<?php
// Tests for main/config2.php: what the public form receives from config2.json.
// Run:  php tests/config2/run.php      (from the reservations folder; no server, no database)
//
// Method: each case writes a temporary config2.json (the hand-made keys at the top level, the engine's part under "auto"),
// runs the real config2.php through the command line with RESERVATIONS_CONFIG_JSON pointing at it, and compares the JSON it prints.
// The arrival-hours cases mirror configMerged() of the other project (app/includes/config_store.php): keep the two in sync.
declare(strict_types=1);

$script = dirname(__DIR__, 2) . '/main/config2.php';
$tmp    = sys_get_temp_dir() . '/config2_test_' . getmypid() . '.json';
$failures = 0;

/** Serve a config2.json with these contents through the real config2.php. */
function serve(string $script, string $tmp, array $file): array
{
    file_put_contents($tmp, json_encode($file));
    $out = shell_exec('RESERVATIONS_CONFIG_JSON=' . escapeshellarg($tmp) . ' php ' . escapeshellarg($script));
    $data = json_decode((string) $out, true);

    return is_array($data) ? $data : ['__broken' => (string) $out];
}

function check(string $label, mixed $actual, mixed $expected): void
{
    global $failures;
    $ok = $actual === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $label . ($ok ? '' : ' (expected ' . json_encode($expected) . ', got ' . json_encode($actual) . ')') . PHP_EOL;
}

$range = fn (string $a, string $b): array => ['start' => $a, 'end' => $b];
$D = '06/07/2030';

// ── Arrival hours: the engine's range must reach the form ──
$r = serve($script, $tmp, ['auto' => ['arrivalTimeRestrictions' => [$D => [$range('16:15', '19:15')]]]]);
check('engine range only: the form receives it', $r['arrivalTimeRestrictions'] ?? null, [$D => [$range('16:15', '19:15')]]);

$r = serve($script, $tmp, ['arrivalTimeRestrictions' => [$D => [$range('10:00', '19:00')]]]);
check('owner range only: unchanged', $r['arrivalTimeRestrictions'] ?? null, [$D => [$range('10:00', '19:00')]]);

$r = serve($script, $tmp, ['arrivalTimeRestrictions' => [$D => [$range('10:00', '19:00')]], 'auto' => ['arrivalTimeRestrictions' => [$D => [$range('16:15', '19:15')]]]]);
check('both set the date: an arrival must satisfy both (intersection 16:15-19:00)', $r['arrivalTimeRestrictions'][$D] ?? null, [$range('16:15', '19:00')]);

$r = serve($script, $tmp, ['arrivalTimeRestrictions' => [$D => [$range('08:30', '09:30'), $range('15:00', '19:15')]], 'auto' => ['arrivalTimeRestrictions' => [$D => [$range('09:00', '16:00')]]]]);
check('several ranges: every pair is intersected (09:00-09:30 and 15:00-16:00)', $r['arrivalTimeRestrictions'][$D] ?? null, [$range('09:00', '09:30'), $range('15:00', '16:00')]);

$r = serve($script, $tmp, ['arrivalDisabledDates' => ['01/07/2030'], 'arrivalTimeRestrictions' => [$D => [$range('08:30', '12:00')], '07/07/2030' => [$range('10:00', '12:00')]],
    'auto' => ['arrivalDisabledDates' => ['02/07/2030'], 'arrivalTimeRestrictions' => [$D => [$range('16:15', '19:15')]]]]);
check('disjoint ranges: the date is disabled (an empty list would mean "no restriction")', [in_array($D, $r['arrivalDisabledDates'], true), array_key_exists($D, $r['arrivalTimeRestrictions'])], [true, false]);
check('...the other dates and the other disabled dates are untouched', [$r['arrivalDisabledDates'], $r['arrivalTimeRestrictions']['07/07/2030'] ?? null], [['01/07/2030', '02/07/2030', $D], [$range('10:00', '12:00')]]);

$r = serve($script, $tmp, ['arrivalTimeRestrictions' => [$D => []], 'auto' => ['arrivalTimeRestrictions' => [$D => [$range('16:15', '19:15')]]]]);
check('an empty hand-made list means "no restriction by hand": the engine range stands', $r['arrivalTimeRestrictions'][$D] ?? null, [$range('16:15', '19:15')]);

// The sharpest case: the engine moved the owner's range forward. It removed hers from the hand-made part, so only the engine's is left.
$r = serve($script, $tmp, ['arrivalTimeRestrictions' => [], 'auto' => ['arrivalTimeRestrictions' => [$D => [$range('16:15', '19:15')]], 'arrivalFloors' => [$D => [$range('14:00', '19:15')]]]]);
check('the engine took over the owner\'s range: the form gets the engine\'s stricter one, not nothing', $r['arrivalTimeRestrictions'][$D] ?? null, [$range('16:15', '19:15')]);
check('...and the record of her original range (arrivalFloors) is not exposed', array_key_exists('arrivalFloors', $r) || array_key_exists('auto', $r), false);

// ── Nothing to merge: nothing changes ──
$r = serve($script, $tmp, ['globalAvailability' => ['start' => '08:30', 'end' => '19:15'], 'arrivalDisabledDates' => ['01/07/2030']]);
check('no arrival ranges anywhere: no key is invented', array_key_exists('arrivalTimeRestrictions', $r), false);
$r = serve($script, $tmp, ['arrivalTimeRestrictions' => [], 'auto' => []]);
check('an empty hand-made object stays an empty object', $r['arrivalTimeRestrictions'] ?? 'missing', []);

// ── The script faces the public: broken entries in the engine's part are ignored, never passed on or fatal ──
$r = serve($script, $tmp, ['auto' => ['arrivalTimeRestrictions' => [$D => 'nonsense', '07/07/2030' => [['foo' => 1]], '08/07/2030' => [$range('16:15', '19:15'), 'x']]]]);
check('malformed ranges are ignored, the valid one is kept', $r['arrivalTimeRestrictions'] ?? null, ['08/07/2030' => [$range('16:15', '19:15')]]);
$r = serve($script, $tmp, ['auto' => ['arrivalTimeRestrictions' => 'nonsense']]);
check('arrivalTimeRestrictions that is not an object: ignored, the script still answers', array_key_exists('__broken', $r), false);

// ── The other keys keep working next to it ──
$r = serve($script, $tmp, ['lengthRestrictions' => [['startDate' => $D, 'endDate' => $D, 'length' => '5.0']],
    'auto' => ['lengthRestrictions' => [['startDate' => $D, 'endDate' => $D, 'length' => '7.4', 'startTime' => '08:30', 'endTime' => '13:00']],
               'departureLimits' => [['date' => $D, 'length' => '7.4', 'latest' => '15:30']], 'arrivalTimeRestrictions' => [$D => [$range('16:15', '19:15')]]]]);
check('hand-made and automatic length rules are both served, hand-made first', array_column($r['lengthRestrictions'], 'length'), ['5.0', '7.4']);
check('departureLimits are served', $r['departureLimits'] ?? null, [['date' => $D, 'length' => '7.4', 'latest' => '15:30']]);

@unlink($tmp);
echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
