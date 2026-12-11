<?php
declare(strict_types=1);

/**
 * trigger_engine.php
 *
 * Asks the Gestionale to run the pitch engine (allocation + reservation blocks
 * in config2.json) right now, instead of waiting for the 15-minute timer.
 *
 * WHY AN HTTP CALL AND NOT A require_once?
 *   The engine belongs to a different project (Gestionale_4.x) with its own
 *   database layer, settings (automation.env) and run lock. Including its files
 *   here would tie the two projects together by file path. The Gestionale already
 *   exposes ONE machine-to-machine door for this job: main/api/auto_assign.php.
 *   The Apps Script timer uses it; this file uses the same door, the same way.
 *
 * HOW THE DOOR IS PROTECTED (and therefore what we must send):
 *   1. A JSON body {"ts": <unix seconds>, "nonce": "<random id>"}.
 *        ts    - the server refuses requests older than 5 minutes.
 *        nonce - the server accepts each nonce once, so a copied request is useless.
 *   2. A header X-Signature = HMAC-SHA256(body, secret), as lowercase hex.
 *        Only someone who knows the secret can produce it.
 *   The signature is computed over the EXACT string we send, so the body is
 *   built once, signed, and sent unchanged.
 *
 * Needs two values in stripe.env (outside the web root, same file as the Stripe keys):
 *   AUTOASSIGN_URL=https://<domain>/<path to Gestionale main>/api/auto_assign.php
 *   AUTOASSIGN_SECRET=<the same 64 hex characters as AUTOASSIGN_SECRET in the Gestionale's automation.env>
 *
 * Contract: this function NEVER throws and NEVER blocks the booking. The
 * reservation is already paid and active when it runs; if the call fails, the
 * Apps Script timer allocates it at most 15 minutes later.
 */

/**
 * @param string   $url      Full https URL of auto_assign.php
 * @param string   $secret   Shared HMAC secret (64 hex characters)
 * @param callable $log      Function that takes one string and writes it to the log (wlog)
 * @param string   $caBundle Path to cacert.pem for TLS verification ('' = system default)
 */
function triggerEngineRun(string $url, string $secret, callable $log, string $caBundle = ''): void
{
    // Not configured = feature off. Say so in the log so a silent skip is visible.
    if ($url === '' || $secret === '') {
        $log('ENGINE SKIP: AUTOASSIGN_URL / AUTOASSIGN_SECRET not set in env');
        return;
    }
    // The server accepts HTTPS only, and a redirect would turn our POST into a GET.
    if (stripos($url, 'https://') !== 0) {
        $log('ENGINE SKIP: AUTOASSIGN_URL must start with https://');
        return;
    }

    try {
        // 1. Build the body ONCE. random_bytes(16) -> 32 hex characters, inside the 16-64 range the server accepts.
        $body = json_encode(
            ['ts' => time(), 'nonce' => bin2hex(random_bytes(16))],
            JSON_THROW_ON_ERROR
        );

        // 2. Sign exactly that string.
        $signature = hash_hmac('sha256', $body, $secret);

        // 3. POST it. http_errors=false: a 4xx/5xx comes back as a normal response we can read
        //    instead of an exception. allow_redirects=false: see above.
        $options = [
            'timeout'         => 30,   // a run takes a few seconds; do not hang forever
            'connect_timeout' => 5,
            'http_errors'     => false,
            'allow_redirects' => false,
            'headers'         => [
                'Content-Type' => 'application/json',
                'X-Signature'  => $signature,
            ],
            'body'            => $body,
        ];
        if ($caBundle !== '' && is_file($caBundle)) {
            $options['verify'] = $caBundle;
        }

        $client   = new \GuzzleHttp\Client();
        $response = $client->request('POST', $url, $options);
        $status   = $response->getStatusCode();

        // 4. Read the result. The secret and the signature are never logged.
        if ($status === 200) {
            $log('ENGINE OK: ' . substr((string)$response->getBody(), 0, 200));
        } elseif ($status === 429) {
            // A run started less than 60 s ago (another booking, or the owner's button).
            // Its read of the database may predate this booking; the 15-minute timer covers it.
            $log('ENGINE SKIP: 429, a run started less than 60 s ago; the timer will cover this booking');
        } else {
            $log("ENGINE FAIL: HTTP {$status}");
        }
    } catch (\Throwable $e) {
        // Network down, DNS, TLS, timeout... Log the class and a short message only.
        $log('ENGINE FAIL: ' . get_class($e) . ': ' . substr($e->getMessage(), 0, 200));
    }
}
