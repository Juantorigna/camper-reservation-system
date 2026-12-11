<?php
/**
 * form_to_db.php
 * Receives one POST per vehicle from sendReservations() and inserts
 * a row into prenotazioni.
 *
 * Security stack:
 *   - Session-based CSRF check
 *   - Dotenv-loaded DB credentials from outside the webroot (never hardcoded)
 *   - Prepared statements (PDO) for all DB writes
 */
require_once __DIR__ . '/require_https.php';
require_once __DIR__ . '/clock.php';
header('Content-Type: text/plain; charset=utf-8');

// ── Session & CSRF ────────────────────────────────────────────────────────────
// session_name must match csrf.php — PHP's default is fine as long as
// both files are on the same domain and neither overrides it.
session_start();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (
        empty($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])
    ) {
        http_response_code(403);
        echo '❌ CSRF token validation failed.';
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo 'Method Not Allowed';
    exit;
}


// ── Dotenv ────────────────────────────────────────────────────────────────────
// db.env lives one level above the webroot — never directly accessible over HTTP.
require 'D:/inetpub/webs/example-site/integration2/vendor/autoload.php';

$envDir = 'D:/inetpub/webs/example-site';
$dotenv = Dotenv\Dotenv::createImmutable($envDir, 'db.env');
$dotenv->load();

$dbHost = $_ENV['DB_HOST'] ?? '';
$dbName = $_ENV['DB_NAME'] ?? '';
$dbUser = $_ENV['DB_USER'] ?? '';
$dbPass = $_ENV['DB_PASS'] ?? '';

if (!$dbHost || !$dbName || !$dbUser) {
    http_response_code(500);
    die('Error: Database credentials not set in environment.');
}


// ── Helpers ───────────────────────────────────────────────────────────────────

function sanitize(string $value, string $type = 'text'): string {
    $value = trim($value);
    switch ($type) {
        case 'email':    return filter_var($value, FILTER_SANITIZE_EMAIL);
        case 'phone':    return preg_replace('/[^\d+]/', '', $value);
        case 'number':   return preg_replace('/[^\d.]/', '', $value);
        case 'alphanum': return preg_replace('/[^a-zA-Z0-9\-]/', '', $value);
        default:
            $value = strip_tags($value);
            $value = str_replace(["\r", "\n", '|'], [' ', ' ', ' '], $value);
            return $value;
    }
}

/**
 * dd/mm/yyyy or dd/mm/yyyy HH:MM  →  yyyy-mm-dd HH:MM:SS (MySQL DATETIME)
 */
function toMysqlDatetime(string $raw): ?string {
    $raw = trim($raw);
    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})(?:\s+(\d{2}):(\d{2}))?$/', $raw, $m)) {
        return sprintf('%s-%s-%s %s:%s:00', $m[3], $m[2], $m[1], $m[4] ?? '00', $m[5] ?? '00');
    }
    return null;
}

/**
 * Map amps (sent as data-amount from the select) to daily electricity surcharge (€).
 *   4A  → 0 €/day
 *   7A  → 5 €/day
 *   10A → 10 €/day
 */
function electricitySurcharge(int $amps): float {
    return match ($amps) {
        4  => 0.0,
        7  => 5.0,
        10 => 10.0,
        default => 0.0,
    };
}


// ── Collect & sanitize POST fields ────────────────────────────────────────────
$d = $_POST;

// Personal / shared fields
$reservationId  = sanitize($d['reservationId']     ?? '', 'alphanum');
$name           = sanitize($d['name']              ?? '');
$countryCode    = sanitize($d['countryCode']       ?? '', 'phone');
$phone          = sanitize($d['phone']             ?? '', 'phone');
$email          = sanitize($d['email']             ?? '', 'email');
$vehicleType    = sanitize($d['vehicleType']       ?? '');
$caravanConsent = (sanitize($d['caravanConsent']   ?? 'No') === 'Yes') ? 'Y' : 'N';
$arrivalRaw     = sanitize($d['arrivalDateTime']   ?? '');
$departureRaw   = sanitize($d['departureDateTime'] ?? '');
$totalCharge    = round((float) sanitize($d['totalCharge'] ?? '0', 'number'), 2);
$dataConsent    = sanitize($d['dataConsent']       ?? '');
$termsConsent   = sanitize($d['termsConsent']      ?? '');

// Per-vehicle fields — JS always sends index 1 (one POST per vehicle)
$nationality = sanitize($d['vehicleCountry1']    ?? '');
$lunghezza   = (float) sanitize($d['vehicleLength1']  ?? '0', 'number');
$plate       = strtoupper(sanitize($d['vehiclePlate1'] ?? '', 'alphanum'));
$corrente    = (int) sanitize($d['vehicleElectricity1'] ?? '0', 'number'); // amps: 4|7|10
$hasCar      = (!empty($d['HasCar1']) && $d['HasCar1'] === 'Yes') ? 'Y' : 'N';

// Combine country code + local number, strip non-digits → fits BIGINT UNSIGNED
$telefono = preg_replace('/\D/', '', $countryCode . $phone) ?: null;


// ── Parse & validate dates ────────────────────────────────────────────────────
$arrivalDT   = toMysqlDatetime($arrivalRaw);
$departureDT = toMysqlDatetime($departureRaw);

if (!$arrivalDT || !$departureDT) {
    http_response_code(400);
    echo '❌ Invalid date format.';
    exit;
}


// ── Field validation ──────────────────────────────────────────────────────────
if ($reservationId === '' || $name === '' || $email === '') {
    http_response_code(400);
    echo '❌ Missing required fields.';
    exit;
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo '❌ Invalid email address.';
    exit;
}
if ($dataConsent !== 'Yes') {
    http_response_code(400);
    echo '❌ Please confirm that you have read the privacy policy.';
    exit;
}
if ($termsConsent !== 'Yes') {
    http_response_code(400);
    echo '❌ Acceptance of the facility rules is required.';
    exit;
}


// ── Calculate per-vehicle Amount (mirrors JS getVehicleAmountsFromIds) ────────
// Whole calendar days between the arrival date and the departure date.
// Both dates are parsed as UTC midnight so the server's time zone / DST can
// never turn a 2-night stay into 3 days (mirrors stayDurationDays() in the JS).
$utc      = new DateTimeZone('UTC');
$arrDate  = new DateTimeImmutable(substr($arrivalDT, 0, 10),   $utc);
$depDate  = new DateTimeImmutable(substr($departureDT, 0, 10), $utc);
$days     = (int) $arrDate->diff($depDate)->format('%r%a');
$duration = max(1, min(9, $days));

// Flat daily rates (€ per 24h)
const BASE_RATE_PER_DAY = 20;
const CAR_RATE_PER_DAY  = 5;

$base       = BASE_RATE_PER_DAY * $duration;
$carCharge  = ($hasCar === 'Y') ? CAR_RATE_PER_DAY * $duration : 0;
$elecCharge = electricitySurcharge($corrente) * $duration;
$amount     = round($base + $carCharge + $elecCharge, 2);


// ── Database insert ───────────────────────────────────────────────────────────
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

    $stmt = $pdo->prepare("
        INSERT INTO prenotazioni (
            `Registration Code`,
            `Name`,
            `Nationality`,
            `Telefono`,
            `Mail`,
            `Quanti`,
            `Category`,
            `Caravan Confirmation`,
            `Lunghezza`,
            `Plate`,
            `Corrente`,
            `Has Car`,
            `Arrival DateTime`,
            `Departure DateTime`,
            `Amount`,
            `Total Charge`,
            `Timestamp`,
            `Data Consent`,
            `Paid`,
            `Mail Sent`,
            `Today Mail`,
            `Active`
        ) VALUES (
            :regCode,
            :name,
            :nationality,
            :telefono,
            :mail,
            1,
            :category,
            :caravanConfirm,
            :lunghezza,
            :plate,
            :corrente,
            :hasCar,
            :arrivalDT,
            :departureDT,
            :amount,
            :totalCharge,
            :today,
            :dataConsent,
            'N',
            'N',
            'N',
            'N'
        )
    ");

    $stmt->execute([
        ':regCode'        => $reservationId,
        ':name'           => $name,
        ':nationality'    => $nationality,
        ':telefono'       => $telefono,
        ':mail'           => $email,
        ':category'       => $vehicleType,
        ':caravanConfirm' => $caravanConsent,
        ':lunghezza'      => $lunghezza,
        ':plate'          => $plate,
        ':corrente'       => $corrente,
        ':hasCar'         => $hasCar,
        ':arrivalDT'      => $arrivalDT,
        ':departureDT'    => $departureDT,
        ':amount'         => $amount,
        ':totalCharge'    => $totalCharge,
        ':today'          => campsiteToday(),
        ':dataConsent'    => $dataConsent . ' (v.112026)',
    ]);

    http_response_code(200);
    echo '✔️ Reservation saved!';

} catch (PDOException $e) {
    error_log('[form_to_db] DB error: ' . $e->getMessage());
    http_response_code(500);
    echo '❌ Database error. Please try again.';
    exit;
}