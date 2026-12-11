<?php
// config2.php — v4.6
// Serves public availability config to the booking form frontend.
// Location: reservations/main/config2.php
//
// HTTPS enforcement is handled by web.config (IIS) — no PHP-level redirect needed.
//
// config2.json has two owners (the pitch-management project writes it):
//   • the top-level keys are blocks made BY HAND (page bUI.php);
//   • the "auto" object holds blocks added AUTOMATICALLY by the pitch engine
//     when a length class or a date runs out of pitches.
// The form must apply both, and it expects ONE flat object. So this script merges
// them: hand-made entries first, then automatic ones. The "auto" key itself is not
// sent to the browser.
//
// The same merge exists in the other project as configMerged() in
// app/includes/config_store.php. Keep the two in sync.
//
// Safe to deploy BEFORE the engine writes "auto": a file without it is served unchanged.
// Deploy this file first: an older config2.php would ignore the automatic blocks.

// Dev override: RESERVATIONS_CONFIG_JSON points to a local copy of config2.json, so the form can be
// tried on a developer machine. Unset in production (IIS), so the Windows path below applies unchanged.
$json2Path = getenv('RESERVATIONS_CONFIG_JSON') ?: 'D:/inetpub/webs/example-site/reservations/app/config2.json';

if (!is_readable($json2Path)) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(["error" => "Configuration data unavailable."]);
    exit;
}

$data = json_decode(file_get_contents($json2Path), true);

if (!is_array($data)) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(["error" => "Failed to parse configuration data."]);
    exit;
}

/** A list from $source[$key], or an empty list when it is missing or has the wrong type. */
function config2_list(array $source, string $key): array
{
    return (isset($source[$key]) && is_array($source[$key])) ? array_values($source[$key]) : [];
}

/**
 * Intersection of two lists of allowed arrival-time ranges {start, end} ('HH:MM', inclusive): a time is allowed by the
 * result only when BOTH lists allow it. Empty result = no time is allowed. Same as configIntersectRanges() in the other
 * project; entries that are not {start, end} are ignored, because this script faces the public.
 */
function config2_intersect_ranges(array $a, array $b): array
{
    $out = [];
    foreach ($a as $x) {
        foreach ($b as $y) {
            if (!isset($x['start'], $x['end'], $y['start'], $y['end'])) {
                continue;
            }
            $start = max($x['start'], $y['start']);
            $end   = min($x['end'], $y['end']);
            if ($start <= $end) {
                $out[] = ['start' => $start, 'end' => $end];
            }
        }
    }

    return $out;
}

$auto = (isset($data['auto']) && is_array($data['auto'])) ? $data['auto'] : [];
unset($data['auto']);

foreach (['arrivalDisabledDates', 'departureDisabledDates'] as $key) {
    $data[$key] = array_values(array_unique(array_merge(
        config2_list($data, $key),
        config2_list($auto, $key)
    )));
}
$data['lengthRestrictions'] = array_merge(
    config2_list($data, 'lengthRestrictions'),
    config2_list($auto, 'lengthRestrictions')
);

// Arrival hours: ONE list of allowed arrival times per date, the same for every length. A date the engine restricts keeps the
// engine's ranges; if the owner also set ranges for that date (by hand, Blocco Date) an arrival must satisfy BOTH, so the two are
// intersected. An owner's empty list for a date means "no restriction by hand". When nothing is left (disjoint ranges) the form
// would read an empty list as "no restriction", so the date goes to arrivalDisabledDates instead. Same as configMerged().
// Without this merge the engine's ranges (and the owner's range the engine moved forward, which it deletes from her part) never
// reach the form.
$mergedRanges = (isset($data['arrivalTimeRestrictions']) && is_array($data['arrivalTimeRestrictions'])) ? $data['arrivalTimeRestrictions'] : [];
$autoRanges   = (isset($auto['arrivalTimeRestrictions']) && is_array($auto['arrivalTimeRestrictions'])) ? $auto['arrivalTimeRestrictions'] : [];
foreach ($autoRanges as $date => $ranges) {
    if (!is_array($ranges)) {
        continue;
    }
    // Only well-formed {start, end} entries (the engine writes nothing else; this script faces the public and passes nothing on blindly).
    $ranges = array_values(array_filter($ranges, static fn ($r): bool => is_array($r) && isset($r['start'], $r['end'])));
    if ($ranges === []) {
        continue;
    }
    $byHand = (isset($mergedRanges[$date]) && is_array($mergedRanges[$date])) ? $mergedRanges[$date] : [];
    $both   = $byHand === [] ? $ranges : config2_intersect_ranges($byHand, $ranges);
    if ($both === []) {
        $data['arrivalDisabledDates'][] = (string) $date;
        unset($mergedRanges[$date]);
    } else {
        $mergedRanges[$date] = $both;
    }
}
$data['arrivalDisabledDates'] = array_values(array_unique($data['arrivalDisabledDates']));
if ($autoRanges !== [] || array_key_exists('arrivalTimeRestrictions', $data)) {
    $data['arrivalTimeRestrictions'] = $mergedRanges;
}

// Free pitches per pool, written by the engine only (nothing is hand-made): the form places the vehicles of a booking on
// them and refuses a group that does not fit. Sent only when the engine wrote some, like configMerged().
if (isset($auto['lengthPools']['nights']) && is_array($auto['lengthPools']['nights']) && $auto['lengthPools']['nights'] !== []) {
    $data['lengthPools'] = $auto['lengthPools'];
}

// Until what time a stay of a length may LEAVE on a date, written by the engine only (nothing is hand-made): a pitch free tonight
// may get its next guest tomorrow at 15:30. Sent only when the engine wrote some, like configMerged().
if (isset($auto['departureLimits']) && is_array($auto['departureLimits']) && $auto['departureLimits'] !== []) {
    $data['departureLimits'] = array_values($auto['departureLimits']);
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode($data, JSON_UNESCAPED_SLASHES);
