<?php
/**
 * Fill unworked regular-holiday pay on a payroll that is ALREADY calculated.
 *
 * New payrolls get the figure when they are calculated. This is for a run that
 * was calculated before the rule existed and has since been edited by hand —
 * Nov 16–30, 2026 (payroll #62, Bonifacio Day) is the case it was written for.
 * A Recalculate would also produce the figure, but it rebuilds every row and
 * drops the Overtime / No. of Days / Rest Day Duty HR typed onto the sheet.
 *
 * What it writes, on the rows that change and on no others:
 *   - payroll_items.unworked_holiday
 *   - one payroll_logs line per employee
 *   - that row's withholding tax (unless it was typed by hand) and its net
 *
 * Verified rows are final and are listed, not changed. A locked payroll is
 * refused. See Action::apply_unworked_holiday() for how the days are decided.
 *
 * Run from CLI, from the payroll directory, AFTER 2026_12_unworked_holiday.sql:
 *   php migrations/2026_12_apply_unworked_holiday.php 62              (dry run)
 *   php migrations/2026_12_apply_unworked_holiday.php 62 --apply
 *   php migrations/2026_12_apply_unworked_holiday.php 62 --apply --user=1
 *
 * --user is the users.id the audit lines are written under (default 1).
 */
if (PHP_SAPI !== 'cli') { exit("CLI only\n"); }
chdir(__DIR__ . '/..');
$_SERVER['REQUEST_METHOD'] = 'GET';
// Local XAMPP: CLI php resolves "localhost" to the system socket path, which
// does not exist, so point mysqli at XAMPP's socket when it is there. On a
// live box that path is absent and this is a no-op; DB_HOST env still wins.
$__sock = '/Applications/XAMPP/xamppfiles/var/mysql/mysql.sock';
if (getenv('DB_HOST') === false && file_exists($__sock)) {
    ini_set('mysqli.default_socket', $__sock);
}

// The Action class buffers output, so print straight to the terminal — and
// make sure a fatal error is not swallowed with the buffer.
function out(string $s = ''): void { fwrite(STDOUT, $s . "\n"); }
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        fwrite(STDERR, "FATAL: {$e['message']} ({$e['file']}:{$e['line']})\n");
    }
});

$payrollId = 0; $apply = false; $userId = 1;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') $apply = true;
    elseif (strpos($arg, '--user=') === 0) $userId = (int) substr($arg, 7);
    elseif (ctype_digit($arg)) $payrollId = (int) $arg;
}
if ($payrollId <= 0) {
    out('Usage: php migrations/2026_12_apply_unworked_holiday.php <payroll_id> [--apply] [--user=<users.id>]');
    exit(2);
}

require_once 'admin_class.php';
$_SESSION['login_id'] = $userId;
$crud = new Action();
$r = $crud->apply_unworked_holiday($payrollId, $apply);

if (empty($r['result'])) {
    out('STOPPED: ' . ($r['message'] ?? 'unknown error'));
    exit(1);
}

out("Payroll #$payrollId — unworked regular holiday (100% of the daily rate)");
out(str_repeat('-', 78));
out($apply ? 'PAID (written):' : 'WOULD BE PAID (dry run — nothing written):');
foreach ($r['rows'] as $row) {
    $why = [];
    foreach ($row['dates'] as $ymd => $d) {
        if (!empty($d['paid'])) $why[] = "$ymd: {$d['why']} ({$d['basis']})";
    }
    out(sprintf('  %-34s %s -> %s day(s)  %10s   %s', mb_strimwidth($row['name'], 0, 34),
        rtrim(rtrim(number_format($row['old'], 3), '0'), '.'), rtrim(rtrim(number_format($row['new'], 3), '0'), '.'),
        number_format($row['amount'], 2), implode('; ', $why)));
}
out(sprintf('  %d employee(s), total %s', count($r['rows']), number_format($r['total'], 2)));

out();
out('NOT PAID:');
foreach ($r['not_paid'] as $n) {
    out(sprintf('  %-34s %s: %s%s', mb_strimwidth($n['name'], 0, 34), $n['holiday'], $n['why'],
        $n['basis'] ? " ({$n['basis']})" : ''));
}
if (!$r['not_paid']) out('  (none)');

out();
out('VERIFIED — left as they are. Clear the Verified mark and run again to include them:');
foreach ($r['verified'] as $v) {
    out(sprintf('  %-34s has %s, would get %s day(s)', mb_strimwidth($v['name'], 0, 34), $v['old'] + 0, $v['would'] + 0));
}
if (!$r['verified']) out('  (none)');

out();
if ($apply) {
    out($r['applied'] ? 'Done. The rows above were updated; no other row was touched.' : 'Nothing to change.');
} else {
    out('Dry run only. Add --apply to write the rows listed under WOULD BE PAID.');
}
