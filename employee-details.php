<?php
require_once __DIR__ . '/includes/require_login.php';


// Check if 'id' parameter is set and is a valid integer
if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    die("Invalid Employee ID");
}

$emp_id = (int) $_GET['id']; // Cast to integer for security

// Shared leave display helpers — the Leave tab prints each request's filed days.
require_once __DIR__ . '/includes/leave_timeline.php';

// One global answer for "may this role change anything here?" — the same
// can_edit() that ajax.php enforces on every write endpoint (db_connect.php).
// HR reads people records but does not change them, so their buttons are not
// rendered at all rather than rendered and refused.
// Leave credits/overrides stay editable: leave IS HR's own workflow.
$emp_readonly = !can_edit('employee-details');

// Prepare the SQL statement to prevent SQL injection
$stmt = $conn->prepare("
    SELECT e.*, p.name AS pname, c.clasification, d.name AS dept_name, a.name AS area_name
    FROM employee e
    INNER JOIN position p ON e.position_id = p.id
    INNER JOIN clasification c ON e.clasification_id = c.id
    LEFT JOIN department d ON e.department_id = d.id
    LEFT JOIN area a ON e.area_id = a.id
    WHERE e.id = ?
");

// Bind the parameter and execute the query
$stmt->bind_param("i", $emp_id);
$stmt->execute();
$result = $stmt->get_result();

// Fetch employee data
$emp = $result->fetch_assoc();

// Check if an employee was found
if (!$emp) {
    die("Employee not found.");
}

// Department Heads may only open employees from their own department.
require_once 'dept-scope.php';
if (dept_scope_id() > 0 && (int)$emp['department_id'] !== dept_scope_id()) {
    die("You don't have access to this employee's record.");
}

// Prev/Next employee for the header: alphabetical (lastname, firstname, id),
// same status as the one shown, and inside the viewer's visibility scope so an
// approver never steps onto a record the guard above would refuse.
// Row-value comparison mirrors the ORDER BY exactly, so ties on name are broken
// by id and every employee is reachable.
$__scope = dept_scope_sql('e.department_id');
$__nav = ['prev' => null, 'next' => null];
foreach (['prev' => ['<', 'DESC'], 'next' => ['>', 'ASC']] as $__k => [$__op, $__dir]) {
    $__s = $conn->prepare("SELECT e.id, e.lastname, e.firstname FROM employee e
        WHERE e.status = ? AND (e.lastname, e.firstname, e.id) $__op (?, ?, ?) $__scope
        ORDER BY e.lastname $__dir, e.firstname $__dir, e.id $__dir LIMIT 1");
    $__s->bind_param('issi', $emp['status'], $emp['lastname'], $emp['firstname'], $emp['id']);
    $__s->execute();
    $__nav[$__k] = $__s->get_result()->fetch_assoc() ?: null;
    $__s->close();
}

// Assign values dynamically using variable variables ($$)
foreach ($emp as $k => $v) {
    $$k = $v;
}

// Close statement
$stmt->close();

// Null-safe escape — nullable employee columns (ext, middlename, sss_no, ...)
// otherwise trigger a deprecation on PHP 8.1+ when passed straight to htmlspecialchars().
if (!function_exists('esc')) {
    function esc($v)
    {
        return htmlspecialchars((string) ($v ?? ''));
    }
}

// Current rest days (day off) for this employee, from the active schedule period.
$cur_rest_days = '';
// Covering TODAY, not merely the open row — with a change scheduled in advance
// the open row is a future period, and prefilling the edit form from it would
// quietly write next month's rest days onto today's schedule.
$__rdq = $conn->query("SELECT rest_days FROM employee_schedules
                       WHERE employee_id = $emp_id AND effective_from <= CURDATE()
                         AND (effective_to IS NULL OR effective_to >= CURDATE())
                       ORDER BY effective_from DESC LIMIT 1");
if ($__rdq && ($__rdr = $__rdq->fetch_assoc())) $cur_rest_days = $__rdr['rest_days'];

// Rest-day (day off) pills renderer — used by the profile panel, schedule card, and modal.
if (!function_exists('ed_rest_pills')) {
    function ed_rest_pills($csv)
    {
        $labels = ['S', 'M', 'T', 'W', 'T', 'F', 'S'];
        $set = array_filter(array_map('intval', $csv === '' || $csv === null ? [] : explode(',', $csv)), fn($d) => $d >= 0 && $d <= 6);
        if (empty($set)) return '<span class="text-muted" style="font-size:12px;">None</span>';
        $out = '';
        foreach ($labels as $i => $lb) {
            $on = in_array($i, $set, true);
            $out .= '<span style="display:inline-block;width:20px;height:20px;line-height:20px;text-align:center;border-radius:50%;font-size:10px;font-weight:700;margin-right:2px;'
                . ($on ? 'background:var(--app-primary);color:#fff;' : 'background:#eef1f5;color:#c2c8d0;') . '">' . $lb . '</span>';
        }
        return $out;
    }
}

// Human day-off label, e.g. "Sun, Sat" (for the profile stat).
$__day_names = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
$__day_off_set = array_filter(array_map('intval', $cur_rest_days === '' ? [] : explode(',', $cur_rest_days)), fn($d) => $d >= 0 && $d <= 6);
$day_off_label = empty($__day_off_set) ? 'None' : implode(', ', array_map(fn($d) => $__day_names[$d], $__day_off_set));

$initials = strtoupper(substr($firstname, 0, 1)) . strtoupper(substr($lastname, 0, 1));
$e201_init = $initials;   // the 201 panes render the same fallback avatar

// Dependant count for the tab badge. Guarded: a deployment that has not run
// the HR migration yet must still open this page.
$hr_photo_set = false;
if ($conn->query("SHOW TABLES LIKE 'employee_profile'")->num_rows) {
    $__pp = $conn->query("SELECT photo FROM employee_profile WHERE employee_id = " . (int) $emp_id);
    $hr_photo_set = $__pp && !empty(($__pp->fetch_assoc() ?: [])['photo']);
}

$e201_dep_count = 0;
if ($conn->query("SHOW TABLES LIKE 'employee_dependents'")->num_rows) {
    $__dc = $conn->query("SELECT COUNT(*) c FROM employee_dependents WHERE employee_id = " . (int) $emp_id);
    if ($__dc) $e201_dep_count = (int) ($__dc->fetch_assoc()['c'] ?? 0);
}
$fullname  = esc($lastname . ', ' . $firstname . ($middlename ? ' ' . substr($middlename, 0, 1) . '.' : ''));

$age = null;
if (!empty($bday) && strtotime($bday)) {
    $age = (new DateTime($bday))->diff(new DateTime())->y;
}

// Aggregates for tab counters, sidebar and summary cards
$fetch_agg = function ($sql) use ($conn) {
    $r = $conn->query($sql);
    return $r ? $r->fetch_assoc() : [];
};
$loan_agg = $fetch_agg("SELECT COUNT(*) cnt,
        COALESCE(SUM(loan_amount),0) amt,
        COALESCE(SUM(CASE WHEN loan_status = 0 THEN loan_balance ELSE 0 END),0) bal,
        COALESCE(SUM(CASE WHEN loan_status = 0 THEN damount ELSE 0 END),0) ded,
        COALESCE(SUM(loan_status = 0),0) active
    FROM loans WHERE employee_id = $emp_id");
$contri_agg = $fetch_agg("SELECT COUNT(*) cnt, COALESCE(SUM(amount),0) amt
    FROM employee_contributions WHERE employee_id = $emp_id");
$deduct_agg = $fetch_agg("SELECT COUNT(*) cnt,
        COALESCE(SUM(CASE WHEN status = 0 THEN amount ELSE 0 END),0) amt,
        COALESCE(SUM(CASE WHEN total_amount > 0 AND status = 0 THEN balance ELSE 0 END),0) bal,
        COALESCE(SUM(total_amount > 0 AND status = 0),0) active,
        COALESCE(SUM(total_amount <= 0),0) recurring
    FROM employee_deductions WHERE employee_id = $emp_id");
$leave_agg = $fetch_agg("SELECT COUNT(*) cnt, COALESCE(SUM(status = 0),0) pending
    FROM leave_requests WHERE employee_id = $emp_id");
// Recurring allowances. "active" = in force today, which is what the next
// Calculate will actually apply — a row that has been ended still shows in the
// list (that is the point of effective_to) but must not be counted as live.
$allow_agg = $fetch_agg("SELECT COUNT(*) cnt,
        COALESCE(SUM(effective_to IS NULL OR effective_to >= CURDATE()),0) active
    FROM employee_allowances WHERE employee_id = $emp_id");
// Needed by the Add Allowance button in the action bar, which renders well
// before the Allowances tab that consumes the rest of these.
$allow_types  = [1 => 'Monthly', 2 => 'Semi-Monthly', 3 => 'Once'];
$allow_master = [];
if ($amq = $conn->query("SELECT id, allowance FROM allowances ORDER BY allowance ASC")) {
    while ($r = $amq->fetch_assoc()) $allow_master[(int) $r['id']] = trim($r['allowance']);
}
$allow_has_to = (bool) $conn->query("SHOW COLUMNS FROM employee_allowances LIKE 'effective_to'")->num_rows;
?>
<style>
    /* Brand purple comes from assets2/css/theme.css — recolour app-wide there. */
    :root { --emp-brand:var(--app-primary); --emp-brand-dark:var(--app-primary-dark); --emp-brand-soft:#eef0f8; --emp-brand-border:#c5cde8; }

    /* ---- Left profile sidebar ---- */
    .emp-sidebar { border:1px solid var(--app-tint-border, #d0d7ee); border-radius:10px; overflow:hidden; background:var(--app-surface, #fff); box-shadow:0 2px 10px rgba(20,30,60,.05); }
    .emp-sidebar-head { position:relative; background:linear-gradient(145deg, var(--emp-brand) 0%, var(--emp-brand-dark) 100%); color:#fff; text-align:center; padding:20px 14px 16px; overflow:hidden; }
    /* .emp-sidebar-head::before { content:""; position:absolute; top:-40px; right:-40px; width:140px; height:140px; border-radius:50%; background:rgba(255,255,255,.08); } */
    /* .emp-sidebar-head::after { content:""; position:absolute; bottom:-60px; left:-30px; width:120px; height:120px; border-radius:50%; background:rgba(255,255,255,.06); } */
    .emp-sidebar-head > * { position:relative; z-index:1; }
    .emp-side-avatar { width:76px; height:76px; border-radius:50%; background:var(--app-surface, #fff); color:var(--emp-brand); font-size:27px; font-weight:700; display:flex; align-items:center; justify-content:center; margin:0 auto 10px; letter-spacing:1px; box-shadow:0 2px 8px rgba(0,0,0,.2), 0 0 0 4px rgba(255,255,255,.25); }
    .emp-side-name { font-size:16px; font-weight:700; line-height:1.25; }
    .emp-side-role { font-size:12px; opacity:.9; margin-top:3px; }
    .emp-side-empno { font-family:monospace; font-size:12px; font-weight:700; letter-spacing:.5px; margin-top:6px; background:rgba(255,255,255,.15); display:inline-block; padding:2px 10px; border-radius:20px; }
    .emp-side-meta { padding:10px 14px; border-bottom:1px solid #eef0f8; display:flex; flex-wrap:wrap; gap:6px; align-items:center; justify-content:center; }
    .emp-side-stats { padding:4px 0; }
    .emp-side-stat { display:flex; align-items:center; justify-content:space-between; padding:9px 16px; border-bottom:1px solid #f1f3f9; }
    .emp-side-stat:last-child { border-bottom:none; }
    .emp-side-stat-lbl { font-size:11px; color:var(--app-text-2, #888); text-transform:uppercase; letter-spacing:.3px; font-weight:700; }
    .emp-side-stat-val { font-size:14px; font-weight:700; color:var(--emp-brand); font-family:'Segoe UI',monospace; }
    .emp-side-barcode { text-align:center; padding:12px 14px; border-top:1px solid #eef0f8; background:var(--app-surface-2, #f8f9fa); }
    /* Sticky card. When it is taller than the window, the script below sets a
       negative `top` so it rides up with the page until its bottom edge is in
       view and then stays fixed — no inner scrollbar, every row reachable. */
    @media (min-width:992px){ .emp-sidebar-sticky { position:sticky; top:80px; } }
    /* Find employee (header) */
    .emp-jump-menu { width:360px; max-width:calc(100vw - 24px); overflow:hidden; }
    .emp-jump-input { display:flex; align-items:center; gap:8px; padding:10px 12px; border-bottom:1px solid var(--app-tint-border, #e5e7eb); }
    .emp-jump-input > i { font-size:16px; opacity:.6; }
    .emp-jump-input input { flex:1; min-width:0; border:0; outline:0; background:transparent; color:inherit; font-size:14px; }
    .emp-jump-spin { width:14px; height:14px; border:2px solid currentColor; border-right-color:transparent; border-radius:50%; opacity:.5; animation:empJumpSpin .7s linear infinite; }
    @keyframes empJumpSpin { to { transform:rotate(360deg); } }
    .emp-jump-list { max-height:340px; overflow-y:auto; padding:4px; }
    .emp-jump-item { display:flex; align-items:center; gap:10px; padding:7px 9px; border-radius:8px; color:inherit; text-decoration:none; cursor:pointer; }
    .emp-jump-item:hover, .emp-jump-item.is-sel { background:rgba(125,135,160,.15); color:inherit; }
    .emp-jump-item.is-cur { opacity:.55; }
    .emp-jump-no { font-family:ui-monospace,Menlo,monospace; font-size:11.5px; font-weight:700; color:var(--emp-brand); flex-shrink:0; min-width:84px; }
    .emp-jump-main { min-width:0; flex:1; line-height:1.25; }
    .emp-jump-main b { display:block; font-size:13px; font-weight:650; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
    .emp-jump-main small { display:block; font-size:11px; opacity:.65; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
    .emp-jump-item mark { padding:0; background:none !important; color:var(--emp-brand); font-weight:800; text-decoration:underline; text-underline-offset:2px; }
    .emp-jump-off { font-size:10px; font-weight:700; padding:1px 6px; border-radius:99px; border:1px solid rgba(214,57,57,.4); color:#d63939; flex-shrink:0; }
    .emp-jump-hint { padding:18px 12px; text-align:center; font-size:12.5px; opacity:.7; }
    .emp-jump-foot { padding:6px 12px; border-top:1px solid var(--app-tint-border, #e5e7eb); font-size:10.5px; opacity:.6; }
    .emp-jump-foot kbd { font-size:10px; padding:0 4px; margin-right:2px; }

    /* Extra sections: Work / Employment / Payout / Leave / Contact / Kiosk */
    .emp-side-sec { display:flex; align-items:center; gap:6px; padding:12px 16px 4px; border-top:1px solid var(--app-tint-border, #eef0f8);
                    font-size:10.5px; font-weight:800; letter-spacing:.08em; text-transform:uppercase; color:var(--emp-brand); }
    .emp-side-sec i { font-size:13px; }
    .emp-side-sec-link { margin-left:auto; font-size:10.5px; font-weight:700; letter-spacing:0; text-transform:none; color:var(--app-text-2, #6b7280); }
    .emp-side-sec-link:hover { color:var(--emp-brand); }
    .emp-side-sec + .emp-side-stats .emp-side-stat { padding-top:7px; padding-bottom:7px; }
    .emp-side-stat .emp-side-stat-lbl { flex-shrink:0; max-width:48%; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .emp-side-stat .emp-side-lbl-wrap { white-space:normal; max-width:58%; line-height:1.3; }
    .emp-side-stat--wrap { flex-wrap:wrap; row-gap:6px; }
    .emp-side-stat--wrap .emp-side-stat-val { margin-left:auto; }
    .emp-side-txt { font-size:12.5px; font-weight:600; color:var(--app-text, #1f2937); text-align:right; min-width:0; margin-left:10px; overflow-wrap:anywhere; }
    .emp-side-txt small { display:block; font-size:11px; font-weight:500; color:var(--app-text-2, #6b7280); margin-top:1px; }
    .emp-side-txt a { color:inherit; text-decoration:none; }
    .emp-side-txt a:hover { color:var(--emp-brand); text-decoration:underline; }
    .emp-side-txt.is-low { color:#d63939; }
    .emp-side-none { font-weight:500; font-style:italic; color:var(--app-text-2, #98a1b0); }
    .emp-side-chips { display:flex; flex-wrap:wrap; gap:6px; padding:6px 16px 14px; }
    .emp-side-chip { display:inline-flex; align-items:center; gap:4px; font-size:11px; font-weight:600; padding:3px 9px; border-radius:99px;
                     border:1px solid var(--app-tint-border, #e1e4e8); color:var(--app-text-2, #6b7280); }
    .emp-side-chip.is-on { color:var(--emp-brand); }

    /* ---- Section cards (Overview) ---- */
    .detail-section { border:1px solid var(--app-tint-border, #d0d7ee); border-radius:6px; margin-bottom:12px; overflow:hidden; }
    .detail-section-title { background:var(--emp-brand); color:#fff; font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.5px; padding:6px 12px; display:flex; align-items:center; gap:6px; }
    .detail-row { display:flex; flex-wrap:wrap; }
    .detail-item { padding:7px 14px; border-bottom:1px solid #eef0f8; border-right:1px solid #eef0f8; flex:1; min-width:180px; transition:background .15s ease; }
    .detail-item:hover { background:#f8f7fb; }
    .detail-item:last-child { border-right:none; }
    .detail-label { font-size:10px; color:var(--app-text-2, #888); font-weight:700; text-transform:uppercase; letter-spacing:.3px; margin-bottom:2px; }
    .detail-value { font-size:13px; font-weight:600; color:var(--app-text, #1a1a1a); }
    .emp-currency-val { font-weight:700; color:var(--emp-brand); font-family:'Segoe UI',monospace; }
    .cn-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(210px,1fr)); gap:10px; margin-top:4px; }
    .cn-item { border:1px solid var(--emp-brand-border); border-radius:4px; padding:10px 12px; background:var(--emp-brand-soft); }
    .cn-item label { font-size:10px; color:var(--emp-brand); font-weight:700; text-transform:uppercase; letter-spacing:.3px; display:block; margin-bottom:5px; }
    .cn-item .form-control { font-size:13px; font-weight:600; border-color:var(--emp-brand-border); }
    .barcode-wrap { background:var(--app-surface, #fff); border:1px solid var(--app-tint-border, #d0d7ee); border-radius:4px; padding:8px 12px; display:inline-block; }

    /* ---- Segmented tab bar ----
       ONE row, always: no wrapping to a second line and no sideways scrollbar
       on desktop. Eleven labelled tabs do not fit a narrow window, so when
       they would overflow the bar switches itself to `.is-compact` — the
       inactive tabs keep only their icon (with a tooltip), the one you are on
       keeps its name. See empTabsFit() further down; it measures rather than
       guesses, so a wide window keeps every label.

       Tints are translucent neutrals rather than fixed light greys so the same
       rules read correctly on a light and a dark theme. */
    .emp-tabs-nav { display:flex; gap:3px; flex-wrap:nowrap; overflow:hidden; background:var(--app-surface, #fff); border:1px solid var(--app-tint-border, #d0d7ee); border-radius:12px; padding:5px; margin-bottom:14px; box-shadow:0 1px 3px rgba(20,30,60,.05); }
    .emp-tabs-nav .nav-item { flex-shrink:0; }
    .emp-tabs-nav .nav-link { display:flex; align-items:center; gap:7px; padding:7px 12px; border-radius:8px; font-size:12.5px; font-weight:600; color:var(--app-text-2, #6b7280); white-space:nowrap; border:1px solid transparent; transition:background .15s ease, color .15s ease, box-shadow .15s ease; }
    .emp-tabs-nav .nav-link i { font-size:15px; line-height:1; opacity:.72; }
    .emp-tabs-nav .nav-link:hover { background:rgba(125,135,160,.15); color:var(--emp-brand); }
    .emp-tabs-nav .nav-link:hover i { opacity:1; }
    .emp-tabs-nav .nav-link.active { background:var(--emp-brand); color:#fff; font-weight:700; box-shadow:0 2px 6px rgba(0,0,0,.22); }
    .emp-tabs-nav .nav-link.active i { opacity:1; }
    .emp-tabs-nav .nav-link:focus-visible { outline:2px solid var(--emp-brand); outline-offset:1px; }

    /* A big monitor misses the full-label fit by only a few dozen pixels, so
       there is a tighter step before any name is given up. */
    .emp-tabs-nav.is-snug .nav-link { padding:7px 10px; gap:6px; font-size:12px; }
    .emp-tabs-nav.is-snug .nav-link i { font-size:14px; }
    .emp-tabs-nav.is-snug .tab-count { padding:3px 5px; }

    /* Narrow window: icon-only for every tab but the current one. The count
       badges stay — a number is the thing worth seeing at a glance, and it is
       narrow. Only the word in "3 pending" goes.

       The tabs then share out the room they saved (flex-grow) instead of
       huddling at the left end of a half-empty bar, which reads as a proper
       segmented control. Grow but never shrink: shrinking would let the bar
       squash itself to fit and the overflow test below would stop being true. */
    .emp-tabs-nav.is-compact .nav-item,
    .emp-tabs-nav.is-icons .nav-item { flex:1 0 auto; }
    .emp-tabs-nav.is-compact .nav-link,
    .emp-tabs-nav.is-icons .nav-link { justify-content:center; }
    /* Where the icon IS the label, it carries full weight. */
    .emp-tabs-nav.is-compact .nav-link i,
    .emp-tabs-nav.is-icons .nav-link i { opacity:1; font-size:16px; }
    .emp-tabs-nav.is-compact .nav-link { padding:7px 10px; gap:5px; }
    /* !important is needed, not decorative: the labels carry Bootstrap's
       .d-sm-inline, which is itself !important and would otherwise win. */
    .emp-tabs-nav.is-compact .nav-link:not(.active) > span:not(.tab-count) { display:none !important; }
    .emp-tabs-nav.is-compact .tc-word { display:none !important; }
    /* Narrower still: icons only, the current tab marked by its fill alone. */
    .emp-tabs-nav.is-icons .nav-link { padding:7px 9px; gap:4px; }
    .emp-tabs-nav.is-icons .nav-link > span:not(.tab-count) { display:none !important; }

    .tab-count { font-size:10px; font-weight:700; line-height:1; padding:3px 6px; border-radius:20px; background:rgba(125,135,160,.22); color:inherit; }
    .emp-tabs-nav .nav-link.active .tab-count { background:rgba(255,255,255,.26); color:#fff; }
    .tab-count.tab-count-alert { background:rgba(245,158,11,.22); color:#b45309; }
    .emp-tabs-nav .nav-link.active .tab-count-alert { background:rgba(255,255,255,.26); color:#fff; }

    @media (max-width: 767.98px) {
        /* Phone: the labels are already hidden by .d-none, so the bar is a
           single icon strip — short enough to scroll if it ever needs to. */
        .emp-tabs-nav { overflow-x:auto; scrollbar-width:thin; }
        .emp-tabs-nav::-webkit-scrollbar { height:4px; }
        .emp-tabs-nav::-webkit-scrollbar-track { background:transparent; }
        .emp-tabs-nav::-webkit-scrollbar-thumb { background:var(--sb-thumb); border-radius:4px; border:0; }
    }

    /* ---- Summary stat cards ---- */
    .emp-stat-cards { display:grid; grid-template-columns:repeat(auto-fit, minmax(160px,1fr)); gap:10px; margin:6px 0 14px; }
    .emp-stat-card { display:flex; align-items:center; gap:11px; background:var(--app-surface, #fff); border:1px solid var(--app-tint-border, #d0d7ee); border-radius:8px; padding:11px 14px; transition:all .18s ease; }
    .emp-stat-card:hover { border-color:var(--emp-brand); box-shadow:0 3px 10px rgba(103,59,182,.12); transform:translateY(-1px); }
    .emp-stat-ic { width:38px; height:38px; border-radius:8px; display:flex; align-items:center; justify-content:center; font-size:18px; flex-shrink:0; background:var(--emp-brand-soft); color:var(--emp-brand); }
    .emp-stat-ic.ic-brand { background:#eae5f2; color:var(--emp-brand); }
    .emp-stat-ic.ic-danger { background:#fdecec; color:#d63939; }
    .emp-stat-ic.ic-warn { background:#fff4e0; color:#b45309; }
    .emp-stat-ic.ic-dark { background:#eceff4; color:#39434f; }
    .emp-stat-lbl { font-size:10px; color:#889; font-weight:700; text-transform:uppercase; letter-spacing:.4px; }
    .emp-stat-val { font-size:16px; font-weight:700; color:var(--app-text, #1a1a1a); line-height:1.2; font-family:'Segoe UI',monospace; }
    .emp-stat-val.text-brand { color:var(--emp-brand); }
    .emp-stat-val.text-loss { color:#d63939; }

    /* ---- Loan repayment progress ---- */
    .loan-progress { height:5px; background:#edf0f6; border-radius:4px; overflow:hidden; margin-top:5px; min-width:90px; }
    .loan-progress-bar { height:100%; border-radius:4px; background:linear-gradient(90deg, var(--emp-brand), #7a56bf); transition:width .3s ease; }
    .loan-progress-pct { font-size:10px; color:#889; font-weight:600; }

    /* ---- Table empty states ---- */
    .emp-empty { text-align:center; padding:28px 10px; color:#98a1b0; }
    /* Deduction groups (Deductions tab) */
    .ded-selbar { position:sticky; top:0; z-index:5; display:flex; align-items:center; flex-wrap:wrap; gap:8px; padding:9px 12px; margin-bottom:10px;
                  background:var(--app-primary-soft); border:1px solid #d9cdef; border-radius:10px; font-size:12.5px; color:var(--app-primary-dark); }
    .ded-selbar > i { font-size:18px; }
    .ded-hint { font-size:11.5px; color:#98a1b0; margin:-4px 0 8px; }
    #table-deductions tr.ded-group-hd > td { background:#f6f3fb !important; border-left:3px solid var(--app-primary); font-size:12.5px; }
    .ded-group-tag { background:var(--app-primary); color:#fff; border-radius:12px; padding:2px 10px; font-size:11px; font-weight:700; }
    #table-deductions tr.ded-in-group > td:first-child { border-left:3px solid #d9cdef; }
    #table-deductions tr.ded-hist > td { background:#fbfdfc !important; padding:6px 10px 10px 34px; }
    .ded-hist table { font-size:11px; }
    .ded-hist th { background:#edebf3; color:var(--app-primary-dark); }
    .ded-q-now { background:#e6f4ea; color:#1e7b34; }
    .ded-q-wait { background:#eef0f4; color:var(--app-text-2, #5f6b7a); }
    .ded-desc { font-size:11px; color:var(--app-text-2, #5f6b7a); margin-top:2px; max-width:320px; white-space:normal; }
    .ded-st { font-weight:700; font-size:10.5px; }
    .ded-st-rec  { background:#e7f0ff; color:#1c5fd1; }
    .ded-st-pay  { background:#fff4e0; color:#a35a00; }
    .ded-st-once { background:#f1ecfa; color:var(--app-primary-dark); }
    .ded-st-paid { background:#e6f4ea; color:#1e7b34; }
    .ded-st-off  { background:#f1f2f4; color:#7a828c; border:1px solid #e1e4e8; }
    .ded-st-sub  { font-size:10px; color:#98a1b0; margin-top:2px; }
    .emp-empty i { font-size:34px; display:block; margin-bottom:6px; opacity:.5; }
    .emp-empty b { display:block; font-size:13px; color:#6b7484; margin-bottom:2px; }
    .emp-empty span { font-size:11.5px; }

    /* ---- Insights tab ---- */
    .ins-grid { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
    @media (max-width:991.98px){ .ins-grid { grid-template-columns:1fr; } }
    .ins-chart-body { background:var(--app-surface, #fff); padding:8px 10px 2px; }
    .ins-chart-body .apexcharts-tooltip { font-size:12px; }
</style>

<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="row">
                <div class="col-12">
                    <div class="page-title-box d-sm-flex align-items-center justify-content-between bg-galaxy-transparent">
                        <h4 class="mb-sm-0">
                            <i class="ri-user-3-line me-2 text-success"></i>
                            <?= $fullname ?>
                            <?php if ($status == 1): ?>
                                <span class="badge bg-success ms-2" style="font-size:11px;vertical-align:middle;"><i class="ri-checkbox-circle-line me-1"></i>Active</span>
                            <?php else: ?>
                                <span class="badge bg-danger ms-2" style="font-size:11px;vertical-align:middle;"><i class="ri-close-circle-line me-1"></i>Inactive</span>
                            <?php endif; ?>
                        </h4>
                        <div class="page-title-right">
                            <ol class="breadcrumb m-0">
                                <li class="breadcrumb-item"><a href="javascript:void(0);">Pages</a></li>
                                <li class="breadcrumb-item"><a href="index.php?page=employee">Employee</a></li>
                                <li class="breadcrumb-item active">Details</li>
                            </ol>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header align-items-center d-flex py-2">
                        <div class="flex-grow-1 d-flex align-items-center gap-2">
                            <a href="javascript:void(0);" onclick="if(document.referrer){history.back();}else{location.href='index.php?page=employee';}" class="btn btn-sm btn-outline-secondary">
                                <i class="ri-arrow-left-line me-1"></i>Back
                            </a>
                            <div class="btn-group btn-group-sm" role="group" aria-label="Previous / next employee">
                                <?php foreach (['prev' => ['ri-arrow-left-s-line', 'Previous', 'Prev'], 'next' => ['ri-arrow-right-s-line', 'Next', 'Next']] as $__k => [$__ico, $__lbl, $__txt]):
                                    $__n = $__nav[$__k];
                                    $__inner = $__k === 'prev' ? "<i class=\"$__ico\"></i>$__txt" : "$__txt<i class=\"$__ico\"></i>";
                                    if ($__n): ?>
                                        <a id="emp-nav-<?= $__k ?>" class="btn btn-outline-primary"
                                           href="index.php?page=employee-details&id=<?= (int) $__n['id'] ?>"
                                           title="<?= $__lbl ?>: <?= esc($__n['lastname'] . ', ' . $__n['firstname']) ?>"><?= $__inner ?></a>
                                    <?php else: ?>
                                        <button type="button" class="btn btn-outline-primary" disabled
                                                title="No <?= strtolower($__lbl) ?> employee"><?= $__inner ?></button>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                            <!-- Find: jump to any employee without going back to the list.
                                 Server-side autocomplete (employee-search.php), debounced. -->
                            <div class="dropdown emp-jump">
                                <button type="button" class="btn btn-sm btn-outline-primary" id="emp-jump-btn" data-bs-toggle="dropdown" data-bs-auto-close="outside"
                                        aria-expanded="false" title="Find employee (press /)">
                                    <i class="ri-search-line"></i><span class="d-none d-md-inline ms-1">Find</span>
                                </button>
                                <div class="dropdown-menu v2-pop emp-jump-menu p-0" aria-labelledby="emp-jump-btn">
                                    <div class="emp-jump-input">
                                        <i class="ri-search-line"></i>
                                        <input type="text" id="emp-jump-q" placeholder="Employee no. or last name…" autocomplete="off" spellcheck="false"
                                               role="combobox" aria-controls="emp-jump-list" aria-expanded="true">
                                        <span class="emp-jump-spin" id="emp-jump-spin" hidden></span>
                                    </div>
                                    <div class="emp-jump-list" id="emp-jump-list" role="listbox">
                                        <div class="emp-jump-hint">Type an employee no. or last name<br><small>e.g. <b>2026-0028</b>, <b>bacayan</b>, or <b>bacayan, hen</b></small></div>
                                    </div>
                                    <div class="emp-jump-foot"><kbd>↑</kbd><kbd>↓</kbd> move · <kbd>Enter</kbd> open · <kbd>Esc</kbd> close</div>
                                </div>
                            </div>
                        </div>
                        <div class="flex-shrink-0 d-flex gap-2">
                            <?php /* No "201 File" button here: it only jumped to the 201 File tab
                                      a few pixels below, so the row of actions carried a control
                                      that was not an action. The tab is the way in. */ ?>
                            <?php if (in_array($login_role, $allowed_values)): ?>
                                <?php if (in_array($login_role, $allowed_values_2)): ?>
                                    <button type="button" class="btn btn-sm btn-info" onclick="edit_details()">
                                        <i class="ri-edit-line me-1"></i>Edit Details
                                    </button>
                                <?php endif; ?>
                                <button type="button" class="btn btn-sm btn-secondary" onclick="add_loans()">
                                    <i class="ri-bank-card-line me-1"></i>Add Loan
                                </button>
                                <button type="button" class="btn btn-sm btn-warning text-dark" onclick="add_deductions()">
                                    <i class="ri-subtract-line me-1"></i>Add Deduction
                                </button>
                                <?php /* Sits with the other "add" actions rather than inside the
                                        Allowances tab, so it reads as one row of controls. It also
                                        switches to that tab, since the result appears there. */ ?>
                                <?php if (!$emp_readonly): ?>
                                <button type="button" class="btn btn-sm btn-success" onclick="empAllowanceAdd()"
                                    <?= $allow_master ? '' : 'disabled title="Create an allowance type first"' ?>>
                                    <i class="ri-gift-2-line me-1"></i>Add Allowance
                                </button>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="card-body">
                        <div class="row g-3">

                        <!-- ============ LEFT PROFILE SIDEBAR ============ -->
                        <div class="col-lg-3">
                            <?php
                            // ---- Extra profile-card facts. Each block is read-only and
                            // only rendered when there is something real to show.
                            $side = ['shift' => null, 'last' => null, 'bank' => null, 'prof' => null, 'leave' => []];
                            // Shift in force today (same "covering today" rule as the day-off pills).
                            $__q = $conn->query("SELECT ws.description, ws.start_time, ws.end_time, ws.is_graveyard
                                FROM employee_schedules es JOIN work_schedules ws ON ws.id = es.schedule_id
                                WHERE es.employee_id = $emp_id AND es.effective_from <= CURDATE()
                                  AND (es.effective_to IS NULL OR es.effective_to >= CURDATE())
                                ORDER BY es.effective_from DESC LIMIT 1");
                            if ($__q && ($__r = $__q->fetch_assoc())) $side['shift'] = $__r;
                            $__q = $conn->query("SELECT MAX(datetime_log) t FROM attendance WHERE employee_id = $emp_id");
                            if ($__q && ($__r = $__q->fetch_assoc()) && $__r['t']) $side['last'] = strtotime($__r['t']);
                            if (!empty($bank_id)) {
                                $__q = $conn->query("SELECT bank_name FROM banks WHERE id = " . (int) $bank_id);
                                if ($__q && ($__r = $__q->fetch_assoc())) $side['bank'] = $__r['bank_name'];
                            }
                            if ($conn->query("SHOW TABLES LIKE 'employee_profile'")->num_rows) {
                                $__q = $conn->query("SELECT date_hired, employment_status, regularization_date, mobile_no,
                                        emergency_name, emergency_relation, emergency_mobile
                                    FROM employee_profile WHERE employee_id = $emp_id");
                                if ($__q) $side['prof'] = $__q->fetch_assoc() ?: null;
                            }
                            // Leave: the same credits − approved-days sum the Leave tab shows.
                            $__ly = leave_current_year();
                            $__elig = $conn->query("SELECT UPPER(COALESCE(cl.clasification,'')) c, e.leave_override FROM employee e
                                LEFT JOIN clasification cl ON cl.id = e.clasification_id WHERE e.id = $emp_id")->fetch_assoc();
                            $side_leave_ok = $__elig && leave_eligibility_from($__elig['c'], $__elig['leave_override']);
                            if ($side_leave_ok) {
                                $__q = $conn->query("SELECT lt.name, lt.no_limit, COALESCE(c.credits,0) credits, COALESCE(u.used,0) used
                                    FROM leave_types lt
                                    LEFT JOIN employee_leave_credits c ON c.leave_type_id = lt.id AND c.employee_id = $emp_id AND c.year = $__ly
                                    LEFT JOIN (SELECT leave_type_id, SUM(duration) used FROM leave_requests
                                               WHERE employee_id = $emp_id AND status = 1 AND YEAR(date_from) = $__ly GROUP BY leave_type_id) u
                                           ON u.leave_type_id = lt.id
                                    WHERE lt.status = 1 AND lt.is_paid = 1 ORDER BY lt.name");
                                // Only types that mean something for this person: credits set,
                                // days used, or no-limit (always fileable). 0 / 0 rows are noise here.
                                if ($__q) while ($__r = $__q->fetch_assoc()) {
                                    if ((float) $__r['credits'] > 0 || (float) $__r['used'] > 0 || (int) $__r['no_limit'] === 1) $side['leave'][] = $__r;
                                }
                            }
                            $side_fmt_d = function ($n) { return rtrim(rtrim(number_format((float) $n, 1), '0'), '.'); };
                            $side_time  = function ($t) { return $t ? date('g:i A', strtotime($t)) : ''; };
                            $side_tenure = function ($from) {
                                $d = (new DateTime($from))->diff(new DateTime('today'));
                                if ($d->invert) return 'starts soon';
                                $p = [];
                                if ($d->y) $p[] = $d->y . ' yr' . ($d->y > 1 ? 's' : '');
                                if ($d->m) $p[] = $d->m . ' mo' . ($d->m > 1 ? 's' : '');
                                return $p ? implode(' ', $p) : $d->days . ' day' . ($d->days == 1 ? '' : 's');
                            };
                            $sp = $side['prof'] ?: [];
                            ?>
                            <div class="emp-sidebar emp-sidebar-sticky">
                                <div class="emp-sidebar-head">
                                    <?php
                                    // The photo HR uploaded, else the face registered on the kiosk — either
                                    // is a real picture of this person and beats two letters. Initials
                                    // stay the fallback for anyone with neither.
                                    require_once __DIR__ . '/hr_class.php';
                                    $ed_face = employee_avatar($conn, $emp_id);
                                    ?>
                                    <?php if ($ed_face): ?>
                                        <img src="<?= $ed_face ?>" alt="" class="emp-side-avatar" style="object-fit:cover;padding:0;"
                                             onerror="this.replaceWith(Object.assign(document.createElement('div'), {className:'emp-side-avatar', textContent:this.dataset.init}))"
                                             data-init="<?= $initials ?>">
                                    <?php else: ?>
                                        <div class="emp-side-avatar"><?= $initials ?></div>
                                    <?php endif; ?>
                                    <?php if (page_allowed('employee-201') && can_edit('employee-201')): ?>
                                        <!-- Setting the picture belongs next to the picture. The
                                             handlers live in component/employee_201_tabs.php, which
                                             this page renders further down. -->
                                        <div class="d-flex gap-1 justify-content-center flex-wrap mb-2" style="margin-top:-4px;">
                                            <label class="btn btn-sm btn-light border py-0 mb-0" style="font-size:11px;">
                                                <i class="ri-camera-line me-1"></i><?= $ed_face ? 'Change' : 'Add photo' ?>
                                                <input type="file" id="e201-photo" accept="image/jpeg,image/png,image/webp" hidden>
                                            </label>
                                            <?php if (!empty($hr_photo_set)): ?>
                                            <button type="button" class="btn btn-sm btn-light border py-0 text-danger" style="font-size:11px;" onclick="e201DeletePhoto()">
                                                <i class="ri-delete-bin-line"></i>
                                            </button>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                    <div class="emp-side-name"><?= $fullname ?></div>
                                    <div class="emp-side-role">
                                        <i class="ri-briefcase-4-line me-1"></i><?= esc(ucwords($pname)) ?>
                                        <?php if (!empty($dept_name)): ?>
                                            <br><i class="ri-building-3-line me-1"></i><?= esc($dept_name) ?>
                                        <?php endif; ?>
                                    </div>
                                    <div class="emp-side-empno"><i class="ri-barcode-line me-1"></i><?= esc($employee_no) ?></div>
                                    <?php if (!empty($portal_username)): ?>
                                        <div style="font-size:11.5px;margin-top:7px;opacity:.95;word-break:break-all;">
                                            <i class="ri-mail-line me-1"></i><a href="mailto:<?= esc($portal_username) ?>" style="color:#fff;"><?= esc($portal_username) ?></a>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div class="emp-side-meta">
                                    <span class="badge" style="display:inline-flex;align-items:center;gap:2px;<?= clasif_badge_style($clasification) ?>">
                                        <i class="mdi mdi-circle-medium"></i><?= esc($clasification) ?>
                                    </span>
                                    <?php if ($status == 1): ?>
                                        <span class="badge rounded-pill bg-success"><i class="ri-checkbox-circle-line me-1"></i>Active</span>
                                    <?php else: ?>
                                        <span class="badge rounded-pill bg-danger"><i class="ri-close-circle-line me-1"></i>Inactive</span>
                                    <?php endif; ?>
                                    <?php if ($age !== null): ?>
                                        <span class="badge bg-light text-dark border"><i class="ri-cake-2-line me-1"></i><?= $age ?> yrs old</span>
                                    <?php endif; ?>
                                </div>
                                <div class="emp-side-stats">
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Basic Pay</span>
                                        <span class="emp-side-stat-val">&#8369;<?= number_format($basic_pay, 2) ?></span>
                                    </div>
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Daily Rate</span>
                                        <span class="emp-side-stat-val">&#8369;<?= number_format($salary, 2) ?></span>
                                    </div>
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">OT Rate</span>
                                        <span class="emp-side-stat-val">&#8369;<?= number_format($ot_rate, 2) ?></span>
                                    </div>
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Allowance</span>
                                        <span class="emp-side-stat-val">&#8369;<?= number_format($allowance_rate, 2) ?></span>
                                    </div>
                                    <div class="emp-side-stat emp-side-stat--wrap">
                                        <span class="emp-side-stat-lbl"><i class="ri-moon-line me-1"></i>Day Off</span>
                                        <span class="emp-side-stat-val d-flex align-items-center flex-wrap justify-content-end gap-1">
                                            <?= ed_rest_pills($cur_rest_days) ?>
                                            <?php if (!$emp_readonly): ?>
                                            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1" style="font-size:11px;"
                                                    data-bs-toggle="modal" data-bs-target="#modal-day-off" title="Update day off">
                                                <i class="ri-edit-line"></i>
                                            </button>
                                            <?php endif; ?>
                                        </span>
                                    </div>
                                    <?php if ($loan_agg['bal'] > 0): ?>
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Loan Balance</span>
                                        <span class="emp-side-stat-val" style="color:#d63939;">&#8369;<?= number_format($loan_agg['bal'], 2) ?></span>
                                    </div>
                                    <?php endif; ?>
                                </div>

                                <!-- Work -->
                                <div class="emp-side-sec"><i class="ri-briefcase-line"></i>Work</div>
                                <div class="emp-side-stats">
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Area</span>
                                        <span class="emp-side-txt"><?= !empty($area_name) ? esc($area_name) : '<span class="emp-side-none">Not assigned</span>' ?></span>
                                    </div>
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Shift</span>
                                        <?php if ($side['shift']): $sh = $side['shift']; ?>
                                            <span class="emp-side-txt" title="<?= esc($sh['description']) ?>">
                                                <?= $side_time($sh['start_time']) ?> – <?= $side_time($sh['end_time']) ?>
                                                <?php if ((int) $sh['is_graveyard'] === 1): ?><i class="ri-moon-clear-line ms-1" title="Graveyard shift"></i><?php endif; ?>
                                                <small><?= esc($sh['description']) ?></small>
                                            </span>
                                        <?php else: ?>
                                            <span class="emp-side-txt"><span class="emp-side-none">No schedule</span></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Pay Basis</span>
                                        <span class="emp-side-txt"><?= strtolower((string) $rate_type) === 'monthly' ? 'Monthly' : 'Daily' ?></span>
                                    </div>
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Last Punch</span>
                                        <span class="emp-side-txt">
                                            <?php if ($side['last']): ?>
                                                <?= date('M j, Y', $side['last']) ?><small><?= date('g:i A', $side['last']) ?></small>
                                            <?php else: ?><span class="emp-side-none">None yet</span><?php endif; ?>
                                        </span>
                                    </div>
                                </div>

                                <?php if (!empty($sp['employment_status']) || !empty($sp['date_hired']) || !empty($sp['regularization_date'])): ?>
                                <!-- Employment (201 file) -->
                                <div class="emp-side-sec"><i class="ri-award-line"></i>Employment</div>
                                <div class="emp-side-stats">
                                    <?php if (!empty($sp['employment_status'])): ?>
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Status</span>
                                        <span class="emp-side-txt"><?= esc(ucwords($sp['employment_status'])) ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($sp['date_hired'])): ?>
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Hired</span>
                                        <span class="emp-side-txt"><?= date('M j, Y', strtotime($sp['date_hired'])) ?><small><?= $side_tenure($sp['date_hired']) ?></small></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($sp['regularization_date'])): ?>
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Regularized</span>
                                        <span class="emp-side-txt"><?= date('M j, Y', strtotime($sp['regularization_date'])) ?></span>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>

                                <!-- Payout -->
                                <div class="emp-side-sec"><i class="ri-bank-line"></i>Payout</div>
                                <div class="emp-side-stats">
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Bank</span>
                                        <?php if ($side['bank']):
                                            $__acct = preg_replace('/\s+/', '', (string) $bank_account_no); ?>
                                            <span class="emp-side-txt"><?= esc($side['bank']) ?>
                                                <?php if ($__acct !== ''): ?><small title="Account ending <?= esc(substr($__acct, -4)) ?>">•••• <?= esc(substr($__acct, -4)) ?></small><?php endif; ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="emp-side-txt"><span class="emp-side-none">No bank account</span></span>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <?php if ($side_leave_ok): ?>
                                <!-- Leave credits (same figures as the Leave tab) -->
                                <div class="emp-side-sec"><i class="ri-calendar-check-line"></i>Leave <?= (int) $__ly ?>
                                    <a href="#arrow-leave" class="emp-side-sec-link" onclick="var t=document.querySelector('#emp-tabs a[href=&quot;#arrow-leave&quot;]'); if(t){bootstrap.Tab.getOrCreateInstance(t).show(); t.scrollIntoView({block:'nearest'});} return false;">View</a>
                                </div>
                                <div class="emp-side-stats">
                                    <?php foreach ($side['leave'] as $lv):
                                        $__rem = (float) $lv['credits'] - (float) $lv['used']; ?>
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl emp-side-lbl-wrap"><?= esc($lv['name']) ?></span>
                                        <?php if ((int) $lv['no_limit'] === 1): ?>
                                            <span class="emp-side-txt" title="Filing is never blocked by balance for this type">No limit<?php if ((float) $lv['used'] > 0): ?><small><?= $side_fmt_d($lv['used']) ?> used</small><?php endif; ?></span>
                                        <?php else: ?>
                                            <span class="emp-side-txt <?= $__rem <= 0 ? 'is-low' : '' ?>"><?= $side_fmt_d($__rem) ?> / <?= $side_fmt_d($lv['credits']) ?><small>days left</small></span>
                                        <?php endif; ?>
                                    </div>
                                    <?php endforeach; ?>
                                    <?php if (!$side['leave']): ?>
                                    <div class="emp-side-stat"><span class="emp-side-none" style="font-size:12px;">No credits set for <?= (int) $__ly ?></span></div>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>

                                <?php if (!empty($sp['mobile_no']) || !empty($sp['emergency_name'])): ?>
                                <!-- Contact (201 file) -->
                                <div class="emp-side-sec"><i class="ri-phone-line"></i>Contact</div>
                                <div class="emp-side-stats">
                                    <?php if (!empty($sp['mobile_no'])): ?>
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Mobile</span>
                                        <span class="emp-side-txt"><a href="tel:<?= esc(preg_replace('/[^0-9+]/', '', $sp['mobile_no'])) ?>"><?= esc($sp['mobile_no']) ?></a></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($sp['emergency_name'])): ?>
                                    <div class="emp-side-stat">
                                        <span class="emp-side-stat-lbl">Emergency</span>
                                        <span class="emp-side-txt"><?= esc($sp['emergency_name']) ?>
                                            <small><?= esc(trim(($sp['emergency_relation'] ?? '') . (!empty($sp['emergency_mobile']) ? ' · ' . $sp['emergency_mobile'] : ''), ' ·')) ?></small>
                                        </span>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>

                                <!-- Kiosk access -->
                                <div class="emp-side-sec"><i class="ri-fingerprint-line"></i>Kiosk</div>
                                <div class="emp-side-chips">
                                    <span class="emp-side-chip <?= !empty($mobile_punch_enabled) ? 'is-on' : '' ?>"><i class="<?= !empty($mobile_punch_enabled) ? 'ri-smartphone-line' : 'ri-forbid-line' ?>"></i>Mobile punch <?= !empty($mobile_punch_enabled) ? 'on' : 'off' ?></span>
                                    <span class="emp-side-chip <?= !empty($kiosk_pin) ? 'is-on' : '' ?>"><i class="ri-lock-password-line"></i><?= !empty($kiosk_pin) ? 'PIN set' : 'No PIN' ?></span>
                                </div>
                                <!-- <div class="emp-side-barcode">
                                    <div class="barcode-wrap">
                                        <img alt="<?= esc($employee_no) ?>" src="includes/barcode.php?codetype=Code39&size=40&text=<?= urlencode($employee_no) ?>&print=true" style="max-width:100%;" />
                                    </div>
                                </div> -->
                            </div>
                        </div>

                        <!-- ============ RIGHT CONTENT COLUMN ============ -->
                        <div class="col-lg-9">
                        <!-- Tabs -->
                        <ul id="emp-tabs" class="nav emp-tabs-nav" role="tablist">
                            <li class="nav-item" role="presentation">
                                <a class="nav-link active" data-bs-toggle="tab" href="#arrow-overview" role="tab">
                                    <i class="ri-user-3-line"></i><span class="d-none d-sm-inline">Overview</span>
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-insights" role="tab">
                                    <i class="ri-line-chart-line"></i><span class="d-none d-sm-inline">Insights</span>
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-profile" role="tab">
                                    <i class="ri-bank-card-line"></i><span class="d-none d-sm-inline">Loans</span>
                                    <?php if ($loan_agg['cnt'] > 0): ?><span class="tab-count"><?= $loan_agg['cnt'] ?></span><?php endif; ?>
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-contact" role="tab">
                                    <i class="ri-hand-coin-line"></i><span class="d-none d-sm-inline">Contributions</span>
                                    <?php if ($contri_agg['cnt'] > 0): ?><span class="tab-count"><?= $contri_agg['cnt'] ?></span><?php endif; ?>
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-cn" role="tab">
                                    <i class="ri-passport-line"></i><span class="d-none d-sm-inline">Gov&rsquo;t IDs</span>
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <?php /* Not ri-subtract-line: on its own, with the label hidden on a
                                        narrow bar, a bare dash reads as a divider rather than a tab. */ ?>
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-deductions" role="tab">
                                    <i class="ri-indeterminate-circle-line"></i><span class="d-none d-sm-inline">Deductions</span>
                                    <?php if ($deduct_agg['cnt'] > 0): ?><span class="tab-count"><?= $deduct_agg['cnt'] ?></span><?php endif; ?>
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-allowances" role="tab">
                                    <i class="ri-gift-2-line"></i><span class="d-none d-sm-inline">Allowances</span>
                                    <?php if ($allow_agg['cnt'] > 0): ?><span class="tab-count"><?= $allow_agg['cnt'] ?></span><?php endif; ?>
                                </a>
                            </li>
                            <!-- <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-sites" role="tab">
                                    <i class="ri-map-pin-2-line"></i><span class="d-none d-sm-inline">Sites</span>
                                </a>
                            </li> -->
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-schedule" role="tab">
                                    <i class="ri-time-line"></i><span class="d-none d-sm-inline">Schedule</span>
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-leave" role="tab">
                                    <i class="ri-calendar-event-line"></i><span class="d-none d-sm-inline">Leave</span>
                                    <?php /* The word is in its own span so the compact bar can drop it
                                            and keep the number, which is the part that matters. */ ?>
                                    <?php if ($leave_agg['pending'] > 0): ?><span class="tab-count tab-count-alert"><?= $leave_agg['pending'] ?><span class="tc-word"> pending</span></span><?php endif; ?>
                                </a>
                            </li>
                            <?php if (page_allowed('employee-201')): ?>
                            <!-- The HR half of the same person. Its own permission:
                                 these tabs are editable for HR, the pay tabs are not. -->
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-201" role="tab">
                                    <i class="ri-folder-user-line"></i><span class="d-none d-sm-inline">201 File</span>
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-201deps" role="tab">
                                    <i class="ri-parent-line"></i><span class="d-none d-sm-inline">Dependants</span>
                                    <?php if ($e201_dep_count > 0): ?><span class="tab-count"><?= $e201_dep_count ?></span><?php endif; ?>
                                </a>
                            </li>
                            <?php
                            // The rest of the HR record (component/employee_hr_tabs.php).
                            // Counts come from one cheap query each so the strip can
                            // show what needs attention without loading the panes.
                            $ehr_counts = ['docs' => 0, 'verify' => 0, 'memo_open' => 0, 'assets_out' => 0];
                            $ehr_t = $conn->query("SHOW TABLES LIKE 'hr_documents'");
                            if ($ehr_t && $ehr_t->num_rows) {
                                $eid = (int) $emp_id;
                                $q = $conn->query("SELECT
                                    (SELECT COUNT(*) FROM hr_documents WHERE employee_id = $eid) AS docs,
                                    (SELECT COUNT(*) FROM hr_documents WHERE employee_id = $eid AND source = 'employee' AND verified_at IS NULL) AS verify,
                                    (SELECT COUNT(*) FROM hr_memos WHERE employee_id = $eid AND status = 'open' AND requires_ack = 1 AND acknowledged_at IS NULL) AS memo_open,
                                    (SELECT COUNT(*) FROM hr_assets WHERE employee_id = $eid AND returned_date IS NULL) AS assets_out");
                                if ($q) $ehr_counts = array_map('intval', $q->fetch_assoc());
                            }
                            ?>
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-hrdocs" role="tab">
                                    <i class="ri-folder-shield-2-line"></i><span class="d-none d-sm-inline">Documents</span>
                                    <?php if ($ehr_counts['verify'] > 0): ?><span class="tab-count tab-count-alert"><?= $ehr_counts['verify'] ?><span class="tc-word"> to verify</span></span>
                                    <?php elseif ($ehr_counts['docs'] > 0): ?><span class="tab-count"><?= $ehr_counts['docs'] ?></span><?php endif; ?>
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-hrhistory" role="tab">
                                    <i class="ri-git-commit-line"></i><span class="d-none d-sm-inline">History</span>
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-hrmemos" role="tab">
                                    <i class="ri-file-text-line"></i><span class="d-none d-sm-inline">Memos</span>
                                    <?php if ($ehr_counts['memo_open'] > 0): ?><span class="tab-count tab-count-alert"><?= $ehr_counts['memo_open'] ?><span class="tc-word"> unacknowledged</span></span><?php endif; ?>
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-hrtrain" role="tab">
                                    <i class="ri-graduation-cap-line"></i><span class="d-none d-sm-inline">Trainings</span>
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a class="nav-link" data-bs-toggle="tab" href="#arrow-hrassets" role="tab">
                                    <i class="ri-archive-drawer-line"></i><span class="d-none d-sm-inline">Property</span>
                                    <?php if ($ehr_counts['assets_out'] > 0): ?><span class="tab-count"><?= $ehr_counts['assets_out'] ?></span><?php endif; ?>
                                </a>
                            </li>
                            <?php endif; ?>
                        </ul>

                        <div class="tab-content text-muted">

                            <!-- OVERVIEW TAB -->
                            <div class="tab-pane active" id="arrow-overview" role="tabpanel">

                                <!-- Personal Information -->
                                <div class="detail-section">
                                    <div class="detail-section-title"><i class="ri-user-3-line"></i>Personal Information</div>
                                    <div class="detail-row">
                                        <div class="detail-item">
                                            <div class="detail-label">First Name</div>
                                            <div class="detail-value"><?= esc($firstname) ?></div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Middle Name</div>
                                            <div class="detail-value"><?= esc($middlename) ?: '<span class="text-muted">—</span>' ?></div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Last Name</div>
                                            <div class="detail-value"><?= esc($lastname) ?></div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Extension</div>
                                            <div class="detail-value"><?= esc($ext) ?: '<span class="text-muted">—</span>' ?></div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Email (Portal Login)</div>
                                            <div class="detail-value" style="word-break:break-all;">
                                                <?= !empty($portal_username) ? '<a href="mailto:' . esc($portal_username) . '">' . esc($portal_username) . '</a>' : '<span class="text-muted">Not set</span>' ?>
                                            </div>
                                        </div>
                                        <?php
                                        // 6-digit PIN for the UareUApp kiosk, used when face recognition
                                        // fails (PIN punches are reviewed on PIN Attendance). Only roles
                                        // that may edit this record see the digits or change them — a PIN
                                        // is a credential, not a profile field.
                                        $kpin     = (string) ($emp['kiosk_pin'] ?? '');
                                        // Admin + HR — the same answer the endpoint gives.
                                        $kpin_can = can_edit('employee-201');
                                        ?>
                                        <div class="detail-item">
                                            <div class="detail-label">Kiosk PIN</div>
                                            <div class="detail-value">
                                                <?php if ($kpin === ''): ?>
                                                    <span class="text-muted">Not set</span>
                                                <?php elseif ($kpin_can): ?>
                                                    <span id="kpin-val" data-pin="<?= esc($kpin) ?>" style="font-family:monospace;letter-spacing:2px;">••••••</span>
                                                    <a href="#" id="kpin-eye" class="ms-1" style="font-size:12px;" onclick="kpinToggle(event)">Show</a>
                                                <?php else: ?>
                                                    <span>Set</span>
                                                <?php endif; ?>
                                                <?php if ($kpin_can): ?>
                                                <div class="d-flex gap-1 flex-wrap mt-1">
                                                    <button type="button" class="btn btn-outline-primary btn-sm py-0" onclick="kpinGenerate(<?= $kpin !== '' ? 'true' : 'false' ?>)"><i class="ri-shuffle-line me-1"></i>Generate</button>
                                                    <button type="button" class="btn btn-outline-secondary btn-sm py-0" onclick="kpinSet()"><i class="ri-edit-line me-1"></i>Set</button>
                                                    <?php if ($kpin !== ''): ?>
                                                    <button type="button" class="btn btn-outline-danger btn-sm py-0" onclick="kpinClear()"><i class="ri-delete-bin-line me-1"></i>Clear</button>
                                                    <?php endif; ?>
                                                </div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <?php
                                        // Punching from the employee's OWN phone (kiosk Phase D).
                                        // Off for everyone until switched on here: a phone punch has
                                        // no timekeeper watching it, so it is a per-person decision.
                                        $mp_col = $conn->query("SHOW COLUMNS FROM employee LIKE 'mobile_punch_enabled'");
                                        $mp_col = $mp_col && $mp_col->num_rows > 0;
                                        $mp_on  = $mp_col && (int) ($emp['mobile_punch_enabled'] ?? 0) === 1;
                                        if ($mp_col):
                                        ?>
                                        <div class="detail-item">
                                            <div class="detail-label">Punch from own phone</div>
                                            <div class="detail-value">
                                                <?php if ($mp_on): ?>
                                                    <span class="badge rounded-pill bg-success"><i class="ri-smartphone-line me-1"></i>Allowed</span>
                                                <?php else: ?>
                                                    <span class="text-muted">Not allowed</span>
                                                <?php endif; ?>
                                                <?php if ($kpin_can): ?>
                                                <div class="d-flex gap-1 flex-wrap mt-1">
                                                    <button type="button" class="btn btn-sm py-0 <?= $mp_on ? 'btn-outline-danger' : 'btn-outline-primary' ?>"
                                                            onclick="mpunchSet(<?= $mp_on ? 0 : 1 ?>)">
                                                        <i class="ri-smartphone-line me-1"></i><?= $mp_on ? 'Turn off' : 'Allow' ?>
                                                    </button>
                                                </div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <?php endif; ?>

                                        <?php if ($kpin_can && $mp_col): ?>
                                        <script>
                                            async function mpunchSet(on) {
                                                var c = await Swal.fire({
                                                    icon: on ? 'question' : 'warning',
                                                    title: on ? 'Allow punching from their own phone?'
                                                              : 'Stop punching from their own phone?',
                                                    html: on
                                                        ? 'They sign in to the app with their <b>employee portal</b> username and password and punch for themselves.<br>' +
                                                          '<small class="text-muted">The punch is measured against the site\'s attendance area and recorded as a phone punch, so it can always be told apart from a kiosk one.</small>'
                                                        : 'Any phone they are already signed in on is signed out at once.',
                                                    showCancelButton: true,
                                                    confirmButtonText: on ? 'Allow' : 'Turn off',
                                                    confirmButtonColor: on ? '#0f9d8a' : '#e15b64',
                                                    reverseButtons: true,
                                                });
                                                if (!c.isConfirmed) return;
                                                var res = await fetch('ajax.php?action=set_mobile_punch', {
                                                    method: 'POST',
                                                    body: new URLSearchParams({ employee_id: '<?= (int) $emp['id'] ?>', enabled: on ? 1 : 0 }),
                                                });
                                                var j = await res.json().catch(function () { return { result: false, message: 'The server sent an unreadable answer.' }; });
                                                if (!j.result) { Swal.fire({ icon: 'error', title: 'Phone punching', text: j.message }); return; }
                                                Swal.fire({ icon: 'success', title: 'Saved', text: j.message, timer: 2200, showConfirmButton: false })
                                                    .then(function () { location.reload(); });
                                            }
                                        </script>
                                        <?php endif; ?>

                                        <?php if ($kpin_can): ?>
                                        <script>
                                            function kpinToggle(ev) {
                                                ev.preventDefault();
                                                var v = document.getElementById('kpin-val'), a = document.getElementById('kpin-eye');
                                                var shown = a.textContent === 'Hide';
                                                v.textContent = shown ? '••••••' : v.getAttribute('data-pin');
                                                a.textContent = shown ? 'Show' : 'Hide';
                                            }
                                            async function kpinPost(action, extra) {
                                                var body = new URLSearchParams(Object.assign({ employee_id: <?= (int) $emp_id ?> }, extra || {}));
                                                var res = await fetch('ajax.php?action=' + action, { method: 'POST', body: body });
                                                return res.json().catch(function () { return { result: false, message: 'The server sent an unreadable answer.' }; });
                                            }
                                            function kpinDone(j) {
                                                if (!j.result) { Swal.fire({ icon: 'error', title: 'Kiosk PIN', text: j.message || 'Could not save.' }); return; }
                                                var html = j.pin
                                                    ? '<div style="font-family:monospace;font-size:30px;letter-spacing:6px;font-weight:800;margin:6px 0 10px;">' + j.pin + '</div>'
                                                      + '<div style="font-size:13px;">Give this PIN to the employee. ' + (j.message || '') + '</div>'
                                                    : (j.message || 'Saved.');
                                                Swal.fire({ icon: 'success', title: j.pin ? 'Kiosk PIN set' : 'Kiosk PIN', html: html }).then(function () { location.reload(); });
                                            }
                                            async function kpinGenerate(hasPin) {
                                                if (hasPin) {
                                                    var c = await Swal.fire({ icon: 'question', title: 'Replace the kiosk PIN?', text: 'The current PIN stops working on the kiosk after its next employee sync.', showCancelButton: true, confirmButtonText: 'Generate new PIN' });
                                                    if (!c.isConfirmed) return;
                                                }
                                                kpinDone(await kpinPost('set_kiosk_pin', { generate: 1 }));
                                            }
                                            async function kpinSet() {
                                                var r = await Swal.fire({
                                                    title: 'Set kiosk PIN', input: 'text', inputLabel: 'Exactly 6 digits',
                                                    inputAttributes: { maxlength: 6, inputmode: 'numeric', autocomplete: 'off' },
                                                    showCancelButton: true, confirmButtonText: 'Save',
                                                    inputValidator: function (v) { return /^\d{6}$/.test(v || '') ? null : 'Enter exactly 6 digits.'; }
                                                });
                                                if (!r.isConfirmed) return;
                                                kpinDone(await kpinPost('set_kiosk_pin', { pin: r.value }));
                                            }
                                            async function kpinClear() {
                                                var c = await Swal.fire({ icon: 'warning', title: 'Remove the kiosk PIN?', text: 'The employee can no longer punch with a PIN.', showCancelButton: true, confirmButtonText: 'Remove' });
                                                if (!c.isConfirmed) return;
                                                kpinDone(await kpinPost('clear_kiosk_pin'));
                                            }
                                        </script>
                                        <?php endif; ?>
                                    </div>
                                    <div class="detail-row">
                                        <div class="detail-item">
                                            <div class="detail-label">Birthdate</div>
                                            <div class="detail-value"><?= $bday ? date('F d, Y', strtotime($bday)) : '<span class="text-muted">—</span>' ?></div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Age</div>
                                            <div class="detail-value"><?= $age !== null ? $age . ' years old' : '<span class="text-muted">—</span>' ?></div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Employee Code</div>
                                            <div class="detail-value" style="font-family:monospace;"><?= esc($employee_code) ?: '<span class="text-muted">—</span>' ?></div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Position</div>
                                            <div class="detail-value"><?= esc(ucwords($pname)) ?></div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Department</div>
                                            <div class="detail-value"><?= !empty($dept_name) ? esc($dept_name) : '<span class="text-muted">—</span>' ?></div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Area</div>
                                            <div class="detail-value"><?= !empty($area_name) ? esc($area_name) : '<span class="text-muted">—</span>' ?></div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Compensation -->
                                <div class="detail-section">
                                    <div class="detail-section-title"><i class="ri-money-dollar-circle-line"></i>Compensation</div>
                                    <div class="detail-row">
                                        <div class="detail-item">
                                            <div class="detail-label">Basic Pay</div>
                                            <div class="detail-value emp-currency-val">&#8369; <?= number_format($basic_pay, 2) ?></div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Daily Rate</div>
                                            <div class="detail-value emp-currency-val">&#8369; <?= number_format($salary, 2) ?></div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Overtime Rate</div>
                                            <div class="detail-value emp-currency-val">&#8369; <?= number_format($ot_rate, 2) ?></div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Allowance Rate</div>
                                            <div class="detail-value emp-currency-val">&#8369; <?= number_format($allowance_rate, 2) ?></div>
                                        </div>
                                    </div>
                                    <div class="detail-row">
                                        <div class="detail-item">
                                            <div class="detail-label">SSS Provident Fund</div>
                                            <div class="detail-value emp-currency-val">&#8369; <?= number_format($sss_fund, 2) ?></div>
                                        </div>
                                        <div class="detail-item" style="flex:3;"></div>
                                    </div>
                                </div>

                                <!-- Bank / Payout -->
                                <?php
                                $__bank_name = '';
                                if (!empty($bank_id)) {
                                    $__bq = $conn->query("SELECT bank_name FROM banks WHERE id = " . (int) $bank_id);
                                    if ($__bq && ($__br = $__bq->fetch_assoc())) $__bank_name = $__br['bank_name'];
                                }
                                ?>
                                <div class="detail-section">
                                    <div class="detail-section-title"><i class="ri-bank-line"></i>Bank / Payout</div>
                                    <div class="detail-row">
                                        <div class="detail-item">
                                            <div class="detail-label">Bank</div>
                                            <div class="detail-value"><?= $__bank_name !== '' ? esc($__bank_name) : '<span class="text-muted">Not set</span>' ?></div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Account Number</div>
                                            <div class="detail-value" style="font-family:monospace;"><?= !empty($bank_account_no) ? esc($bank_account_no) : '<span class="text-muted">Not set</span>' ?></div>
                                        </div>
                                        <div class="detail-item" style="flex:2;"></div>
                                    </div>
                                </div>

                                <!-- Payroll Settings -->
                                <div class="detail-section">
                                    <div class="detail-section-title"><i class="ri-settings-3-line"></i>Payroll Settings</div>
                                    <div class="detail-row">
                                        <div class="detail-item">
                                            <div class="detail-label">Rate Type</div>
                                            <div class="detail-value">
                                                <?php
                                                $__rt = (isset($rate_type) && in_array($rate_type, ['daily', 'monthly', 'fixed'], true)) ? $rate_type : 'daily';
                                                $__rt_meta = [
                                                    'daily'   => ['bg-secondary', 'Daily (per day present)'],
                                                    'monthly' => ['bg-info', 'Monthly (salary − absences)'],
                                                    'fixed'   => ['bg-primary', 'Fixed (full salary, no attendance)'],
                                                ][$__rt];
                                                ?>
                                                <span class="badge <?= $__rt_meta[0] ?>">
                                                    <i class="ri-money-dollar-circle-line me-1"></i><?= $__rt_meta[1] ?>
                                                </span>
                                            </div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Benefit Deductions (SSS/HDMF/PHIC)</div>
                                            <div class="detail-value">
                                                <?php if ($isAutoDeduct == 1): ?>
                                                    <span class="badge bg-success"><i class="ri-checkbox-circle-line me-1"></i>Auto Deduct</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary"><i class="ri-close-circle-line me-1"></i>Manual</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <div class="detail-item">
                                            <div class="detail-label">Status</div>
                                            <div class="detail-value">
                                                <?php if ($status == 1): ?>
                                                    <span class="badge rounded-pill bg-success"><i class="ri-checkbox-circle-line me-1"></i>Active</span>
                                                <?php else: ?>
                                                    <span class="badge rounded-pill bg-danger"><i class="ri-close-circle-line me-1"></i>Inactive</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <div class="detail-item"></div>
                                    </div>
                                </div>
                            </div>

                            <!-- INSIGHTS TAB -->
                            <div class="tab-pane" id="arrow-insights" role="tabpanel">
                                <?php
                                // Per-period figures for the charts. Earnings come from
                                // payroll_earnings() (db_connect.php) — the same formula as the
                                // payslip, register and exports — never from the stored net,
                                // which is not refreshed by a recalculation.
                                $ins_rows = [];
                                $__iq = $conn->query("SELECT pi.*, p.date_from, p.date_to, p.type AS payroll_type
                                    FROM payroll_items pi
                                    INNER JOIN payroll p ON p.id = pi.payroll_id
                                    WHERE pi.employee_id = $emp_id
                                    ORDER BY p.date_from ASC, p.id ASC");
                                if ($__iq) while ($__ir = $__iq->fetch_assoc()) $ins_rows[] = $__ir;

                                // Named one-off extras (kind 1 deducts, kind 2 adds), fetched in
                                // one query for every item. Guarded for DBs without the migration.
                                $ins_extras = [];
                                if ($ins_rows && $conn->query("SHOW TABLES LIKE 'payroll_item_extras'")->num_rows) {
                                    $__ids = implode(',', array_map(fn($r) => (int) $r['id'], $ins_rows));
                                    $__xq = $conn->query("SELECT payroll_item_id pid, kind, SUM(amount) amt
                                        FROM payroll_item_extras WHERE payroll_item_id IN ($__ids)
                                        GROUP BY payroll_item_id, kind");
                                    if ($__xq) while ($__x = $__xq->fetch_assoc()) {
                                        $ins_extras[(int) $__x['pid']][(int) $__x['kind']] = (float) $__x['amt'];
                                    }
                                }

                                $__json_sum = function ($txt) {
                                    $t = 0.0;
                                    foreach (json_decode((string) $txt, true) ?: [] as $it) $t += (float) ($it['amount'] ?? 0);
                                    return $t;
                                };

                                $ins = ['labels' => [], 'full' => [], 'net' => [], 'basic' => [], 'allow' => [], 'otprem' => [],
                                        'contrib' => [], 'loans' => [], 'taxother' => [], 'present' => [], 'leave' => [], 'absent' => [],
                                        'gross' => [], 'ded' => [], 'late' => [], 'under' => []];
                                $ins_ytd = ['gross' => 0.0, 'net' => 0.0, 'ded' => 0.0, 'ot_hrs' => 0.0, 'runs' => 0];
                                $ins_year = (int) date('Y');

                                foreach ($ins_rows as $__ir) {
                                    $__e     = payroll_earnings($__ir);
                                    $__xadd  = $ins_extras[(int) $__ir['id']][2] ?? 0.0;
                                    $__xless = $ins_extras[(int) $__ir['id']][1] ?? 0.0;
                                    $__gross = $__e['gross'] + $__xadd;

                                    $__contrib  = $__json_sum($__ir['contributions']);
                                    $__loans    = $__json_sum($__ir['loans']);
                                    $__taxother = $__json_sum($__ir['deductions'])
                                        + (float) $__ir['tax'] + (float) $__ir['other_deduction']
                                        + (float) $__ir['jei_advances'] + (float) $__ir['jcc_advances']
                                        + (float) ($__ir['sss_fund'] ?? 0) + $__xless;
                                    $__ded = $__contrib + $__loans + $__taxother;

                                    $__refunds = 0.0;
                                    foreach (json_decode((string) ($__ir['refunds'] ?? ''), true) ?: [] as $__rf) $__refunds += (float) ($__rf['amount'] ?? 0);
                                    // Same arithmetic as the payslip / resync_item_net().
                                    $__net = $__gross - $__ded + $__refunds + (float) ($__ir['adjustment'] ?? 0);

                                    $__f = strtotime($__ir['date_from']); $__t = strtotime($__ir['date_to']);
                                    $ins['labels'][] = date('M j', $__f) . '–' . (date('M', $__f) === date('M', $__t) ? date('j', $__t) : date('M j', $__t));
                                    $ins['full'][]   = date('M j, Y', $__f) . ' – ' . date('M j, Y', $__t);
                                    $ins['net'][]     = round($__net, 2);
                                    $ins['gross'][]   = round($__gross, 2);
                                    $ins['ded'][]     = round($__ded, 2);
                                    $ins['basic'][]   = round($__e['subtotal'], 2);
                                    $ins['allow'][]   = round($__e['allowance'], 2);
                                    $ins['otprem'][]  = round($__e['overtime'] + $__e['legal_amt'] + $__e['rest_amt'] + $__e['special_amt'] + $__e['nsd_amt']
                                                                   + ($__e['unworked_amt'] ?? 0), 2);   // regular holiday not worked
                                    $ins['contrib'][]  = round($__contrib, 2);
                                    $ins['loans'][]    = round($__loans, 2);
                                    $ins['taxother'][] = round($__taxother, 2);
                                    $ins['present'][] = (float) $__ir['present'];
                                    $ins['leave'][]   = (float) $__ir['paid_leave'];
                                    $ins['absent'][]  = (float) $__ir['absent'];
                                    $ins['late'][]    = (float) $__ir['late'];
                                    $ins['under'][]   = (float) $__ir['under_time'];

                                    if ((int) date('Y', $__f) === $ins_year) {
                                        $ins_ytd['gross'] += $__gross;
                                        $ins_ytd['net']   += $__net;
                                        $ins_ytd['ded']   += $__ded;
                                        $ins_ytd['ot_hrs'] += (float) $__ir['ot'];
                                        $ins_ytd['runs']++;
                                    }
                                }
                                // Charts read the most recent 12 periods; the table lists the same.
                                $ins_chart = $ins;
                                if (count($ins['labels']) > 12) {
                                    foreach ($ins_chart as $k => $v) $ins_chart[$k] = array_slice($v, -12);
                                }
                                ?>

                                <?php if (!$ins_rows): ?>
                                    <div class="emp-empty mt-3">
                                        <i class="ri-line-chart-line"></i>
                                        <b>No payroll history yet</b>
                                        <span>Charts appear here once this employee is included in a payroll run.</span>
                                    </div>
                                <?php else: ?>

                                <div class="emp-stat-cards mt-2">
                                    <div class="emp-stat-card">
                                        <div class="emp-stat-ic ic-brand"><i class="ri-money-dollar-circle-line"></i></div>
                                        <div>
                                            <div class="emp-stat-lbl">Gross Earned · <?= $ins_year ?></div>
                                            <div class="emp-stat-val text-brand">&#8369;<?= number_format($ins_ytd['gross'], 2) ?></div>
                                        </div>
                                    </div>
                                    <div class="emp-stat-card">
                                        <div class="emp-stat-ic"><i class="ri-wallet-3-line"></i></div>
                                        <div>
                                            <div class="emp-stat-lbl">Net Pay · <?= $ins_year ?></div>
                                            <div class="emp-stat-val">&#8369;<?= number_format($ins_ytd['net'], 2) ?></div>
                                        </div>
                                    </div>
                                    <div class="emp-stat-card">
                                        <div class="emp-stat-ic ic-danger"><i class="ri-subtract-line"></i></div>
                                        <div>
                                            <div class="emp-stat-lbl">Deductions · <?= $ins_year ?></div>
                                            <div class="emp-stat-val text-loss">&#8369;<?= number_format($ins_ytd['ded'], 2) ?></div>
                                        </div>
                                    </div>
                                    <div class="emp-stat-card">
                                        <div class="emp-stat-ic ic-warn"><i class="ri-timer-flash-line"></i></div>
                                        <div>
                                            <div class="emp-stat-lbl">OT Hours · <?= $ins_year ?></div>
                                            <div class="emp-stat-val"><?= rtrim(rtrim(number_format($ins_ytd['ot_hrs'], 2), '0'), '.') ?> <span style="font-size:11px;color:#889;font-weight:600;">across <?= $ins_ytd['runs'] ?> run<?= $ins_ytd['runs'] == 1 ? '' : 's' ?></span></div>
                                        </div>
                                    </div>
                                </div>

                                <div class="detail-section">
                                    <div class="detail-section-title"><i class="ri-line-chart-line"></i>Net Pay Trend <span style="font-weight:400;opacity:.8;text-transform:none;">— last <?= count($ins_chart['labels']) ?> payroll period<?= count($ins_chart['labels']) == 1 ? '' : 's' ?></span></div>
                                    <div class="ins-chart-body"><div id="ins-chart-net"></div></div>
                                </div>

                                <div class="ins-grid mb-3">
                                    <div class="detail-section mb-0">
                                        <div class="detail-section-title"><i class="ri-stack-line"></i>Earnings Composition</div>
                                        <div class="ins-chart-body"><div id="ins-chart-earn"></div></div>
                                    </div>
                                    <div class="detail-section mb-0">
                                        <div class="detail-section-title"><i class="ri-scissors-cut-line"></i>Deductions Breakdown</div>
                                        <div class="ins-chart-body"><div id="ins-chart-ded"></div></div>
                                    </div>
                                </div>

                                <div class="ins-grid mb-3">
                                    <div class="detail-section mb-0">
                                        <div class="detail-section-title"><i class="ri-calendar-check-line"></i>Attendance per Period <span style="font-weight:400;opacity:.8;text-transform:none;">(days)</span></div>
                                        <div class="ins-chart-body"><div id="ins-chart-att"></div></div>
                                    </div>
                                    <div class="detail-section mb-0">
                                        <div class="detail-section-title"><i class="ri-table-line"></i>Recent Periods</div>
                                        <div class="table-responsive" style="max-height:300px;overflow-y:auto;">
                                            <table class="table table-sm table-hover align-middle mb-0" style="font-size:12px;">
                                                <thead class="table-light" style="position:sticky;top:0;">
                                                    <tr>
                                                        <th>Period</th>
                                                        <th class="text-end">Gross</th>
                                                        <th class="text-end">Deductions</th>
                                                        <th class="text-end">Net</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php for ($__i = count($ins_chart['labels']) - 1; $__i >= 0; $__i--): ?>
                                                    <tr>
                                                        <td style="white-space:nowrap;"><?= esc($ins_chart['full'][$__i]) ?></td>
                                                        <td class="text-end"><span class="emp-currency-val">&#8369;<?= number_format($ins_chart['gross'][$__i], 2) ?></span></td>
                                                        <td class="text-end" style="color:#d63939;font-weight:600;">&#8369;<?= number_format($ins_chart['ded'][$__i], 2) ?></td>
                                                        <td class="text-end"><b>&#8369;<?= number_format($ins_chart['net'][$__i], 2) ?></b></td>
                                                    </tr>
                                                    <?php endfor; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>

                                <script src="assets/libs/apexcharts/apexcharts.min.js"></script>
                                <script>
                                (function () {
                                    const D = <?= json_encode($ins_chart) ?>;
                                    const peso = v => '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                                    const compact = v => Math.abs(v) >= 1000 ? '₱' + (v / 1000).toFixed(Math.abs(v) >= 100000 ? 0 : 1) + 'k' : '₱' + (Math.round(v * 10) / 10);
                                    const days = v => v + ' day' + (v == 1 ? '' : 's');
                                    // All-zero stacked series render a degenerate axis — show a note instead.
                                    const chartOrEmpty = (sel, seriesArrays, msg, cfg) => {
                                        const el = document.querySelector(sel);
                                        if (!el) return;
                                        if (seriesArrays.every(a => a.every(v => !v))) {
                                            el.innerHTML = '<div class="emp-empty" style="padding:44px 10px;"><i class="ri-bar-chart-2-line"></i><b>' + msg + '</b></div>';
                                            return;
                                        }
                                        new ApexCharts(el, cfg).render();
                                    };

                                    // Shared chrome: recessive grid/axes, muted labels, no toolbar.
                                    const base = {
                                        chart: { toolbar: { show: false }, fontFamily: 'inherit', animations: { speed: 400 } },
                                        grid: { borderColor: '#e9ecf3', strokeDashArray: 0, padding: { left: 8, right: 8 } },
                                        dataLabels: { enabled: false },
                                        xaxis: { categories: D.labels, labels: { style: { colors: '#889', fontSize: '10px' } }, axisBorder: { color: '#d8dce6' }, axisTicks: { show: false } },
                                        legend: { position: 'bottom', fontSize: '11px', labels: { colors: '#5a6474' }, markers: { size: 5 }, itemMargin: { horizontal: 8 } },
                                        tooltip: { shared: true, intersect: false, x: { formatter: (v, o) => D.full[o.dataPointIndex] || v } }
                                    };
                                    const stackedBar = {
                                        ...base.chart, type: 'bar', height: 250, stacked: true
                                    };
                                    // 2px white stroke = the surface gap between stacked segments.
                                    const segGap = { show: true, width: 2, colors: ['#fff'] };
                                    const barShape = { columnWidth: D.labels.length > 8 ? '70%' : '45%', borderRadius: 2, borderRadiusApplication: 'end', borderRadiusWhenStacked: 'last' };

                                    let rendered = false;
                                    function render() {
                                        if (rendered || typeof ApexCharts === 'undefined' || !D.labels.length) return;
                                        rendered = true;

                                        new ApexCharts(document.querySelector('#ins-chart-net'), {
                                            ...base,
                                            chart: { ...base.chart, type: 'area', height: 240 },
                                            series: [{ name: 'Net Pay', data: D.net }],
                                            colors: ['#673bb6'],
                                            stroke: { curve: 'straight', width: 2 },
                                            fill: { type: 'gradient', gradient: { shadeIntensity: 0, opacityFrom: 0.18, opacityTo: 0.02 } },
                                            markers: { size: 0, hover: { size: 5 } },
                                            legend: { show: false },
                                            yaxis: { labels: { formatter: compact, style: { colors: '#889', fontSize: '10px' } } },
                                            tooltip: { ...base.tooltip, y: { formatter: peso } }
                                        }).render();

                                        chartOrEmpty('#ins-chart-earn', [D.basic, D.allow, D.otprem], 'No earnings recorded', {
                                            ...base,
                                            chart: stackedBar,
                                            series: [
                                                { name: 'Basic Pay', data: D.basic },
                                                { name: 'Allowance', data: D.allow },
                                                { name: 'OT & Premiums', data: D.otprem }
                                            ],
                                            colors: ['#673bb6', '#1baf7a', '#eda100'],
                                            stroke: segGap,
                                            plotOptions: { bar: barShape },
                                            yaxis: { labels: { formatter: compact, style: { colors: '#889', fontSize: '10px' } } },
                                            tooltip: { ...base.tooltip, y: { formatter: peso } }
                                        });

                                        chartOrEmpty('#ins-chart-ded', [D.contrib, D.loans, D.taxother], 'No deductions in these periods', {
                                            ...base,
                                            chart: stackedBar,
                                            series: [
                                                { name: 'Contributions', data: D.contrib },
                                                { name: 'Loans', data: D.loans },
                                                { name: 'Tax & Other', data: D.taxother }
                                            ],
                                            colors: ['#2a78d6', '#eb6834', '#4a3aa7'],
                                            stroke: segGap,
                                            plotOptions: { bar: barShape },
                                            yaxis: { labels: { formatter: compact, style: { colors: '#889', fontSize: '10px' } } },
                                            tooltip: { ...base.tooltip, y: { formatter: peso } }
                                        });

                                        chartOrEmpty('#ins-chart-att', [D.present, D.leave, D.absent], 'No attendance days on these runs', {
                                            ...base,
                                            chart: stackedBar,
                                            series: [
                                                { name: 'Present', data: D.present },
                                                { name: 'Paid Leave', data: D.leave },
                                                { name: 'Absent', data: D.absent }
                                            ],
                                            colors: ['#0ca30c', '#2a78d6', '#d03b3b'],
                                            stroke: segGap,
                                            plotOptions: { bar: barShape },
                                            yaxis: { labels: { formatter: v => Math.round(v), style: { colors: '#889', fontSize: '10px' } } },
                                            tooltip: {
                                                ...base.tooltip,
                                                y: { formatter: (v, o) => {
                                                    // Late/undertime minutes ride on the Present row of the tooltip.
                                                    if (o && o.seriesIndex === 0) {
                                                        const i = o.dataPointIndex, extra = [];
                                                        if (D.late[i] > 0) extra.push(D.late[i] + 'm late');
                                                        if (D.under[i] > 0) extra.push(D.under[i] + 'm undertime');
                                                        return days(v) + (extra.length ? ' (' + extra.join(', ') + ')' : '');
                                                    }
                                                    return days(v);
                                                } }
                                            }
                                        });
                                    }

                                    // Panes start hidden (width 0), so charts render on first reveal.
                                    document.addEventListener('DOMContentLoaded', function () {
                                        const link = document.querySelector('a[href="#arrow-insights"]');
                                        if (link) link.addEventListener('shown.bs.tab', render);
                                        // Covers the tab already being active (URL hash / remembered tab
                                        // restored before this listener attached).
                                        if (document.querySelector('#arrow-insights.active')) render();
                                    });
                                })();
                                </script>
                                <?php endif; ?>
                            </div>

                            <!-- LOANS TAB -->
                            <div class="tab-pane" id="arrow-profile" role="tabpanel">
                                <div class="emp-stat-cards">
                                    <div class="emp-stat-card">
                                        <div class="emp-stat-ic ic-brand"><i class="ri-bank-card-line"></i></div>
                                        <div>
                                            <div class="emp-stat-lbl">Total Loaned</div>
                                            <div class="emp-stat-val">&#8369;<?= number_format($loan_agg['amt'], 2) ?></div>
                                        </div>
                                    </div>
                                    <div class="emp-stat-card">
                                        <div class="emp-stat-ic ic-danger"><i class="ri-scales-3-line"></i></div>
                                        <div>
                                            <div class="emp-stat-lbl">Outstanding Balance</div>
                                            <div class="emp-stat-val <?= $loan_agg['bal'] > 0 ? 'text-loss' : 'text-brand' ?>">&#8369;<?= number_format($loan_agg['bal'], 2) ?></div>
                                        </div>
                                    </div>
                                    <div class="emp-stat-card">
                                        <div class="emp-stat-ic ic-warn"><i class="ri-subtract-line"></i></div>
                                        <div>
                                            <div class="emp-stat-lbl">Per-Cutoff Deduction</div>
                                            <div class="emp-stat-val">&#8369;<?= number_format($loan_agg['ded'], 2) ?></div>
                                        </div>
                                    </div>
                                    <div class="emp-stat-card">
                                        <div class="emp-stat-ic ic-dark"><i class="ri-pulse-line"></i></div>
                                        <div>
                                            <div class="emp-stat-lbl">Active Loans</div>
                                            <div class="emp-stat-val"><?= (int)$loan_agg['active'] ?> <span style="font-size:11px;color:#889;font-weight:600;">of <?= (int)$loan_agg['cnt'] ?></span></div>
                                        </div>
                                    </div>
                                </div>
                                <div class="table-responsive">
                                    <table id="table-loan" class="table table-hover table-bordered align-middle">
                                        <thead class="table-dark">
                                            <tr>
                                                <th><i class="ri-list-check-2 me-1"></i>Loan Type</th>
                                                <th><i class="ri-calendar-2-line me-1"></i>Loan Date</th>
                                                <th class="text-end"><i class="ri-money-dollar-circle-line me-1"></i>Amount</th>
                                                <th class="text-end"><i class="ri-scales-3-line me-1"></i>Balance</th>
                                                <th class="text-end"><i class="ri-subtract-line me-1"></i>Deduction</th>
                                                <th class="text-center"><i class="ri-pulse-line me-1"></i>Status</th>
                                                <th class="text-center" style="width:140px;"><i class="ri-settings-3-line me-1"></i>Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php
                                            $loans = $conn->query("SELECT loans.*, contribution_loan_types.loan_type, contribution_loan_types.clt_id AS loan_type_id FROM loans
                                            INNER JOIN employee ON loans.employee_id = employee.id
                                            INNER JOIN contribution_loan_types ON contribution_loan_types.clt_id = loans.loan_type
                                            WHERE loans.employee_id = $emp_id
                                            ORDER BY loan_id ASC");
                                            while ($row = $loans->fetch_assoc()):
                                                $paid_pct = (float)$row['loan_amount'] > 0
                                                    ? max(0, min(100, round((($row['loan_amount'] - $row['loan_balance']) / $row['loan_amount']) * 100)))
                                                    : 0;
                                            ?>
                                                <tr>
                                                    <td>
                                                        <span style="font-weight:600;"><?= esc($row['loan_type']) ?></span>
                                                        <?php if (!empty($row['reference_no'])): ?>
                                                            <div style="font-size:10px;color:var(--app-primary);font-family:monospace;margin-top:1px;" title="Reference number">
                                                                <i class="ri-hashtag me-1"></i><?= esc($row['reference_no']) ?>
                                                            </div>
                                                        <?php endif; ?>
                                                        <?php if (!empty($row['attachment'])): ?>
                                                            <a href="uploads/<?= rawurlencode($row['attachment']) ?>" class="att-view"
                                                               data-att-name="<?= htmlspecialchars($row['attachment']) ?>"
                                                               title="View attached document" style="margin-left:4px;color:var(--app-primary);text-decoration:none;font-size:13px;">
                                                                <i class="ri-attachment-2"></i>
                                                            </a>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <span style="font-size:12px;color:#555;"><i class="ri-calendar-2-line me-1 text-muted"></i><?= esc($row['loan_date']) ?></span>
                                                        <?php if (!empty($row['effective_date']) && $row['effective_date'] !== $row['loan_date']): ?>
                                                            <div style="font-size:10px;color:var(--app-text-2, #888);margin-top:2px;" title="Deductions start on this date">
                                                                <i class="ri-calendar-check-line me-1"></i>deducts from <?= esc($row['effective_date']) ?>
                                                            </div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-end"><span class="emp-currency-val">&#8369; <?= number_format($row['loan_amount'], 2) ?></span></td>
                                                    <td class="text-end">
                                                        <span class="emp-currency-val">&#8369; <?= number_format($row['loan_balance'], 2) ?></span>
                                                        <div class="loan-progress" title="<?= $paid_pct ?>% repaid"><div class="loan-progress-bar" style="width:<?= $paid_pct ?>%;"></div></div>
                                                        <span class="loan-progress-pct"><?= $paid_pct ?>% repaid</span>
                                                    </td>
                                                    <td class="text-end"><span class="emp-currency-val">&#8369; <?= number_format($row['damount'], 2) ?></span></td>
                                                    <td class="text-center">
                                                        <?php if ($row['loan_status'] == 1): ?>
                                                            <span class="badge rounded-pill bg-success"><i class="ri-checkbox-circle-line me-1"></i>Paid</span>
                                                        <?php else: ?>
                                                            <span class="badge rounded-pill bg-danger"><i class="ri-time-line me-1"></i>Unpaid</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-center">
                                                        <div style="display:flex;gap:4px;justify-content:center;">
                                                            <?php if (!$emp_readonly): ?>
                                                            <button class="btn btn-sm btn-outline-primary" type="button"
                                                                loan_id="<?= $row['loan_id'] ?>" employee_id="<?= $row['employee_id'] ?>"
                                                                loan_balance="<?= $row['loan_balance'] ?>" damount="<?= $row['damount'] ?>"
                                                                loan_amount="<?= $row['loan_amount'] ?>" loan_date="<?= $row['loan_date'] ?>"
                                                                effective_date="<?= esc($row['effective_date'] ?? '') ?>"
                                                                reference_no="<?= esc($row['reference_no'] ?? '') ?>"
                                                                loan_type="<?= $row['loan_type_id'] ?>" loan_status="<?= $row['loan_status'] ?>"
                                                                onclick="editLoan(this)"
                                                                data-bs-toggle="tooltip" data-bs-placement="top" title="Edit Loan">
                                                                <i class="ri-edit-line"></i>
                                                            </button>
                                                            <?php endif; ?>
                                                            <button class="btn btn-sm btn-outline-secondary" type="button"
                                                                onclick="loanHistory(<?= $row['loan_id'] ?>)"
                                                                data-bs-toggle="tooltip" data-bs-placement="top" title="View History">
                                                                <i class="ri-history-line"></i>
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endwhile; ?>
                                            <?php if (!$loans->num_rows): ?>
                                                <tr><td colspan="7">
                                                    <div class="emp-empty">
                                                        <i class="ri-bank-card-line"></i>
                                                        <b>No loans recorded</b>
                                                        <span>Use the &ldquo;Add Loan&rdquo; button above to record one.</span>
                                                    </div>
                                                </td></tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <!-- CONTRIBUTIONS TAB -->
                            <div class="tab-pane" id="arrow-contact" role="tabpanel">
                                <div class="table-responsive mt-2">
                                    <table id="table-contributions" class="table table-hover table-bordered align-middle">
                                        <thead class="table-dark">
                                            <tr>
                                                <th><i class="ri-hand-coin-line me-1"></i>Contribution</th>
                                                <th class="text-end" style="width:200px;"><i class="ri-money-dollar-circle-line me-1"></i>Amount</th>
                                                <th class="text-center" style="width:100px;"><i class="ri-settings-3-line me-1"></i>Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php
                                            // Driven by the contributions master so a newly added type
                                            // (e.g. MP2) shows here at 0 and can be set — new employees
                                            // only get SSS/PHIC/HDMF rows on creation.
                                            $contributions = $conn->query("SELECT c.id AS contribution_id, c.contribution, COALESCE(ea.id, 0) AS id, COALESCE(ea.amount, 0) AS amount
                                                FROM contributions c
                                                LEFT JOIN employee_contributions ea ON ea.contribution_id = c.id AND ea.employee_id = " . (int) $emp_id . "
                                                ORDER BY c.id ASC");
                                            while ($row = $contributions->fetch_assoc()):
                                            ?>
                                                <tr>
                                                    <td><span style="font-weight:600;"><?= esc($row['contribution']) ?></span></td>
                                                    <td class="text-end"><span class="emp-currency-val">&#8369; <?= number_format($row['amount'], 2) ?></span></td>
                                                    <td class="text-center">
                                                        <?php if (!$emp_readonly): ?>
                                                        <button type="button"
                                                            data-id="<?= $row['id'] ?>" data-cid="<?= $row['contribution_id'] ?>" data-emp="<?= (int) $emp_id ?>" data-name="<?= esc($row['contribution']) ?>" data-amount="<?= $row['amount'] ?>"
                                                            class="btn btn-sm btn-outline-primary"
                                                            onclick="editContriAmount(this)"
                                                            data-bs-toggle="tooltip" data-bs-placement="top" title="Edit Amount">
                                                            <i class="ri-edit-line"></i>
                                                        </button>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endwhile; ?>
                                            <?php if (!$contributions->num_rows): ?>
                                                <tr><td colspan="3">
                                                    <div class="emp-empty">
                                                        <i class="ri-hand-coin-line"></i>
                                                        <b>No contributions set</b>
                                                        <span>Government contributions will appear here once configured.</span>
                                                    </div>
                                                </td></tr>
                                            <?php endif; ?>
                                        </tbody>
                                        <?php if ($contributions->num_rows): ?>
                                        <tfoot>
                                            <tr class="table-light">
                                                <td class="text-end fw-bold" style="font-size:12px;text-transform:uppercase;letter-spacing:.3px;">Total per cutoff</td>
                                                <td class="text-end"><span class="emp-currency-val" style="font-size:14px;">&#8369; <?= number_format($contri_agg['amt'], 2) ?></span></td>
                                                <td></td>
                                            </tr>
                                        </tfoot>
                                        <?php endif; ?>
                                    </table>
                                </div>
                            </div>

                            <!-- CONTRIBUTION NUMBERS TAB -->
                            <div class="tab-pane" id="arrow-cn" role="tabpanel">
                                <div class="cn-grid mt-2">
                                    <div class="cn-item">
                                        <label><i class="ri-passport-line me-1"></i>SSS No.</label>
                                        <input type="text" class="form-control sss_no" data-id="sss_no" value="<?= esc($sss_no) ?>" name="sss_no" placeholder="Enter SSS No." />
                                    </div>
                                    <div class="cn-item">
                                        <label><i class="ri-passport-line me-1"></i>HDMF No.</label>
                                        <input type="text" class="form-control sss_no" data-id="hdmf_no" value="<?= esc($hdmf_no) ?>" name="hdmf_no" placeholder="Enter HDMF No." />
                                    </div>
                                    <div class="cn-item">
                                        <label><i class="ri-passport-line me-1"></i>PhilHealth No.</label>
                                        <input type="text" class="form-control sss_no" id="ph_no" data-id="ph_no" value="<?= esc($ph_no) ?>" placeholder="Enter PhilHealth No." />
                                    </div>
                                    <div class="cn-item">
                                        <label><i class="ri-passport-line me-1"></i>TIN No.</label>
                                        <input type="text" class="form-control sss_no" data-id="tin_no" value="<?= esc($tin_no) ?>" placeholder="Enter TIN No." />
                                    </div>
                                </div>
                            </div>

                            <!-- DEDUCTIONS TAB -->
                            <div class="tab-pane" id="arrow-deductions" role="tabpanel">
                                <div class="emp-stat-cards">
                                    <div class="emp-stat-card">
                                        <div class="emp-stat-ic ic-warn"><i class="ri-subtract-line"></i></div>
                                        <div>
                                            <div class="emp-stat-lbl">Per-Cutoff Total</div>
                                            <div class="emp-stat-val">&#8369;<?= number_format($deduct_agg['amt'], 2) ?></div>
                                        </div>
                                    </div>
                                    <div class="emp-stat-card">
                                        <div class="emp-stat-ic ic-danger"><i class="ri-wallet-3-line"></i></div>
                                        <div>
                                            <div class="emp-stat-lbl">Remaining Balance</div>
                                            <div class="emp-stat-val <?= $deduct_agg['bal'] > 0 ? 'text-loss' : 'text-brand' ?>">&#8369;<?= number_format($deduct_agg['bal'], 2) ?></div>
                                        </div>
                                    </div>
                                    <div class="emp-stat-card">
                                        <div class="emp-stat-ic ic-brand"><i class="ri-refresh-line"></i></div>
                                        <div>
                                            <div class="emp-stat-lbl">Recurring</div>
                                            <div class="emp-stat-val"><?= (int)$deduct_agg['recurring'] ?></div>
                                        </div>
                                    </div>
                                    <div class="emp-stat-card">
                                        <div class="emp-stat-ic ic-dark"><i class="ri-pulse-line"></i></div>
                                        <div>
                                            <div class="emp-stat-lbl">Amortizing Active</div>
                                            <div class="emp-stat-val"><?= (int)$deduct_agg['active'] ?></div>
                                        </div>
                                    </div>
                                </div>
                                <?php
                                // ── Deductions, grouped: amortizing rows can share ONE per-payroll
                                //    amount and are paid one at a time, oldest first
                                //    (includes/deduction_groups.php). Works before the
                                //    groups migration too — everything is then ungrouped.
                                require_once __DIR__ . '/includes/deduction_groups.php';
                                $ded_has_groups = (bool) $conn->query("SHOW COLUMNS FROM employee_deductions LIKE 'group_id'")->num_rows;
                                $ded_rows = [];
                                $dq = $conn->query("SELECT ea.*, d.deduction AS dname FROM employee_deductions ea
                                                    INNER JOIN deductions d ON d.id = ea.deduction_id
                                                    WHERE ea.employee_id = $emp_id
                                                    ORDER BY ea.type ASC, DATE(ea.effective_date) ASC, ea.id ASC");
                                while ($r = $dq->fetch_assoc()) {
                                    $r['dname'] = trim(preg_replace('/\s+/', ' ', $r['dname']));
                                    $r['amortizing'] = (float) $r['total_amount'] > 0;
                                    $r['active'] = $r['amortizing'] && (int) $r['status'] === 0 && (float) $r['balance'] > 0;
                                    $ded_rows[(int) $r['id']] = $r;
                                }
                                // Payment history for every row, in one query.
                                $ded_hist = [];
                                if ($ded_rows) {
                                    $hq = $conn->query("SELECT dh.ded_id, dh.amount, dh.current_bal, dh.new_bal, p.ref_no, p.date_from, p.date_to
                                                        FROM deduction_history dh LEFT JOIN payroll p ON p.id = dh.payroll_id
                                                        WHERE dh.employee_id = $emp_id AND dh.ded_id IN (" . implode(',', array_keys($ded_rows)) . ")
                                                        ORDER BY p.date_to DESC, dh.ded_his_id DESC");
                                    while ($hq && ($h = $hq->fetch_assoc())) $ded_hist[(int) $h['ded_id']][] = $h;
                                }
                                // Groups, numbered per employee in creation order.
                                $ded_groups = [];
                                if ($ded_has_groups) {
                                    $gq = $conn->query("SELECT id, per_payroll FROM deduction_groups WHERE employee_id = $emp_id ORDER BY id");
                                    $gn = 0;
                                    while ($gq && ($g = $gq->fetch_assoc())) {
                                        $g['no'] = ++$gn; $g['rows'] = []; $g['remaining'] = 0.0;
                                        $ded_groups[(int) $g['id']] = $g;
                                    }
                                }
                                $ungrouped = [];
                                foreach ($ded_rows as $id => $r) {
                                    $gid = (int) ($r['group_id'] ?? 0);
                                    if ($gid && isset($ded_groups[$gid]) && $r['amortizing']) {
                                        $ded_groups[$gid]['rows'][] = $r;
                                        if ($r['active']) $ded_groups[$gid]['remaining'] += (float) $r['balance'];
                                    } else {
                                        $ungrouped[] = $r;
                                    }
                                }
                                // Queue label per grouped row — the same allocation payroll will
                                // make. Rows whose first deduction date is still ahead wait.
                                $ded_queue = [];
                                $today = date('Y-m-d');
                                foreach ($ded_groups as $gid => &$g) {
                                    usort($g['rows'], 'deduction_group_order');
                                    $due = array_filter($g['rows'], function ($r) use ($today) {
                                        return $r['active'] && (empty($r['effective_date']) || $r['effective_date'] <= $today);
                                    });
                                    $paying = [];
                                    foreach (allocate_group(array_values($due), $g['per_payroll']) as $a) $paying[(int) $a['id']] = $a['alloc'];
                                    $pos = count($paying);
                                    foreach ($g['rows'] as $r) {
                                        $rid = (int) $r['id'];
                                        if (!$r['active'])                 $ded_queue[$rid] = ['done'];
                                        elseif (isset($paying[$rid]))      $ded_queue[$rid] = ['now', $paying[$rid]];
                                        elseif (!empty($r['effective_date']) && $r['effective_date'] > $today)
                                                                           $ded_queue[$rid] = ['later', $r['effective_date']];
                                        else                               $ded_queue[$rid] = ['wait', ++$pos];
                                    }
                                    $g['payrolls'] = $g['per_payroll'] > 0 ? (int) ceil($g['remaining'] / $g['per_payroll']) : 0;
                                }
                                unset($g);
                                $ded_can_group = $ded_has_groups && !$emp_readonly;
                                $ded_cols = $ded_can_group ? 8 : 7;
                                $ded_group_opts = [];
                                foreach ($ded_groups as $gid => $g) {
                                    if ($g['rows']) $ded_group_opts[] = ['id' => $gid, 'no' => $g['no'], 'per_payroll' => (float) $g['per_payroll']];
                                }

                                $ded_row_html = function ($row, $in_group) use ($emp_readonly, $ded_can_group, $ded_hist, $ded_queue, $ded_cols) {
                                    $rid = (int) $row['id'];
                                    $h = $ded_hist[$rid] ?? [];
                                    ob_start(); ?>
                                                <tr class="ded-row<?= $in_group ? ' ded-in-group' : '' ?>">
                                                    <?php if ($ded_can_group): ?>
                                                    <td class="text-center" style="width:34px;">
                                                        <?php if ($row['active']): ?>
                                                        <input type="checkbox" class="form-check-input ded-pick" value="<?= $rid ?>"
                                                               data-bal="<?= (float) $row['balance'] ?>" data-name="<?= esc($row['dname']) ?>" title="Select to group">
                                                        <?php endif; ?>
                                                    </td>
                                                    <?php endif; ?>
                                                    <td>
                                                        <?php if ($h): ?>
                                                        <button type="button" class="btn btn-sm btn-link p-0 me-1 ded-hist-toggle" data-id="<?= $rid ?>" title="Deduction history"><i class="ri-arrow-right-s-line"></i></button>
                                                        <?php endif; ?>
                                                        <span style="font-weight:600;"><?= esc($row['dname']) ?></span>
                                                        <?php if (!empty($row['reference_no'])): ?>
                                                            <div style="font-size:10px;color:var(--app-primary);font-family:monospace;margin-top:1px;" title="Reference number">
                                                                <i class="ri-hashtag me-1"></i><?= esc($row['reference_no']) ?>
                                                            </div>
                                                        <?php endif; ?>
                                                        <?php if (!empty($row['description'])): ?>
                                                            <div class="ded-desc" title="Description"><i class="ri-file-text-line me-1"></i><?= esc($row['description']) ?></div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-nowrap"><?= !empty($row['effective_date']) && $row['effective_date'] !== '0000-00-00' ? date('M d, Y', strtotime($row['effective_date'])) : '<span class="text-muted">—</span>' ?></td>
                                                    <td class="text-end">
                                                        <?php if ($in_group): ?><span class="text-muted" title="The group's per-payroll amount applies instead">—</span>
                                                        <?php else: ?><span class="emp-currency-val">&#8369; <?= number_format($row['amount'], 2) ?></span><?php endif; ?>
                                                    </td>
                                                    <td class="text-end"><?= $row['amortizing'] ? '<span class="emp-currency-val">&#8369; ' . number_format($row['total_amount'], 2) . '</span>' : '<span class="text-muted">—</span>' ?></td>
                                                    <td class="text-end"><?= $row['amortizing'] ? '<span class="emp-currency-val">&#8369; ' . number_format($row['balance'], 2) . '</span>' : '<span class="text-muted">—</span>' ?></td>
                                                    <td class="text-center">
                                                        <?php
                                                        // One badge that says both WHAT the row is and WHERE it stands:
                                                        //   Every payroll   recurring, no total — never ends (Stop to end)
                                                        //   Paying          has a total, still being collected
                                                        //   Once            single deduction not yet taken
                                                        //   Paid / Stopped  finished, or ended by hand
                                                        $is_once = (int) $row['type'] === 2;
                                                        $future  = !empty($row['effective_date']) && $row['effective_date'] > date('Y-m-d');
                                                        $left_n  = ($row['amortizing'] && (float) $row['amount'] > 0) ? (int) ceil((float) $row['balance'] / (float) $row['amount']) : 0;
                                                        ?>
                                                        <?php if (!$row['amortizing']): ?>
                                                            <?php if ((int) $row['status'] === 1): ?>
                                                            <span class="badge ded-st ded-st-off" title="Stopped by hand — no longer deducted">Stopped</span>
                                                            <?php else: ?>
                                                            <span class="badge ded-st ded-st-rec" title="Deducted every payroll with no end — use Stop to end it"><i class="ri-repeat-line me-1"></i>Every payroll</span>
                                                            <div class="ded-st-sub"><?= $future ? 'starts ' . date('M d, Y', strtotime($row['effective_date'])) : 'no end date' ?></div>
                                                            <?php endif; ?>
                                                        <?php elseif (!$row['active']): ?>
                                                            <span class="badge ded-st ded-st-paid" title="Fully collected (or marked paid)"><i class="ri-check-line me-1"></i>Paid</span>
                                                            <?php if ($is_once): ?><div class="ded-st-sub">once only</div><?php endif; ?>
                                                        <?php elseif ($in_group && isset($ded_queue[$rid])): $q = $ded_queue[$rid]; ?>
                                                            <?php if ($q[0] === 'now'): ?><span class="badge ded-q-now">Paying now · &#8369;<?= number_format($q[1], 2) ?></span>
                                                            <?php elseif ($q[0] === 'later'): ?><span class="badge ded-q-wait">Starts <?= date('M d, Y', strtotime($q[1])) ?></span>
                                                            <?php else: ?><span class="badge ded-q-wait"><?= $q[1] == 2 ? 'Next' : '#' . (int) $q[1] . ' in line' ?></span><?php endif; ?>
                                                            <div class="ded-st-sub">in group</div>
                                                        <?php elseif ($is_once): ?>
                                                            <span class="badge ded-st ded-st-once" title="Taken in full in one payroll, then marked Paid"><i class="ri-checkbox-blank-circle-line me-1"></i>Once</span>
                                                            <div class="ded-st-sub"><?= $future ? 'on ' . date('M d, Y', strtotime($row['effective_date'])) : 'next payroll' ?></div>
                                                        <?php else: ?>
                                                            <span class="badge ded-st ded-st-pay" title="Has a total — deducted each payroll until paid, like a loan"><i class="ri-loader-2-line me-1"></i>Paying</span>
                                                            <div class="ded-st-sub"><?= $future ? 'starts ' . date('M d, Y', strtotime($row['effective_date'])) : '≈' . $left_n . ' payroll' . ($left_n == 1 ? '' : 's') . ' left' ?></div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-center">
                                                        <?php if (!$emp_readonly): ?>
                                                        <?php /* Correcting a figure must not mean delete-and-re-add: the row
                                                                 is what deduction_history points at, i.e. the record of what
                                                                 has already been withheld. */ ?>
                                                        <button type="button"
                                                            class="btn btn-sm btn-outline-primary edit_deduction"
                                                            data-row="<?= htmlspecialchars(json_encode([
                                                                'id'             => (int) $row['id'],
                                                                'deduction_id'   => (int) $row['deduction_id'],
                                                                'dname'          => $row['dname'],
                                                                'amount'         => (float) $row['amount'],
                                                                'total_amount'   => (float) $row['total_amount'],
                                                                'balance'        => (float) $row['balance'],
                                                                'effective_date' => $row['effective_date'],
                                                                'reference_no'   => $row['reference_no'],
                                                                'description'    => $row['description'] ?? '',
                                                                'type'           => (int) $row['type'],
                                                            ]), ENT_QUOTES) ?>"
                                                            data-bs-toggle="tooltip" data-bs-placement="top" title="Edit Deduction">
                                                            <i class="ri-pencil-line"></i>
                                                        </button>
                                                        <?php
                                                        // Settle by hand, like a loan: balance rows are marked Paid,
                                                        // open-ended recurring rows are Stopped; both can be reactivated.
                                                        $is_off = (int) $row['status'] === 1 || ($row['amortizing'] && (float) $row['balance'] <= 0);
                                                        if ($is_off): ?>
                                                        <button type="button" class="btn btn-sm btn-outline-success ded-set-status" data-id="<?= $rid ?>" data-status="0"
                                                            data-name="<?= esc($row['dname']) ?>" data-bs-toggle="tooltip" title="<?= $row['amortizing'] ? 'Reactivate' : 'Resume' ?>">
                                                            <i class="ri-play-circle-line"></i>
                                                        </button>
                                                        <?php else: ?>
                                                        <button type="button" class="btn btn-sm btn-outline-secondary ded-set-status" data-id="<?= $rid ?>" data-status="1"
                                                            data-name="<?= esc($row['dname']) ?>" data-kind="<?= $row['amortizing'] ? 'paid' : 'stop' ?>"
                                                            data-bal="<?= (float) $row['balance'] ?>" data-bs-toggle="tooltip" title="<?= $row['amortizing'] ? 'Mark as paid' : 'Stop' ?>">
                                                            <i class="<?= $row['amortizing'] ? 'ri-checkbox-circle-line' : 'ri-stop-circle-line' ?>"></i>
                                                        </button>
                                                        <?php endif; ?>
                                                        <button type="button" data-id="<?= $row['id'] ?>"
                                                            class="btn btn-sm btn-outline-danger remove_deduction"
                                                            data-bs-toggle="tooltip" data-bs-placement="top" title="Delete Deduction">
                                                            <i class="ri-delete-bin-line"></i>
                                                        </button>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                                <?php if ($h): ?>
                                                <tr class="ded-hist" id="ded-hist-<?= $rid ?>" style="display:none;">
                                                    <td colspan="<?= $ded_cols ?>">
                                                        <table class="table table-sm table-bordered mb-0">
                                                            <thead><tr><th>Payroll</th><th>Period</th><th class="text-end">Deducted</th><th class="text-end">Balance Before</th><th class="text-end">Balance After</th></tr></thead>
                                                            <tbody>
                                                                <?php foreach ($h as $x): ?>
                                                                <tr>
                                                                    <td><?= esc($x['ref_no'] ?? '—') ?></td>
                                                                    <td><?= $x['date_from'] ? date('M d', strtotime($x['date_from'])) . ' – ' . date('M d, Y', strtotime($x['date_to'])) : '—' ?></td>
                                                                    <td class="text-end">&#8369; <?= number_format($x['amount'], 2) ?></td>
                                                                    <td class="text-end">&#8369; <?= number_format($x['current_bal'], 2) ?></td>
                                                                    <td class="text-end">&#8369; <?= number_format($x['new_bal'], 2) ?></td>
                                                                </tr>
                                                                <?php endforeach; ?>
                                                            </tbody>
                                                        </table>
                                                    </td>
                                                </tr>
                                                <?php endif; ?>
                                    <?php return ob_get_clean();
                                };
                                ?>
                                <?php if ($ded_can_group): ?>
                                <div id="ded-selbar" class="ded-selbar" style="display:none;">
                                    <i class="ri-checkbox-multiple-line"></i>
                                    <span><b id="ded-sel-count">0</b> selected · Total balance <b>&#8369;<span id="ded-sel-total">0.00</span></b></span>
                                    <button type="button" class="btn btn-sm text-white ms-auto" id="ded-group-btn" style="background:var(--app-primary);border-color:var(--app-primary);">
                                        <i class="ri-stack-line me-1"></i>Group &amp; set per-payroll amount
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="ded-sel-clear">Clear</button>
                                </div>
                                <div class="ded-hint"><i class="ri-information-line me-1"></i>Tick several balance deductions to group them under one amount per payroll — they are then paid one at a time, oldest first.</div>
                                <?php endif; ?>
                                <div class="table-responsive">
                                    <table id="table-deductions" class="table table-hover table-bordered align-middle"
                                           data-emp="<?= (int) $emp_id ?>" data-groups="<?= esc(json_encode($ded_group_opts)) ?>">
                                        <thead class="table-dark">
                                            <tr>
                                                <?php if ($ded_can_group): ?>
                                                <th class="text-center"><input type="checkbox" class="form-check-input" id="ded-pick-all" title="Select all active balances"></th>
                                                <?php endif; ?>
                                                <th><i class="ri-subtract-line me-1"></i>Deduction Name</th>
                                                <th><i class="ri-calendar-line me-1"></i>Start Date</th>
                                                <th class="text-end"><i class="ri-money-dollar-circle-line me-1"></i>Per Payroll</th>
                                                <th class="text-end"><i class="ri-bank-card-line me-1"></i>Total</th>
                                                <th class="text-end"><i class="ri-wallet-3-line me-1"></i>Balance</th>
                                                <th class="text-center"><i class="ri-pulse-line me-1"></i>Status</th>
                                                <th class="text-center" style="width:140px;"><i class="ri-settings-3-line me-1"></i>Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($ded_groups as $gid => $g): if (!$g['rows']) continue; ?>
                                                <tr class="ded-group-hd">
                                                    <td colspan="<?= $ded_cols ?>">
                                                        <div class="d-flex align-items-center flex-wrap gap-2">
                                                            <span class="ded-group-tag"><i class="ri-stack-line me-1"></i>Group <?= $g['no'] ?></span>
                                                            <span><b>&#8369;<?= number_format($g['per_payroll'], 2) ?></b> per payroll</span>
                                                            <span class="text-muted">·</span>
                                                            <?php if ($g['remaining'] > 0): ?>
                                                            <span>Remaining <b>&#8369;<?= number_format($g['remaining'], 2) ?></b></span>
                                                            <span class="text-muted">· ≈<?= $g['payrolls'] ?> payroll<?= $g['payrolls'] == 1 ? '' : 's' ?> · paid one at a time, oldest first</span>
                                                            <?php else: ?>
                                                            <span class="badge bg-success">Done — all paid</span>
                                                            <?php endif; ?>
                                                            <?php if (!$emp_readonly): ?>
                                                            <span class="ms-auto d-flex gap-1">
                                                                <button type="button" class="btn btn-sm btn-outline-primary ded-group-edit" data-id="<?= $gid ?>" data-no="<?= $g['no'] ?>" data-amt="<?= (float) $g['per_payroll'] ?>" data-rem="<?= round($g['remaining'], 2) ?>"><i class="ri-pencil-line me-1"></i>Edit amount</button>
                                                                <button type="button" class="btn btn-sm btn-outline-danger ded-group-ungroup" data-id="<?= $gid ?>" data-no="<?= $g['no'] ?>"><i class="ri-link-unlink me-1"></i>Ungroup</button>
                                                            </span>
                                                            <?php endif; ?>
                                                        </div>
                                                    </td>
                                                </tr>
                                                <?php foreach ($g['rows'] as $row) echo $ded_row_html($row, true); ?>
                                            <?php endforeach; ?>
                                            <?php foreach ($ungrouped as $row) echo $ded_row_html($row, false); ?>
                                            <?php if (!$ded_rows): ?>
                                                <tr><td colspan="<?= $ded_cols ?>">
                                                    <div class="emp-empty">
                                                        <i class="ri-subtract-line"></i>
                                                        <b>No deductions recorded</b>
                                                        <span>Use the &ldquo;Add Deduction&rdquo; button above to add one.</span>
                                                    </div>
                                                </td></tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>

                                <?php
                                // ── Withheld per payroll: what each LOCKED payroll actually took,
                                //    per deduction / loan type (recurring ones included) ──
                                require_once __DIR__ . '/includes/deductions_withheld.php';
                                $wh_pays = [];
                                $wq = $conn->query("SELECT p.id, p.ref_no, p.date_from, p.date_to, p.status FROM payroll p
                                                    INNER JOIN payroll_items pi ON pi.payroll_id = p.id AND pi.employee_id = $emp_id
                                                    WHERE p.status = 2 ORDER BY p.date_to DESC, p.id DESC");
                                while ($wq && ($p = $wq->fetch_assoc())) $wh_pays[(int) $p['id']] = $p;
                                $wh = dw_collect($conn, $wh_pays, ['employee_id' => $emp_id]);
                                $wh_cols = $wh['cols'];
                                $wh_emp  = $wh['emps'][$emp_id] ?? null;
                                $wh_kind = ['ded' => 'Deduction', 'loan' => 'Loan', 'extra' => 'One-off'];
                                ?>
                                <div class="d-flex align-items-center mt-4 mb-2">
                                    <h6 class="mb-0 flex-grow-1" style="color:var(--app-primary-dark);font-weight:800;"><i class="ri-scissors-cut-line me-1"></i>Withheld per Payroll</h6>
                                    <?php if ($wh_emp && function_exists('page_allowed') && page_allowed('deductions-report')): ?>
                                    <a class="btn btn-sm btn-outline-secondary" href="index.php?<?= esc(http_build_query(['page' => 'deductions-report', 'q' => $employee_no ?? '', 'from' => min(array_column($wh_pays, 'date_to')), 'to' => date('Y-m-d')])) ?>">
                                        <i class="ri-external-link-line me-1"></i>Deductions Report
                                    </a>
                                    <?php endif; ?>
                                </div>
                                <div class="ded-hint mt-0">Every deduction and loan taken from this employee by a <b>locked</b> payroll — recurring ones (COOP, Pharmacy…) included.</div>
                                <?php if (!$wh_emp): ?>
                                    <div class="emp-empty"><i class="ri-scissors-cut-line"></i><b>Nothing withheld yet</b><span>Amounts appear here once a payroll that includes this employee is locked.</span></div>
                                <?php else: ?>
                                <div class="table-responsive">
                                    <table id="table-withheld" class="table table-sm table-bordered align-middle">
                                        <thead class="table-dark">
                                            <tr>
                                                <th>Payroll</th>
                                                <th>Period</th>
                                                <?php foreach ($wh_cols as $c): ?>
                                                <th class="text-end" style="white-space:normal;min-width:90px;"><?= esc($c['label']) ?><div style="font-size:9.5px;font-weight:600;opacity:.75;text-transform:none;"><?= $wh_kind[$c['kind']] ?></div></th>
                                                <?php endforeach; ?>
                                                <th class="text-end">Total</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($wh_pays as $pid => $p): if (empty($wh_emp['pay'][$pid])) continue; $amts = $wh_emp['pay'][$pid]; ?>
                                            <tr>
                                                <td style="font-family:monospace;"><?= esc($p['ref_no']) ?></td>
                                                <td class="text-nowrap"><?= date('M d', strtotime($p['date_from'])) ?> – <?= date('M d, Y', strtotime($p['date_to'])) ?></td>
                                                <?php foreach ($wh_cols as $k => $c): $v = $amts[$k] ?? 0; $wn = $wh_emp['notes'][$pid][$k] ?? []; ?>
                                                <td class="text-end"><?= $v ? '&#8369; ' . number_format($v, 2) : '<span class="text-muted">—</span>' ?>
                                                    <?php foreach ($wn as $n): ?><div class="ded-desc ms-auto" style="font-style:italic;">↳ <?= esc($n['desc']) ?><?= count($wn) > 1 ? ' — &#8369;' . number_format($n['amount'], 2) : '' ?></div><?php endforeach; ?>
                                                </td>
                                                <?php endforeach; ?>
                                                <td class="text-end fw-bold">&#8369; <?= number_format(array_sum($amts), 2) ?></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                        <tfoot>
                                            <tr style="font-weight:800;background:#f6f3fb;">
                                                <td colspan="2" class="text-end">TOTAL</td>
                                                <?php foreach ($wh_cols as $k => $c): ?><td class="text-end">&#8369; <?= number_format($wh_emp['tot'][$k] ?? 0, 2) ?></td><?php endforeach; ?>
                                                <td class="text-end">&#8369; <?= number_format($wh_emp['sum'], 2) ?></td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                                <?php endif; ?>
                            </div>

                            <!-- ALLOWANCES TAB -->
                            <?php
                            // Recurring allowances: defined once per employee and applied by
                            // every Calculate inside their effectivity window
                            // (employee_allowance_amount_for_run, db_connect.php). This screen
                            // replaces view_employee.php, whose buttons called uni_modal() —
                            // a helper that no longer exists anywhere in the app, so nothing
                            // on it worked and no allowance could ever be assigned.
                            // $allow_types / $allow_master / $allow_has_to are built in the
                            // top block, where the action bar's button already needs them.
                            $allow_rows = [];
                            $aq = $conn->query("SELECT ea.*, a.allowance AS aname FROM employee_allowances ea
                                                LEFT JOIN allowances a ON a.id = ea.allowance_id
                                                WHERE ea.employee_id = $emp_id
                                                ORDER BY ea.type ASC, DATE(ea.effective_date) ASC, ea.id ASC");
                            while ($aq && ($r = $aq->fetch_assoc())) $allow_rows[] = $r;
                            // A zero date is not a date. strtotime() does NOT reject 0000-00-00 —
                            // it returns a negative timestamp that date() prints as "Nov 30,-0001".
                            $allow_dt = function ($d) {
                                $d = trim((string) $d);
                                if ($d === '' || strpos($d, '0000-00-00') === 0) return null;
                                $t = strtotime($d);
                                return $t ? date('M d, Y', $t) : null;
                            };
                            $today_ymd = date('Y-m-d');
                            ?>
                            <div class="tab-pane" id="arrow-allowances" role="tabpanel">
                                <div class="text-muted mt-2 mb-2" style="font-size:12px;">
                                    Applied automatically by every Calculate inside the effectivity window.
                                    The allowance type must also be ticked in that run&rsquo;s <b>Payroll Settings</b>.
                                    <?php if (!$emp_readonly): ?>Use <b>Add Allowance</b> above to add one.<?php endif; ?>
                                </div>
                                <?php if (!$allow_master): ?>
                                <div class="alert alert-warning py-2" style="font-size:12px;">
                                    <i class="ri-error-warning-line me-1"></i>No allowance types exist yet.
                                    Create one under <b>Payroll &rarr; Benefits &amp; Compensation &rarr; Allowances</b> first.
                                </div>
                                <?php endif; ?>
                                <div class="table-responsive">
                                    <table class="table table-hover table-bordered align-middle">
                                        <thead class="table-dark">
                                            <tr>
                                                <th><i class="ri-gift-2-line me-1"></i>Allowance</th>
                                                <th style="width:130px;"><i class="ri-repeat-line me-1"></i>Type</th>
                                                <th class="text-end" style="width:130px;"><i class="ri-money-dollar-circle-line me-1"></i>Amount</th>
                                                <th style="width:210px;"><i class="ri-calendar-line me-1"></i>Effectivity</th>
                                                <th class="text-center" style="width:110px;">Status</th>
                                                <?php if (!$emp_readonly): ?><th class="text-center" style="width:110px;"><i class="ri-settings-3-line me-1"></i>Action</th><?php endif; ?>
                                            </tr>
                                        </thead>
                                        <tbody>
                                        <?php foreach ($allow_rows as $r):
                                            $from = $allow_dt($r['effective_date']);
                                            $to   = $allow_has_to ? $allow_dt($r['effective_to'] ?? null) : null;
                                            $rawTo = $allow_has_to ? trim((string) ($r['effective_to'] ?? '')) : '';
                                            $ended = $rawTo !== '' && strpos($rawTo, '0000-00-00') !== 0 && $rawTo < $today_ymd;
                                        ?>
                                            <tr<?= $ended ? ' class="table-light text-muted"' : '' ?>>
                                                <td><span style="font-weight:600;"><?= esc($r['aname'] ?? '(deleted type)') ?></span></td>
                                                <td><?= esc($allow_types[(int) $r['type']] ?? '—') ?></td>
                                                <td class="text-end"><span class="emp-currency-val">&#8369; <?= number_format((float) $r['amount'], 2) ?></span></td>
                                                <td style="font-size:12px;">
                                                    <?php if ((int) $r['type'] === 3): ?>
                                                        <?= $from ? esc($from) : '<span class="text-muted">no date</span>' ?>
                                                    <?php else: ?>
                                                        <?= $from ? esc($from) : '<span class="text-muted">since always</span>' ?>
                                                        &rarr; <?= $to ? esc($to) : '<span class="text-muted">ongoing</span>' ?>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-center">
                                                    <?php if ($ended): ?><span class="badge bg-secondary">Ended</span>
                                                    <?php else: ?><span class="badge bg-success">Active</span><?php endif; ?>
                                                </td>
                                                <?php if (!$emp_readonly): ?>
                                                <td class="text-center">
                                                    <?php /* Ending keeps the row, and with it the record that it was paid;
                                                            deleting is for a row entered by mistake. */ ?>
                                                    <?php if ($allow_has_to && !$ended && (int) $r['type'] !== 3): ?>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary" title="Stop this allowance"
                                                        onclick="empAllowanceEnd(<?= (int) $r['id'] ?>, '<?= esc($r['aname'] ?? '') ?>')"><i class="ri-stop-circle-line"></i></button>
                                                    <?php endif; ?>
                                                    <button type="button" class="btn btn-sm btn-outline-danger" title="Delete this row"
                                                        onclick="empAllowanceDelete(<?= (int) $r['id'] ?>)"><i class="ri-delete-bin-line"></i></button>
                                                </td>
                                                <?php endif; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                        <?php if (!$allow_rows): ?>
                                            <tr><td colspan="<?= $emp_readonly ? 5 : 6 ?>">
                                                <div class="emp-empty">
                                                    <i class="ri-gift-2-line"></i>
                                                    <b>No recurring allowances</b>
                                                    <span>One-off amounts can still be added per payroll on the payroll sheet.</span>
                                                </div>
                                            </td></tr>
                                        <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <!-- SITES TAB -->
                            <div class="tab-pane" id="arrow-sites" role="tabpanel">
                                <div class="table-responsive mt-2">
                                    <table id="table-sites" class="table table-hover table-bordered align-middle">
                                        <thead class="table-dark">
                                            <tr>
                                                <th class="text-center" style="width:90px;"><i class="ri-qr-code-line me-1"></i>Code</th>
                                                <th class="text-center" style="width:100px;"><i class="ri-device-line me-1"></i>Device ID</th>
                                                <th><i class="ri-map-pin-2-line me-1"></i>Site</th>
                                                <th><i class="ri-global-line me-1"></i>Cluster</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php
                                            $query = $conn->query("SELECT A.*, B.cluster, C.name AS timekeeper, D.employer_name AS employer, E.device_id, E.code
                                                FROM sites AS A
                                                INNER JOIN clusters AS B ON A.cluster_id = B.id
                                                LEFT JOIN users AS C ON A.timekeeper_id = C.id
                                                LEFT JOIN employers AS D ON C.employer_id = D.id
                                                INNER JOIN employee_bio AS E ON E.site_id = A.id
                                                WHERE E.employee_id=" . $emp_id . "
                                                GROUP BY E.site_id
                                                ORDER BY A.site_name ASC");
                                            while ($row = $query->fetch_assoc()):
                                            ?>
                                                <tr>
                                                    <td class="text-center"><span style="font-family:monospace;font-weight:700;color:#1976d2;"><?= esc($row['code']) ?></span></td>
                                                    <td class="text-center"><span style="font-family:monospace;font-size:12px;"><?= esc($row['device_id']) ?></span></td>
                                                    <td>
                                                        <div style="font-weight:600;font-size:13px;"><i class="ri-radio-button-line text-success me-1"></i><?= esc($row['site_name']) ?></div>
                                                        <div style="font-size:11px;color:var(--app-text-2, #666);"><i class="ri-hashtag text-muted me-1"></i><?= esc($row['site_code']) ?></div>
                                                        <div style="font-size:11px;color:var(--app-text-2, #888);"><i class="ri-map-pin-line text-muted me-1"></i><?= esc($row['site_address']) ?></div>
                                                    </td>
                                                    <td><span style="font-weight:600;"><?= esc($row['cluster']) ?></span></td>
                                                </tr>
                                            <?php endwhile; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <!-- SCHEDULE TAB -->
                            <div class="tab-pane" id="arrow-schedule" role="tabpanel">
                                <?php
                                // Deleting a schedule period or a fingerprint destroys history the
                                // rest of the app already computed against — Administrator (role 1)
                                // only. The server re-checks the role; this just hides the buttons.
                                $ed_can_delete = (int) ($_SESSION['login_role'] ?? 0) === 1;

                                $cur_sched_q = $conn->query("
                                    SELECT es.effective_from, es.rest_days,
                                           ws.description, ws.start_time, ws.end_time,
                                           ws.total_hours, ws.break_minutes,
                                           ws.is_graveyard, ws.has_nsd, ws.nsd_rate
                                    FROM employee_schedules es
                                    INNER JOIN work_schedules ws ON ws.id = es.schedule_id
                                    WHERE es.employee_id = $emp_id
                                      AND es.effective_from <= CURDATE()
                                      AND (es.effective_to IS NULL OR es.effective_to >= CURDATE())
                                    ORDER BY es.effective_from DESC
                                    LIMIT 1
                                ");
                                $cur_sched = $cur_sched_q ? $cur_sched_q->fetch_assoc() : null;

                                // Rest-day pills (0=Sun … 6=Sat). Reused for the card and, below, the modal.
                                if (!function_exists('ed_rest_pills')) {
                                    function ed_rest_pills($csv)
                                    {
                                        $labels = ['S', 'M', 'T', 'W', 'T', 'F', 'S'];
                                        $set = array_filter(array_map('intval', $csv === '' || $csv === null ? [] : explode(',', $csv)), fn($d) => $d >= 0 && $d <= 6);
                                        if (empty($set)) return '<span class="text-muted" style="font-size:12px;">None</span>';
                                        $out = '';
                                        foreach ($labels as $i => $lb) {
                                            $on = in_array($i, $set, true);
                                            $out .= '<span style="display:inline-block;width:20px;height:20px;line-height:20px;text-align:center;border-radius:50%;font-size:10px;font-weight:700;margin-right:2px;'
                                                . ($on ? 'background:var(--app-primary);color:#fff;' : 'background:#eef1f5;color:#c2c8d0;') . '">' . $lb . '</span>';
                                        }
                                        return $out;
                                    }
                                }
                                ?>

                                <!-- Current Schedule Card -->
                                <div class="d-flex align-items-center justify-content-between mb-3 mt-2">
                                    <h6 class="mb-0 fw-semibold"><i class="ri-time-line me-1 text-success"></i>Current Schedule</h6>
                                    <?php if (!$emp_readonly): ?>
                                    <button class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#modal-assign-schedule">
                                        <i class="ri-edit-line me-1"></i>Change Schedule
                                    </button>
                                    <?php endif; ?>
                                </div>

                                <?php if ($cur_sched): ?>
                                <div class="alert alert-success d-flex gap-4 align-items-center py-3">
                                    <i class="ri-time-fill fs-2"></i>
                                    <div>
                                        <div class="fw-bold fs-6"><?= esc($cur_sched['description']) ?></div>
                                        <div class="text-muted" style="font-size:13px;">
                                            <?= date('h:i A', strtotime($cur_sched['start_time'])) ?> –
                                            <?= date('h:i A', strtotime($cur_sched['end_time'])) ?>
                                            &nbsp;|&nbsp; <?= $cur_sched['total_hours'] ?> hrs
                                            <?php if ($cur_sched['is_graveyard']): ?>
                                                &nbsp;<span class="badge bg-dark"><i class="ri-moon-line me-1"></i>Graveyard</span>
                                            <?php endif; ?>
                                            <?php if ($cur_sched['has_nsd']): ?>
                                                &nbsp;<span class="badge bg-info">NSD <?= ($cur_sched['nsd_rate'] * 100) ?>%</span>
                                            <?php endif; ?>
                                        </div>
                                        <div style="font-size:12px;color:var(--app-text-2, #666);">Effective: <?= date('F d, Y', strtotime($cur_sched['effective_from'])) ?></div>
                                        <div class="mt-1" style="font-size:12px;color:var(--app-text-2, #666);">
                                            <i class="ri-moon-line me-1"></i>Rest days: <?= ed_rest_pills($cur_sched['rest_days'] ?? '') ?>
                                        </div>
                                    </div>
                                </div>
                                <?php else: ?>
                                <div class="alert alert-warning"><i class="ri-alert-line me-2"></i>No schedule assigned yet.</div>
                                <?php endif; ?>

                                <!-- History Table -->
                                <h6 class="fw-semibold mt-4 mb-2"><i class="ri-history-line me-1 text-muted"></i>Schedule History</h6>
                                <div class="table-responsive">
                                    <table id="table-schedule-history" class="table table-sm table-hover table-bordered align-middle">
                                        <thead class="table-dark">
                                            <tr>
                                                <th>Shift</th>
                                                <th class="text-center">Time</th>
                                                <th class="text-center">Hours</th>
                                                <th class="text-center">Effective From</th>
                                                <th class="text-center">Effective To</th>
                                                <th>Changed By</th>
                                                <th>Notes</th>
                                                <?php if ($ed_can_delete): ?><th class="text-center" style="width:60px;">Action</th><?php endif; ?>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php
                                            $hist = $conn->query("
                                                SELECT es.id, es.effective_from, es.effective_to,
                                                       es.notes, es.created_at,
                                                       ws.description, ws.start_time, ws.end_time,
                                                       ws.total_hours, ws.break_minutes,
                                                       ws.is_graveyard, ws.has_nsd, ws.nsd_rate,
                                                       u.name AS changed_by_name
                                                FROM employee_schedules es
                                                INNER JOIN work_schedules ws ON ws.id = es.schedule_id
                                                LEFT JOIN users u ON u.id = es.changed_by
                                                WHERE es.employee_id = $emp_id
                                                ORDER BY es.effective_from DESC
                                            ");
                                            if (!$hist) { echo '<!-- query error: ' . esc($conn->error) . ' -->'; }
                                            while ($hist && ($h = $hist->fetch_assoc())):
                                            ?>
                                            <?php
                                            // Which period is actually in force. Without this a period
                                            // dated ahead looks identical to the running one, and the
                                            // page can no longer answer "what is this person on today".
                                            $__today = date('Y-m-d');
                                            $__upcoming = $h['effective_from'] > $__today;
                                            $__current  = !$__upcoming
                                                && (empty($h['effective_to']) || $h['effective_to'] >= $__today);
                                            ?>
                                            <tr<?= $__upcoming ? ' style="background:#f4f9ff;"' : '' ?>>
                                                <td>
                                                    <span class="fw-semibold"><?= esc($h['description']) ?></span>
                                                    <?php if ($h['is_graveyard']): ?>
                                                        <span class="badge bg-dark ms-1"><i class="ri-moon-line"></i></span>
                                                    <?php endif; ?>
                                                    <?php if ($__current): ?>
                                                        <span class="badge bg-success ms-1">Current</span>
                                                    <?php elseif ($__upcoming): ?>
                                                        <span class="badge bg-primary ms-1"><i class="ri-time-line me-1"></i>Upcoming</span>
                                                    <?php else: ?>
                                                        <span class="badge bg-secondary ms-1">Ended</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-center" style="font-size:12px;white-space:nowrap;">
                                                    <?= date('h:i A', strtotime($h['start_time'])) ?> –
                                                    <?= date('h:i A', strtotime($h['end_time'])) ?>
                                                </td>
                                                <td class="text-center"><span class="badge bg-success"><?= $h['total_hours'] ?></span></td>
                                                <td class="text-center"><?= date('M d, Y', strtotime($h['effective_from'])) ?></td>
                                                <td class="text-center">
                                                    <?php // "no end date" ≠ "in force" once periods can be dated ahead;
                                                          // the status badge on the left says which one is running. ?>
                                                    <?= $h['effective_to']
                                                        ? date('M d, Y', strtotime($h['effective_to']))
                                                        : '<span class="text-muted" style="font-size:11px;">open-ended</span>' ?>
                                                </td>
                                                <td><?= esc($h['changed_by_name'] ?? '—') ?></td>
                                                <td><small class="text-muted"><?= esc($h['notes'] ?? '') ?></small></td>
                                                <?php if ($ed_can_delete): ?>
                                                <td class="text-center">
                                                    <?php if (!$emp_readonly): ?>
                                                    <button type="button" class="btn btn-sm btn-outline-danger js-sched-del"
                                                            data-id="<?= (int) $h['id'] ?>"
                                                            data-label="<?= esc($h['description']) ?> (from <?= date('M d, Y', strtotime($h['effective_from'])) ?>)"
                                                            data-current="<?= $h['effective_to'] ? 0 : 1 ?>"
                                                            title="Delete this schedule period"
                                                            style="padding:2px 7px;">
                                                        <i class="ri-delete-bin-line"></i>
                                                    </button>
                                                    <?php endif; ?>
                                                </td>
                                                <?php endif; ?>
                                            </tr>
                                            <?php endwhile; ?>
                                        </tbody>
                                    </table>
                                </div>

                                <!-- Registered Fingerprints (two-hand status) — one card per
                                     scanner, since the mobile kiosk and the desktop scanner
                                     store their templates in separate tables. -->
                                <?php require_once __DIR__ . '/component/finger_hands.php'; ?>
                                <div class="row mt-4">
                                    <div class="col-md-6 mb-3">
                                        <?= render_finger_hands($conn, $emp_id, ['can_delete' => $ed_can_delete, 'who' => $lastname . ', ' . $firstname]) ?>
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <?= render_finger_hands($conn, $emp_id, ['source' => 'device', 'can_delete' => $ed_can_delete]) ?>
                                    </div>
                                </div>
                            </div>

                            <!-- LEAVE TAB -->
                            <div class="tab-pane" id="arrow-leave" role="tabpanel">

                                <?php
                                $can_edit_credits = can_edit_leave_credits($login_role);
                                $elig_row = $conn->query("SELECT UPPER(COALESCE(cl.clasification,'')) AS c, e.leave_override FROM employee e LEFT JOIN clasification cl ON cl.id = e.clasification_id WHERE e.id = " . $emp_id)->fetch_assoc();
                                $emp_leave_eligible = $elig_row && leave_eligibility_from($elig_row['c'], $elig_row['leave_override']);
                                ?>
                                <?php if (!$emp_leave_eligible): ?>
                                <div class="alert alert-warning d-flex align-items-center py-2" role="alert">
                                    <i class="ri-information-line fs-20 me-2"></i>
                                    <div style="font-size:12px;">Only <b>Regular</b> and <b>Executive</b> employees are entitled to leave credits.</div>
                                </div>
                                <?php endif; ?>

                                <?php if ($can_edit_credits): ?>
                                <!-- Leave eligibility override -->
                                <div class="card border mb-3">
                                    <div class="card-body d-flex flex-wrap align-items-center gap-2 py-2">
                                        <div class="flex-grow-1" style="font-size:13px;">
                                            <b><i class="ri-shield-user-line me-1 text-success"></i>Leave Eligibility</b>
                                            <span class="text-muted">· <?= $emp_leave_eligible ? 'Eligible' : 'Not eligible' ?><?= $elig_row['leave_override'] !== null ? ' · overridden' : '' ?></span>
                                        </div>
                                        <?php $ov = $elig_row['leave_override']; ?>
                                        <select id="leave-override" class="form-select form-select-sm" style="max-width:220px;">
                                            <option value=""  <?= ($ov === null) ? 'selected' : '' ?>>Auto (by classification)</option>
                                            <option value="1" <?= ($ov !== null && (int)$ov === 1) ? 'selected' : '' ?>>Always allowed (override)</option>
                                            <option value="0" <?= ($ov !== null && (int)$ov === 0) ? 'selected' : '' ?>>Always blocked (override)</option>
                                        </select>
                                        <button id="leave-override-save" class="btn btn-sm btn-success" data-employee="<?= $emp_id ?>"><i class="ri-save-line me-1"></i>Apply</button>
                                    </div>
                                </div>
                                <?php endif; ?>

                                <!-- Leave Credits (HR / Admin can set available leaves) -->
                                <div class="card border mb-3">
                                    <div class="card-header bg-light d-flex align-items-center py-2">
                                        <h6 class="mb-0 flex-grow-1"><i class="ri-coins-line me-2 text-success"></i>Leave Credits / Available</h6>
                                        <?php if (!$can_edit_credits): ?>
                                            <span class="badge bg-secondary-subtle text-secondary">View only</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="card-body p-0">
                                        <table class="table table-bordered align-middle mb-0" style="font-size:13px;">
                                            <thead class="table-light">
                                                <tr>
                                                    <th>Leave Type</th>
                                                    <?php /* Wide enough for the input + Set / Add / Deduct on one line. */ ?>
                                                    <th class="text-center" style="width:<?= ($can_edit_credits && $emp_leave_eligible) ? '250' : '150' ?>px;">Available</th>
                                                    <th class="text-center" style="width:90px;">Used</th>
                                                    <th class="text-center" style="width:110px;">Remaining</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php
                                                $leave_year = leave_current_year();
                                                $cr = $conn->query("
                                                    SELECT lt.id, lt.name, lt.days_allowed, lt.no_limit,
                                                        COALESCE(c.credits, 0) AS credits,
                                                        COALESCE(u.used, 0) AS used
                                                    FROM leave_types lt
                                                    LEFT JOIN employee_leave_credits c ON c.leave_type_id = lt.id AND c.employee_id = " . $emp_id . " AND c.year = " . $leave_year . "
                                                    LEFT JOIN (
                                                        SELECT leave_type_id, SUM(duration) AS used
                                                        FROM leave_requests
                                                        WHERE employee_id = " . $emp_id . " AND status = 1 AND YEAR(date_from) = " . $leave_year . "
                                                        GROUP BY leave_type_id
                                                    ) u ON u.leave_type_id = lt.id
                                                    WHERE lt.status = 1 AND lt.is_paid = 1
                                                    ORDER BY lt.name ASC
                                                ");
                                                if ($cr) while ($c = $cr->fetch_assoc()):
                                                    $avail = (float)$c['credits'];
                                                    $used  = (float)$c['used'];
                                                    $rem   = $avail - $used;
                                                ?>
                                                <tr>
                                                    <td><b><i class="ri-calendar-event-line me-1 text-success"></i><?= esc($c['name']) ?></b>
                                                        <?php if ((int)$c['no_limit'] === 1): ?>
                                                            <span class="badge bg-info-subtle text-info border border-info-subtle" style="font-size:9.5px;" title="Filing is never blocked by balance for this type">No limit</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-center">
                                                        <?php if ($can_edit_credits && $emp_leave_eligible): ?>
                                                            <div class="input-group input-group-sm flex-nowrap" style="max-width:230px;margin:0 auto;">
                                                                <input type="number" min="0" step="0.5" class="form-control text-center leave-credit-input" style="min-width:70px;"
                                                                    value="<?= rtrim(rtrim(number_format($avail, 1), '0'), '.') ?>"
                                                                    data-employee="<?= $emp_id ?>" data-type="<?= $c['id'] ?>">
                                                                <button class="btn btn-success leave-credit-save" type="button" title="Set balance"><i class="ri-save-line"></i></button>
                                                                <button class="btn btn-outline-success leave-credit-adjust" type="button" data-mode="add"
                                                                    data-employee="<?= $emp_id ?>" data-type="<?= $c['id'] ?>" data-type-name="<?= esc($c['name']) ?>" title="Add credits"><i class="ri-add-line"></i></button>
                                                                <button class="btn btn-outline-danger leave-credit-adjust" type="button" data-mode="deduct"
                                                                    data-employee="<?= $emp_id ?>" data-type="<?= $c['id'] ?>" data-type-name="<?= esc($c['name']) ?>" title="Deduct credits"><i class="ri-subtract-line"></i></button>
                                                            </div>
                                                        <?php else: ?>
                                                            <?= $emp_leave_eligible ? rtrim(rtrim(number_format($avail, 1), '0'), '.') : '<span class="text-muted">—</span>' ?>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-center"><span class="badge bg-warning-subtle text-warning"><?= rtrim(rtrim(number_format($used, 1), '0'), '.') ?></span></td>
                                                    <td class="text-center"><span class="badge <?= $rem <= 0 ? 'bg-danger' : 'bg-success' ?> rounded-pill"><?= rtrim(rtrim(number_format($rem, 1), '0'), '.') ?> day(s)</span></td>
                                                </tr>
                                                <?php endwhile; ?>
                                                <?php if (!$cr || !$cr->num_rows): ?>
                                                <tr><td colspan="4">
                                                    <div class="dt-empty-state">
                                                        <div class="dt-empty-ic"><i class="ri-coins-line"></i></div>
                                                        <p class="dt-empty-title">No leave types configured</p>
                                                        <span class="dt-empty-sub">Add leave types to assign credits.</span>
                                                    </div>
                                                </td></tr>
                                                <?php endif; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <?php
                                $bh = $conn->query("
                                    SELECT h.*, lt.name AS type_name, u.name AS changed_name
                                    FROM leave_credit_history h
                                    INNER JOIN leave_types lt ON lt.id = h.leave_type_id
                                    LEFT JOIN users u ON u.id = h.changed_by
                                    WHERE h.employee_id = " . $emp_id . "
                                    ORDER BY h.created_at DESC LIMIT 20
                                ");
                                ?>
                                <div class="card border mb-3">
                                    <div class="card-header bg-light py-2"><h6 class="mb-0"><i class="ri-history-line me-2 text-success"></i>Balance Change History</h6></div>
                                    <div class="card-body p-0" style="max-height:240px;overflow-y:auto;">
                                        <table class="table table-sm table-hover mb-0" style="font-size:12px;">
                                            <thead class="table-light"><tr><th>When</th><th>Type</th><th class="text-center">Change</th><th>By</th></tr></thead>
                                            <tbody>
                                            <?php
                                            $ctMap = ['set' => ['Set', 'bg-secondary-subtle text-secondary'], 'add' => ['Add', 'bg-success-subtle text-success'], 'deduct' => ['Deduct', 'bg-danger-subtle text-danger'], 'restore' => ['Restore', 'bg-info-subtle text-info']];
                                            if ($bh && $bh->num_rows): while ($h = $bh->fetch_assoc()):
                                                $f = function ($n) { return rtrim(rtrim(number_format($n, 1), '0'), '.'); };
                                                $up = (float)$h['new_credits'] >= (float)$h['old_credits'];
                                                $ct = $h['change_type'] ?? 'set';
                                                [$ctLabel, $ctClass] = $ctMap[$ct] ?? $ctMap['set'];
                                                $delta = (float)$h['new_credits'] - (float)$h['old_credits'];
                                            ?>
                                                <tr>
                                                    <td><?= date('M d, Y g:i A', strtotime($h['created_at'])) ?></td>
                                                    <td><?= esc($h['type_name']) ?>
                                                        <?php if (!empty($h['reason'])): ?><div class="text-muted" style="font-size:10px;" title="<?= esc($h['reason']) ?>"><i class="ri-chat-1-line"></i> <?= esc(mb_strimwidth($h['reason'], 0, 36, '…')) ?></div><?php endif; ?>
                                                    </td>
                                                    <td class="text-center">
                                                        <span class="badge <?= $ctClass ?>" style="font-size:9px;"><?= $ctLabel ?><?= $ct !== 'set' ? ' ' . ($delta >= 0 ? '+' : '') . $f($delta) : '' ?></span>
                                                        <div><span class="text-muted"><?= $f($h['old_credits']) ?></span> <i class="ri-arrow-right-line <?= $up ? 'text-success' : 'text-danger' ?>"></i> <b class="<?= $up ? 'text-success' : 'text-danger' ?>"><?= $f($h['new_credits']) ?></b></div>
                                                    </td>
                                                    <td><?= esc($h['changed_name'] ?? 'System') ?></td>
                                                </tr>
                                            <?php endwhile; else: ?>
                                                <tr><td colspan="4">
                                                    <div class="dt-empty-state">
                                                        <div class="dt-empty-ic"><i class="ri-history-line"></i></div>
                                                        <p class="dt-empty-title">No balance changes yet</p>
                                                        <span class="dt-empty-sub">Leave credit adjustments will appear here.</span>
                                                    </div>
                                                </td></tr>
                                            <?php endif; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <div class="table-responsive mt-2">
                                    <table id="table-leave" class="table table-hover table-bordered align-middle">
                                        <thead class="table-dark">
                                            <tr>
                                                <th><i class="ri-calendar-line me-1"></i>Date Applied</th>
                                                <th><i class="ri-bookmark-line me-1"></i>Type</th>
                                                <th class="text-center"><i class="ri-time-line me-1"></i>Duration</th>
                                                <th><i class="ri-chat-1-line me-1"></i>Reason</th>
                                                <?php foreach (leave_stages() as $sdef): ?>
                                                <th class="text-center"><?= esc($sdef['label']) ?></th>
                                                <?php endforeach; ?>
                                                <th class="text-center"><i class="ri-pulse-line me-1"></i>Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php
                                            $lv = $conn->query("
                                                SELECT lr.*, lt.name AS leave_type_name,
                                                    se.name AS sec_name,
                                                    su.name AS sup_name, hu.name AS hr_name, au.name AS admin_name
                                                FROM leave_requests lr
                                                INNER JOIN leave_types lt ON lt.id = lr.leave_type_id
                                                LEFT JOIN users se ON se.id = lr.sec_by
                                                LEFT JOIN users su ON su.id = lr.sup_by
                                                LEFT JOIN users hu ON hu.id = lr.hr_by
                                                LEFT JOIN users au ON au.id = lr.admin_by
                                                WHERE lr.employee_id = " . $emp_id . "
                                                ORDER BY lr.date_applied DESC, lr.id DESC
                                            ");
                                            $lv_status = [0 => ['Pending','bg-warning'], 1 => ['Approved','bg-success'], 2 => ['Rejected','bg-danger'], 3 => ['Cancelled','bg-secondary']];
                                            $lv_stage = function ($s, $by, $rem) use ($lv_status) {
                                                if ($s == 1) return '<span class="badge bg-success-subtle text-success border border-success-subtle" title="' . esc($by ?? '') . '"><i class="ri-check-line"></i></span>';
                                                if ($s == 2) return '<span class="badge bg-danger-subtle text-danger border border-danger-subtle" title="' . esc($rem ?? '') . '"><i class="ri-close-line"></i></span>';
                                                return '<span class="badge bg-warning-subtle text-warning border border-warning-subtle"><i class="ri-time-line"></i></span>';
                                            };
                                            if ($lv) while ($row = $lv->fetch_assoc()):
                                                [$slabel, $sclass] = $lv_status[$row['status']] ?? ['Unknown','bg-secondary'];
                                            ?>
                                                <tr>
                                                    <td><?= date('M d, Y', strtotime($row['date_applied'])) ?></td>
                                                    <td><span class="badge bg-info-subtle text-info border border-info-subtle"><?= esc($row['leave_type_name']) ?></span></td>
                                                    <td class="text-center">
                                                        <b><?= rtrim(rtrim(number_format($row['duration'], 1), '0'), '.') ?></b> day(s)
                                                        <?php if ($row['is_half_day']): ?>
                                                            <span class="badge bg-warning text-dark ms-1" style="font-size:10px;">
                                                                <?= esc($row['half_period']) ?> Half<?= !empty($row['half_date']) && (float)$row['duration'] > 0.5 ? ' · ' . date('M j', strtotime($row['half_date'])) : '' ?>
                                                            </span>
                                                        <?php endif; ?>
                                                        <?php /* The days actually filed, not date_from–date_to: a split
                                                                 leave (Sep 28–29 plus Oct 7–9) would otherwise read as
                                                                 twelve days. Hover for each day with its weekday. */ ?>
                                                        <div class="text-muted" style="font-size:11px;" title="<?= esc(leave_days_title($row)) ?>"><?= leave_days_label($row) ?></div>
                                                    </td>
                                                    <td style="max-width:220px;"><span class="text-muted"><?= nl2br(esc($row['reason'] ?? '')) ?></span>
                                                        <?php
                                                        $rej_remark = '';
                                                        foreach (array_reverse(leave_stages(), true) as $rk => $rd) {
                                                            if ((int)$row[$rk . '_status'] === 2 && !empty($row[$rk . '_remarks'])) { $rej_remark = $row[$rk . '_remarks']; break; }
                                                        }
                                                        ?>
                                                        <?php if ($row['status'] == 2 && $rej_remark): ?>
                                                            <div class="text-danger" style="font-size:11px;"><i class="ri-information-line"></i> <?= esc($rej_remark) ?></div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <?php foreach (leave_stages() as $skey => $sdef): ?>
                                                    <td class="text-center"><?= $lv_stage($row[$skey . '_status'], $row[$skey . '_name'] ?? '', $row[$skey . '_remarks']) ?></td>
                                                    <?php endforeach; ?>
                                                    <td class="text-center"><span class="badge <?= $sclass ?> rounded-pill"><?= $slabel ?></span></td>
                                                </tr>
                                            <?php endwhile; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <?php if (page_allowed('employee-201')) require __DIR__ . '/component/employee_201_tabs.php'; ?>
                            <?php if (page_allowed('employee-201')) require __DIR__ . '/component/employee_hr_tabs.php'; ?>

                        </div><!-- end tab-content -->
                        </div><!-- end col-lg-9 -->
                        </div><!-- end row -->

                        <!-- Add / Deduct Credit Modal -->
                        <div class="modal fade" id="modal-adjust-credit" tabindex="-1">
                            <div class="modal-dialog modal-dialog-centered">
                                <form id="form-adjust-credit" class="modal-content">
                                    <div class="modal-header">
                                        <h6 class="modal-title" id="adjust-title"><i class="ri-coins-line me-2" style="color:var(--app-primary);"></i>Adjust Credits</h6>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <div class="modal-body">
                                        <input type="hidden" id="adj-employee">
                                        <input type="hidden" id="adj-type">
                                        <input type="hidden" id="adj-mode">
                                        <p class="mb-3 text-muted" id="adj-desc" style="font-size:13px;"></p>
                                        <div class="mb-3">
                                            <label class="form-label">Amount (days) <span class="text-danger">*</span></label>
                                            <input type="number" min="0.5" step="0.5" class="form-control" id="adj-amount" placeholder="e.g. 2" required>
                                        </div>
                                        <div class="mb-1">
                                            <label class="form-label">Reason <span class="text-danger">*</span></label>
                                            <textarea class="form-control" id="adj-reason" rows="2" placeholder="Why this adjustment? (e.g. carry-over, correction)" required></textarea>
                                        </div>
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" class="btn btn-sm btn-success" id="adj-submit"><i class="ri-check-line me-1"></i>Apply</button>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <script>
                        // Save per-employee leave credits (delegated → works before jQuery loads).
                        document.addEventListener('click', function (e) {
                            const btn = e.target.closest('.leave-credit-save');
                            if (!btn) return;
                            const grp = btn.closest('.input-group');
                            const input = grp.querySelector('.leave-credit-input');
                            const body = new URLSearchParams({
                                employee_id: input.dataset.employee,
                                leave_type_id: input.dataset.type,
                                credits: input.value
                            });
                            btn.disabled = true;
                            fetch('ajax.php?action=save_leave_credit', { method: 'POST', body: body })
                                .then(r => r.json())
                                .then(j => {
                                    btn.disabled = false;
                                    if (j && j.result) {
                                        Swal.fire({ icon: 'success', title: 'Saved', text: j.message, timer: 1000, showConfirmButton: false }).then(() => location.reload());
                                    } else {
                                        Swal.fire({ icon: 'error', title: 'Error', text: (j && j.message) || 'Failed to save.' });
                                    }
                                })
                                .catch(() => { btn.disabled = false; });
                        });

                        // Save the per-employee leave eligibility override.
                        document.getElementById('leave-override-save')?.addEventListener('click', function () {
                            const btn = this;
                            const body = new URLSearchParams({
                                employee_id: btn.dataset.employee,
                                override: document.getElementById('leave-override').value
                            });
                            btn.disabled = true;
                            fetch('ajax.php?action=save_leave_override', { method: 'POST', body: body })
                                .then(r => r.json())
                                .then(j => {
                                    btn.disabled = false;
                                    if (j && j.result) {
                                        Swal.fire({ icon: 'success', title: 'Saved', text: j.message, timer: 1200, showConfirmButton: false }).then(() => location.reload());
                                    } else {
                                        Swal.fire({ icon: 'error', title: 'Error', text: (j && j.message) || 'Failed to save.' });
                                    }
                                })
                                .catch(() => { btn.disabled = false; });
                        });

                        // Open the Add/Deduct modal prefilled for the chosen row + mode.
                        document.addEventListener('click', function (e) {
                            const b = e.target.closest('.leave-credit-adjust');
                            if (!b) return;
                            const mode = b.dataset.mode, isAdd = mode === 'add';
                            document.getElementById('adj-employee').value = b.dataset.employee;
                            document.getElementById('adj-type').value = b.dataset.type;
                            document.getElementById('adj-mode').value = mode;
                            document.getElementById('adj-amount').value = '';
                            document.getElementById('adj-reason').value = '';
                            document.getElementById('adjust-title').innerHTML = '<i class="ri-coins-line me-2" style="color:var(--app-primary);"></i>' + (isAdd ? 'Add' : 'Deduct') + ' Credits';
                            document.getElementById('adj-desc').innerHTML = (isAdd ? 'Add days to' : 'Deduct days from') + ' <b>' + b.dataset.typeName + '</b> balance.';
                            document.getElementById('adj-submit').className = 'btn btn-sm ' + (isAdd ? 'btn-success' : 'btn-danger');
                            new bootstrap.Modal(document.getElementById('modal-adjust-credit')).show();
                        });

                        // Submit an Add/Deduct adjustment.
                        document.getElementById('form-adjust-credit').addEventListener('submit', function (e) {
                            e.preventDefault();
                            const submit = document.getElementById('adj-submit');
                            const body = new URLSearchParams({
                                employee_id: document.getElementById('adj-employee').value,
                                leave_type_id: document.getElementById('adj-type').value,
                                mode: document.getElementById('adj-mode').value,
                                amount: document.getElementById('adj-amount').value,
                                reason: document.getElementById('adj-reason').value
                            });
                            submit.disabled = true;
                            fetch('ajax.php?action=save_leave_credit', { method: 'POST', body: body })
                                .then(r => r.json())
                                .then(j => {
                                    submit.disabled = false;
                                    if (j && j.result) {
                                        bootstrap.Modal.getInstance(document.getElementById('modal-adjust-credit')).hide();
                                        Swal.fire({ icon: 'success', title: 'Done', text: j.message, timer: 1200, showConfirmButton: false }).then(() => location.reload());
                                    } else {
                                        Swal.fire({ icon: 'error', title: 'Error', text: (j && j.message) || 'Failed to apply.' });
                                    }
                                })
                                .catch(() => { submit.disabled = false; });
                        });
                        </script>
                    </div><!-- end card-body -->
                </div>
            </div>
        </div>
    </div>

    <!-- Add Recurring Allowance -->
    <?php if (!$emp_readonly && !empty($allow_master)): ?>
    <div class="modal fade" id="modal-emp-allowance" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <form id="form-emp-allowance">
                    <div class="modal-header">
                        <h6 class="modal-title"><i class="ri-gift-2-line me-2" style="color:var(--app-primary);"></i>Add Recurring Allowance</h6>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="employee_id" value="<?= (int) $emp_id ?>">
                        <?php /* save_employee_allowance() takes parallel arrays (the old screen
                                posted a batch), so one row is posted as one-element arrays. */ ?>
                        <div class="mb-3">
                            <label class="form-label" style="font-size:12px;font-weight:600;">Allowance</label>
                            <select class="form-select" name="allowance_id[]" id="ea-allowance" required>
                                <option value="">Select allowance…</option>
                                <?php foreach ($allow_master as $aid => $aname): ?>
                                <option value="<?= (int) $aid ?>"><?= esc($aname) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="row g-3">
                            <div class="col-7">
                                <label class="form-label" style="font-size:12px;font-weight:600;">Type</label>
                                <select class="form-select" name="type[]" id="ea-type">
                                    <option value="2">Semi-Monthly — full amount every cutoff</option>
                                    <option value="1">Monthly — half on a semi-monthly cutoff</option>
                                    <option value="3">Once — only the cutoff holding the date</option>
                                </select>
                            </div>
                            <div class="col-5">
                                <label class="form-label" style="font-size:12px;font-weight:600;">Amount</label>
                                <input type="number" step="0.01" min="0.01" class="form-control text-end" name="amount[]" id="ea-amount" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label" style="font-size:12px;font-weight:600;">Effective Date <span id="ea-from-hint" class="text-muted" style="font-weight:400;"></span></label>
                                <input type="date" class="form-control" name="effective_date[]" id="ea-from" required>
                            </div>
                            <div class="col-6" id="ea-to-wrap">
                                <label class="form-label" style="font-size:12px;font-weight:600;">Effective To <span class="text-muted" style="font-weight:400;">(optional)</span></label>
                                <input type="date" class="form-control" name="effective_to[]" id="ea-to">
                            </div>
                        </div>
                        <div class="alert alert-info py-2 mt-3 mb-0" style="font-size:11.5px;">
                            <i class="ri-information-line me-1"></i>Applied on the next <b>Calculate</b>, and only if this
                            allowance type is ticked in that run&rsquo;s Payroll Settings. Runs already calculated keep their frozen figures.
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary"><i class="ri-add-line me-1"></i>Add Allowance</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Loan History Modal -->
    <div class="modal fade" id="modal-loan-history" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-lg" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h6 class="modal-title"><i class="ri-history-line me-2 text-success"></i>Loan History</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="loanHistoryDiv"></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Assign Schedule Modal -->
    <div class="modal fade" id="modal-assign-schedule" tabindex="-1">
        <div class="modal-dialog">
            <form id="form-assign-schedule">
                <div class="modal-content">
                    <div class="modal-header">
                        <h6 class="modal-title"><i class="ri-time-line me-2 text-success"></i>Assign Work Schedule</h6>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="employee_id" value="<?= $emp_id ?>">
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Shift <span class="text-danger">*</span></label>
                            <select class="form-select" name="schedule_id" required>
                                <option value="">— Select shift —</option>
                                <?php
                                $scheds = $conn->query("SELECT id, description, start_time, end_time FROM work_schedules WHERE status=1 ORDER BY start_time ASC");
                                while ($s = $scheds->fetch_assoc()):
                                ?>
                                <option value="<?= $s['id'] ?>">
                                    <?= esc($s['description']) ?>
                                    (<?= date('h:i A', strtotime($s['start_time'])) ?> – <?= date('h:i A', strtotime($s['end_time'])) ?>)
                                </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Effective From <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="effective_from"
                                   value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold"><i class="ri-moon-line me-1 text-success"></i>Rest Days</label>
                            <?php
                            $__cur_rest = ($cur_sched['rest_days'] ?? '0');
                            $__cur_set  = array_map('intval', array_filter(explode(',', $__cur_rest), fn($x) => $x !== ''));
                            $__rd_names = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
                            $__rd_lbl   = ['S', 'M', 'T', 'W', 'T', 'F', 'S'];
                            ?>
                            <!-- Always post the key, so unticking every day means "no rest days"
                                 and not "keep the current ones" (see applyScheduleChange). -->
                            <input type="hidden" name="rest_days[]" value="">
                            <div class="d-flex gap-2 flex-wrap">
                                <?php foreach ($__rd_lbl as $i => $lb): ?>
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="rest_days[]" value="<?= $i ?>"
                                               id="asch_rd_<?= $i ?>" <?= in_array($i, $__cur_set, true) ? 'checked' : '' ?>>
                                        <label class="form-check-label" for="asch_rd_<?= $i ?>" title="<?= $__rd_names[$i] ?>"><?= $lb ?></label>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Notes</label>
                            <input type="text" class="form-control" name="notes" placeholder="Optional reason for change">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-sm btn-success"><i class="ri-save-line me-1"></i>Save</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Update Day Off (rest days only — no shift change) -->
    <div class="modal fade" id="modal-day-off" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form id="form-day-off">
                <div class="modal-content">
                    <div class="modal-header">
                        <h6 class="modal-title"><i class="ri-moon-line me-2 text-success"></i>Update Day Off</h6>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="employee_id" value="<?= $emp_id ?>">
                        <p class="text-muted" style="font-size:12px;">Tick the day(s) this employee is off. This updates their current schedule only — the shift stays the same.</p>
                        <?php
                        $__do_set = array_map('intval', array_filter(explode(',', $cur_rest_days), fn($x) => $x !== ''));
                        $__do_names = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
                        $__do_lbl   = ['S', 'M', 'T', 'W', 'T', 'F', 'S'];
                        ?>
                        <div class="d-flex gap-2 flex-wrap">
                            <?php foreach ($__do_lbl as $i => $lb): ?>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="rest_days[]" value="<?= $i ?>"
                                           id="do_rd_<?= $i ?>" <?= in_array($i, $__do_set, true) ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="do_rd_<?= $i ?>" title="<?= $__do_names[$i] ?>"><?= $lb ?></label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-sm btn-success"><i class="ri-save-line me-1"></i>Save Day Off</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <script>
        document.getElementById('form-assign-schedule').addEventListener('submit', async function(e) {
            e.preventDefault();
            const data = new FormData(this);
            try {
                const res  = await fetch('ajax.php?action=assign_employee_schedule', { method: 'POST', body: new URLSearchParams(data) });
                const json = await res.json();
                if (json?.result) {
                    bootstrap.Modal.getInstance(document.getElementById('modal-assign-schedule'))?.hide();
                    // Punches already recorded under the old shift stay frozen — offer to
                    // recompute them right here instead of sending the admin to the batch.
                    if (json.stale_rows > 0) {
                        const ask = await Swal.fire({
                            icon: 'warning', title: 'Schedule assigned',
                            html: json.stale_rows + ' attendance record(s) were already computed under the old schedule.<br>' +
                                  'Apply the new schedule to them now? Approved records whose figures change go back to Pending.',
                            showCancelButton: true,
                            confirmButtonText: 'Apply now', cancelButtonText: 'Later',
                            confirmButtonColor: '#6642aa',
                        });
                        if (ask.isConfirmed) {
                            const empId = data.get('employee_id');
                            const rr = await fetch('ajax.php?action=recompute_employee_dtr', {
                                method: 'POST',
                                body: new URLSearchParams({ employee_id: empId }),
                            }).then(r => r.json()).catch(() => null);
                            await Swal.fire(rr?.result
                                ? { icon: 'success', title: 'Recomputed', text: rr.message }
                                : { icon: 'error', title: 'Error', text: rr?.message || 'Recompute failed.' });
                        }
                    }
                    location.reload();
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: json?.message || 'Failed to assign schedule.' });
                }
            } catch (err) {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Failed to assign schedule. Please try again.' });
            }
        });

        // Update Day Off — rest days only, no shift change (roster_update_rest_days).
        document.getElementById('form-day-off').addEventListener('submit', async function(e) {
            e.preventDefault();
            const data = new FormData(this);
            try {
                const res  = await fetch('ajax.php?action=roster_update_rest_days', { method: 'POST', body: new URLSearchParams(data) });
                const json = await res.json();
                if (json?.result) {
                    bootstrap.Modal.getInstance(document.getElementById('modal-day-off'))?.hide();
                    location.reload();
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: json?.message || 'Failed to update day off.' });
                }
            } catch (err) {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Failed to update day off. Please try again.' });
            }
        });

        <?php if ($ed_can_delete): ?>
        // Delete a schedule period (Administrator only — ajax.php re-checks the role).
        // Deleting the current period reopens the previous one server-side, so the
        // employee is never left without a schedule.
        document.addEventListener('click', async function (e) {
            const btn = e.target.closest('.js-sched-del');
            if (!btn) return;

            const isCurrent = btn.dataset.current === '1';
            const ask = await Swal.fire({
                icon: 'warning',
                title: 'Are you sure?',
                html: 'Delete the schedule period <b>' + btn.dataset.label + '</b>?'
                    + (isCurrent
                        ? '<br><small class="text-muted">This is the current schedule — the previous period will become current again.</small>'
                        : '<br><small class="text-muted">DTR and payroll already computed with this period will not be recalculated automatically — open the affected DTR batch and press <b>Recompute</b> to apply the change.</small>'),
                showCancelButton: true,
                confirmButtonText: 'Yes, delete it',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#e15b64',
                reverseButtons: true,
            });
            if (!ask.isConfirmed) return;

            btn.disabled = true;
            try {
                const res  = await fetch('ajax.php?action=delete_employee_schedule', {
                    method: 'POST',
                    body: new URLSearchParams({ id: btn.dataset.id }),
                });
                const json = await res.json();
                if (json?.result) {
                    await Swal.fire({ icon: 'success', title: 'Deleted', text: json.message || 'Schedule period deleted', timer: 1400, showConfirmButton: false });
                    location.reload();
                } else {
                    btn.disabled = false;
                    Swal.fire({ icon: 'error', title: 'Error', text: json?.message || 'Failed to delete schedule period.' });
                }
            } catch (err) {
                btn.disabled = false;
                Swal.fire({ icon: 'error', title: 'Error', text: 'Failed to delete schedule period. Please try again.' });
            }
        });
        <?php endif; ?>
    </script>

    <script>
        let employee_id = "<?= $emp_id ?>";

        // ← / → step to the previous / next employee (same guards as daily-board.js:
        // no modifier keys, not while typing, not while a modal or datepicker is open).
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
            if (e.ctrlKey || e.metaKey || e.altKey || e.shiftKey) return;
            var t = e.target;
            if (t && (/^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName) || t.isContentEditable)) return;
            if (document.querySelector('.modal.show')) return;
            var drp = document.querySelector('.daterangepicker');
            if (drp && drp.offsetParent !== null) return;
            var link = document.getElementById(e.key === 'ArrowLeft' ? 'emp-nav-prev' : 'emp-nav-next');
            if (link && link.href) window.location.href = link.href;
        });

        // Initialize tooltips
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
                new bootstrap.Tooltip(el, { trigger: 'hover' });
            });
        });

        // Keep the open tab across reloads — every save on this page calls
        // location.reload(), which would otherwise drop the user back on Overview.
        // Remembered per employee for this browser tab only (sessionStorage).
        (function () {
            const KEY = 'empdet-tab-<?= $emp_id ?>';
            const TABS = '.nav-link[data-bs-toggle="tab"]';

            function activate(href) {
                const link = document.querySelector(TABS + '[href="' + href + '"]');
                if (!link || link.classList.contains('active')) return;
                if (typeof bootstrap !== 'undefined' && bootstrap.Tab) {
                    bootstrap.Tab.getOrCreateInstance(link).show();
                }
            }

            function start() {
                // An explicit #arrow-… in the URL wins over the remembered tab.
                const hash = location.hash && location.hash.indexOf('#arrow-') === 0 ? location.hash : null;
                const want = hash || sessionStorage.getItem(KEY);
                if (want) activate(want);

                document.querySelectorAll(TABS).forEach(function (link) {
                    link.addEventListener('shown.bs.tab', function (e) {
                        const href = e.target.getAttribute('href');
                        if (href) sessionStorage.setItem(KEY, href);
                    });
                });
            }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', start);
            } else {
                start();
            }
        })();
    </script>
    <!-- Find employee: debounced server autocomplete (employee-search.php) -->
    <script>
    (function () {
        var btn = document.getElementById('emp-jump-btn');
        var input = document.getElementById('emp-jump-q');
        var list = document.getElementById('emp-jump-list');
        var spin = document.getElementById('emp-jump-spin');
        if (!btn || !input || !list) return;

        var CUR_ID = <?= (int) $emp_id ?>;
        var DELAY = 300;            // wait this long after the last keystroke
        var cache = {};             // q → items: repeat searches never hit the server
        var timer = null, ctrl = null, seq = 0, items = [], sel = 0;
        var hintHtml = list.innerHTML;

        function go(id) {
            var href = 'index.php?page=employee-details&id=' + id;
            var dd = bootstrap.Dropdown.getInstance(btn); if (dd) dd.hide();
            if (window.v2Go) window.v2Go(href); else location.href = href;
        }
        function mark(parent, text, q) {
            // Highlight the typed text without ever parsing names as HTML.
            var i = q ? text.toLowerCase().indexOf(q.toLowerCase()) : -1;
            if (i < 0) { parent.appendChild(document.createTextNode(text)); return; }
            parent.appendChild(document.createTextNode(text.slice(0, i)));
            var m = document.createElement('mark'); m.textContent = text.slice(i, i + q.length); parent.appendChild(m);
            parent.appendChild(document.createTextNode(text.slice(i + q.length)));
        }
        function message(txt) { list.innerHTML = ''; var d = document.createElement('div'); d.className = 'emp-jump-hint'; d.textContent = txt; list.appendChild(d); }
        function render(q) {
            if (!items.length) { message('No employee matches “' + q + '”'); return; }
            var term = q.split(',')[0].trim();
            list.innerHTML = '';
            items.forEach(function (it, i) {
                var a = document.createElement('a');
                a.className = 'emp-jump-item' + (i === sel ? ' is-sel' : '') + (it.id === CUR_ID ? ' is-cur' : '');
                a.href = 'index.php?page=employee-details&id=' + it.id;
                a.setAttribute('role', 'option');
                a.dataset.i = i;
                var no = document.createElement('span'); no.className = 'emp-jump-no'; mark(no, it.no || '—', term);
                var main = document.createElement('span'); main.className = 'emp-jump-main';
                var b = document.createElement('b'); mark(b, it.name, term);
                var s = document.createElement('small'); s.textContent = it.id === CUR_ID ? 'You are here' : (it.sub || '');
                main.appendChild(b); main.appendChild(s);
                a.appendChild(no); a.appendChild(main);
                if (!it.active) { var off = document.createElement('span'); off.className = 'emp-jump-off'; off.textContent = 'Inactive'; a.appendChild(off); }
                list.appendChild(a);
            });
        }
        function search(q) {
            if (cache[q]) { items = cache[q]; sel = 0; render(q); return; }
            if (ctrl) ctrl.abort();                       // drop the request still in flight
            ctrl = window.AbortController ? new AbortController() : null;
            var my = ++seq;
            spin.hidden = false;
            fetch('employee-search.php?q=' + encodeURIComponent(q), {
                credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: ctrl ? ctrl.signal : undefined
            }).then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            }).then(function (data) {
                if (my !== seq) return;                    // a newer search won
                cache[q] = items = (data && data.items) || [];
                sel = 0; render(q);
            }).catch(function (e) {
                if (e && e.name === 'AbortError') return;
                if (my === seq) message('Search failed — please try again.');
            }).then(function () { if (my === seq) spin.hidden = true; });
        }

        input.addEventListener('input', function () {
            clearTimeout(timer);
            var q = input.value.trim().replace(/\s+/g, ' ');
            if (!q) { if (ctrl) ctrl.abort(); seq++; spin.hidden = true; items = []; list.innerHTML = hintHtml; return; }
            if (cache[q]) { search(q); return; }          // instant, no request
            timer = setTimeout(function () { search(q); }, DELAY);
        });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                if (!items.length) return;
                e.preventDefault();
                sel = (sel + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
                list.querySelectorAll('.emp-jump-item').forEach(function (a, i) { a.classList.toggle('is-sel', i === sel); if (i === sel) a.scrollIntoView({ block: 'nearest' }); });
            } else if (e.key === 'Enter') {
                e.preventDefault();
                var q = input.value.trim().replace(/\s+/g, ' ');
                if (items[sel]) go(items[sel].id);
                else if (q) { clearTimeout(timer); search(q); }  // Enter before the delay ran out
            }
        });
        list.addEventListener('click', function (e) {
            var a = e.target.closest('.emp-jump-item'); if (!a) return;
            if (e.metaKey || e.ctrlKey || e.shiftKey) return;  // let new-tab clicks through
            e.preventDefault(); go(items[+a.dataset.i].id);
        });
        btn.addEventListener('shown.bs.dropdown', function () { input.focus(); input.select(); });
        // "/" opens Find from anywhere on the page (not while typing in a field).
        document.addEventListener('keydown', function (e) {
            if (e.key !== '/' || e.metaKey || e.ctrlKey || e.altKey) return;
            var t = e.target;
            if (/^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName) || t.isContentEditable || document.querySelector('.modal.show')) return;
            e.preventDefault();
            bootstrap.Dropdown.getOrCreateInstance(btn).show();
        });
    })();
    </script>
    <!-- Profile card: stick at the top when it fits, stick at the bottom when it doesn't -->
    <script>
    (function () {
        var card = document.querySelector('.emp-sidebar-sticky');
        if (!card) return;
        var TOP = 80, GAP = 16;
        function fit() {
            if (!window.matchMedia('(min-width: 992px)').matches) { card.style.top = ''; return; }
            var room = window.innerHeight - TOP - GAP;
            card.style.top = (card.offsetHeight > room ? window.innerHeight - card.offsetHeight - GAP : TOP) + 'px';
        }
        fit();
        window.addEventListener('resize', fit);
        if (window.ResizeObserver) new ResizeObserver(fit).observe(card);
    })();
    </script>
    <!-- Tab bar: keep all eleven tabs on one line, whatever the window width -->
    <script>
    (function () {
        var nav = document.getElementById('emp-tabs');
        if (!nav) return;

        // Every tab gets a tooltip from its own label, so an icon on its own is
        // never a guess. The global tooltip engine (assets2/js/app-tooltip.js)
        // picks up data-tip by delegation — nothing to initialise here.
        nav.querySelectorAll('.nav-link').forEach(function (a) {
            var s = a.querySelector('span');
            if (s && !a.getAttribute('data-tip')) a.setAttribute('data-tip', s.textContent.trim());
        });

        /**
         * Fit the bar to the width it actually has, giving up as little as
         * possible at each step and stopping at the first one that fits:
         *   1. every label, at full size — the best case;
         *   2. .is-snug      — same labels, tighter type and padding;
         *   3. .is-compact   — inactive tabs drop to their icon (with the
         *                      tooltip), the current tab keeps its name so you
         *                      can still see where you are;
         *   4. .is-icons     — even that is too wide: everything is an icon.
         * Measured, never guessed, so a wide window keeps its labels.
         */
        var STAGES = ['is-snug', 'is-compact', 'is-icons'];

        function empTabsFit() {
            nav.classList.remove.apply(nav.classList, STAGES);
            // Below the tablet breakpoint the labels are already hidden by
            // Bootstrap's .d-none .d-sm-inline, and the strip may scroll.
            if (window.matchMedia('(max-width: 767.98px)').matches) return;
            for (var i = 0; i < STAGES.length; i++) {
                if (nav.scrollWidth <= nav.clientWidth + 1) return;
                nav.classList.add(STAGES[i]);
            }
        }

        empTabsFit();
        window.addEventListener('resize', empTabsFit);
        // Switching tabs moves which label is on show, so the measurement is
        // worth taking again.
        document.addEventListener('shown.bs.tab', empTabsFit);
        // Fonts and icon webfonts land after first paint and change the widths.
        if (document.fonts && document.fonts.ready) document.fonts.ready.then(empTabsFit);
        window.addEventListener('load', empTabsFit);
    })();
    </script>
    <!-- Recurring allowances: add / end / delete -->
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        var TAB = '#arrow-allowances';

        function showTab() {
            var link = document.querySelector('#emp-tabs a[href="' + TAB + '"]');
            if (link) bootstrap.Tab.getOrCreateInstance(link).show();
        }

        // The page reloads after a save, which would drop the viewer back on
        // Overview — away from the row they just created. Reload onto the hash
        // and reopen that tab here. Only a hash that names a real tab is used.
        (function restoreTabFromHash() {
            var h = window.location.hash;
            if (!h) return;
            var link = document.querySelector('#emp-tabs a[href="' + h + '"]');
            if (link) bootstrap.Tab.getOrCreateInstance(link).show();
        })();

        function reloadOnTab() {
            window.location.hash = TAB;
            window.location.reload();
        }

        // "Once" is paid in the single cutoff holding its date, so it has no
        // end date; the recurring types use the pair as a window.
        function syncOnce() {
            var once = $('#ea-type').val() === '3';
            $('#ea-to-wrap').toggle(!once);
            $('#ea-from-hint').text(once ? '(the cutoff it is paid in)' : '(first cutoff it applies)');
            if (once) $('#ea-to').val('');
        }

        window.empAllowanceAdd = function () {
            var f = document.getElementById('form-emp-allowance');
            if (!f) return;
            f.reset();
            $('#ea-from').val(new Date().toISOString().slice(0, 10));
            syncOnce();
            showTab();   // the result appears there, so go there first
            bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-emp-allowance')).show();
        };

        $(document).on('change', '#ea-type', syncOnce);

        $(document).on('submit', '#form-emp-allowance', function (e) {
            e.preventDefault();
            var to = $('#ea-to').val(), from = $('#ea-from').val();
            if (to && from && to < from) {
                Swal.fire({ icon: 'warning', title: 'Check the dates', text: 'Effective To cannot be earlier than Effective Date.' });
                return;
            }
            var $btn = $(this).find('button[type=submit]').prop('disabled', true);
            $.ajax({
                url: 'ajax.php?action=save_employee_allowance',
                method: 'POST',
                data: $(this).serialize(),
                error: function () {
                    $btn.prop('disabled', false);
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Something went wrong.' });
                },
                success: function (resp) {
                    $btn.prop('disabled', false);
                    // save_employee_allowance() returns 1 on success, 0 on a
                    // rolled-back failure — do not reload on 0 or the row would
                    // look saved when nothing was written.
                    if (String(resp).trim() === '1') {
                        // Say so before reloading: the page coming back looks the
                        // same whether the row saved or the request quietly failed.
                        bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-emp-allowance')).hide();
                        Swal.fire({
                            icon: 'success',
                            title: 'Success!',
                            text: 'Recurring allowance successfully added.',
                        }).then(reloadOnTab);
                    } else {
                        Swal.fire({ icon: 'error', title: 'Not saved', text: 'The allowance could not be saved.' });
                    }
                }
            });
        });

        window.empAllowanceEnd = function (id, name) {
            Swal.fire({
                title: 'Stop this allowance?',
                html: 'From which date should <b>' + $('<div>').text(name || 'this allowance').html()
                    + '</b> stop being paid?<br><span style="font-size:12px;color:#777;">'
                    + 'It stays on the list as a record of what was paid.</span>',
                input: 'date',
                inputValue: new Date().toISOString().slice(0, 10),
                showCancelButton: true,
                confirmButtonText: 'Stop it',
                inputValidator: function (v) { return v ? null : 'Pick a date.'; }
            }).then(function (r) {
                if (!r.isConfirmed) return;
                $.ajax({
                    url: 'ajax.php?action=end_employee_allowance',
                    method: 'POST',
                    data: { id: id, effective_to: r.value },
                    error: function () { Swal.fire({ icon: 'error', title: 'Error', text: 'Something went wrong.' }); },
                    success: function (resp) {
                        if (String(resp).trim() === '1') {
                            Swal.fire({
                                icon: 'success',
                                title: 'Stopped',
                                text: 'The allowance will not be paid from that date onward.',
                            }).then(reloadOnTab);
                        } else {
                            Swal.fire({ icon: 'error', title: 'Not saved', text: 'Could not stop the allowance.' });
                        }
                    }
                });
            });
        };

        window.empAllowanceDelete = function (id) {
            Swal.fire({
                title: 'Delete this row?',
                text: 'This erases the record that it was ever paid. To stop a live allowance, use Stop instead.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#d33',
                confirmButtonText: 'Yes, delete'
            }).then(function (r) {
                if (!r.isConfirmed) return;
                $.ajax({
                    url: 'ajax.php?action=delete_employee_allowance',
                    method: 'POST',
                    data: { id: id },
                    error: function () { Swal.fire({ icon: 'error', title: 'Error', text: 'Something went wrong.' }); },
                    success: function (resp) {
                        if (String(resp).trim() === '1') {
                            Swal.fire({
                                icon: 'success',
                                title: 'Deleted',
                                text: 'The allowance row has been removed.',
                            }).then(reloadOnTab);
                        } else {
                            Swal.fire({ icon: 'error', title: 'Not deleted', text: 'Could not delete the row.' });
                        }
                    }
                });
            });
        };
    });
    </script>
    <?php include 'component/add_employee_form.php'; ?>
