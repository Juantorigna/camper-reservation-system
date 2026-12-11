<?php
/**
 * require_https.php
 *
 * Defense-in-depth: blocks any request that arrives over plain HTTP.
 * IIS should already enforce HTTPS via binding/redirect rules, but
 * this guard catches misconfigurations or future changes.
 *
 * Include at the very top of every entry-point PHP file:
 *   require_once __DIR__ . '/require_https.php';
 *
 * Logs the blocked request so silent failures are visible in the logs.
 */

if (empty($_SERVER['HTTPS']) || strtolower($_SERVER['HTTPS']) === 'off') {

    // --- best-effort logging (won't crash if logs dir is missing) ---
    $logDir = __DIR__ . '/logs/';
    if (is_dir($logDir)) {
        $entry = sprintf(
            "[%s] HTTPS-REJECT  script=%s  ip=%s  method=%s  uri=%s\n",
            date('Y-m-d H:i:s'),
            $_SERVER['SCRIPT_NAME']   ?? '(unknown)',
            $_SERVER['REMOTE_ADDR']   ?? '(unknown)',
            $_SERVER['REQUEST_METHOD'] ?? '(unknown)',
            $_SERVER['REQUEST_URI']   ?? '(unknown)'
        );
        // One file per day; same_day.php deletes files older than 90 days.
        @file_put_contents($logDir . 'https_reject_' . date('Y-m-d') . '.log', $entry, FILE_APPEND | LOCK_EX);
    }

    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('HTTPS required');
}