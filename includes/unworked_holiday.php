<?php
/**
 * Unworked regular-holiday pay — who is entitled (GLOBAL, pure: no database).
 *
 * A REGULAR holiday (calendar_events.type = 1) is paid at 100% of the daily
 * rate to a daily-rate employee who did not work it — but only when they were
 * present, or on leave with pay, on their working day immediately before it
 * (the DOLE rule). Special holidays stay "no work, no pay", and monthly / fixed
 * staff need nothing: the day is already inside their salary.
 *
 * Until this existed the only holiday rule was "worked = paid, not worked =
 * not paid", which is right for a special holiday and wrong for a regular one:
 * on Bonifacio Day 2026 eighty daily-rate employees who were not on duty were
 * paid nothing for the day.
 *
 * Walking back from the holiday, one day at a time:
 *   - a day with duty on it             → present. Entitled.
 *   - a day off, or another holiday     → not a working day. Keep walking.
 *   - a working day on paid leave       → entitled.
 *   - a working day with neither        → absent (or leave WITHOUT pay). Not entitled.
 *
 * Duty is checked before the day-off test on purpose: someone who rendered
 * rest-day duty the day before the holiday was at work on the last day they
 * could have been, and a worked holiday counts the same way — which is what
 * makes the second of two regular holidays payable to someone who worked the
 * first.
 *
 * @param array    $legalHolidays Regular-holiday dates to decide, 'Y-m-d'.
 * @param array    $worked        'Y-m-d' => true: duty that earned a day credit
 *                                on that date. A holiday in here is already
 *                                paid on the holiday-duty line.
 * @param array    $present       'Y-m-d' => true: the employee was at work that
 *                                date (any approved attendance row).
 * @param array    $paidLeave     'Y-m-d' => day fraction of leave actually PAID.
 * @param array    $holidays      'Y-m-d' => calendar type, every declared
 *                                holiday the walk may cross (legal + special).
 * @param callable $isRestDay     fn(string $ymd): bool — the employee's day off.
 * @param int      $lookback      How many days back to look for a working day.
 *
 * @return array ['days' => float,
 *                'dates' => ['Y-m-d' => ['paid' => bool, 'why' => string, 'basis' => ?string]]]
 *                `basis` is the date that decided it.
 */
if (!function_exists('unworked_holiday_days')) {
    function unworked_holiday_days(array $legalHolidays, array $worked, array $present, array $paidLeave,
                                   array $holidays, callable $isRestDay, int $lookback = 10): array
    {
        $out = ['days' => 0.0, 'dates' => []];
        foreach ($legalHolidays as $holiday) {
            $holiday = date('Y-m-d', strtotime($holiday));
            if (!empty($worked[$holiday])) {
                $out['dates'][$holiday] = ['paid' => false, 'why' => 'worked the holiday', 'basis' => $holiday];
                continue;
            }
            if ((float) ($paidLeave[$holiday] ?? 0) > 0) {
                $out['dates'][$holiday] = ['paid' => false, 'why' => 'paid as leave', 'basis' => $holiday];
                continue;
            }

            $verdict = ['paid' => false, 'why' => 'no working day before the holiday', 'basis' => null];
            for ($i = 1; $i <= $lookback; $i++) {
                $d = date('Y-m-d', strtotime("-$i day", strtotime($holiday)));
                if (!empty($worked[$d]) || !empty($present[$d])) {
                    $verdict = ['paid' => true, 'why' => 'present before the holiday', 'basis' => $d];
                    break;
                }
                if (isset($holidays[$d]) || $isRestDay($d)) continue;   // not a working day
                $verdict = (float) ($paidLeave[$d] ?? 0) > 0
                    ? ['paid' => true,  'why' => 'paid leave before the holiday', 'basis' => $d]
                    : ['paid' => false, 'why' => 'absent before the holiday',     'basis' => $d];
                break;
            }
            if ($verdict['paid']) $out['days'] += 1.0;
            $out['dates'][$holiday] = $verdict;
        }
        return $out;
    }
}
