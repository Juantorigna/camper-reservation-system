<?php
// ============================================================
// STRIPE WEBHOOK HANDLER — DB VERSION (PHP 8+, HARDENED)
//
// Listens for checkout.session.completed, reads reservation_ids
// from Stripe metadata, sets Active = 'Y' in prenotazioni.
//
// Security model:
//   - Stripe signature verification (primary auth)
//   - DB-based idempotency with transactional processing
//   - Logs directory blocked by web.config (deploy logs/web.config)
//   - .env lives outside web root (D:/inetpub/webs/...)
//   - 200 returned ONLY after successful processing
// ============================================================

declare(strict_types=1);
require_once __DIR__ . '/require_https.php';

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// --- REJECT NON-POST IMMEDIATELY ---------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

// --- LOG SETUP ---------------------------------------------------------------
// Outside the code folder; the web identity needs Modify rights on this folder.
$logDir = 'D:/inetpub/webs/example-site/webhook_logs/';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0750, true);
}

// One file per day. Old files are deleted by same_day.php (the daily job), see log_retention.php.
require_once __DIR__ . '/log_retention.php';
$logFile      = datedLogPath($logDir, 'webhook_debug', 'txt');
$errorLogFile = datedLogPath($logDir, 'php_error', 'log');

ini_set('error_log', $errorLogFile);

/**
 * Append a line to a log file. A logging failure must never break a payment,
 * so the @ hides the PHP warning (which IIS would turn into an HTTP 500).
 * LOCK_EX stops two simultaneous requests from interleaving their lines.
 */
function safeAppend(string $file, string $line): void {
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

/**
 * Append a timestamped line to the debug log.
 * Centralised to avoid repetition and ensure consistent format.
 */
function wlog(string $msg): void {
    global $logFile;
    safeAppend($logFile, '[' . date('c') . '] ' . $msg . "\n");
}

wlog('====== NEW REQUEST ======');

// --- ERROR HANDLERS ----------------------------------------------------------
set_error_handler(function (int $no, string $str, string $file, int $line) use ($errorLogFile): bool {
    $m = sprintf("[%s] ERROR %d: %s in %s:%d\n", date('c'), $no, $str, basename($file), $line);
    wlog("ERROR: $str (line $line)");
    safeAppend($errorLogFile, $m);
    return true;
});

set_exception_handler(function (\Throwable $ex) use ($errorLogFile): void {
    $m = sprintf("[%s] EXCEPTION: %s in %s:%d\n", date('c'), $ex->getMessage(), basename($ex->getFile()), $ex->getLine());
    wlog('EXCEPTION: ' . $ex->getMessage());
    safeAppend($errorLogFile, $m);
});

register_shutdown_function(function () use ($errorLogFile): void {
    $e = error_get_last();
    if ($e && ($e['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR))) {
        $m = sprintf("[%s] FATAL: %s in %s:%d\n", date('c'), $e['message'], basename($e['file']), $e['line']);
        wlog('FATAL: ' . $e['message']);
        safeAppend($errorLogFile, $m);
    }
});

// --- AUTOLOAD ----------------------------------------------------------------
require 'D:/inetpub/webs/example-site/integration2/vendor/autoload.php';

// --- LOAD ENV ----------------------------------------------------------------
// The .env file is outside the web root — that's the real protection.
// A direct path is clearer and equally secure as encrypting it with a key
// stored on the same server (see notes below).
$envDir  = 'D:/inetpub/webs/example-site';
$envFile = 'stripe.env';

if (!file_exists($envDir . '/' . $envFile)) {
    wlog('FATAL: env file not found');
    http_response_code(500);
    exit;
}

$dotenv = Dotenv\Dotenv::createImmutable($envDir, $envFile);
$dotenv->load();

// --- LOAD DB ENV -------------------------------------------------------------
$dbEnvFile = 'db.env';

if (!file_exists($envDir . '/' . $dbEnvFile)) {
    wlog('FATAL: db.env not found');
    http_response_code(500);
    exit;
}

$dotenvDb = Dotenv\Dotenv::createImmutable($envDir, $dbEnvFile);
$dotenvDb->load();

// --- STRIPE SETUP ------------------------------------------------------------
$stripeSecretKey = $_ENV['STRIPE_SECRET_KEY'] ?? '';
$endpointSecret  = $_ENV['STRIPE_WEBHOOK_SECRET'] ?? '';

if ($stripeSecretKey === '' || $endpointSecret === '') {
    wlog('FATAL: Stripe credentials missing from env');
    http_response_code(500);
    exit;
}

\Stripe\Stripe::setApiKey($stripeSecretKey);

// --- DATABASE SETUP (credentials from db.env) --------------------------------
$dbHost = $_ENV['DB_HOST'] ?? '';
$dbName = $_ENV['DB_NAME'] ?? '';
$dbUser = $_ENV['DB_USER'] ?? '';
$dbPass = $_ENV['DB_PASS'] ?? '';

if ($dbHost === '' || $dbName === '' || $dbUser === '' || $dbPass === '') {
    wlog('FATAL: Database credentials missing from env');
    http_response_code(500);
    exit;
}

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    // Do NOT log PDO messages — they can contain credentials in DSN strings
    wlog('FATAL: DB connection failed');
    http_response_code(500);
    exit;
}

// --- READ & VERIFY PAYLOAD ---------------------------------------------------
$payload    = file_get_contents('php://input');
$sig_header = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';

if ($payload === false || $payload === '' || $sig_header === '') {
    wlog('REJECT: empty payload or missing signature header');
    http_response_code(400);
    exit;
}

try {
    $event = \Stripe\Webhook::constructEvent($payload, $sig_header, $endpointSecret);
} catch (\UnexpectedValueException $e) {
    wlog('REJECT: invalid payload');
    http_response_code(400);
    exit;
} catch (\Stripe\Exception\SignatureVerificationException $e) {
    wlog('REJECT: signature verification failed');
    http_response_code(400);
    exit;
}

wlog("EVENT: {$event->type} ({$event->id})");

// --- IDEMPOTENCY (DB-BASED) --------------------------------------------------
// The webhook_events table has a UNIQUE constraint on event_id.
// INSERT IGNORE silently skips if the event was already recorded.
// We only mark processed=1 AFTER the business logic succeeds.
// If a previous attempt failed (processed=0), we allow retry.
try {
    $insert = $pdo->prepare("
        INSERT IGNORE INTO `webhook_events` (`event_id`, `event_type`, `processed`)
        VALUES (:eid, :etype, 0)
    ");
    $insert->execute([
        ':eid'   => $event->id,
        ':etype' => $event->type,
    ]);

    // rowCount = 0 means event_id already existed — but was it processed?
    if ($insert->rowCount() === 0) {
        $check = $pdo->prepare("
            SELECT `processed` FROM `webhook_events` WHERE `event_id` = :eid LIMIT 1
        ");
        $check->execute([':eid' => $event->id]);
        $row = $check->fetch();

        if ($row && (int)$row['processed'] === 1) {
            // Successfully processed before — true duplicate, skip
            wlog("SKIP: duplicate event {$event->id} (already processed)");
            http_response_code(200);
            echo 'OK (duplicate)';
            exit;
        }

        // processed=0 means a previous attempt failed — allow retry
        wlog("RETRY: event {$event->id} exists but was not processed, retrying");
    }
} catch (PDOException $e) {
    // If dedup table is broken, don't block processing.
    // The UPDATE itself is idempotent (Active N→Y is a no-op if already Y).
    wlog('WARN: dedup check failed, continuing');
}

// Set to true below when at least one reservation was activated. It is read
// AFTER the response to Stripe has been sent, to start the pitch engine.
$runEngine = false;

// --- PROCESS CHECKOUT COMPLETED ----------------------------------------------
if ($event->type === 'checkout.session.completed') {
    wlog('PROCESS: handling checkout.session.completed');

    $session = $event->data->object;

    // ── Extract reservation_ids from metadata ────────────────────────────
    // create_stripe_checkout_session.php sends:
    //   'metadata' => [
    //       'reservation_ids'     => 'ABC123,DEF456',     (comma-separated)
    //       'per_vehicle_amounts' => '25.00,30.00',
    //   ]
    $idsRaw = trim((string)($session->metadata->reservation_ids ?? ''));

    if ($idsRaw === '') {
        wlog('ERROR: no reservation_ids in session metadata');
        // Log metadata keys only (not values) for safe debugging
        $keys = is_object($session->metadata)
            ? implode(', ', array_keys((array)$session->metadata))
            : 'none';
        wlog("DEBUG: metadata keys present: {$keys}");
        // Return 200 — retrying won't fix missing metadata
        http_response_code(200);
        echo 'OK (no reservation ids)';
        exit;
    }

    // Split and validate each registration code individually
    $reservationIds = array_filter(array_map('trim', explode(',', $idsRaw)));

    if (empty($reservationIds)) {
        wlog('ERROR: reservation_ids parsed to empty list');
        http_response_code(200);
        echo 'OK (empty ids)';
        exit;
    }

    foreach ($reservationIds as $rid) {
        if (!preg_match('/^[A-Za-z0-9\-]{4,64}$/', $rid)) {
            wlog("ERROR: invalid reservation ID format: {$rid}");
            http_response_code(200);
            echo 'OK (bad format)';
            exit;
        }
    }

    wlog('INFO: reservation_ids = ' . implode(', ', $reservationIds));

    // ── Ownership check: customer_email must match Mail in DB ────────
    // Defence-in-depth: even though create_stripe_checkout_session.php
    // already validates this, we re-verify at activation time.
    $customerEmail = trim((string)($session->customer_email ?? ''));

    if ($customerEmail === '') {
        wlog('ERROR: no customer_email on Stripe session — cannot verify ownership');
        http_response_code(200);  // don't retry; metadata issue
        echo 'OK (no customer email)';
        exit;
    }

    try {
        $ownerPlaceholders = [];
        $ownerParams       = [':ownerEmail' => $customerEmail];
        foreach ($reservationIds as $i => $rid) {
            $key = ":orid{$i}";
            $ownerPlaceholders[] = $key;
            $ownerParams[$key]   = $rid;
        }
        $ownerIn = implode(',', $ownerPlaceholders);

        $ownerStmt = $pdo->prepare("
            SELECT `Registration Code`
              FROM `prenotazioni`
             WHERE `Registration Code` IN ({$ownerIn})
               AND LOWER(`Mail`) = LOWER(:ownerEmail)
        ");
        $ownerStmt->execute($ownerParams);
        $ownedRows = $ownerStmt->fetchAll(PDO::FETCH_COLUMN, 0);

        $notOwned = array_diff($reservationIds, $ownedRows);
        if (!empty($notOwned)) {
            wlog('REJECT: ownership mismatch — IDs not belonging to ' . $customerEmail . ': ' . implode(', ', $notOwned));
            // Return 200 so Stripe doesn't retry a fundamentally bad request
            http_response_code(200);
            echo 'OK (ownership mismatch)';
            exit;
        }

        wlog('OK: ownership verified for ' . $customerEmail);
    } catch (PDOException $e) {
        // If the ownership check itself fails, log and halt.
        // Better to fail safe than activate unverified IDs.
        wlog('ERROR: ownership check query failed');
        http_response_code(500);
        echo 'DB error (ownership check)';
        exit;
    }

    // ── Update prenotazioni: set Active + Paid = 'Y' for each ID ────────
    try {
        $stmtUpdate = $pdo->prepare("
            UPDATE `prenotazioni`
               SET `Active` = 'Y',
                   `Paid`   = 'Y'
             WHERE `Registration Code` = :regCode
               AND `Active` = 'N'
             LIMIT 1
        ");

        $stmtCheck = $pdo->prepare("
            SELECT `Active`, `Paid`
              FROM `prenotazioni`
             WHERE `Registration Code` = :regCode
             LIMIT 1
        ");

        $activated = 0;
        $skipped   = 0;
        $notFound  = 0;

        foreach ($reservationIds as $rid) {
            $stmtUpdate->execute([':regCode' => $rid]);

            if ($stmtUpdate->rowCount() > 0) {
                wlog("OK: activated {$rid}");
                $activated++;
            } else {
                // Diagnostic — why wasn't it updated?
                $stmtCheck->execute([':regCode' => $rid]);
                $row = $stmtCheck->fetch();

                if ($row) {
                    wlog("WARN: {$rid} exists, Active='{$row['Active']}' Paid='{$row['Paid']}' — no update needed");
                    $skipped++;
                } else {
                    wlog("WARN: no row found for {$rid}");
                    $notFound++;
                }
            }
        }

        wlog("SUMMARY: {$activated} activated, {$skipped} already active, {$notFound} not found");

        // ── Send confirmation email if any reservations were activated ────
        if ($activated > 0) {
            try {
                require_once __DIR__ . '/send_mail_one.php';
                wlog("MAIL: send_mail_one.php executed");
            } catch (\Throwable $e) {
                wlog("MAIL ERROR: " . $e->getMessage());
                // Don't return 500 — reservation is already active.
                // A failed email shouldn't trigger a Stripe retry.
            }
        }

        // ── Pitch engine: allocation + reservation blocks ────────────────
        // Deliberately OUTSIDE the mail try/catch above. send_mail_one.php can
        // stop early (bad address, Gmail token problem, missing OAuth file) and
        // the try/catch above swallows every error, so execution always arrives
        // here whether the email was delivered or not. The engine must run in
        // both cases: it only needs the reservation to be Active = 'Y'.
        // The actual call happens after the response to Stripe (see below).
        if ($activated > 0) {
            $runEngine = true;
        }

        // Mark event as fully processed
        try {
            $pdo->prepare("UPDATE `webhook_events` SET `processed` = 1 WHERE `event_id` = :eid")
                ->execute([':eid' => $event->id]);
        } catch (PDOException $e) {
            // Non-critical — event won't be reprocessed anyway (UNIQUE constraint)
        }

    } catch (PDOException $e) {
        wlog('ERROR: DB update failed');
        // Log full error only to the error log (not the debug log)
        safeAppend($errorLogFile, '[' . date('c') . '] DB update error: ' . $e->getMessage() . "\n");
        // Return 500 so Stripe retries
        http_response_code(500);
        echo 'DB error';
        exit;
    }

} else {
    // Unhandled event type — acknowledge so Stripe stops sending it
    wlog("SKIP: unhandled event type {$event->type}");
    try {
        $pdo->prepare("UPDATE `webhook_events` SET `processed` = 1 WHERE `event_id` = :eid")
            ->execute([':eid' => $event->id]);
    } catch (PDOException $e) {
        // Non-critical
    }
}

// --- SUCCESS -----------------------------------------------------------------
http_response_code(200);
echo 'OK';

// --- PITCH ENGINE (after the response, non-critical) --------------------------
// Stripe only needs the 200. fastcgi_finish_request() (when the PHP build has it)
// sends the response and closes the connection, while the script keeps running.
// ignore_user_abort() keeps it running even if Stripe hangs up first.
if ($runEngine) {
    ignore_user_abort(true);
    set_time_limit(60);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    try {
        require_once __DIR__ . '/trigger_engine.php';
        triggerEngineRun(
            (string)($_ENV['AUTOASSIGN_URL'] ?? ''),
            (string)($_ENV['AUTOASSIGN_SECRET'] ?? ''),
            'wlog',
            dirname(__DIR__) . '/app/cacert.pem'
        );
    } catch (\Throwable $e) {
        wlog('ENGINE ERROR: ' . $e->getMessage());
    }
}

// --- HOUSEKEEPING (runs after response, non-critical) ------------------------

// Prune dedup rows older than 7 days
try {
    $pdo->exec("DELETE FROM `webhook_events` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL 7 DAY)");
} catch (PDOException $e) {
    // Will clean up next time
}

// Prune log files older than 2 days
try {
    $cutoff = strtotime('-2 days');
    foreach (scandir($logDir) as $f) {
        if ($f === '.' || $f === '..' || $f === 'web.config') continue;
        $path = $logDir . $f;
        if (!is_file($path)) continue;
        if (preg_match('/\.(php|env|lock|config)$/i', $f)) continue;
        $mtime = @filemtime($path);
        if ($mtime && $mtime < $cutoff) {
            @unlink($path);
        }
    }
} catch (\Throwable $e) {
    // Non-critical
}

wlog('DONE');