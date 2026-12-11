<?php
/**
 * backend_prices.php  --  "what does the SERVER charge?"
 *
 * form_to_db.php cannot run on a laptop (needs a database, Stripe, D:/ paths).
 * So this script reads the file as TEXT, cuts out the two pieces that decide
 * the price, and runs only those. No copy of the formula lives here: if
 * form_to_db.php changes, this test sees the change automatically.
 *
 * Usage: php backend_prices.php <path-to-form_to_db.php>
 * Output: JSON list of {nights, amps, car, amount}
 */
$src = file_get_contents($argv[1]);

// Piece 1: the constants + electricitySurcharge() function.
//   From "function electricitySurcharge" up to the closing "}" at column 0.
preg_match('/function electricitySurcharge.*?^}/ms', $src, $fn) or die("electricitySurcharge() not found\n");

// Piece 2: the calculation block.
//   From "$utc = ..." through the line that assigns "$amount = round(...)".
preg_match('/^\$utc\s*=.*?^\$amount\s*=[^;]*;/ms', $src, $calc) or die("amount block not found\n");

// Piece 3: top-level constants (BASE_RATE_PER_DAY ...) declared inside piece 2 via `const`.
eval($fn[0]);                       // defines electricitySurcharge()
$calcCode = $calc[0];

// `const X = ...;` is legal at file level but not inside eval'd function scope twice,
// so wrap each run in a closure and hoist the const lines out once.
preg_match_all('/^const\s+\w+\s*=[^;]*;/m', $calcCode, $consts);
foreach ($consts[0] as $c) { eval($c); }
$calcCode = preg_replace('/^const\s+\w+\s*=[^;]*;/m', '', $calcCode);

function serverAmount(string $calcCode, string $arr, string $dep, int $corrente, string $hasCar): float {
    // Same variable names form_to_db.php uses before this block runs.
    $arrivalDT   = $arr;   // 'YYYY-MM-DD HH:MM:SS'
    $departureDT = $dep;
    eval($calcCode);       // sets $amount
    return $amount;
}

$out = [];
foreach ([1,2,3,4,5,6,7,8,9] as $n) {
    foreach ([4,7,10] as $amps) {
        foreach (['N','Y'] as $car) {
            $arr = '2026-12-10 12:00:00';
            $dep = (new DateTimeImmutable($arr))->modify("+$n days")->format('Y-m-d H:i:s');
            $out[] = ['nights'=>$n,'amps'=>$amps,'car'=>$car,
                      'amount'=>serverAmount($calcCode,$arr,$dep,$amps,$car)];
        }
    }
}
echo json_encode($out);
