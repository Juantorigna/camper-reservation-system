<?php
/**
 * csrf.php
 * Called once by the booking form on page load via fetch().
 * Starts a session, generates a cryptographically secure token,
 * stores it server-side, and returns it to the client.
 *
 * Must live in the same directory as form_to_db.php so they
 * share the same session scope.
 */
require_once __DIR__ . '/require_https.php';
header('Content-Type: text/plain; charset=utf-8');

// Prevent caching — token must be fresh each page load
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

// Only GET is valid here — this endpoint just hands out a token
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo 'Method Not Allowed';
    exit;
}

session_start();

// One token per session. Regenerating on every page load invalidated the
// token of any other open tab (or a page reloaded in the background),
// causing "CSRF token validation failed" on submit.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Return it to the JS — 64 hex characters
echo $_SESSION['csrf_token'];