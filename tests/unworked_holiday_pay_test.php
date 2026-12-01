<?php
/**
 * Unworked regular-holiday pay — the money (payroll_earnings + its SQL twin).
 *
 *   php -d mysqli.default_socket=/Applications/XAMPP/xamppfiles/var/mysql/mysql.sock \
 *       tests/unworked_holiday_pay_test.php
 *
 * Read-only: db_connect.php opens a connection, and the SQL twin is evaluated
 * against literal values in a derived table — no table is read or written
 * beyond the column check on payroll_items.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../db_connect.php';

$failed = 0;
function check(string $name, $expected, $actual): void
{
    global $failed;
    if ($expected === $actual) { echo "ok    $name\n"; return; }
    $failed++;
    echo "FAIL  $name\n      expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n";
}

// A daily-rate item as calculate_payroll writes it: holidays on their own lines.
$daily = [
    'rate_type' => 'daily', 'holiday_separate' => 1, 'day_hours' => 8,
    'per_day' => 800, 'basic_pay' => 17600, 'present' => 10, 'paid_leave' => 0, 'absent' => 0,
    'allowance_amount' => 0, 'allowance_days' => 0, 'allowance_total' => 0,
    'ot' => 0, 'ot_rate' => 130, 'late' => 0, 'under_time' => 0,
    'legal_holiday' => 0, 'special_holiday' => 0, 'sunday_duty' => 0,
    'nsd_amount' => 0, 'excess_days' => 0, 'unworked_holiday' => 0,
];

$e = payroll_earnings(['unworked_holiday' => 1] + $daily);
check('an unworked regular holiday is one day at the daily rate', 800.0, (float) ($e['unworked_amt'] ?? -1));
check('it is added to gross on top of the days worked', 8800.0, (float) $e['gross']);

$e = payroll_earnings($daily);
check('no unworked holiday adds nothing', 0.0, (float) ($e['unworked_amt'] ?? -1));
check('gross is the days worked alone', 8000.0, (float) $e['gross']);

$legacy = $daily;
unset($legacy['unworked_holiday']);   // a row read by a query that does not select the column
check('a row without the column still prices', 8000.0, (float) payroll_earnings($legacy)['gross']);

$e = payroll_earnings(['legal_holiday' => 1] + $daily);
check('a WORKED regular holiday still pays 200% on its own line', 1600.0, (float) $e['legal_amt']);
check('and earns no unworked-holiday pay', 0.0, (float) ($e['unworked_amt'] ?? -1));

// SQL twin: the dashboards and reports price in the database, and must agree.
$row  = ['unworked_holiday' => 1, 'legal_holiday' => 0.5, 'ot' => 2, 'late' => 30] + $daily;
$cols = [];
foreach ($row as $k => $v) {
    $cols[] = (is_numeric($v) ? (0 + $v) : "'" . $conn->real_escape_string($v) . "'") . " AS `$k`";
}
$res = $conn->query('SELECT ' . sql_gross('x') . ' AS g FROM (SELECT ' . implode(', ', $cols) . ') x');
$sqlGross = $res ? round((float) $res->fetch_assoc()['g'], 2) : null;
check('the SQL gross agrees with payroll_earnings to the centavo', round(payroll_earnings($row)['gross'], 2), $sqlGross);
check('and both include the unworked holiday', 9810.0, $sqlGross);   // 8000 + 800 unworked + 800 (0.5 x 200%) + 260 OT - 50 late

echo $failed ? "\n$failed FAILED\n" : "\nall passed\n";
exit($failed ? 1 : 0);
