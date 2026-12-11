<?php
declare(strict_types=1);

/**
 * log_retention.php
 *
 * Two small helpers that give our log files a fixed lifetime
 * (GDPR Art. 5(1)(e) — storage limitation).
 *
 * THE PROBLEM
 *   A log that is always written to the SAME file (e.g. same_day_debug.txt)
 *   only ever grows. Deleting "old lines" from the middle of a file that other
 *   requests are appending to is fragile: a request that writes while we
 *   rewrite the file loses its line.
 *
 * THE SOLUTION: ONE FILE PER DAY
 *   1. datedLogPath()  -> each day writes to its own file
 *                         (same_day_debug_2026-11-15.txt). Nothing is ever
 *                         rewritten, so there is nothing to race against.
 *   2. pruneOldLogs()  -> deletes whole files whose last write is older than
 *                         the retention period. Called once a day by
 *                         same_day.php (the daily cron job).
 *
 * A line therefore lives at most LOG_RETENTION_DAYS + 1 day: the file is kept
 * until 90 days after its LAST write, which is the end of its own day.
 */

/** How long a log file is kept after its last write. */
const LOG_RETENTION_DAYS = 90;

/**
 * Path of today's log file: <dir><base>_YYYY-MM-DD.<ext>
 *
 * @param string $dir  Folder WITH trailing slash, e.g. '.../webhook_logs/'
 * @param string $base File name without date or extension, e.g. 'same_day_debug'
 * @param string $ext  'txt' or 'log'
 */
function datedLogPath(string $dir, string $base, string $ext): string
{
    return $dir . $base . '_' . date('Y-m-d') . '.' . $ext;
}

/**
 * Delete log files older than the retention period.
 *
 * Only files that start with one of $prefixes AND end in .txt or .log are
 * considered, so web.config and anything else in the folder is never touched.
 * Old, undated files from before this change (same_day_debug.txt, ...) match
 * the prefix too, so they disappear 90 days after their last write.
 *
 * Never throws: a failed cleanup must not break the job that called it.
 *
 * @param string   $dir      Folder WITH trailing slash
 * @param string[] $prefixes File-name prefixes this call may delete
 * @param int      $days     Retention in days
 * @return int Number of files deleted
 */
function pruneOldLogs(string $dir, array $prefixes, int $days = LOG_RETENTION_DAYS): int
{
    if (!is_dir($dir)) {
        return 0;
    }

    $cutoff  = time() - $days * 86400;
    $deleted = 0;

    foreach (@scandir($dir) ?: [] as $file) {
        if (!preg_match('/\.(txt|log)$/', $file)) {
            continue;
        }

        $matches = false;
        foreach ($prefixes as $prefix) {
            if (str_starts_with($file, $prefix)) {
                $matches = true;
                break;
            }
        }
        if (!$matches) {
            continue;
        }

        $path  = $dir . $file;
        $mtime = @filemtime($path);
        if (is_file($path) && $mtime !== false && $mtime < $cutoff && @unlink($path)) {
            $deleted++;
        }
    }

    return $deleted;
}
