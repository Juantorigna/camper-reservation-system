<?php
// clock.php
// Single source of truth for "what day is it at the campsite?".
//
// Why this exists: PHP's date() and MySQL's CURDATE() both use the time zone
// of the machine they run on, which is not guaranteed to be Italy's. Arrival
// and departure times are stored as Italian wall-clock time, so every
// comparison against "today" must use Italian time too. Setting the zone
// here fixes PHP; for SQL we compute the date in PHP and pass it as a bound
// parameter, which avoids relying on MySQL's time-zone tables.
//
// Keep CAMPSITE_TZ in sync with CAMPSITE_TZ in new_one3.html.
const CAMPSITE_TZ = 'Europe/Rome';

date_default_timezone_set(CAMPSITE_TZ);

/**
 * Today's date at the campsite as 'Y-m-d', optionally shifted.
 *   campsiteToday()            -> '2026-10-08'
 *   campsiteToday('-30 days')  -> '2026-09-08'
 */
function campsiteToday(string $modifier = ''): string {
    $d = new DateTimeImmutable('now', new DateTimeZone(CAMPSITE_TZ));
    if ($modifier !== '') {
        $d = $d->modify($modifier);
    }
    return $d->format('Y-m-d');
}
