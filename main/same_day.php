<?php
/**
 * same_day.php
 *
 * Triggered daily by Google Apps Script cron.
 * Sends a reminder email to customers whose arrival is today.
 * Reads from prenotazioni (DB), marks `Today Mail` = 'Y' after sending.
 *
 * Authentication: SHA-256 hashed token sent via POST, hash stored in env.
 * Gmail OAuth files live in /app (blocked by web.config).
 */
 declare(strict_types=1);
require_once __DIR__ . '/require_https.php';
require_once __DIR__ . '/clock.php';
require_once __DIR__ . '/log_retention.php';


error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// --- LOG SETUP ---------------------------------------------------------------
// Outside the code folder; the web identity needs Modify rights on this folder.
$logDir = 'D:/inetpub/webs/example-site/webhook_logs/';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0750, true);
}

// One file per day; pruneOldLogs() at the end of this script deletes files older
// than LOG_RETENTION_DAYS (see log_retention.php).
$logFile      = datedLogPath($logDir, 'same_day_debug', 'txt');
$errorLogFile = datedLogPath($logDir, 'php_error', 'log');

ini_set('error_log', $errorLogFile);

/**
 * Append a line to a log file. A logging failure must never break the job,
 * so the @ hides the PHP warning (which IIS would turn into an HTTP 500).
 * LOCK_EX stops two simultaneous requests from interleaving their lines.
 */
function safeAppend(string $file, string $line): void {
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

function sdlog(string $msg): void {
    global $logFile;
    safeAppend($logFile, '[' . date('c') . '] ' . $msg . "\n");
}

sdlog('====== NEW REQUEST ======');

// --- POST ONLY ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

// --- LOAD ENV ----------------------------------------------------------------
require 'D:/inetpub/webs/example-site/integration2/vendor/autoload.php';

$envDir = 'D:/inetpub/webs/example-site';

// Load db.env for database credentials and CRON_TOKEN_HASH
$dbEnvFile = 'db.env';
if (!file_exists($envDir . '/' . $dbEnvFile)) {
    sdlog('FATAL: db.env not found');
    http_response_code(500);
    exit;
}

$dotenvDb = Dotenv\Dotenv::createImmutable($envDir, $dbEnvFile);
$dotenvDb->load();

// --- TOKEN AUTHENTICATION ----------------------------------------------------
// The Apps Script sends a token via POST. We compare its SHA-256 hash
// against the hash stored in db.env as CRON_TOKEN_HASH.
// To generate: php -r "echo hash('sha256', 'your_new_secret_token');"
$expectedHash = $_ENV['CRON_TOKEN_HASH'] ?? '';

if ($expectedHash === '') {
    sdlog('FATAL: CRON_TOKEN_HASH not set in env');
    http_response_code(500);
    exit;
}

$rawBody = file_get_contents('php://input');
$postData = [];
parse_str($rawBody, $postData);
$token = $postData['token'] ?? '';

if ($token === '' || !hash_equals($expectedHash, hash('sha256', $token))) {
    sdlog('REJECT: invalid or missing token');
    http_response_code(403);
    exit;
}

sdlog('AUTH: token accepted');

// --- DATABASE CONNECTION -----------------------------------------------------
$dbHost = $_ENV['DB_HOST'] ?? '';
$dbName = $_ENV['DB_NAME'] ?? '';
$dbUser = $_ENV['DB_USER'] ?? '';
$dbPass = $_ENV['DB_PASS'] ?? '';

if ($dbHost === '' || $dbName === '' || $dbUser === '' || $dbPass === '') {
    sdlog('FATAL: Database credentials missing');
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
    sdlog('FATAL: DB connection failed');
    http_response_code(500);
    exit;
}

// --- GMAIL CLIENT SETUP ------------------------------------------------------
$appDir          = dirname(__DIR__) . '/app';
$cacertPath      = $appDir . '/cacert.pem';
$credentialsPath = $appDir . '/credentials.json';
$tokenPath       = $appDir . '/token.json';

foreach (['cacert.pem' => $cacertPath, 'credentials.json' => $credentialsPath, 'token.json' => $tokenPath] as $name => $path) {
    if (!file_exists($path)) {
        sdlog("FATAL: {$name} not found at {$appDir}");
        http_response_code(500);
        exit;
    }
}

putenv("CURL_CA_BUNDLE={$cacertPath}");

use Google\Client;
use Google\Service\Gmail;
use GuzzleHttp\Client as GuzzleClient;

$guzzle = new GuzzleClient([
    'verify' => $cacertPath,
]);

$client = new Client();
$client->setHttpClient($guzzle);
$client->setApplicationName('Gmail API PHP');
$client->setScopes(Gmail::GMAIL_SEND);
$client->setAuthConfig($credentialsPath);
$client->setAccessType('offline');

$accessToken = json_decode(file_get_contents($tokenPath), true);
if (!$accessToken) {
    sdlog('FATAL: token.json is empty or invalid');
    http_response_code(500);
    exit;
}
$client->setAccessToken($accessToken);

if ($client->isAccessTokenExpired()) {
    if ($client->getRefreshToken()) {
        $newToken = $client->fetchAccessTokenWithRefreshToken($client->getRefreshToken());
        if (!isset($newToken['error'])) {
            file_put_contents($tokenPath, json_encode($client->getAccessToken()));
            sdlog('GMAIL: token refreshed');
        } else {
            sdlog('FATAL: token refresh failed');
            http_response_code(500);
            exit;
        }
    } else {
        sdlog('FATAL: no refresh token available');
        http_response_code(500);
        exit;
    }
}

$gmailService = new Gmail($client);

// --- LOAD INLINE IMAGE -------------------------------------------------------
$imagePath = __DIR__ . '/strisce.png';
if (!file_exists($imagePath)) {
    sdlog('WARN: strisce.png not found, emails will be sent without image');
    $hasImage = false;
} else {
    $hasImage      = true;
    $imageFilename = basename($imagePath);
    $imageMimeType = mime_content_type($imagePath);
    $imageBase64   = base64_encode(file_get_contents($imagePath));
    $contentId     = 'parking_image_001';
}

// --- QUERY TODAY'S ARRIVALS --------------------------------------------------
try {
    $stmt = $pdo->prepare("
        SELECT *
          FROM `prenotazioni`
         WHERE `Active` = 'Y'
           AND `Today Mail` = 'N'
           AND DATE(`Arrival DateTime`) = :today
    ");
    $stmt->execute([':today' => campsiteToday()]);
    $rows = $stmt->fetchAll();
} catch (PDOException $e) {
    sdlog('FATAL: query failed');
    safeAppend($errorLogFile, '[' . date('c') . '] same_day query: ' . $e->getMessage() . "\n");
    http_response_code(500);
    exit;
}

if (empty($rows)) {
    sdlog('INFO: no arrivals today needing reminder');
} else {
    sdlog('INFO: ' . count($rows) . ' arrival(s) today');
}

// --- PREPARED STATEMENT FOR MARKING SENT -------------------------------------
$stmtMark = $pdo->prepare("
    UPDATE `prenotazioni`
       SET `Today Mail` = 'Y'
     WHERE `Registration Code` = :regCode
       AND `Today Mail` = 'N'
     LIMIT 1
");

// --- SEND REMINDERS ----------------------------------------------------------
$sent   = 0;
$failed = 0;

foreach ($rows as $row) {
    $email         = trim($row['Mail'] ?? '');
    $code          = $row['Registration Code'] ?? '';
    $arrivalDate   = $row['Arrival DateTime'] ?? '';
    $departureDate = $row['Departure DateTime'] ?? '';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        sdlog("WARN: invalid email for {$code}");
        $failed++;
        continue;
    }

    // Build HTML body
    $subject = "Reminder: Your Reservation for Today";

    $htmlBody = <<<EOD
<html>
<body style="font-family: sans-serif; font-size: 14px; color: #222;">
<p>🛑 <strong>Automatic Message – Please Do Not Reply</strong></p>

<p>We remind you of your reservation for today with:<br>
<strong>Registration Code:</strong> {$code}<br>
<strong>Arrival DateTime:</strong> <strong>{$arrivalDate}</strong><br>
<strong>Departure DateTime:</strong> <strong>{$departureDate}</strong></p>

<p>🔗 <a href="https://www.example.com/info/info_en.html" target="_blank">SOME USEFUL INFO</a></p>
EOD;

    if ($hasImage) {
        $htmlBody .= <<<EOD

<p>How to park:</p>
<img src="cid:{$contentId}" style="max-width:400px; border:2px solid #eee;"><br>
EOD;
    }

    $htmlBody .= <<<'EOD'

<p><strong>In case your reservation has already been canceled, please ignore this email.</strong></p>

<hr>

<p>🇬🇧 <strong>English</strong>:<br>
- Any cancellation with the right to a refund must be communicated not later than 7 days from the given arrival. If the written cancellation is received within 7 days from your arrival, there will be no refund. All refunds have the management costs subtracted from their amount.<br>
- It is mandatory to communicate any delay of your arrival. If no communication is received after 30 minutes from your supposed arrival, the reservation might get cancelled with no refund right.<br>
- In case of any notified delay, the staff reserves any right to ask the client to free their pitch before the departure time provided in the current email.<br>
- The vehicle must respect the length provided in the reservation, including bike racks, motorbike carriers and any other accessory that increases its overall size. Otherwise the right to the reservation lapses, with no refund.<br>
- The reception is open from 08:30 to 19:45.<br>
- <strong>It is not possible to enter or leave after the closing of the reception</strong>.</p>

<p>🇮🇹 <strong>Italiano</strong>:<br>
- Qualsiasi cancellazione con diritto al rimborso deve essere comunicata non oltre 7 giorni dalla data di arrivo indicata. Se la cancellazione scritta viene ricevuta entro o meno di 7 giorni dall'arrivo, non è previsto alcun rimborso. Tutti i rimborsi saranno decurtati dei costi di gestione.<br>
- È obbligatorio comunicare qualsiasi ritardo nell'arrivo. In mancanza di comunicazione entro 30 minuti dall'orario previsto, la prenotazione potrà essere annullata senza diritto a rimborso.<br>
- In caso di ritardo notificato, lo staff si riserva il diritto di richiedere al cliente di liberare la piazzola entro l'orario di partenza indicato in questa email.<br>
- Il mezzo deve rispettare le misure di lunghezza fornite in prenotazione, comprensive di portabici, portamoto e altri accessori che ne aumentano l'ingombro. In caso contrario il diritto alla prenotazione decade, senza rimborso.<br>
- La reception è aperta dalle 08:30 alle 19:45.<br>
- <strong>Non è possibile entrare o uscire dopo la chiusura della reception</strong>.</p>

<p>🇫🇷 <strong>Français</strong>:<br>
- Toute annulation avec droit à remboursement doit être communiquée au plus tard 7 jours avant la date d'arrivée prévue. Si l'annulation écrite est reçue moins de 7 jours avant votre arrivée, aucun remboursement ne sera accordé. Tous les remboursements seront déduits des frais de gestion.<br>
- Il est obligatoire de signaler tout retard d'arrivée. En cas d'absence de communication 30 minutes après l'heure d'arrivée prévue, la réservation pourra être annulée sans droit à remboursement.<br>
- En cas de retard signalé, le personnel se réserve le droit de demander au client de libérer l'emplacement avant l'heure de départ indiquée dans cet e-mail.<br>
- Le véhicule doit respecter les dimensions de longueur indiquées lors de la réservation, y compris porte-vélos, porte-motos et autres accessoires qui en augmentent l'encombrement. Dans le cas contraire, le droit à la réservation est perdu, sans remboursement.<br>
- La réception est ouverte de 08:30 à 19:45.<br>
- <strong>Il n'est pas possible d'entrer ou de sortir après la fermeture de la réception</strong>.</p>

<p>🇩🇪 <strong>Deutsch</strong>:<br>
- Jede Stornierung mit Anspruch auf Rückerstattung muss spätestens 7 Tage vor dem angegebenen Ankunftsdatum mitgeteilt werden. Wird die schriftliche Stornierung innerhalb oder weniger als 7 Tage vor der Ankunft erhalten, besteht kein Anspruch auf Rückerstattung. Alle Rückerstattungen werden abzüglich der Verwaltungskosten ausgezahlt.<br>
- Es ist verpflichtend, eine Verspätung bei der Ankunft mitzuteilen. Erfolgt innerhalb von 30 Minuten nach der geplanten Ankunftszeit keine Mitteilung, kann die Reservierung ohne Rückerstattung storniert werden.<br>
- Im Falle einer mitgeteilten Verspätung behält sich das Personal das Recht vor, den Kunden aufzufordern, den Stellplatz vor der angegebenen Abreisezeit zu räumen.<br>
- Das Fahrzeug muss die bei der Reservierung angegebene Länge einhalten, einschließlich Fahrradträger, Motorradträger und sonstigem Zubehör, das die Abmessungen vergrößert. Andernfalls erlischt der Anspruch auf die Reservierung, ohne Rückerstattung.<br>
- Die Rezeption ist von 08:30 bis 19:45 Uhr geöffnet.<br>
- <strong>Ein- oder Ausfahrt nach Schließung der Rezeption ist nicht möglich.</strong></p>

<p>🇪🇸 <strong>Español</strong>:<br>
- Cualquier cancelación con derecho a reembolso debe ser comunicada como máximo 7 días antes de la fecha de llegada prevista. Si la cancelación escrita se recibe con menos de 7 días de antelación, no se realizará ningún reembolso. Todos los reembolsos estarán sujetos a la deducción de los gastos de gestión.<br>
- Es obligatorio comunicar cualquier retraso en la llegada. Si no se recibe ninguna notificación 30 minutos después de la hora prevista de llegada, la reserva puede ser cancelada sin derecho a reembolso.<br>
- En caso de retraso notificado, el personal se reserva el derecho de solicitar al cliente que libere su plaza antes de la hora de salida indicada en este correo electrónico.<br>
- El vehículo debe respetar las medidas de longitud indicadas en la reserva, incluidos portabicicletas, portamotos y otros accesorios que aumenten su tamaño. En caso contrario, el derecho a la reserva decae, sin reembolso.<br>
- La recepción está abierta de 08:30 a 19:45.<br>
- <strong>No es posible entrar ni salir después del cierre de la recepción.</strong></p>
</body>
</html>
EOD;

    // --- BUILD MIME MESSAGE --------------------------------------------------
    $boundary = uniqid('rel_');

    $raw  = "To: {$email}\r\n";
    $raw .= "Subject: {$subject}\r\n";
    $raw .= "MIME-Version: 1.0\r\n";
    $raw .= "Content-Type: multipart/related; boundary=\"{$boundary}\"\r\n\r\n";

    // Part 1: HTML
    $raw .= "--{$boundary}\r\n";
    $raw .= "Content-Type: text/html; charset=UTF-8\r\n";
    $raw .= "Content-Transfer-Encoding: 7bit\r\n\r\n";
    $raw .= $htmlBody . "\r\n\r\n";

    // Part 2: Inline image (if available)
    if ($hasImage) {
        $raw .= "--{$boundary}\r\n";
        $raw .= "Content-Type: {$imageMimeType}; name=\"{$imageFilename}\"\r\n";
        $raw .= "Content-Transfer-Encoding: base64\r\n";
        $raw .= "Content-ID: <{$contentId}>\r\n";
        $raw .= "Content-Disposition: inline; filename=\"{$imageFilename}\"\r\n\r\n";
        $raw .= chunk_split($imageBase64) . "\r\n";
    }

    $raw .= "--{$boundary}--";

    // Gmail API requires base64url encoding
    $mime = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

    $message = new Gmail\Message();
    $message->setRaw($mime);

    try {
        $gmailService->users_messages->send('me', $message);
        sdlog("MAIL OK: sent reminder for {$code}");

        $stmtMark->execute([':regCode' => $code]);
        $sent++;
    } catch (\Exception $e) {
        sdlog("MAIL FAIL: {$code}: " . $e->getMessage());
        $failed++;
    }
}

sdlog("REMINDERS: {$sent} sent, {$failed} failed out of " . count($rows));

// --- FLUSH INACTIVE ROWS OLDER THAN 30 DAYS ---------------------------------
$flushed = 0;
try {
    $flush = $pdo->prepare("
        DELETE FROM `prenotazioni`
         WHERE `Active` = 'N'
           AND `Timestamp` < :cutoff
    ");
    $flush->execute([':cutoff' => campsiteToday('-30 days')]);
    $flushed = $flush->rowCount();

    if ($flushed > 0) {
        sdlog("CLEANUP: deleted {$flushed} inactive row(s) older than 30 days");
    }
} catch (PDOException $e) {
    sdlog('CLEANUP ERROR: ' . $e->getMessage());
    // Non-critical — will try again next run
}

// --- ANONYMIZE PERSONAL DATA IN USCITI OLDER THAN 12 MONTHS -----------------
// GDPR Art. 5(1)(e) — storage limitation.
//
// usciti contains only checked-out guests, so there is no ambiguity about
// late arrivals or pushed-forward reservations — every row here is a
// completed stay. Personal identifiers are wiped once Departure DateTime
// exceeds 12 months. Financial and booking columns are kept to satisfy the
// 10-year Italian fiscal retention obligation (D.P.R. 633/1972).
//
// Fields anonymized : Name, Mail, Telefono, Plate, Nationality, Notes
//                     (Notes is free text: staff may have typed names or
//                     phone numbers into it, so it is wiped like the rest)
// Fields preserved  : Registration Code, Amount, Arrival/Departure DateTime,
//                     Timestamp, Entry Timestamp, Payment Method
//
// The guard (not yet anonymized OR notes still present) makes the UPDATE idempotent —
// safe to run daily without touching already-anonymized rows.
// -----------------------------------------------------------------------------
$anonymized = 0;
try {
    $anon = $pdo->prepare("
        UPDATE `usciti`
           SET `Name`        = 'ANONYMIZED',
               `Mail`        = 'anonymized@deleted.invalid',
               `Telefono`    = NULL,
               `Plate`       = 'ANONYMIZED',
               `Nationality` = NULL,
               `Notes`       = NULL
         WHERE `Departure DateTime` < :cutoff
           AND (`Name` != 'ANONYMIZED' OR `Notes` IS NOT NULL)
    ");
    $anon->execute([':cutoff' => campsiteToday('-12 months')]);
    $anonymized = $anon->rowCount();

    if ($anonymized > 0) {
        sdlog("ANONYMIZE [usciti]: {$anonymized} row(s) anonymized (departure > 12 months ago)");
    }
} catch (PDOException $e) {
    sdlog('ANONYMIZE ERROR [usciti]: ' . $e->getMessage());
    // Non-critical — will retry on next run
}

// --- PURGE ANONYMISED SOFT-DELETED ROWS OLDER THAN 30 DAYS ------------------
// GDPR Art. 5(1)(e) — storage limitation, second stage. Same 30-day rule as the
// prenotazioni flush above.
//
// When staff press "delete" in the Gestionale, the row is NOT removed: it is
// marked Active = 'N' and its personal columns are overwritten with
// 'ANONYMIZED' (see app/actions/delete*.php in the Gestionale project).
// Without this step those empty shells would pile up forever.
//
// A row is purged only if ALL of these hold:
//   Active = 'N'          -> it was soft-deleted
//   Name   = 'ANONYMIZED' -> it really was anonymised (a row that somehow
//                            escaped anonymisation is never deleted silently)
//   Timestamp < cutoff    -> created more than 30 days ago. Timestamp is the
//                            CREATION date; the tables have no "deleted on"
//                            column, same limitation as the 30-day flush above.
//
// The table name is interpolated into the SQL because PDO cannot bind
// identifiers (only values). That is safe here because the names come from
// this hard-coded list, never from user input.
// -----------------------------------------------------------------------------
$purged = 0;
foreach (['registrati', 'stanziali', 'rimessaggi'] as $table) {
    try {
        $purge = $pdo->prepare("
            DELETE FROM `{$table}`
             WHERE `Active`    = 'N'
               AND `Name`      = 'ANONYMIZED'
               AND `Timestamp` < :cutoff
        ");
        $purge->execute([':cutoff' => campsiteToday('-30 days')]);
        $n = $purge->rowCount();
        $purged += $n;

        if ($n > 0) {
            sdlog("PURGE [{$table}]: deleted {$n} anonymised row(s) older than 30 days");
        }
    } catch (PDOException $e) {
        sdlog("PURGE ERROR [{$table}]: " . $e->getMessage());
        // Non-critical — will retry on next run
    }
}

// --- DELETE LOG FILES OLDER THAN THE RETENTION PERIOD ------------------------
// Logs hold reservation codes and IP addresses; keep them LOG_RETENTION_DAYS only.
// Two folders: the shared webhook_logs/ and main/logs/ (HTTPS rejections).
$logsPruned = pruneOldLogs($logDir, ['same_day_debug', 'webhook_debug', 'php_error'])
            + pruneOldLogs(__DIR__ . '/logs/', ['https_reject']);
if ($logsPruned > 0) {
    sdlog("LOGS: deleted {$logsPruned} log file(s) older than " . LOG_RETENTION_DAYS . ' days');
}

sdlog('DONE');
http_response_code(200);
echo "OK ({$sent} sent, {$failed} failed, {$flushed} flushed, {$anonymized} anonymized)";