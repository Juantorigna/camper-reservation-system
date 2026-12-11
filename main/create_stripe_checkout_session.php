<?php
require_once __DIR__ . '/require_https.php';
require_once __DIR__ . '/fees.php';
/**
 * create_stripe_checkout_session.php
 * Receives a JSON POST from redirectToStripeCheckout() and creates
 * a Stripe Checkout session, returning the redirect URL.
 *
 * Security stack:
 *   - Session-based CSRF check
 *   - stripe.env + db.env loaded from outside the webroot (never hardcoded)
 *   - Server-side price verification against prenotazioni.Amount
 *   - php://input read exactly once
 *   - All values sanitized before use
 */

header('Content-Type: application/json; charset=utf-8');

// This endpoint must emit ONLY JSON: the browser calls res.json() on the
// response, and any PHP warning printed before the JSON makes that parse fail.
// Send warnings to the error log instead of the response (same settings as
// stripe_webhook.php), and buffer output so a stray notice can be discarded.
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ob_start();

// ini_set() can be overridden by the host's PHP configuration, so also install
// our own error handler. Returning true tells PHP the error is handled and
// stops its built-in handler, which is the part that prints HTML to the page.
set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
    error_log("[stripe] PHP error $errno: $errstr in $errfile:$errline");
    return true;
});

// ── Session & CSRF ────────────────────────────────────────────────────────────
session_start();

// Read php://input exactly once — store it so CSRF check and data parsing
// both use the same read. On some servers the stream cannot be rewound.
$rawInput = file_get_contents('php://input');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfCheck = json_decode($rawInput, true);
    if (
        empty($csrfCheck['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'] ?? '', $csrfCheck['csrf_token'])
    ) {
        http_response_code(403);
        echo json_encode(['error' => 'CSRF token validation failed.']);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method Not Allowed']);
    exit;
}


// ── Autoloader ────────────────────────────────────────────────────────────────
require 'D:/inetpub/webs/example-site/integration2/vendor/autoload.php';


// ── Environment files ─────────────────────────────────────────────────────────
// Both live one level above the webroot:
//   D:/inetpub/webs/example-site/stripe.env
//   D:/inetpub/webs/example-site/db.env
//   D:/inetpub/webs/example-site/reservations/  ← webroot

$envDir = 'D:/inetpub/webs/example-site';

$dotenvStripe = Dotenv\Dotenv::createImmutable($envDir, 'stripe.env');
$dotenvStripe->load();

$dotenvDb = Dotenv\Dotenv::createImmutable($envDir, 'db.env');
$dotenvDb->load();

// ── Stripe credentials ──────────────────────────────────────────────────────
$stripeSecretKey = $_ENV['STRIPE_SECRET_KEY'] ?? '';
if (!$stripeSecretKey) {
    http_response_code(500);
    echo json_encode(['error' => 'Stripe credentials not configured.']);
    exit;
}

\Stripe\Stripe::setApiKey($stripeSecretKey);

// ── Database credentials ────────────────────────────────────────────────────
$dbHost = $_ENV['DB_HOST'] ?? '';
$dbName = $_ENV['DB_NAME'] ?? '';
$dbUser = $_ENV['DB_USER'] ?? '';
$dbPass = $_ENV['DB_PASS'] ?? '';

if (!$dbHost || !$dbName || !$dbUser) {
    http_response_code(500);
    echo json_encode(['error' => 'Database not configured.']);
    exit;
}


// ── Helpers ───────────────────────────────────────────────────────────────────

/**
 * Sanitize a value for use in Stripe API calls and metadata.
 * No htmlspecialchars — that's for HTML output, not API data.
 */
function clean(string $val, string $type = 'text'): string {
    $val = trim($val);
    switch ($type) {
        case 'email':    return filter_var($val, FILTER_SANITIZE_EMAIL);
        case 'number':   return preg_replace('/[^\d.]/', '', $val);
        case 'alphanum': return preg_replace('/[^a-zA-Z0-9\-,]/', '', $val);
        default:
            return strip_tags($val);
    }
}


// ── Parse & validate payload ──────────────────────────────────────────────────
$data = json_decode($rawInput, true);

if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON payload.']);
    exit;
}

$amountRaw      = clean($data['totalCharge']        ?? '', 'number');
$email          = clean($data['email']              ?? '', 'email');
$reservationRaw = clean($data['reservation_ids']    ?? '', 'alphanum');

// Split and re-sanitize each ID individually
$reservationIdsArray = array_filter(array_map(
    fn($id) => preg_replace('/[^a-zA-Z0-9\-]/', '', trim($id)),
    explode(',', $reservationRaw)
));

// Basic client-side validation (server recalculates anyway)
if (!is_numeric($amountRaw) || (float) $amountRaw <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid or missing total charge.']);
    exit;
}

if (empty($reservationIdsArray)) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing reservation IDs.']);
    exit;
}


// ── Server-side price verification ───────────────────────────────────────────
// Query each reservation's Amount from prenotazioni. These amounts were
// calculated server-side by form_to_db.php at submission time.
// The client-submitted totalCharge is NEVER trusted for the Stripe charge.

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbName),
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    error_log('[stripe] DB connection failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Internal error. Please try again.']);
    exit;
}

// Build placeholders for IN clause — one named param per ID
$placeholders = [];
$params       = [];
foreach ($reservationIdsArray as $i => $rid) {
    $key = ":rid{$i}";
    $placeholders[] = $key;
    $params[$key]   = $rid;
}

$inClause = implode(',', $placeholders);

try {
    // Ownership check: every reservation must belong to this email.
    // If someone tampers with reservation_ids to include another
    // customer's ID, that row won't match and the count check below
    // will reject the request.
    $params[':ownerEmail'] = $email;

    $stmt = $pdo->prepare("
        SELECT `Registration Code`, `Amount`
          FROM `prenotazioni`
         WHERE `Registration Code` IN ({$inClause})
           AND `Active` = 'N'
           AND LOWER(`Mail`) = LOWER(:ownerEmail)
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('[stripe] DB query failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Internal error. Please try again.']);
    exit;
}

// Every submitted reservation ID must exist as an inactive row owned by this email
if (count($rows) !== count($reservationIdsArray)) {
    $foundIds  = array_column($rows, 'Registration Code');
    $missing   = array_diff($reservationIdsArray, $foundIds);
    error_log('[stripe] Missing, already active, or email-mismatch reservation IDs: ' . implode(', ', $missing));
    http_response_code(400);
    echo json_encode(['error' => 'One or more reservations not found or already processed.']);
    exit;
}

// Sum server-side amounts and build per-vehicle amounts string
$serverTotal         = 0.0;
$serverAmountsLookup = [];

foreach ($rows as $row) {
    $amt = round((float)$row['Amount'], 2);
    $serverAmountsLookup[$row['Registration Code']] = $amt;
    $serverTotal += $amt;
}

$serverTotal = round($serverTotal, 2);

// Build per_vehicle_amounts in the same order as the submitted IDs
$serverPerVehicleAmounts = [];
foreach ($reservationIdsArray as $rid) {
    $serverPerVehicleAmounts[] = $serverAmountsLookup[$rid];
}

// Compare client total vs server total — reject on mismatch
// The client total includes the online reservation fee; the DB amounts don't.
// Using a small epsilon to avoid floating-point comparison issues
$clientTotal   = round((float)$amountRaw, 2);
$expectedTotal = round($serverTotal + ONLINE_RESERVATION_FEE_CENTS / 100, 2);

if (abs($clientTotal - $expectedTotal) > 0.01) {
    error_log(sprintf(
        '[stripe] Price mismatch: client=%.2f expected=%.2f ids=%s',
        $clientTotal, $expectedTotal, implode(',', $reservationIdsArray)
    ));
    http_response_code(400);
    echo json_encode(['error' => 'Price verification failed. Please refresh and try again.']);
    exit;
}

// ── Use server-calculated total for Stripe ───────────────────────────────────
$amountCents = (int) round($serverTotal * 100);

$reservationIds    = implode(',', $reservationIdsArray);
$perVehicleAmounts = implode(',', $serverPerVehicleAmounts);


// ── Create Stripe Checkout Session ────────────────────────────────────────────
try {
    $session = \Stripe\Checkout\Session::create([
        'payment_method_types' => ['card'],
        'line_items' => [
            [
                'price_data' => [
                    'currency'     => 'eur',
                    'product_data' => ['name' => 'Reservation Payment'],
                    'unit_amount'  => $amountCents,
                ],
                'quantity' => 1,
            ],
            [
                'price_data' => [
                    'currency'     => 'eur',
                    'product_data' => ['name' => 'Reservation fee'],
                    'unit_amount'  => ONLINE_RESERVATION_FEE_CENTS,
                ],
                'quantity' => 1,
            ],
        ],
        'mode'                 => 'payment',
        'success_url'          => 'https://www.example.com/reservations/main/payment_success.html?session_id={CHECKOUT_SESSION_ID}',
        'cancel_url'           => 'https://www.example.com/reservations/main/payment_cancelled.html',
        'client_reference_id'  => $reservationIds,
        'customer_email'       => $email ?: null,
        'metadata'             => [
            'reservation_ids'    => $reservationIds,
            'per_vehicle_amounts'=> $perVehicleAmounts,
            'reservation_fee_cents' => (string) ONLINE_RESERVATION_FEE_CENTS,
            'client_ip'          => $_SERVER['REMOTE_ADDR']      ?? '',
            'user_agent'         => $_SERVER['HTTP_USER_AGENT']  ?? '',
        ],
        'payment_method_options' => [
            'card' => ['request_three_d_secure' => 'any'],
        ],
    ]);

    ob_clean(); // drop anything printed so far; only the JSON below is sent
    echo json_encode(['sessionId' => $session->id, 'url' => $session->url]);

} catch (\Stripe\Exception\ApiErrorException $e) {
    error_log('[stripe] API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Payment session creation failed.']);
    exit;
}