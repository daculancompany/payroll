<?php
/**
 * Unworked regular-holiday pay — who is entitled (DOLE rule).
 *
 *   php tests/unworked_holiday_test.php
 *
 * Pure rule, no database: a daily-rate employee who did not work a regular
 * holiday is paid 100% for it when they were present, or on leave with pay,
 * on their working day immediately before it.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../includes/unworked_holiday.php';

$failed = 0;
function check(string $name, $expected, $actual): void
{
    global $failed;
    if ($expected === $actual) { echo "ok    $name\n"; return; }
    $failed++;
    echo "FAIL  $name\n      expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n";
}

// Sat/Sun off, like the weekday CSV '0,6'.
$weekend = fn(string $ymd): bool => in_array((int) date('w', strtotime($ymd)), [0, 6], true);
$days = fn(array $r): float => (float) $r['days'];

// 2026-11-30 is a Monday; the working day before it is Friday the 27th.
$bonifacio = ['2026-11-30' => 1];

check('present on the working day before the holiday is paid one day', 1.0, $days(
    unworked_holiday_days(['2026-11-30'], [], ['2026-11-27' => true], [], $bonifacio, $weekend)
));

check('absent on the working day before the holiday is not paid', 0.0, $days(
    unworked_holiday_days(['2026-11-30'], [], ['2026-11-26' => true], [], $bonifacio, $weekend)
));

check('paid leave on the working day before the holiday is paid', 1.0, $days(
    unworked_holiday_days(['2026-11-30'], [], [], ['2026-11-27' => 1.0], $bonifacio, $weekend)
));

check('a holiday that was worked is left to the holiday-duty line', 0.0, $days(
    unworked_holiday_days(['2026-11-30'], ['2026-11-30' => true], ['2026-11-27' => true, '2026-11-30' => true], [], $bonifacio, $weekend)
));

check('paid leave already paid on the holiday itself is not paid twice', 0.0, $days(
    unworked_holiday_days(['2026-11-30'], [], ['2026-11-27' => true], ['2026-11-30' => 1.0], $bonifacio, $weekend)
));

// Rotating staff: the roster, not the weekday, says which day is off.
$rosterOffThuFri = fn(string $ymd): bool => in_array($ymd, ['2026-11-26', '2026-11-27'], true);
check('days off before the holiday are skipped to the last rostered working day', 1.0, $days(
    unworked_holiday_days(['2026-11-30'], [], ['2026-11-29' => true], [], $bonifacio, $rosterOffThuFri)
));
check('absent on a rostered working day right before the holiday is not paid', 0.0, $days(
    unworked_holiday_days(['2026-11-30'], [], ['2026-11-25' => true], [], $bonifacio, $rosterOffThuFri)
));

// 2026-12-24 Thu special, 2026-12-25 Fri regular.
$xmas = ['2026-12-24' => 3, '2026-12-25' => 1];
check('an unworked special holiday in between is skipped, not read as an absence', 1.0, $days(
    unworked_holiday_days(['2026-12-25'], [], ['2026-12-23' => true], [], $xmas, $weekend)
));

// Two regular holidays back to back: Thu 2027-04-01 and Fri 2027-04-02.
$holyWeek = ['2027-04-01' => 1, '2027-04-02' => 1];
check('two regular holidays in a row are both paid on one day of presence before them', 2.0, $days(
    unworked_holiday_days(['2027-04-01', '2027-04-02'], [], ['2027-03-31' => true], [], $holyWeek, $weekend)
));
check('absent before two regular holidays in a row pays neither', 0.0, $days(
    unworked_holiday_days(['2027-04-01', '2027-04-02'], [], ['2027-03-30' => true], [], $holyWeek, $weekend)
));
check('working the first of two regular holidays earns the second one', 1.0, $days(
    unworked_holiday_days(['2027-04-01', '2027-04-02'], ['2027-04-01' => true], ['2027-03-30' => true, '2027-04-01' => true], [], $holyWeek, $weekend)
));

$alwaysOff = fn(string $ymd): bool => true;
check('no working day found before the holiday is not paid', 0.0, $days(
    unworked_holiday_days(['2026-11-30'], [], [], [], $bonifacio, $alwaysOff)
));

$r = unworked_holiday_days(['2026-11-30'], [], ['2026-11-26' => true], [], $bonifacio, $weekend);
check('the reason names the working day that was missed', '2026-11-27', $r['dates']['2026-11-30']['basis'] ?? null);
check('the reason says why it was not paid', false, $r['dates']['2026-11-30']['paid'] ?? null);

echo $failed ? "\n$failed FAILED\n" : "\nall passed\n";
exit($failed ? 1 : 0);
