<?php
/**
 * send_mail_one.php
 *
 * Called via require_once from stripe_webhook.php AFTER reservations
 * have been activated (Active = 'Y'). Inherits $pdo and $reservationIds
 * from the webhook's scope.
 *
 * Reads reservation data from prenotazioni, sends an HTML confirmation email
 * via Gmail API, and marks `Mail Sent` = 'Y' in the database.
 *
 * Email format: text/html with inline-styled table for reservation details.
 * All user data is htmlspecialchars()-escaped at render time (stored raw in DB).
 *
 * Gmail OAuth files live in /app (blocked by web.config):
 *   - cacert.pem
 *   - credentials.json
 *   - token.json
 */
require_once __DIR__ . '/require_https.php';
// --- VALIDATE INHERITED SCOPE ------------------------------------------------
// These must exist from stripe_webhook.php's scope
if (!isset($pdo) || !($pdo instanceof PDO)) {
    wlog('MAIL ERROR: $pdo not available in scope');
    return;
}

if (!isset($reservationIds) || !is_array($reservationIds) || empty($reservationIds)) {
    wlog('MAIL ERROR: $reservationIds not available in scope');
    return;
}

// --- PATHS TO GMAIL OAUTH FILES ----------------------------------------------
$appDir         = dirname(__DIR__) . '/app';
$cacertPath     = $appDir . '/cacert.pem';
$credentialsPath = $appDir . '/credentials.json';
$tokenPath      = $appDir . '/token.json';

foreach (['cacert.pem' => $cacertPath, 'credentials.json' => $credentialsPath, 'token.json' => $tokenPath] as $name => $path) {
    if (!file_exists($path)) {
        wlog("MAIL ERROR: {$name} not found at {$appDir}");
        return;
    }
}

// --- GMAIL CLIENT SETUP ------------------------------------------------------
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
    wlog('MAIL ERROR: token.json is empty or invalid JSON');
    return;
}
$client->setAccessToken($accessToken);

// Auto-refresh if expired
if ($client->isAccessTokenExpired()) {
    if ($client->getRefreshToken()) {
        $newToken = $client->fetchAccessTokenWithRefreshToken($client->getRefreshToken());
        if (!isset($newToken['error'])) {
            file_put_contents($tokenPath, json_encode($client->getAccessToken()));
            wlog('MAIL: OAuth token refreshed');
        } else {
            wlog('MAIL ERROR: token refresh failed');
            return;
        }
    } else {
        wlog('MAIL ERROR: no refresh token available');
        return;
    }
}

$gmailService = new Gmail($client);

// --- SECTION LAYOUT FOR EMAIL -------------------------------------------------

$sections = [
    "👤 Personal Information" => [
        'Registration Code',
        'Name',
        'Plate nationality',
        'Phone number',
        'Mail',
    ],
    "🚐 Vehicle Information" => [
        'Category',
        'Vehicle length (bike rack included)',
        'Plate',
        'Electricity amount (amps)',
        'Extra space (car/trailer)',
    ],
    "💰 Payment" => [
        'Paid',
        'Amount paid €',
    ],
    "📅 Reservation Timing" => [
        'Arrival DateTime',
        'Departure DateTime',
        'Timestamp',
        'Privacy policy read',
    ],
];

// --- PROCESS EACH RESERVATION ------------------------------------------------
$stmtFetch = $pdo->prepare("
    SELECT *
      FROM `prenotazioni`
     WHERE `Registration Code` = :regCode
     LIMIT 1
");

$stmtMarkMail = $pdo->prepare("
    UPDATE `prenotazioni`
       SET `Mail Sent` = 'Y'
     WHERE `Registration Code` = :regCode
       AND `Mail Sent` = 'N'
     LIMIT 1
");

// Reservation fee: read from the Stripe session metadata set by
// create_stripe_checkout_session.php, so the note appears only when the fee
// was actually charged (checkouts without the fee send no note). It is
// charged once per checkout, so it is mentioned only in the email for the
// first reservation of the booking.
$feeCents         = isset($session) ? (int)($session->metadata->reservation_fee_cents ?? 0) : 0;
$feeReservationId = $feeCents > 0 ? reset($reservationIds) : null;
$feeNote          = sprintf(' (+ %s€ reservation fee)', number_format($feeCents / 100, 2, '.', ''));

foreach ($reservationIds as $rid) {
    $stmtFetch->execute([':regCode' => $rid]);
    $row = $stmtFetch->fetch();

    if (!$row) {
        wlog("MAIL WARN: no row found for {$rid}, skipping email");
        continue;
    }

    $email = trim($row['Mail'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        wlog("MAIL WARN: invalid email for {$rid}");
        continue;
    }

    $code = $row['Registration Code'] ?? $rid;

    // Build field lookup with translated keys
    // htmlspecialchars() applied here — this is the HTML output point.
    // Data is stored raw in DB (fix #2), so we escape at render time.
    $h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $fieldAssoc = [
        'Registration Code'                  => $h($row['Registration Code']),
        'Name'                               => $h($row['Name']),
        'Plate nationality'                  => $h($row['Nationality']),
        'Phone number'                       => $h($row['Telefono']),
        'Mail'                               => $h($row['Mail']),
        'Category'                           => $h($row['Category']),
        'Vehicle length (bike rack included)' => $h($row['Lunghezza']),
        'Plate'                              => $h($row['Plate']),
        'Electricity amount (amps)'          => $h($row['Corrente']),
        'Extra space (car/trailer)'          => $h($row['Has Car']),
        'Paid'                               => $h($row['Paid']),
        'Amount paid €'                     => $h($row['Amount']) . ($rid === $feeReservationId ? $h($feeNote) : ''),
        'Arrival DateTime'                   => $h($row['Arrival DateTime']),
        'Departure DateTime'                 => $h($row['Departure DateTime']),
        'Timestamp'                          => $h($row['Timestamp']),
        'Privacy policy read'                => $h($row['Data Consent']),
    ];

    // Build HTML table rows grouped by section
    $detailsHtml = '';
    foreach ($sections as $title => $keys) {
        $detailsHtml .= "<tr><td colspan=\"2\" style=\"background:#f0f4f8; padding:10px 12px; font-weight:bold; font-size:14px; border-bottom:2px solid #ddd;\">{$title}</td></tr>\n";
        foreach ($keys as $k) {
            $val = $fieldAssoc[$k] ?? '';
            $labelEsc = htmlspecialchars($k, ENT_QUOTES, 'UTF-8');
            $detailsHtml .= "<tr><td style=\"padding:8px 12px; border-bottom:1px solid #eee; color:#555; width:45%;\">{$labelEsc}</td><td style=\"padding:8px 12px; border-bottom:1px solid #eee;\">{$val}</td></tr>\n";
        }
    }

    $codeEsc = $h($code);

    $htmlBody = <<<EOD
<html>
<body style="font-family: sans-serif; font-size: 14px; color: #222; max-width: 600px; margin: 0 auto;">
<p>🛑 <strong>Automatic Message – Please Do Not Reply</strong></p>

<p>👋 Hello,</p>
<p>Thank you for your reservation.</p>

<h3 style="color:#333; margin-bottom:5px;">📄 Reservation Details</h3>
<table style="width:100%; border-collapse:collapse; border:1px solid #ddd; margin-bottom:20px;">
{$detailsHtml}
</table>

<p style="font-size:16px;">✅ <strong>Your reservation has been confirmed.</strong><br>
🆔 Confirmation Code: <strong>{$codeEsc}</strong></p>

<p>If you have any questions, feel free to reach out to our support team at
<a href="mailto:info@example.com">info@example.com</a>.</p>

<p>Warm regards,<br>The staff.</p>

<hr style="border:none; border-top:1px solid #ccc; margin:20px 0;">

<p><strong>Important notes:</strong></p>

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

    // Build MIME message — text/html, no multipart needed (no inline images)
    $subject = "Reservation Confirmation - {$codeEsc}";
    $raw  = "To: {$email}\r\n";
    $raw .= "Subject: {$subject}\r\n";
    $raw .= "MIME-Version: 1.0\r\n";
    $raw .= "Content-Type: text/html; charset=UTF-8\r\n";
    $raw .= "Content-Transfer-Encoding: 7bit\r\n\r\n";
    $raw .= $htmlBody;

    $mime = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

    $message = new Gmail\Message();
    $message->setRaw($mime);

    try {
        $gmailService->users_messages->send('me', $message);
        wlog("MAIL OK: sent for {$rid}");

        // Mark as sent in database
        $stmtMarkMail->execute([':regCode' => $rid]);

    } catch (\Exception $e) {
        wlog("MAIL FAIL: {$rid}: " . $e->getMessage());
        // Don't throw — let the loop continue for other reservations
    }
}