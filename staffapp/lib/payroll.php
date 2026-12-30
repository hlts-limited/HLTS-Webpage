<?php
/**
 * Payroll (Stage 4), worked the same way as the Nazareth payroll:
 *   stage 1 statutory (pension, NHF, NHIS; employer pension, NSITF, ITF)
 *   stage 2 PAYE (Nigeria Tax Act 2025 bands, rent relief)
 *   stage 3 penalties, loans and bonuses (penalties capped at a share of pay after tax, the rest carried)
 * Each stage is calculated, then reviewed. Someone who didn't prepare it approves. Then it is paid
 * (Paystack, or recorded as paid outside) and locks once its month is over.
 * Money is in kobo throughout. Rates are copied onto each run when stage 1 is calculated.
 */

declare(strict_types=1);

const STAFF_PAYROLL_ORDER = ['draft', 'statutory_reviewed', 'tax_reviewed', 'defaults_reviewed', 'approved', 'paid', 'locked'];
const STAFF_PAYROLL_OPEN = ['draft', 'statutory_reviewed', 'tax_reviewed', 'defaults_reviewed'];
const STAFF_PAYROLL_FINAL = ['approved', 'paid', 'locked'];
const STAFF_PAYROLL_STATUS_LABELS = [
    'draft' => 'Being prepared', 'statutory_reviewed' => 'Stage 1 reviewed', 'tax_reviewed' => 'Stage 2 reviewed',
    'defaults_reviewed' => 'Waiting for approval', 'approved' => 'Approved, to pay', 'paid' => 'Paid', 'locked' => 'Locked',
];
const STAFF_PAYROLL_SWITCHABLE = ['pension' => 'Pension', 'nhf' => 'NHF', 'nhis' => 'NHIS'];

// ---- Rates ------------------------------------------------------------------------------------------

function staff_payroll_default_rates(): array
{
    return [
        'components' => [
            ['key' => 'basic', 'name' => 'Basic', 'share' => 50.0, 'pension' => true, 'nhf' => true, 'active' => true],
            ['key' => 'housing', 'name' => 'Housing', 'share' => 25.0, 'pension' => true, 'nhf' => false, 'active' => true],
            ['key' => 'transport', 'name' => 'Transport', 'share' => 15.0, 'pension' => true, 'nhf' => false, 'active' => true],
            ['key' => 'utility', 'name' => 'Utility', 'share' => 10.0, 'pension' => false, 'nhf' => false, 'active' => true],
        ],
        // 'components': pension on the ticked components, NHF on basic. 'gross': both on the whole salary.
        'statutory_base' => 'components',
        'pension_on' => true, 'pension_pct' => 8.0, 'employer_pension_pct' => 10.0,
        'nhf_on' => true, 'nhf_pct' => 2.5,
        'nhis_on' => false, 'nhis_pct' => 0.0,
        'nsitf_on' => true, 'nsitf_pct' => 1.0,
        'itf_on' => true, 'itf_pct' => 1.0,
        'paye_on' => true,
        'rent_relief_pct' => 20.0, 'rent_relief_cap_naira' => 500000,
        // Annual taxable income, Nigeria Tax Act 2025: [up to ₦ (null = no limit), rate %].
        'tax_bands' => [[800000, 0.0], [3000000, 15.0], [12000000, 18.0], [25000000, 21.0], [50000000, 23.0], [null, 25.0]],
        // Clock-ins after work_start plus the grace minutes count as late (from the attendance register).
        'work_start' => '07:45', 'late_naira' => 2000, 'late_grace_minutes' => 10,
        // 'day_pay': a day's pay (salary ÷ working days in the month) per day. 'fixed': absence_naira per day.
        'absence_rule' => 'day_pay', 'absence_naira' => 0,
        // Each task set by someone else that was missed (done late or still open), as in the old app.
        'overdue_task_on' => true, 'overdue_task_naira' => 4000,
        'max_penalty_pct' => 50.0,
        'penalty_categories' => ['KPI fine', 'Lost or damaged item', 'Misconduct', 'Other'],
        'bonus_types' => ['Performance', 'Overtime', '13th month', 'KPI bonus', 'Other'],
        'confirmed' => false,
    ];
}

function staff_payroll_rates(): array
{
    $defaults = staff_payroll_default_rates();
    $stored = json_decode((string) staff_value("SELECT value FROM settings WHERE name = 'payroll'"), true);
    return is_array($stored) ? array_replace($defaults, array_intersect_key($stored, $defaults)) : $defaults;
}

/** Check and save the Rates form. Returns an error message, or null. */
function staff_payroll_save_rates(array $session, array $in): ?string
{
    $before = staff_payroll_rates();
    $pct = function (string $name, float $max = 100.0) use ($in): ?float {
        $t = trim((string) ($in[$name] ?? ''));
        if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $t) || (float) $t > $max) {
            return null;
        }
        return (float) $t;
    };
    $naira = function (string $name) use ($in): ?int {
        $k = staff_parse_naira((string) ($in[$name] ?? ''));
        return $k === null || $k < 0 ? null : intdiv($k, 100);
    };
    $r = $before;

    // Components
    $components = [];
    $total = 0.0;
    $names = [];
    foreach ((array) ($in['comp_name'] ?? []) as $i => $name) {
        $name = trim((string) $name);
        if ($name === '') {
            continue;
        }
        if (mb_strlen($name) > 40) {
            return 'Keep component names under 40 characters.';
        }
        $lower = mb_strtolower($name);
        if (isset($names[$lower])) {
            return 'Two components are called ' . $name . '. Give each a different name.';
        }
        $names[$lower] = true;
        $share = trim((string) ($in['comp_share'][$i] ?? ''));
        if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $share)) {
            return 'Give ' . $name . ' a share between 0 and 100.';
        }
        $active = !empty($in['comp_active'][$i]);
        $key = preg_replace('/[^a-z0-9]+/', '_', $lower) ?: 'c' . $i;
        $key = trim($key, '_') ?: 'c' . $i;
        $components[] = ['key' => $key, 'name' => $name, 'share' => (float) $share, 'pension' => !empty($in['comp_pension'][$i]),
            'nhf' => !empty($in['comp_nhf'][$i]), 'active' => $active];
        if ($active) {
            $total += (float) $share;
        }
    }
    if (!array_filter($components, fn ($c) => $c['active'])) {
        return 'Keep at least one salary component switched on.';
    }
    if (abs($total - 100) > 0.001) {
        return 'The shares of the components that are on must add up to 100% (they add up to ' . rtrim(rtrim(number_format($total, 2), '0'), '.') . '%).';
    }
    $r['components'] = $components;
    $r['statutory_base'] = ($in['statutory_base'] ?? '') === 'gross' ? 'gross' : 'components';

    foreach (['pension_pct' => 20, 'employer_pension_pct' => 30, 'nhf_pct' => 10, 'nhis_pct' => 20, 'nsitf_pct' => 10, 'itf_pct' => 10, 'rent_relief_pct' => 100, 'max_penalty_pct' => 100] as $name => $max) {
        $v = $pct($name, (float) $max);
        if ($v === null) {
            return 'Check the rate for ' . str_replace(['_pct', '_'], ['', ' '], $name) . ' (a number up to ' . $max . ').';
        }
        $r[$name] = $v;
    }
    foreach (['pension_on', 'nhf_on', 'nhis_on', 'nsitf_on', 'itf_on', 'paye_on', 'overdue_task_on'] as $name) {
        $r[$name] = !empty($in[$name]);
    }
    foreach (['rent_relief_cap_naira', 'late_naira', 'absence_naira', 'overdue_task_naira'] as $name) {
        $v = $naira($name);
        if ($v === null) {
            return 'Check the amount for ' . str_replace(['_naira', '_'], ['', ' '], $name) . '.';
        }
        $r[$name] = $v;
    }
    $grace = trim((string) ($in['late_grace_minutes'] ?? ''));
    if (!preg_match('/^\d{1,2}$/', $grace)) {
        return 'The grace period is a number of minutes (0 to 99).';
    }
    $r['late_grace_minutes'] = (int) $grace;
    $start = trim((string) ($in['work_start'] ?? '07:45'));
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start)) {
        return 'Enter the time work starts, like 07:45.';
    }
    $r['work_start'] = $start;
    $r['absence_rule'] = ($in['absence_rule'] ?? '') === 'fixed' ? 'fixed' : 'day_pay';

    // Tax bands: each ends above the one before; the last has no limit.
    $bands = [];
    $prev = 0;
    $tops = array_values((array) ($in['band_to'] ?? []));
    foreach (array_values((array) ($in['band_rate'] ?? [])) as $i => $rate) {
        $rate = trim((string) $rate);
        $top = trim((string) ($tops[$i] ?? ''));
        if ($rate === '' && $top === '') {
            continue;
        }
        if (!preg_match('/^\d{1,2}(\.\d{1,2})?$/', $rate)) {
            return 'Each tax band needs a rate between 0 and 99%.';
        }
        if ($top === '') {
            $bands[] = [null, (float) $rate];
            break;
        }
        $k = staff_parse_naira($top);
        if ($k === null || intdiv($k, 100) <= $prev) {
            return 'Each tax band must end above the one before it.';
        }
        $prev = intdiv($k, 100);
        $bands[] = [$prev, (float) $rate];
    }
    if (!$bands || end($bands)[0] !== null) {
        return 'Leave the last tax band’s “up to” empty: it covers everything above the band before it.';
    }
    $r['tax_bands'] = $bands;

    foreach (['penalty_categories', 'bonus_types'] as $name) {
        if (!isset($in[$name])) {
            continue;
        }
        $out = [];
        foreach (preg_split('/\r?\n|,/', (string) $in[$name]) as $item) {
            $item = trim($item);
            if ($item !== '' && mb_strlen($item) <= 40 && !in_array($item, $out, true)) {
                $out[] = $item;
            }
        }
        $r[$name] = $out;
    }
    if (!$r['penalty_categories'] || !$r['bonus_types']) {
        return 'Keep at least one penalty category and one bonus type.';
    }
    $r['confirmed'] = !empty($in['confirmed']);

    staff_acct_write_setting('payroll', $r);
    staff_audit('payroll.rates_changed', $session['user_id'], 'settings', 'payroll', ['before' => $before, 'after' => $r]);
    if ($r !== $before) {
        staff_payroll_reset_open('draft');
    }
    return null;
}

// ---- The calculation (no database) ----------------------------------------------------------------

/** A person's salary split into components: their own amounts if they add up to the salary, otherwise the shares. */
function staff_payroll_split(int $gross, array $rates, ?array $own = null): array
{
    $active = array_values(array_filter($rates['components'], fn ($c) => $c['active']));
    if ($own) {
        $mine = [];
        foreach ($active as $c) {
            $mine[$c['key']] = max(0, (int) ($own[$c['key']] ?? 0));
        }
        if (array_sum($mine) === $gross) {
            return $mine;
        }
    }
    $out = [];
    foreach ($active as $c) {
        $out[$c['key']] = (int) floor($gross * $c['share'] / 100);
    }
    if ($active) {
        $out[$active[0]['key']] += $gross - array_sum($out); // rounding to the first component
    }
    return $out;
}

/** Tax on a year's taxable income, band by band (kobo). */
function staff_payroll_annual_tax(int $taxableKobo, array $bands): int
{
    $tax = 0.0;
    $prev = 0;
    foreach ($bands as [$upTo, $rate]) {
        $top = $upTo === null ? PHP_INT_MAX : (int) $upTo * 100;
        $slice = min($taxableKobo, $top) - $prev;
        if ($slice > 0) {
            $tax += $slice * (float) $rate / 100;
        }
        if ($taxableKobo <= $top) {
            break;
        }
        $prev = $top;
    }
    return (int) round($tax);
}

/**
 * Stages 1 and 2 for one person. $profile: components (own split), switched_off [item => reason], annual_rent_kobo.
 * Returns the item fields plus 'statutory' and 'tax' working for the payslip.
 */
function staff_payroll_statutory(int $gross, array $rates, array $profile = []): array
{
    $split = staff_payroll_split($gross, $rates, $profile['components'] ?? null);
    $off = array_keys($profile['switched_off'] ?? []);
    $byKey = [];
    foreach ($rates['components'] as $c) {
        $byKey[$c['key']] = $c;
    }
    if ($rates['statutory_base'] === 'gross') {
        $pensionBase = $gross;
        $nhfBase = $gross;
    } else {
        $pensionBase = 0;
        $nhfBase = 0;
        foreach ($split as $key => $amount) {
            $pensionBase += !empty($byKey[$key]['pension']) ? $amount : 0;
            $nhfBase += !empty($byKey[$key]['nhf']) ? $amount : 0;
        }
    }
    $pct = fn (int $base, float $p) => (int) round($base * $p / 100);
    $pensionOn = $rates['pension_on'] && !in_array('pension', $off, true);
    $pension = $pensionOn ? $pct($pensionBase, (float) $rates['pension_pct']) : 0;
    $employerPension = $pensionOn ? $pct($pensionBase, (float) $rates['employer_pension_pct']) : 0;
    $nhf = $rates['nhf_on'] && !in_array('nhf', $off, true) ? $pct($nhfBase, (float) $rates['nhf_pct']) : 0;
    $nhis = $rates['nhis_on'] && !in_array('nhis', $off, true) ? $pct($gross, (float) $rates['nhis_pct']) : 0;
    $nsitf = $rates['nsitf_on'] ? $pct($gross, (float) $rates['nsitf_pct']) : 0;
    $itf = $rates['itf_on'] ? $pct($gross, (float) $rates['itf_pct']) : 0;

    $annualRent = max(0, (int) ($profile['annual_rent_kobo'] ?? 0));
    $rentRelief = min((int) round($annualRent * (float) $rates['rent_relief_pct'] / 100), (int) $rates['rent_relief_cap_naira'] * 100);
    $taxable = max(0, $gross * 12 - ($pension + $nhf + $nhis) * 12 - $rentRelief);
    $annualTax = $rates['paye_on'] ? staff_payroll_annual_tax($taxable, $rates['tax_bands']) : 0;
    $tax = (int) round($annualTax / 12);

    $breakdown = [];
    foreach ($split as $key => $amount) {
        $breakdown[] = ['name' => $byKey[$key]['name'] ?? $key, 'monthly' => $amount];
    }
    return [
        'gross_kobo' => $gross, 'pension_kobo' => $pension, 'nhf_kobo' => $nhf, 'nhis_kobo' => $nhis,
        'employer_pension_kobo' => $employerPension, 'nsitf_kobo' => $nsitf, 'itf_kobo' => $itf, 'tax_kobo' => $tax,
        'statutory' => ['breakdown' => $breakdown, 'off' => $profile['switched_off'] ?? [], 'pension_base' => $pensionBase, 'nhf_base' => $nhfBase],
        'tax' => ['annual_gross' => $gross * 12, 'rent_relief' => $rentRelief, 'taxable' => $taxable, 'annual_tax' => $annualTax, 'paye_on' => (bool) $rates['paye_on']],
    ];
}

/** Monday to Friday in the month. */
function staff_payroll_working_days(string $period): int
{
    $d = new DateTimeImmutable($period . '-01');
    $n = 0;
    for ($i = 0, $days = (int) $d->format('t'); $i < $days; $i++) {
        if ((int) $d->modify("+$i day")->format('N') <= 5) {
            $n++;
        }
    }
    return $n;
}

/**
 * Stage 3 for one person. $in: pay_after_tax, gross, late_days, absent_days, working_days, carried,
 * adjustments [kind, category, amount_kobo, reason], loans [id, kind, instalment_kobo, balance_kobo],
 * late_tasks [titles] (missed tasks due this month).
 */
function staff_payroll_defaults(array $in, array $rates): array
{
    $late = max(0, (int) $in['late_days']) * (int) $rates['late_naira'] * 100;
    $dayPay = $in['working_days'] > 0 ? (int) round($in['gross'] / $in['working_days']) : 0;
    $absentDays = max(0, (int) $in['absent_days']);
    $absence = $rates['absence_rule'] === 'fixed' ? $absentDays * (int) $rates['absence_naira'] * 100 : $absentDays * $dayPay;
    // Runs calculated before Stage 8 kept rates without this rule: treat it as off for them.
    $lateTasks = !empty($rates['overdue_task_on']) ? array_values((array) ($in['late_tasks'] ?? [])) : [];
    $taskFine = count($lateTasks) * (int) ($rates['overdue_task_naira'] ?? 0) * 100;
    $byCategory = [];
    $waived = 0;
    $bonuses = [];
    foreach ($in['adjustments'] as $a) {
        $amount = (int) $a['amount_kobo'];
        if ($a['kind'] === 'penalty') {
            $cat = (string) ($a['category'] ?: 'Other');
            $byCategory[$cat] = ($byCategory[$cat] ?? 0) + $amount;
        } elseif ($a['kind'] === 'waiver') {
            $waived += $amount;
        } elseif ($a['kind'] === 'bonus') {
            $bonuses[] = ['type' => (string) ($a['category'] ?: 'Bonus'), 'amount' => $amount, 'reason' => (string) $a['reason']];
        }
    }
    $manual = array_sum($byCategory);
    $carried = max(0, (int) $in['carried']);
    $before = $late + $absence + $taskFine + $manual + $carried;
    $waivedUsed = min($waived, $before);
    $total = $before - $waivedUsed;
    $cap = (int) floor(max(0, (int) $in['pay_after_tax']) * (float) $rates['max_penalty_pct'] / 100);
    $applied = min($total, $cap);
    $carryForward = $total - $applied;

    // Loans and advances come off what is left, never below nothing.
    $left = max(0, (int) $in['pay_after_tax'] - $applied);
    $loanLines = [];
    foreach ($in['loans'] as $l) {
        $take = min((int) $l['instalment_kobo'], (int) $l['balance_kobo'], $left);
        if ($take > 0) {
            $loanLines[] = ['loan_id' => $l['id'], 'kind' => $l['kind'], 'amount' => $take, 'balance_after' => (int) $l['balance_kobo'] - $take];
            $left -= $take;
        }
    }
    $loans = array_sum(array_column($loanLines, 'amount'));
    $bonus = array_sum(array_column($bonuses, 'amount'));
    $cats = [];
    foreach ($byCategory as $name => $amount) {
        $cats[] = ['name' => $name, 'amount' => $amount];
    }
    return [
        'penalties_kobo' => $applied, 'carry_forward_kobo' => $carryForward, 'loans_kobo' => $loans, 'bonus_kobo' => $bonus,
        'net_kobo' => (int) $in['pay_after_tax'] - $applied - $loans + $bonus,
        'defaults' => [
            'days' => ['late' => (int) $in['late_days'], 'absent' => $absentDays, 'working' => (int) $in['working_days']],
            'late' => $late, 'absence' => $absence, 'day_pay' => $dayPay, 'by_category' => $cats, 'carried' => $carried,
            'tasks' => $taskFine, 'task_titles' => array_slice($lateTasks, 0, 5), 'task_count' => count($lateTasks),
            'waived' => $waivedUsed, 'total' => $total, 'cap' => $cap, 'carry_forward' => $carryForward,
            'bonuses' => $bonuses, 'loans' => $loanLines,
        ],
    ];
}

// ---- Who is paid ------------------------------------------------------------------------------------

function staff_payroll_label(string $period): string
{
    return date('F Y', strtotime($period . '-01'));
}

function staff_payroll_period_ok(string $period): bool
{
    return (bool) preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $period);
}

function staff_payroll_profile(string $employeeId): array
{
    $p = staff_one('SELECT * FROM payroll_profiles WHERE employee_id = ?', [$employeeId]);
    return [
        'on_payroll' => $p ? (int) $p['on_payroll'] === 1 : true,
        'tin' => $p['tin'] ?? null, 'rsa_pin' => $p['rsa_pin'] ?? null, 'pfa' => $p['pfa'] ?? null,
        'annual_rent_kobo' => (int) ($p['annual_rent_kobo'] ?? 0),
        'components' => json_decode((string) ($p['components'] ?? ''), true) ?: null,
        'switched_off' => json_decode((string) ($p['switched_off'] ?? ''), true) ?: [],
        'updated_at' => $p['updated_at'] ?? null,
    ];
}

/** Everyone on the month's payroll: active staff with a salary who started by the month's end (as Nazareth). */
function staff_payroll_staff_for(string $period): array
{
    $end = date('Y-m-t', strtotime($period . '-01'));
    $rows = staff_all("SELECT e.*, p.on_payroll FROM employees e LEFT JOIN payroll_profiles p ON p.employee_id = e.id
        WHERE e.deleted_at IS NULL AND e.active = 1 AND e.salary_kobo > 0 AND (e.hire_date IS NULL OR e.hire_date <= ?)
        ORDER BY e.employee_code", [$end]);
    return array_values(array_filter($rows, fn ($r) => $r['on_payroll'] === null || (int) $r['on_payroll'] === 1));
}

function staff_payroll_held_reason(array $employee): ?string
{
    if (empty($employee['bank_account_enc'])) {
        return 'No bank details';
    }
    if (empty($employee['bank_verified_at'])) {
        return 'Bank details not yet verified';
    }
    return null;
}

// ---- Runs -------------------------------------------------------------------------------------------

function staff_payroll_run(string $period): ?array
{
    $run = staff_one('SELECT * FROM payroll_runs WHERE period = ?', [$period]);
    if ($run) {
        $run['rates_used'] = json_decode((string) $run['rates'], true) ?: null;
        $run['preparers'] = json_decode((string) $run['preparer_ids'], true) ?: [];
    }
    return $run;
}

function staff_payroll_runs(): array
{
    $runs = staff_all('SELECT r.*, (SELECT COUNT(*) FROM payroll_items i WHERE i.run_id = r.id) AS staff_count,
        (SELECT SUM(i.net_kobo) FROM payroll_items i WHERE i.run_id = r.id) AS net_total,
        (SELECT SUM(i.gross_kobo) FROM payroll_items i WHERE i.run_id = r.id) AS gross_total
        FROM payroll_runs r ORDER BY r.period DESC');
    return $runs;
}

function staff_payroll_items(string $runId): array
{
    $rows = staff_all('SELECT i.*, e.full_name, e.employee_code, e.position, e.user_id, e.bank_last4,
        (SELECT COUNT(*) FROM salary_payments p WHERE p.item_id = i.id AND p.status = \'success\') AS paid,
        (SELECT COUNT(*) FROM salary_payments p WHERE p.item_id = i.id AND p.status = \'pending\') AS waiting
        FROM payroll_items i JOIN employees e ON e.id = i.employee_id WHERE i.run_id = ? ORDER BY e.full_name', [$runId]);
    foreach ($rows as &$r) {
        $r['detail'] = json_decode((string) $r['detail'], true) ?: [];
    }
    return $rows;
}

function staff_payroll_totals(array $items): array
{
    $t = ['staff' => 0, 'held' => 0, 'gross' => 0, 'pension' => 0, 'nhf' => 0, 'nhis' => 0, 'statutory' => 0, 'employer_pension' => 0,
        'nsitf' => 0, 'itf' => 0, 'tax' => 0, 'penalties' => 0, 'carry' => 0, 'loans' => 0, 'bonus' => 0, 'net' => 0, 'net_payable' => 0];
    foreach ($items as $i) {
        $t['staff']++;
        $t['held'] += (int) $i['held'];
        $t['gross'] += (int) $i['gross_kobo'];
        $t['pension'] += (int) $i['pension_kobo'];
        $t['nhf'] += (int) $i['nhf_kobo'];
        $t['nhis'] += (int) $i['nhis_kobo'];
        $t['employer_pension'] += (int) $i['employer_pension_kobo'];
        $t['nsitf'] += (int) $i['nsitf_kobo'];
        $t['itf'] += (int) $i['itf_kobo'];
        $t['tax'] += (int) $i['tax_kobo'];
        $t['penalties'] += (int) $i['penalties_kobo'];
        $t['carry'] += (int) $i['carry_forward_kobo'];
        $t['loans'] += (int) $i['loans_kobo'];
        $t['bonus'] += (int) $i['bonus_kobo'];
        $t['net'] += (int) $i['net_kobo'];
        $t['net_payable'] += (int) $i['held'] ? 0 : (int) $i['net_kobo'];
    }
    $t['statutory'] = $t['pension'] + $t['nhf'] + $t['nhis'];
    return $t;
}

function staff_payroll_start(array $session, string $period)
{
    if (!staff_payroll_period_ok($period)) {
        return ['error' => 'Choose a month.'];
    }
    if ($period > date('Y-m')) {
        return ['error' => 'You can’t start a month that hasn’t begun.'];
    }
    if (staff_payroll_run($period)) {
        return ['error' => staff_payroll_label($period) . ' already has a payroll run.'];
    }
    staff_insert('payroll_runs', [
        'id' => staff_uuid(), 'period' => $period, 'status' => 'draft', 'preparer_ids' => '[]',
        'created_by' => $session['user_id'], 'created_at' => staff_now(), 'updated_at' => staff_now(),
    ]);
    staff_audit('payroll.run_started', $session['user_id'], 'payroll_run', $period);
    return staff_payroll_run($period);
}

/** Carry-forward from the last approved run before this month. */
function staff_payroll_carried(string $period): array
{
    $prev = staff_value("SELECT id FROM payroll_runs WHERE period < ? AND status IN ('approved','paid','locked') ORDER BY period DESC LIMIT 1", [$period]);
    if (!$prev) {
        return [];
    }
    $out = [];
    foreach (staff_all('SELECT employee_id, carry_forward_kobo FROM payroll_items WHERE run_id = ?', [$prev]) as $r) {
        $out[$r['employee_id']] = (int) $r['carry_forward_kobo'];
    }
    return $out;
}

/** Active loans for someone in a month, with what is still owed before this run. */
function staff_payroll_loans_due(string $employeeId, string $period, ?string $runId = null): array
{
    $loans = staff_all("SELECT * FROM staff_loans WHERE employee_id = ? AND status = 'active' AND start_period <= ? ORDER BY created_at", [$employeeId, $period]);
    $out = [];
    foreach ($loans as $l) {
        $repaid = (int) staff_value("SELECT COALESCE(SUM(x.amount_kobo), 0) FROM payroll_loan_repayments x JOIN payroll_runs r ON r.id = x.run_id
            WHERE x.loan_id = ? AND r.status IN ('approved','paid','locked')" . ($runId ? ' AND x.run_id <> ?' : ''), $runId ? [$l['id'], $runId] : [$l['id']]);
        $balance = (int) $l['principal_kobo'] - $repaid;
        if ($balance > 0) {
            $out[] = ['id' => $l['id'], 'kind' => $l['kind'], 'instalment_kobo' => (int) $l['instalment_kobo'], 'balance_kobo' => $balance];
        }
    }
    return $out;
}

/**
 * Work out every person's figures up to a stage (1, 2 or 3) with the given rates.
 * Returns [employee_id => item fields + detail].
 */
function staff_payroll_compute(array $run, array $rates, int $stage): array
{
    $period = $run['period'];
    $out = [];
    $carried = $stage >= 3 ? staff_payroll_carried($period) : [];
    $days = [];
    $adjustments = [];
    if ($stage >= 3) {
        $days = staff_payroll_days($period);
        foreach (staff_all('SELECT * FROM payroll_adjustments WHERE period = ? ORDER BY created_at', [$period]) as $a) {
            $adjustments[$a['employee_id']][] = $a;
        }
    }
    $working = staff_payroll_working_days($period);
    $lateTasks = $stage >= 3 ? staff_task_late_for_payroll($period) : [];
    foreach (staff_payroll_staff_for($period) as $e) {
        $profile = staff_payroll_profile($e['id']);
        $s = staff_payroll_statutory((int) $e['salary_kobo'], $rates, $profile);
        $held = staff_payroll_held_reason($e);
        $item = [
            'employee_id' => $e['id'], 'held' => $held ? 1 : 0, 'held_reason' => $held,
            'gross_kobo' => $s['gross_kobo'], 'pension_kobo' => $s['pension_kobo'], 'nhf_kobo' => $s['nhf_kobo'], 'nhis_kobo' => $s['nhis_kobo'],
            'employer_pension_kobo' => $s['employer_pension_kobo'], 'nsitf_kobo' => $s['nsitf_kobo'], 'itf_kobo' => $s['itf_kobo'],
            'tax_kobo' => $stage >= 2 ? $s['tax_kobo'] : 0,
            'penalties_kobo' => 0, 'carry_forward_kobo' => 0, 'loans_kobo' => 0, 'bonus_kobo' => 0,
            'detail' => ['statutory' => $s['statutory']] + ($stage >= 2 ? ['tax' => $s['tax']] : []),
        ];
        $afterTax = $item['gross_kobo'] - $item['pension_kobo'] - $item['nhf_kobo'] - $item['nhis_kobo'] - $item['tax_kobo'];
        $item['net_kobo'] = $afterTax;
        if ($stage >= 3) {
            $d = staff_payroll_defaults([
                'pay_after_tax' => $afterTax, 'gross' => $item['gross_kobo'], 'working_days' => $working,
                'late_days' => (int) ($days[$e['id']]['late_days'] ?? 0), 'absent_days' => (int) ($days[$e['id']]['absent_days'] ?? 0),
                'carried' => $carried[$e['id']] ?? 0, 'adjustments' => $adjustments[$e['id']] ?? [], 'late_tasks' => $lateTasks[$e['id']] ?? [],
                'loans' => staff_payroll_loans_due($e['id'], $period, $run['id']),
            ], $rates);
            $item['penalties_kobo'] = $d['penalties_kobo'];
            $item['carry_forward_kobo'] = $d['carry_forward_kobo'];
            $item['loans_kobo'] = $d['loans_kobo'];
            $item['bonus_kobo'] = $d['bonus_kobo'];
            $item['net_kobo'] = $d['net_kobo'];
            $item['detail']['defaults'] = $d['defaults'];
        }
        $item['detail']['pay_after_tax'] = $afterTax;
        $out[$e['id']] = $item;
    }
    return $out;
}

const STAFF_PAYROLL_STAGE_FIELDS = [
    1 => ['gross_kobo', 'pension_kobo', 'nhf_kobo', 'nhis_kobo', 'employer_pension_kobo', 'nsitf_kobo', 'itf_kobo', 'held', 'held_reason'],
    2 => ['tax_kobo'],
    3 => ['penalties_kobo', 'carry_forward_kobo', 'loans_kobo', 'bonus_kobo', 'net_kobo'],
];

/** Do the stored figures still match a fresh calculation up to this stage? */
function staff_payroll_still_current(array $run, int $stage): bool
{
    $rates = $run['rates_used'] ?? null;
    if (!$rates) {
        return false;
    }
    $fresh = staff_payroll_compute($run, $rates, $stage);
    $stored = [];
    foreach (staff_all('SELECT * FROM payroll_items WHERE run_id = ?', [$run['id']]) as $i) {
        $stored[$i['employee_id']] = $i;
    }
    if (count($fresh) !== count($stored) || array_diff_key($fresh, $stored)) {
        return false;
    }
    foreach ($fresh as $id => $f) {
        for ($s = 1; $s <= $stage; $s++) {
            foreach (STAFF_PAYROLL_STAGE_FIELDS[$s] as $field) {
                if ((string) $f[$field] !== (string) $stored[$id][$field]) {
                    return false;
                }
            }
        }
    }
    return true;
}

function staff_payroll_add_preparer(array $run, string $userId): void
{
    $ids = $run['preparers'];
    if (!in_array($userId, $ids, true)) {
        $ids[] = $userId;
        staff_run('UPDATE payroll_runs SET preparer_ids = ? WHERE id = ?', [json_encode($ids), $run['id']]);
    }
}

/** Calculate a stage. Returns an error message, or null. */
function staff_payroll_calculate(array $session, string $period, int $stage): ?string
{
    $run = staff_payroll_run($period);
    if (!$run || !in_array($run['status'], STAFF_PAYROLL_OPEN, true)) {
        return 'This month’s payroll is already approved, so it can’t be recalculated.';
    }
    $need = [1 => 'draft', 2 => 'statutory_reviewed', 3 => 'tax_reviewed'][$stage] ?? null;
    if ($need === null) {
        return 'Unknown stage.';
    }
    if (array_search($run['status'], STAFF_PAYROLL_ORDER, true) < array_search($need, STAFF_PAYROLL_ORDER, true)) {
        return 'Review stage ' . ($stage - 1) . ' first.';
    }
    $rates = $stage === 1 ? staff_payroll_rates() : ($run['rates_used'] ?? staff_payroll_rates());
    $items = staff_payroll_compute($run, $rates, $stage);
    if (!$items) {
        return 'Nobody is on the payroll for ' . staff_payroll_label($period) . '. Check staff salaries, start dates and the “on payroll” setting.';
    }
    $pdo = staff_db();
    $pdo->beginTransaction();
    try {
        $now = staff_now();
        if ($stage === 1) {
            staff_run('DELETE FROM payroll_loan_repayments WHERE run_id = ?', [$run['id']]);
            staff_run('DELETE FROM payroll_items WHERE run_id = ?', [$run['id']]);
            foreach ($items as $i) {
                staff_insert('payroll_items', ['id' => staff_uuid(), 'run_id' => $run['id']] + array_diff_key($i, ['detail' => 1]) + ['detail' => json_encode($i['detail'], JSON_UNESCAPED_UNICODE)]);
            }
            staff_run('UPDATE payroll_runs SET status = ?, rates = ?, statutory_calc_at = ?, statutory_by = NULL, statutory_at = NULL, tax_calc_at = NULL, tax_by = NULL, tax_at = NULL,
                defaults_calc_at = NULL, defaults_by = NULL, defaults_at = NULL, sent_back_note = NULL, updated_at = ? WHERE id = ?',
                ['draft', json_encode($rates, JSON_UNESCAPED_UNICODE), $now, $now, $run['id']]);
        } else {
            $stored = [];
            foreach (staff_all('SELECT id, employee_id FROM payroll_items WHERE run_id = ?', [$run['id']]) as $r) {
                $stored[$r['employee_id']] = $r['id'];
            }
            if (array_diff_key($items, $stored) || array_diff_key($stored, $items)) {
                $pdo->rollBack();
                return 'Staff on the payroll have changed since stage 1. Calculate stage 1 again.';
            }
            if ($stage === 3) {
                staff_run('DELETE FROM payroll_loan_repayments WHERE run_id = ?', [$run['id']]);
            }
            foreach ($items as $empId => $i) {
                $fields = $stage === 2 ? ['tax_kobo', 'net_kobo'] : ['penalties_kobo', 'carry_forward_kobo', 'loans_kobo', 'bonus_kobo', 'net_kobo'];
                $set = [];
                $params = [];
                foreach ($fields as $f) {
                    $set[] = "$f = ?";
                    $params[] = $i[$f];
                }
                $params[] = json_encode($i['detail'], JSON_UNESCAPED_UNICODE);
                $params[] = $stored[$empId];
                staff_run('UPDATE payroll_items SET ' . implode(', ', $set) . ', detail = ? WHERE id = ?', $params);
                foreach ($i['detail']['defaults']['loans'] ?? [] as $l) {
                    staff_insert('payroll_loan_repayments', ['id' => staff_uuid(), 'loan_id' => $l['loan_id'], 'run_id' => $run['id'], 'item_id' => $stored[$empId], 'amount_kobo' => $l['amount']]);
                }
            }
            if ($stage === 2) {
                staff_run('UPDATE payroll_runs SET status = ?, tax_calc_at = ?, tax_by = NULL, tax_at = NULL, defaults_calc_at = NULL, defaults_by = NULL, defaults_at = NULL, updated_at = ? WHERE id = ?',
                    ['statutory_reviewed', $now, $now, $run['id']]);
            } else {
                staff_run('UPDATE payroll_runs SET status = ?, defaults_calc_at = ?, defaults_by = NULL, defaults_at = NULL, updated_at = ? WHERE id = ?',
                    ['tax_reviewed', $now, $now, $run['id']]);
            }
        }
        staff_payroll_add_preparer(staff_payroll_run($period), $session['user_id']);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    staff_audit('payroll.stage_calculated', $session['user_id'], 'payroll_run', $period, ['stage' => $stage, 'staff' => count($items)]);
    return null;
}

/** Mark a calculated stage as reviewed. Returns an error message, or null. */
function staff_payroll_review(array $session, string $period, int $stage): ?string
{
    $run = staff_payroll_run($period);
    $need = [1 => ['draft', 'statutory_calc_at', 'statutory_reviewed', 'statutory'], 2 => ['statutory_reviewed', 'tax_calc_at', 'tax_reviewed', 'tax'],
        3 => ['tax_reviewed', 'defaults_calc_at', 'defaults_reviewed', 'defaults']][$stage] ?? null;
    if (!$run || !$need) {
        return 'That payroll run no longer exists.';
    }
    [$status, $calcField, $next, $prefix] = $need;
    if ($run['status'] !== $status || empty($run[$calcField])) {
        return 'Calculate stage ' . $stage . ' before reviewing it.';
    }
    if (!staff_payroll_still_current($run, $stage)) {
        return $stage === 3
            ? 'Late days, absences, missed tasks, penalties, bonuses or loans have changed since you calculated. Press Calculate again.'
            : 'Salaries, staff or bank details have changed since you calculated. Press Calculate again.';
    }
    $now = staff_now();
    staff_run("UPDATE payroll_runs SET status = ?, {$prefix}_by = ?, {$prefix}_at = ?, updated_at = ? WHERE id = ?", [$next, $session['user_id'], $now, $now, $run['id']]);
    staff_payroll_add_preparer($run, $session['user_id']);
    staff_audit('payroll.stage_reviewed', $session['user_id'], 'payroll_run', $period, ['stage' => $stage]);
    if ($stage === 3) {
        $run = staff_payroll_run($period);
        $approvers = array_filter(staff_users_with_roles(['ceo', 'finance_officer']), fn ($id) => !in_array($id, $run['preparers'], true));
        staff_notify(array_values($approvers), staff_payroll_label($period) . ' payroll is waiting for approval', 'All three stages have been calculated and reviewed.', '/payroll/' . $period);
    }
    return null;
}

/**
 * Something changed (rates, a person's payroll details, days, adjustments): open runs go back so the
 * figures are calculated again. 'draft' sends them to the start; 'tax_reviewed' only redoes stage 3.
 */
function staff_payroll_reset_open(string $to, ?array $periods = null): void
{
    $runs = staff_all("SELECT * FROM payroll_runs WHERE status IN ('draft','statutory_reviewed','tax_reviewed','defaults_reviewed')");
    foreach ($runs as $r) {
        if ($periods !== null && !in_array($r['period'], $periods, true)) {
            continue;
        }
        if ($to === 'draft') {
            staff_run('UPDATE payroll_runs SET status = ?, statutory_by = NULL, statutory_at = NULL, tax_calc_at = NULL, tax_by = NULL, tax_at = NULL,
                defaults_calc_at = NULL, defaults_by = NULL, defaults_at = NULL, updated_at = ? WHERE id = ?', ['draft', staff_now(), $r['id']]);
        } elseif (array_search($r['status'], STAFF_PAYROLL_ORDER, true) >= array_search('tax_reviewed', STAFF_PAYROLL_ORDER, true)) {
            staff_run('UPDATE payroll_runs SET status = ?, defaults_calc_at = NULL, defaults_by = NULL, defaults_at = NULL, updated_at = ? WHERE id = ?', ['tax_reviewed', staff_now(), $r['id']]);
        }
    }
}

/** Which stage figures can be shown for this run (0 = none yet). */
function staff_payroll_stage_shown(array $run): int
{
    if (in_array($run['status'], STAFF_PAYROLL_FINAL, true) || !empty($run['defaults_calc_at'])) {
        return 3;
    }
    if (!empty($run['tax_calc_at'])) {
        return 2;
    }
    return !empty($run['statutory_calc_at']) ? 1 : 0;
}

// ---- Days, adjustments, per-person details ------------------------------------------------------------

/**
 * Where a month's late and absent days come from: the attendance register once anyone has clocked
 * in that month, otherwise the days typed in on the payroll page (months before attendance began).
 */
function staff_payroll_days_from_register(string $period): bool
{
    return (bool) staff_value('SELECT 1 FROM attendance WHERE work_date BETWEEN ? AND ? AND clock_in IS NOT NULL LIMIT 1',
        [$period . '-01', date('Y-m-t', strtotime($period . '-01'))]);
}

/** Late and absent days for a month: [employee_id => ['late_days' => n, 'absent_days' => n]]. */
function staff_payroll_days(string $period): array
{
    if (staff_payroll_days_from_register($period)) {
        return staff_att_days_for_payroll($period);
    }
    $days = [];
    foreach (staff_all('SELECT * FROM payroll_days WHERE period = ?', [$period]) as $d) {
        $days[$d['employee_id']] = $d;
    }
    return $days;
}

/** Late and absent days for a month typed in by hand: [employee_id => [late, absent]]. */
function staff_payroll_save_days(array $session, string $period, array $late, array $absent): ?string
{
    $run = staff_payroll_run($period);
    if ($run && !in_array($run['status'], STAFF_PAYROLL_OPEN, true)) {
        return 'This month is approved. Enter changes for next month.';
    }
    if (staff_payroll_days_from_register($period)) {
        return 'This month’s days come from the attendance register. Correct them there.';
    }
    $max = (int) (new DateTimeImmutable($period . '-01'))->format('t');
    $changed = false;
    foreach ($late as $empId => $l) {
        $l = trim((string) $l);
        $a = trim((string) ($absent[$empId] ?? '0'));
        if (!preg_match('/^\d{1,2}$/', $l === '' ? '0' : $l) || !preg_match('/^\d{1,2}$/', $a === '' ? '0' : $a) || (int) $l > $max || (int) $a > $max) {
            return 'Days must be whole numbers no bigger than the days in the month.';
        }
        if (!staff_employee((string) $empId)) {
            continue;
        }
        $old = staff_one('SELECT * FROM payroll_days WHERE period = ? AND employee_id = ?', [$period, $empId]);
        if ($old && (int) $old['late_days'] === (int) $l && (int) $old['absent_days'] === (int) $a) {
            continue;
        }
        if (!$old && (int) $l === 0 && (int) $a === 0) {
            continue;
        }
        staff_run('DELETE FROM payroll_days WHERE period = ? AND employee_id = ?', [$period, $empId]);
        staff_insert('payroll_days', ['period' => $period, 'employee_id' => $empId, 'late_days' => (int) $l, 'absent_days' => (int) $a, 'updated_by' => $session['user_id'], 'updated_at' => staff_now()]);
        $changed = true;
    }
    if ($changed) {
        staff_audit('payroll.days_saved', $session['user_id'], 'payroll_run', $period);
        staff_payroll_reset_open('tax_reviewed', [$period]);
    }
    return null;
}

function staff_payroll_add_adjustment(array $session, string $period, array $in)
{
    $kind = (string) ($in['kind'] ?? '');
    if (!in_array($kind, ['penalty', 'waiver', 'bonus'], true)) {
        return ['error' => 'Choose penalty, waiver or bonus.'];
    }
    $employee = staff_employee((string) ($in['employee_id'] ?? ''));
    if (!$employee) {
        return ['error' => 'Choose the staff member.'];
    }
    if (!in_array($employee['id'], array_column(staff_payroll_staff_for($period), 'id'), true)) {
        return ['error' => $employee['full_name'] . ' isn’t on the payroll for ' . staff_payroll_label($period) . ' (check their salary, start date and “on payroll”).'];
    }
    $amount = staff_parse_naira((string) ($in['amount'] ?? ''));
    if (!$amount || $amount <= 0) {
        return ['error' => 'Enter an amount above zero.'];
    }
    $reason = trim((string) ($in['reason'] ?? ''));
    if (mb_strlen($reason) < 3 || mb_strlen($reason) > 300) {
        return ['error' => 'Give a reason (it shows on the payslip).'];
    }
    $rates = staff_payroll_rates();
    $category = null;
    if ($kind !== 'waiver') {
        $category = trim((string) ($in['category'] ?? ''));
        if (!in_array($category, $kind === 'penalty' ? $rates['penalty_categories'] : $rates['bonus_types'], true)) {
            return ['error' => 'Choose a ' . ($kind === 'penalty' ? 'category' : 'bonus type') . '.'];
        }
    }
    $run = staff_payroll_run($period);
    if ($run && !in_array($run['status'], STAFF_PAYROLL_OPEN, true)) {
        return ['error' => staff_payroll_label($period) . ' is already approved. Enter it for next month.'];
    }
    $id = staff_uuid();
    staff_insert('payroll_adjustments', ['id' => $id, 'period' => $period, 'employee_id' => $employee['id'], 'kind' => $kind, 'category' => $category,
        'amount_kobo' => $amount, 'reason' => $reason, 'by_id' => $session['user_id'], 'created_at' => staff_now()]);
    staff_audit('payroll.adjustment_added', $session['user_id'], 'payroll_adjustment', $id, ['period' => $period, 'kind' => $kind, 'amount' => $amount, 'employee' => $employee['id']]);
    staff_payroll_reset_open('tax_reviewed', [$period]);
    return $id;
}

function staff_payroll_remove_adjustment(array $session, string $id): ?string
{
    $a = staff_one('SELECT * FROM payroll_adjustments WHERE id = ?', [$id]);
    if (!$a) {
        return 'That entry was not found.';
    }
    $run = staff_payroll_run($a['period']);
    if ($run && !in_array($run['status'], STAFF_PAYROLL_OPEN, true)) {
        return 'That month’s payroll is already approved.';
    }
    staff_run('DELETE FROM payroll_adjustments WHERE id = ?', [$id]);
    staff_audit('payroll.adjustment_removed', $session['user_id'], 'payroll_adjustment', $id, $a);
    staff_payroll_reset_open('tax_reviewed', [$a['period']]);
    return null;
}

function staff_payroll_adjustments(string $period): array
{
    return staff_all('SELECT a.*, e.full_name, e.employee_code, u.name AS by_name FROM payroll_adjustments a JOIN employees e ON e.id = a.employee_id
        LEFT JOIN users u ON u.id = a.by_id WHERE a.period = ? ORDER BY a.created_at DESC', [$period]);
}

/** Save a person's payroll details. Switching an item off needs a reason. */
function staff_payroll_save_profile(array $session, array $employee, array $in): ?string
{
    $rates = staff_payroll_rates();
    $before = staff_payroll_profile($employee['id']);
    $clean = fn ($v, int $max) => ($t = trim((string) $v)) === '' ? null : mb_substr($t, 0, $max);
    $tin = $clean($in['tin'] ?? '', 32);
    $rsa = $clean($in['rsa_pin'] ?? '', 32);
    if ($tin !== null && !preg_match('/^[0-9A-Za-z\-]{8,32}$/', $tin)) {
        return 'The TIN should be 8 or more letters and numbers.';
    }
    if ($rsa !== null && !preg_match('/^[Pp][Ee][Nn]\d{12}$/', $rsa)) {
        return 'An RSA PIN looks like PEN followed by 12 numbers.';
    }
    $rent = trim((string) ($in['annual_rent'] ?? '')) === '' ? 0 : staff_parse_naira((string) $in['annual_rent']);
    if ($rent === null || $rent < 0) {
        return 'Check the yearly rent amount.';
    }
    $components = null;
    if (!empty($in['own_split'])) {
        $components = [];
        foreach ($rates['components'] as $c) {
            if (!$c['active']) {
                continue;
            }
            $v = trim((string) ($in['comp'][$c['key']] ?? ''));
            $k = $v === '' ? 0 : staff_parse_naira($v);
            if ($k === null || $k < 0) {
                return 'Check the amount for ' . $c['name'] . '.';
            }
            $components[$c['key']] = $k;
        }
        if (array_sum($components) !== (int) $employee['salary_kobo']) {
            return 'The components add up to ' . staff_naira(array_sum($components), true) . ', but the monthly salary is ' . staff_naira((int) $employee['salary_kobo'], true) . '. Make them match, or untick “Own split”.';
        }
    }
    $off = [];
    foreach (STAFF_PAYROLL_SWITCHABLE as $key => $label) {
        if (!empty($in['off'][$key])) {
            $reason = trim((string) ($in['off_reason'][$key] ?? ''));
            if (mb_strlen($reason) < 5) {
                return 'Say why ' . $label . ' is switched off for this person.';
            }
            $off[$key] = mb_substr($reason, 0, 200);
        }
    }
    $row = [
        'on_payroll' => empty($in['on_payroll']) ? 0 : 1, 'tin' => $tin, 'rsa_pin' => $rsa ? strtoupper($rsa) : null, 'pfa' => $clean($in['pfa'] ?? '', 120),
        'annual_rent_kobo' => $rent, 'components' => $components ? json_encode($components) : null, 'switched_off' => $off ? json_encode($off, JSON_UNESCAPED_UNICODE) : null,
        'updated_by' => $session['user_id'], 'updated_at' => staff_now(),
    ];
    staff_run('DELETE FROM payroll_profiles WHERE employee_id = ?', [$employee['id']]);
    staff_insert('payroll_profiles', ['employee_id' => $employee['id']] + $row);
    staff_audit('payroll.profile_saved', $session['user_id'], 'employee', $employee['id'], ['before' => $before, 'after' => $row]);
    staff_payroll_reset_open('draft');
    return null;
}

/** People in payroll with their details, for the Staff tab. */
function staff_payroll_people(): array
{
    $rows = staff_all('SELECT e.id, e.full_name, e.employee_code, e.position, e.salary_kobo, e.active, e.bank_account_enc, e.bank_verified_at,
        p.on_payroll, p.tin, p.rsa_pin, p.pfa, p.switched_off, p.components
        FROM employees e LEFT JOIN payroll_profiles p ON p.employee_id = e.id WHERE e.deleted_at IS NULL AND e.active = 1 ORDER BY e.full_name');
    foreach ($rows as &$r) {
        $r['held_reason'] = staff_payroll_held_reason($r);
        unset($r['bank_account_enc']);
        $r['off'] = json_decode((string) $r['switched_off'], true) ?: [];
    }
    return $rows;
}
