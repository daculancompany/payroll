<?php
/**
 * Paysheet — the payroll register in the layout of the old Crystal Reports
 * paysheet (PAYSHEET SAMPLE.xls, Sheet1): employees grouped by department,
 * each block "DEPT <id> | <name>" → rows → "TOTAL | <name>", then Grand Total.
 *
 * One builder feeds all three outputs — the Table View tab (paysheet.php), the
 * PDF (print-paysheet.php via pdf-payroll.php?src=paysheet) and the workbook
 * (export-paysheet.php) — so they can never disagree with each other.
 *
 * Every figure comes from the same pieces the Detailed table uses
 * (payroll_earnings, the run's ticked settings, payroll_item_extras), so GROSS
 * and NET match the Detailed table / payslip to the centavo. The paysheet only
 * re-buckets them into its fixed columns:
 *   OT/ND            overtime + night diff + holiday / rest-day premiums
 *   ALLOWANCE        allowance slots + configured allowance types + one-off
 *                    earnings, less anything bucketed below
 *   ADJUSTMENT       manual adjustment + refunds (+ adds, − deducts) — counted
 *                    in GROSS PAY, as HR's own paysheet does
 *   HAZARD           earnings labelled "…hazard…" — one-off OR configured
 *   MEAL             earnings labelled "…meal…"   — one-off OR configured
 *   BACKPAY          one-off earnings labelled "Backpay"
 *   SSS              the SSS contribution (id 1); MPF has no source yet → 0
 *   PHILHEALTH       the PHIC contribution (id 2)
 *   PAG-IBIG         the HDMF contribution (id 3)
 *   OTHER DEDUCTION  every other ticked contribution / deduction / loan
 *                    (MP2, loans, coop, …) + one-off deductions
 *   NET PAY          gross − deductions (as on screen)
 */

if (!defined('PAYSHEET_COLUMNS')) {
    // key => [header, is_money]. 'sss' and 'mpf' sit under one merged header.
    define('PAYSHEET_COLUMNS', [
        'emp_no'   => ['EMP NO', false],
        'name'     => ['NAME', false],
        'rate'     => ['RATE', true],
        'basic'    => ['BASIC DAYS', true],
        'otnd'     => ['OT/ND', true],
        'allow'    => ['ALLOWANCE', true],
        'adjust'   => ['ADJUSTMENT', true],
        'adj1'     => ['HAZARD', true],
        'adj2'     => ['MEAL ALLOWANCE', true],
        'adj3'     => ['BACKPAY', true],
        'under'    => ['UNDERTIME', true],
        'late'     => ['LATE', true],
        'gross'    => ['GROSS PAY', true],
        'sss'      => ['SSS CONTRIBUTION EMPLOYEE SHARE', true],
        'mpf'      => ['MPF', true],
        'phic'     => ['PHILHEALTH', true],
        'hdmf'     => ['PAG-IBIG', true],
        'tax'      => ['TAX', true],
        'other'    => ['OTHER DEDUCTION', true],
        'net'      => ['NET PAY', true],
    ]);
    // Short headers for the printed PDF, where every millimetre of width goes to
    // a bigger type size. Screen and Excel keep the full PAYSHEET_COLUMNS labels.
    define('PAYSHEET_SHORT_LABELS', [
        'basic' => 'BASIC', 'allow' => 'ALLOW.', 'adjust' => 'ADJ.', 'adj2' => 'MEAL',
        'under' => 'UT', 'gross' => 'GROSS', 'sss' => 'SSS', 'phic' => 'PHIC',
        'hdmf' => 'HDMF', 'other' => 'OTHER DED.', 'net' => 'NET PAY',
    ]);
    // Contribution id of SSS in the `contributions` master.
    define('PAYSHEET_SSS_ID', 1);
    // Group key of the Non-ATM (paid in cash) block — always listed last.
    define('PAYSHEET_NONATM', -1);
    // O. DEDUCTIONS breakdown on the Department Summary, in print order.
    // Every peso of OTHER DEDUCTION lands in exactly one bucket (paysheet_ded_bucket).
    // PhilHealth / Pag-IBIG have their own columns (line keys 'phic' / 'hdmf') and
    // are not part of OTHER DEDUCTION / O. DEDUCTIONS.
    define('PAYSHEET_DED_BUCKETS', [
        'coop'       => 'COOP',
        'housing'    => 'HOUSING LOANS',
        'hdmf_loans' => 'HDMF LOANS',
        'sss_loans'  => 'SSS LOANS',
        'mp2'        => 'MP2',
        'pharm'      => 'PHARMACY/HOSPITAL/LAB',
        'salary_exc' => 'SALARY EXCESS',
        'others'     => 'OTHERS',
    ]);
}

/**
 * Which breakdown bucket one ticked deduction belongs to.
 * $type: 1 contribution (contributions.id), 2 deduction (deductions.id),
 * 3 loan (contribution_loan_types.clt_id). Unknown ids fall to OTHERS.
 */
function paysheet_ded_bucket(int $type, int $id): string
{
    if ($type === 1) return [2 => 'phic', 3 => 'hdmf'][$id] ?? 'others';
    // 15 PHARMACY, 17 HOSPITAL, 18 LABORATORY, 20 ACLS → pharm; 19 SALARY EXCESS
    if ($type === 2) return [16 => 'coop', 15 => 'pharm', 17 => 'pharm', 18 => 'pharm', 20 => 'pharm', 19 => 'salary_exc'][$id] ?? 'others';
    if ($type === 3) {
        if ($id === 14) return 'housing';                    // HOUSING LOAN
        // MPL / emergency / calamity / SAFE LOAN (13 is HDMF SAFE LOAN, not housing)
        if (in_array($id, [10, 11, 12, 13], true)) return 'hdmf_loans';
        if (in_array($id, [7, 8, 9], true)) return 'sss_loans';
    }
    return 'others';
}

/**
 * Which earnings column a NAMED earning belongs to, by its label: 'adj1'
 * HAZARD, 'adj2' MEAL ALLOWANCE, or null for the general ALLOWANCE column.
 *
 * The rule lives here because the same label can arrive two ways — as a one-off
 * payroll_item_extras line, or as a configured allowance type frozen onto the
 * item (payroll_items.allowances). It used to be inlined on the extras loop
 * only, so the SAME "Hazard Pay" landed in HAZARD when typed as a one-off but
 * in ALLOWANCE when set up as a recurring allowance — the paysheet changed
 * shape depending on how HR happened to enter it.
 *
 * Backpay is NOT handled here: it has its own exact-match test
 * (payroll_is_backpay_label) and only ever arrives as a one-off.
 */
function paysheet_earning_bucket($label): ?string
{
    $label = (string) $label;
    if (preg_match('/hazard/i', $label)) return 'adj1';
    if (preg_match('/meal/i', $label))   return 'adj2';
    return null;
}

/** Columns summed on the TOTAL rows (RATE is not a sum). */
function paysheet_sum_keys(): array
{
    $keys = [];
    foreach (PAYSHEET_COLUMNS as $k => $c) if ($c[1] && $k !== 'rate') $keys[] = $k;
    return $keys;
}

/**
 * Build the grouped paysheet for one payroll run.
 * Returns ['payroll' => row, 'period' => 'July 01 - July 15, 2026',
 *          'groups' => [['id','name','rows'=>[…],'total'=>[…]], …], 'grand' => […]].
 */
function paysheet_build(mysqli $conn, int $payroll_id): array
{
    $payroll = $conn->query("SELECT * FROM payroll WHERE id = " . (int) $payroll_id)->fetch_assoc();
    if (!$payroll) return ['payroll' => null, 'period' => '', 'groups' => [], 'grand' => []];

    // Non-ATM (cash-paid) employees leave their department for the NONATM block.
    // is_default means nobody confirmed the list for this run, so membership is
    // still being answered live from who has a blank bank_account_no — the
    // reports flag that, because encoding or clearing one account shifts money
    // between the ATM and NON ATM lines of an already-printed run.
    $na       = payroll_non_atm($conn, $payroll_id);
    $nonAtm   = array_flip($na['ids']);
    $breakdown = array_fill_keys(array_keys(PAYSHEET_DED_BUCKETS), 0.0);

    $split    = payroll_settings_split($payroll['settings']);
    $deds     = $split['deds'];      // ticked contributions (1) / deductions (2) / loans (3)
    $refundsS = $split['refunds'];

    // One-off lines per item (kind 2 earning, kind 1 deduction).
    $extras = [];
    if ($conn->query("SHOW TABLES LIKE 'payroll_item_extras'")->num_rows) {
        $xq = $conn->query("SELECT payroll_item_id, kind, label, amount FROM payroll_item_extras WHERE payroll_id = " . (int) $payroll_id);
        while ($xq && ($x = $xq->fetch_assoc())) $extras[(int) $x['payroll_item_id']][] = $x;
    }

    $q = $conn->query("SELECT a.*, e.employee_no, e.lastname, e.firstname, e.middlename,
                              e.department_id AS dept_id, d.name AS department
                       FROM payroll_items a
                       INNER JOIN employee e ON a.employee_id = e.id
                       LEFT JOIN department d ON e.department_id = d.id
                       WHERE a.payroll_id = " . (int) $payroll_id . "
                       ORDER BY e.lastname ASC, e.firstname ASC");

    // MP2 (voluntary Pag-IBIG savings) by name — it exists both as a contribution
    // and as a loan type, and its ids differ per install.
    $mp2 = [1 => [], 3 => []];
    foreach ([1 => "SELECT id, contribution AS n FROM contributions", 3 => "SELECT clt_id AS id, loan_type AS n FROM contribution_loan_types"] as $t => $sql) {
        $mq = $conn->query($sql);
        while ($mq && ($m = $mq->fetch_assoc())) if (stripos($m['n'], 'MP2') !== false) $mp2[$t][(int) $m['id']] = true;
    }

    $sumKeys = paysheet_sum_keys();
    // Summary-only total: 'oded' = O. DEDUCTIONS, the same figure as 'other'.
    $sumOnly = ['oded'];
    $zero    = array_fill_keys(array_merge($sumKeys, $sumOnly), 0.0);
    $groups  = [];
    while ($q && ($row = $q->fetch_assoc())) {
        $row['payroll_type'] = $payroll['type'];   // payroll_earnings' legacy monthly-run override
        $e = payroll_earnings($row);

        // One-off earnings, bucketed by label; deductions summed.
        $hazard = $meal = $backpay = $otherEarn = $extraLess = 0.0;
        foreach ($extras[(int) $row['id']] ?? [] as $x) {
            $amt = (float) $x['amount'];
            if ((int) $x['kind'] !== 2) { $extraLess += $amt; continue; }
            if (payroll_is_backpay_label($x['label'])) { $backpay += $amt; continue; }
            switch (paysheet_earning_bucket($x['label'])) {
                case 'adj1': $hazard += $amt; break;
                case 'adj2': $meal   += $amt; break;
                default:     $otherEarn += $amt;
            }
        }
        // Configured allowance types (payroll_items.allowances) follow the SAME
        // label rule. They are already inside $e['allowance'], so what is moved
        // to HAZARD / MEAL has to come back OUT of the ALLOWANCE column below —
        // never added to gross again. Without this a recurring "Hazard Pay"
        // showed up under ALLOWANCE while the identical one-off line showed up
        // under HAZARD, so the two cutoffs either side of the switch-over did
        // not line up on HR's paysheet.
        $allowHazard = $allowMeal = 0.0;
        foreach (payroll_allowance_list($row) as $__a) {
            $amt = (float) ($__a['amount'] ?? 0);
            switch (paysheet_earning_bucket($__a['label'] ?? '')) {
                case 'adj1': $allowHazard += $amt; break;
                case 'adj2': $allowMeal   += $amt; break;
            }
        }
        $gross = $e['gross'] + $hazard + $meal + $backpay + $otherEarn;

        // Ticked deductions only — same lookup as the Detailed table.
        $jsonFor = [1 => 'contributions', 2 => 'deductions', 3 => 'loans'];
        $idKey   = [1 => 'contribution_id', 2 => 'deduction_id', 3 => 'deduction_id'];
        $decoded = [];
        $sss = $otherDed = $phic = $hdmf = 0.0;
        foreach ($deds as $k) {
            $t = (int) $k['type'];
            if (!isset($jsonFor[$t])) continue;
            $decoded[$t] ??= (json_decode($row[$jsonFor[$t]] ?? '', true) ?: []);
            $amt = 0.0;
            foreach ($decoded[$t] as $d) if (($d[$idKey[$t]] ?? null) == $k['id']) $amt += (float) $d['amount'];
            if ($t === 1 && (int) $k['id'] === PAYSHEET_SSS_ID) { $sss += $amt; continue; }
            $otherDed += $amt;
            $bucket = isset($mp2[$t][(int) $k['id']]) ? 'mp2' : paysheet_ded_bucket($t, (int) $k['id']);
            if ($bucket === 'phic')     $phic += $amt;
            elseif ($bucket === 'hdmf') $hdmf += $amt;
            else                        $breakdown[$bucket] += $amt;
        }
        $otherDed += $extraLess;
        $breakdown['others'] += $extraLess;   // one-off deductions
        $tax = (float) $row['tax'];

        $refunds = 0.0;
        $rj = json_decode($row['refunds'] ?? '', true) ?: [];
        foreach ($refundsS as $k) foreach ($rj as $d) if (($d['refund_id'] ?? null) == $k['id']) $refunds += (float) $d['amount'];

        $net = $gross - ($sss + $tax + $otherDed) + $refunds + (float) ($row['adjustment'] ?? 0);

        $line = [
            'employee_id' => (int) $row['employee_id'],   // not a column — for paysheet_atm_net_by_employee()
            'emp_no' => (string) $row['employee_no'],
            'name'   => strtoupper(trim($row['lastname'] . ', ' . $row['firstname'] . ' ' . ($row['middlename'] ?? ''))),
            'rate'   => $e['is_monthly'] ? (float) $row['basic_pay'] : (float) $row['per_day'],
            'basic'  => $e['subtotal'],
            // Holiday pay sits here whether the holiday was worked (200% / 130%)
            // or, for a regular holiday on the daily rate, not worked (100%).
            'otnd'   => $e['overtime'] + $e['nsd_amt'] + $e['legal_amt'] + $e['rest_amt'] + $e['special_amt']
                      + $e['unworked_amt'],
            'allow'  => $e['allowance'] + $otherEarn - $allowHazard - $allowMeal,
            'adj1'   => $hazard + $allowHazard,
            'adj2'   => $meal + $allowMeal,
            'adj3'   => $backpay,
            'under'  => $e['under_amt'],
            'late'   => $e['late_amt'],
            'gross'  => $gross,
            'sss'    => $sss,
            'mpf'    => 0.0,
            'phic'   => $phic,
            'hdmf'   => $hdmf,
            'tax'    => $tax,
            'other'  => $otherDed - $phic - $hdmf,
            'adjust' => $refunds + (float) ($row['adjustment'] ?? 0),
            'net'    => $net,
        ];
        // Round each cell to the centavo BEFORE totalling, so every total is the
        // sum of the amounts actually printed and paid. Half-centavos (60 min
        // late at 1,095/day = 136.875) are common; rounding them all UP drifted
        // the #53 ATM total 0.20 above the exact sum, so .xx5 goes to the even
        // centavo instead — the per-row amounts then add up to the exact total.
        // NET is rounded from the exact figure (it is what gets deposited); GROSS
        // is then net + deductions (ADJUSTMENT counted inside it), so every printed row
        // still adds up across even when gross alone would round the other way.
        $line['rate'] = round($line['rate'], 2, PHP_ROUND_HALF_EVEN);
        foreach ($sumKeys as $k) $line[$k] = round($line[$k], 2, PHP_ROUND_HALF_EVEN);
        // OTHER DEDUCTION is the remainder of the rounded total, so the printed
        // PHIC + HDMF + OTHER still equal the deductions behind NET.
        $line['other'] = round(round($otherDed, 2, PHP_ROUND_HALF_EVEN) - $line['phic'] - $line['hdmf'], 2);
        // ADJUSTMENT sits inside GROSS, so the row reads GROSS − deductions = NET.
        $line['gross'] = round($line['net'] + $line['sss'] + $line['phic'] + $line['hdmf'] + $line['tax'] + $line['other'], 2);
        // Each earnings cell is rounded on its own (basic 8,582.625 + OT 1,711.665),
        // so they can land ±0.01 off GROSS. The centavo goes into BASIC DAYS so the
        // earnings columns also add up to GROSS across the row.
        $line['basic'] = round($line['gross'] - ($line['otnd'] + $line['allow'] + $line['adjust'] + $line['adj1']
                             + $line['adj2'] + $line['adj3'] - $line['under'] - $line['late']), 2);
        $line['oded'] = $line['other'];   // Department Summary's O. DEDUCTIONS

        $isNonAtm = isset($nonAtm[(int) $row['employee_id']]);
        $gid = $isNonAtm ? PAYSHEET_NONATM : (int) ($row['dept_id'] ?? 0);
        if (!isset($groups[$gid])) {
            $groups[$gid] = [
                'id'    => $gid,
                'name'  => $isNonAtm ? 'NONATM'
                         : (strtoupper(trim((string) ($row['department'] ?? '')) ?: 'NO DEPARTMENT')),
                'rows'  => [],
                'total' => $zero,
            ];
        }
        $groups[$gid]['rows'][] = $line;
        foreach (array_merge($sumKeys, $sumOnly) as $k) $groups[$gid]['total'][$k] += $line[$k];
    }

    // Department order: by id (the sheet's "DEPT n" labels); unassigned, then NONATM, last.
    $rank = fn($k) => $k === PAYSHEET_NONATM ? 2 : ($k === 0 ? 1 : 0);
    uksort($groups, fn($a, $b) => $rank($a) <=> $rank($b) ?: $a <=> $b);

    $grand = $zero;
    foreach ($groups as $g) foreach (array_merge($sumKeys, $sumOnly) as $k) $grand[$k] += $g['total'][$k];
    $nonAtmNet = (float) ($groups[PAYSHEET_NONATM]['total']['net'] ?? 0);

    $period = date('F d', strtotime($payroll['date_from'])) . ' - ' . date('F j, Y', strtotime($payroll['date_to']));
    return [
        'payroll'    => $payroll,
        'period'     => $period,
        'groups'     => array_values($groups),
        'grand'      => $grand,
        'atm_net'    => $grand['net'] - $nonAtmNet,
        'nonatm_net' => $nonAtmNet,
        'nonatm_is_default' => $na['is_default'],   // list never confirmed: split can still move
        'breakdown'  => $breakdown,   // sums to grand['oded'] (= OTHER DEDUCTION)
    ];
}

/**
 * Net pay per ATM employee for one run — [employee_id => net], NONATM block
 * left out. Same figures as the paysheet / Detailed table, so the bank payout
 * never quotes the stored payroll_items.net, which goes stale whenever a
 * deduction, extra or ticked setting changes after the last calculate.
 */
function paysheet_atm_net_by_employee(mysqli $conn, int $payroll_id): array
{
    $nets = [];
    foreach (paysheet_build($conn, $payroll_id)['groups'] as $g) {
        if ($g['id'] === PAYSHEET_NONATM) continue;
        foreach ($g['rows'] as $r) $nets[$r['employee_id']] = ($nets[$r['employee_id']] ?? 0) + $r['net'];
    }
    return array_map(fn($n) => round($n, 2, PHP_ROUND_HALF_EVEN), $nets);
}

/**
 * Second title line of the bank list: "MONTHLY PAYROLL AUGUST 16-31, 2026"
 * (or "... AUGUST 26 - SEPTEMBER 10, 2026" when the run crosses a month).
 */
function paysheet_banklist_title(array $payroll): string
{
    $type = [1 => 'MONTHLY ', 2 => 'SEMI-MONTHLY '][(int) ($payroll['type'] ?? 0)] ?? '';
    $f = strtotime($payroll['date_from']);
    $t = strtotime($payroll['date_to']);
    $period = date('Y-m', $f) === date('Y-m', $t)
        ? date('F j', $f) . '-' . date('j, Y', $t)
        : date('F j', $f) . ' - ' . date('F j, Y', $t);
    return strtoupper($type . 'PAYROLL ' . $period);
}

/** "DEPT 13" label for a group ('' for the unassigned and NONATM blocks). */
function paysheet_dept_label(array $g): string
{
    return $g['id'] > 0 ? 'DEPT ' . $g['id'] : '';
}

/**
 * Shown while nobody has confirmed this run's Non-ATM list in Payroll Settings.
 * Until they do, membership is re-decided on every print from who still has a
 * blank bank_account_no, so one edited account silently moves money between the
 * ATM and NON ATM lines of a sheet that was already printed and paid out.
 * Empty once the list is saved, or once Lock freezes it.
 */
function paysheet_nonatm_notice(array $ps): string
{
    if (empty($ps['nonatm_is_default'])) return '';
    return '<div class="ps-nonatm-note" style="font-family:Arial,Helvetica,sans-serif;font-size:10px;'
        . 'color:#8a6100;background:#fff8e1;border:1px solid #f0d089;border-radius:3px;'
        . 'padding:5px 8px;margin:6px 0;">'
        . '<b>Non-ATM list not yet confirmed for this run.</b> The ATM / NON ATM split follows the '
        . 'bank accounts on file and can still change. Confirm it in Payroll Settings.'
        . '</div>';
}

/**
 * The paysheet as an HTML <table> (inline styles only, so the same markup works
 * on screen and in dompdf). $keys limits it to those PAYSHEET_COLUMNS (in
 * column order; null = every column). $short swaps in PAYSHEET_SHORT_LABELS —
 * the printed PDF uses them so the type can be bigger.
 */
function paysheet_table_html(array $ps, ?array $keys = null, bool $short = false): string
{
    $cols  = $keys === null ? PAYSHEET_COLUMNS
           : array_intersect_key(PAYSHEET_COLUMNS, array_flip($keys));
    $n     = count($cols);
    $sums  = array_flip(paysheet_sum_keys());
    $lead  = 0;   // leading label columns (EMP NO, NAME, RATE) merged on Grand Total
    foreach ($cols as $k => $c) { if (isset($sums[$k])) break; $lead++; }
    $fmt   = fn($v) => number_format((float) $v, 2);
    $h     = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
    $hdr   = 'background:#ffff00;font-weight:bold;text-align:center;vertical-align:middle;border:1px solid #000;padding:3px 4px;white-space:normal;';
    $cell  = 'border:1px solid #bbb;padding:2px 4px;';
    $num   = $cell . 'text-align:right;white-space:nowrap;';
    $tot   = 'font-weight:bold;border-top:1px solid #000;border-bottom:2px solid #000;';
    // SSS + MPF share one long header on screen; short PDF labels name each.
    $pair  = !$short && isset($cols['sss'], $cols['mpf']);

    $out  = paysheet_nonatm_notice($ps);
    $out .= '<table class="paysheet-table" style="border-collapse:collapse;font-family:Arial,Helvetica,sans-serif;font-size:11px;width:100%;">';
    $out .= '<thead><tr>';
    foreach ($cols as $k => $c) {
        if ($k === 'mpf' && $pair) continue;
        $label = $k === 'rate' ? '' : ($short ? (PAYSHEET_SHORT_LABELS[$k] ?? $c[0]) : $c[0]);
        $span  = $k === 'sss' && $pair ? ' colspan="2"' : '';
        $out  .= '<th' . $span . ' style="' . $hdr . '">' . $h($label) . '</th>';
    }
    $out .= '</tr></thead><tbody>';

    if (!$ps['groups']) {
        $out .= '<tr><td colspan="' . $n . '" style="' . $cell . 'text-align:center;color:#888;">No employees in this payroll.</td></tr>';
    }
    foreach ($ps['groups'] as $g) {
        $out .= '<tr class="ps-dept"><td style="' . $cell . 'font-weight:bold;white-space:nowrap;">' . $h(paysheet_dept_label($g)) . '</td>'
              . '<td colspan="' . ($n - 1) . '" style="' . $cell . 'font-weight:bold;">' . $h($g['name']) . '</td></tr>';
        foreach ($g['rows'] as $r) {
            $out .= '<tr>';
            foreach ($cols as $k => $c) {
                $out .= $c[1]
                    ? '<td style="' . $num . '">' . $fmt($r[$k]) . '</td>'
                    : '<td class="ps-' . $k . '" style="' . $cell . 'white-space:nowrap;' . '">' . $h($r[$k]) . '</td>';
            }
            $out .= '</tr>';
        }
        $out .= '<tr class="ps-total">';
        foreach ($cols as $k => $c) {
            if (isset($sums[$k]))   $out .= '<td style="' . $num . $tot . '">' . $fmt($g['total'][$k]) . '</td>';
            elseif ($k === 'emp_no') $out .= '<td style="' . $cell . $tot . '">TOTAL</td>';
            elseif ($k === 'name')   $out .= '<td class="ps-name" style="' . $cell . $tot . 'white-space:nowrap;">' . $h($g['name']) . '</td>';
            else                     $out .= '<td style="' . $cell . $tot . '"></td>';
        }
        $out .= '</tr>';
    }
    if ($ps['groups']) {
        $gt = 'font-weight:bold;background:#fff7c2;border-top:2px solid #000;border-bottom:3px double #000;';
        $out .= '<tr class="ps-grand"><td colspan="' . $lead . '" style="' . $cell . $gt . 'text-align:right;">Grand Total</td>';
        foreach ($cols as $k => $c) if (isset($sums[$k])) $out .= '<td style="' . $num . $gt . '">' . $fmt($ps['grand'][$k]) . '</td>';
        $out .= '</tr>';
    }
    return $out . '</tbody></table>';
}

/**
 * The Department Summary ("PAYROLL SUMMARY" sheet) as HTML: one row per group
 * total, TOTAL, then the ATM / NON ATM / TOTAL box and the O. DEDUCTIONS
 * breakdown. Inline styles only — the same markup is shown in the web view
 * (paysheet.php?view=summary) and printed to PDF (print-payroll-dept.php).
 */
/**
 * Department Summary columns → paysheet total keys (SSS PROV. = the paysheet's
 * MPF column). Shared by the web view / PDF (paysheet_summary_html) and the
 * Excel export (export-payroll-dept.php) so they list the same figures.
 */
function paysheet_summary_columns(): array
{
    return [
        'basic' => 'BASIC PAY', 'otnd' => 'OT/ND', 'allow' => 'ALLOWANCE', 'adjust' => 'ADJUSTMENT',
        'adj1' => 'HAZARD', 'adj2' => 'MEAL ALLOWANCE', 'adj3' => 'BACKPAY',
        'under' => 'UT', 'late' => 'LATE', 'gross' => 'GROSS AMOUNT',
        'sss' => 'SSS', 'mpf' => 'SSS PROV.', 'phic' => 'PHIC', 'hdmf' => 'HDMF',
        'tax' => 'W/TAX', 'oded' => 'O. DEDUCTIONS', 'net' => 'AMOUNT DUE',
    ];
}

function paysheet_summary_html(array $ps): string
{
    $cols = paysheet_summary_columns();
    $fmt  = fn($v) => number_format((float) $v, 2);
    $h    = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
    $cell = 'border:1px solid #000;padding:3px 5px;';
    $num  = $cell . 'text-align:right;white-space:nowrap;';
    $tot  = 'font-weight:bold;border-top:2px solid #000;';

    $out  = '<table class="ps-summary" style="width:100%;border-collapse:collapse;font-family:Arial,Helvetica,sans-serif;font-size:11px;">';
    $out .= '<thead><tr><th style="' . $cell . 'background:#ffff00;text-align:left;">DEPARTMENT</th>';
    foreach ($cols as $label) $out .= '<th style="' . $cell . 'background:#ffff00;text-align:center;">' . $label . '</th>';
    $out .= '</tr></thead><tbody>';
    foreach ($ps['groups'] as $g) {
        $out .= '<tr><td style="' . $cell . 'font-weight:bold;">' . $h($g['name']) . '</td>';
        foreach ($cols as $k => $label) $out .= '<td style="' . $num . '">' . $fmt($g['total'][$k]) . '</td>';
        $out .= '</tr>';
    }
    $out .= '<tr><td style="' . $cell . $tot . '">TOTAL</td>';
    foreach ($cols as $k => $label) $out .= '<td style="' . $num . $tot . '">' . $fmt($ps['grand'][$k]) . '</td>';
    $out .= '</tr></tbody></table>';

    // Footer: payout split (left) and O. DEDUCTIONS breakdown (right).
    $row  = fn($label, $amt, $grand = false) =>
        '<tr><td' . ($grand ? ' class="ps-line"' : '') . ' style="padding:2px 8px;font-weight:bold;' . ($grand ? 'border-top:1px solid #000;' : '') . '">' . $label . '</td>'
        . '<td' . ($grand ? ' class="ps-line"' : '') . ' style="padding:2px 8px;font-weight:bold;text-align:right;min-width:110px;'
        . ($grand ? 'border-top:1px solid #000;text-decoration:underline;' : '') . '">' . $fmt($amt) . '</td></tr>';
    $box  = '<table style="border-collapse:collapse;font-family:Arial,Helvetica,sans-serif;font-size:11px;">';
    $left = $box . $row('ATM', $ps['atm_net']) . $row('NON ATM', $ps['nonatm_net'])
          . $row('TOTAL', $ps['grand']['net'], true) . '</table>'
          . paysheet_nonatm_notice($ps);
    $right = $box;
    foreach ($ps['breakdown'] as $key => $amt) {
        if (abs($amt) >= 0.005) $right .= $row(PAYSHEET_DED_BUCKETS[$key], $amt);
    }
    $right .= $row('TOTAL O. DEDUCTIONS', $ps['grand']['oded'], true) . '</table>';

    return $out . '<table class="ps-sum-foot" style="width:100%;border-collapse:collapse;margin-top:18px;"><tr>'
        . '<td style="width:50%;vertical-align:top;">' . $left . '</td>'
        . '<td style="width:50%;vertical-align:top;"><div style="float:right;">' . $right . '</div></td>'
        . '</tr></table>';
}
