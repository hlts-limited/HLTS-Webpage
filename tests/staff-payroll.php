<?php
/**
 * Checks for staff app Stage 4: payroll (rates, the three stages, approval by someone else,
 * Paystack in practice mode, paid outside, the books, loans, carry-forward, remittances, payslips).
 *
 *   php tests/staff-payroll.php
 *
 * Command line only. Uses a throwaway SQLite database (deleted afterwards).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
foreach (glob($root . '/storage/test-staffpay-*.sqlite') ?: [] as $old) {
    @unlink($old);
}
$testDb = $root . '/storage/test-staffpay-' . bin2hex(random_bytes(4)) . '.sqlite';
putenv('HLTS_TEST_STAFF_SQLITE=' . $testDb);
register_shutdown_function(fn () => @unlink($testDb));

require $root . '/staffapp/bootstrap.php';

$failures = 0;
$passes = 0;
function check(string $what, bool $ok, $detail = null): void
{
    global $failures, $passes;
    if ($ok) {
        $passes++;
        return;
    }
    $failures++;
    echo "FAIL  $what" . ($detail !== null ? '  ->  ' . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '') . PHP_EOL;
}
function same(string $what, $actual, $expected): void
{
    check($what, $actual === $expected, ['got' => $actual, 'expected' => $expected]);
}

same('uses the throwaway database', staff_db_config()['sqlite_path'] ?? null, $testDb);
staff_db();
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
set_error_handler(function ($no, $str) {
    if (str_contains($str, 'headers already sent') || str_contains($str, 'Cannot modify header')) {
        return true;
    }
    return false;
});

function actor(string $userId): array
{
    $u = staff_find_user($userId);
    return ['user_id' => $userId, 'user' => $u, 'roles' => staff_user_roles($u), 'id' => 'sess-' . $userId, 'verified_at' => staff_now()];
}
function make_user(string $id, string $role): void
{
    staff_insert('users', [
        'id' => $id, 'name' => ucfirst($id) . ' Okafor', 'email' => $id . '@example.test', 'username' => 'u-' . $id, 'display_username' => 'U-' . $id,
        'password_hash' => staff_hash_password('a long test password'), 'role' => $role, 'extra_roles' => null, 'active' => 1,
        'must_change_password' => 0, 'two_factor_enabled' => 0, 'school_id' => null, 'last_login_at' => null,
        'created_at' => staff_now(), 'updated_at' => staff_now(),
    ]);
}
function make_employee(string $id, string $name, int $salaryNaira, ?string $account, ?string $userId = null): void
{
    staff_insert('employees', [
        'id' => $id, 'employee_code' => 'HLTS-' . strtoupper($id), 'user_id' => $userId, 'full_name' => $name, 'email' => null, 'phone' => null,
        'department' => 'Teaching', 'position' => 'Teacher', 'office_role' => 'staff', 'office_id' => null, 'salary_kobo' => $salaryNaira * 100,
        'bank_name_enc' => $account ? staff_encrypt('GTBank') : null, 'bank_account_enc' => $account ? staff_encrypt($account) : null,
        'bank_account_name_enc' => $account ? staff_encrypt(strtoupper($name)) : null, 'bank_code' => $account ? '058' : null,
        'bank_last4' => $account ? substr($account, -4) : null, 'bank_verified_at' => $account ? staff_now() : null,
        'paystack_recipient_code' => null, 'paystack_recipient_for' => null, 'hire_date' => '2025-01-06', 'exit_date' => null, 'exit_type' => null,
        'active' => 1, 'notes' => null, 'created_at' => staff_now(), 'updated_at' => staff_now(), 'deleted_at' => null,
    ]);
}
$N = fn (int $naira) => $naira * 100;

// ---- The calculation --------------------------------------------------------------------------------
$rates = staff_payroll_default_rates();
same('default split follows the shares', staff_payroll_split($N(100000), $rates), ['basic' => $N(50000), 'housing' => $N(25000), 'transport' => $N(15000), 'utility' => $N(10000)]);
same('rounding goes to the first component', array_sum(staff_payroll_split(100001, $rates)), 100001);
same('own split used when it adds up', staff_payroll_split($N(100000), $rates, ['basic' => $N(70000), 'housing' => $N(30000)])['basic'], $N(70000));
same('own split ignored when it doesn’t add up', staff_payroll_split($N(100000), $rates, ['basic' => $N(70000)])['basic'], $N(50000));

$s = staff_payroll_statutory($N(300000), $rates, ['annual_rent_kobo' => $N(1200000)]);
same('pension 8% of basic + housing + transport', $s['pension_kobo'], $N(21600));
same('employer pension 10%', $s['employer_pension_kobo'], $N(27000));
same('NHF 2.5% of basic', $s['nhf_kobo'], $N(3750));
same('NSITF 1% of gross', $s['nsitf_kobo'], $N(3000));
same('ITF 1% of gross', $s['itf_kobo'], $N(3000));
same('rent relief 20% of rent', $s['tax']['rent_relief'], $N(240000));
same('taxable income for the year', $s['tax']['taxable'], $N(3055800));
same('annual tax band by band', $s['tax']['annual_tax'], $N(340044));
same('monthly PAYE is a twelfth', $s['tax_kobo'], $N(28337));
same('rent relief is capped at ₦500,000', staff_payroll_statutory($N(300000), $rates, ['annual_rent_kobo' => $N(5000000)])['tax']['rent_relief'], $N(500000));
same('no tax at or under ₦800,000 a year', staff_payroll_statutory($N(60000), $rates)['tax_kobo'], 0);
same('top band reached', staff_payroll_annual_tax($N(60000000), $rates['tax_bands']), $N(0 + 330000 + 1620000 + 2730000 + 5750000 + 2500000));
same('gross basis puts pension on the whole salary', staff_payroll_statutory($N(100000), ['statutory_base' => 'gross'] + $rates)['pension_kobo'], $N(8000));
$sOff = staff_payroll_statutory($N(300000), $rates, ['switched_off' => ['pension' => 'Over 60, exempt']]);
same('pension switched off for one person', [$sOff['pension_kobo'], $sOff['employer_pension_kobo']], [0, 0]);
same('PAYE off gives no tax', staff_payroll_statutory($N(300000), ['paye_on' => false] + $rates)['tax_kobo'], 0);
same('working days in June 2027', staff_payroll_working_days('2027-06'), 22);

$d = staff_payroll_defaults([
    'pay_after_tax' => $N(100000), 'gross' => $N(110000), 'working_days' => 22, 'late_days' => 3, 'absent_days' => 2, 'carried' => $N(5000),
    'adjustments' => [['kind' => 'penalty', 'category' => 'KPI fine', 'amount_kobo' => $N(40000), 'reason' => 'x'],
        ['kind' => 'waiver', 'category' => null, 'amount_kobo' => $N(1000), 'reason' => 'y'],
        ['kind' => 'bonus', 'category' => 'Performance', 'amount_kobo' => $N(7000), 'reason' => 'z']],
    'loans' => [['id' => 'L1', 'kind' => 'loan', 'instalment_kobo' => $N(20000), 'balance_kobo' => $N(30000)]],
], $rates);
same('lateness per day', $d['defaults']['late'], $N(6000));
same('absence at a day’s pay', $d['defaults']['absence'], $N(10000));
same('penalties capped at 50% of pay after tax', $d['penalties_kobo'], $N(50000));
same('the rest carries to next month', $d['carry_forward_kobo'], $N(10000));
same('loan instalment taken', $d['loans_kobo'], $N(20000));
same('bonus added after tax and penalties', $d['bonus_kobo'], $N(7000));
same('net pay', $d['net_kobo'], $N(37000));
$d2 = staff_payroll_defaults(['pay_after_tax' => $N(100000), 'gross' => $N(110000), 'working_days' => 22, 'late_days' => 0, 'absent_days' => 0, 'carried' => 0,
    'adjustments' => [['kind' => 'penalty', 'category' => 'Other', 'amount_kobo' => $N(90000), 'reason' => 'x']],
    'loans' => [['id' => 'L1', 'kind' => 'loan', 'instalment_kobo' => $N(80000), 'balance_kobo' => $N(80000)]]], $rates);
same('loan never takes pay below nothing', [$d2['penalties_kobo'], $d2['loans_kobo'], $d2['net_kobo']], [$N(50000), $N(50000), 0]);
same('fixed absence rule', staff_payroll_defaults(['pay_after_tax' => $N(100000), 'gross' => $N(110000), 'working_days' => 22, 'late_days' => 0, 'absent_days' => 2,
    'carried' => 0, 'adjustments' => [], 'loans' => []], ['absence_rule' => 'fixed', 'absence_naira' => 3000] + $rates)['defaults']['absence'], $N(6000));

// ---- Rates form -------------------------------------------------------------------------------------------
foreach (['ceo' => 'ceo', 'fin' => 'finance_officer', 'hr' => 'welfare_hr', 'amaka' => 'staff', 'tunde' => 'staff'] as $id => $role) {
    make_user($id, $role);
}
$ceo = actor('ceo');
$fin = actor('fin');
$hr = actor('hr');
check('Welfare can prepare payroll', staff_can($hr['roles'], 'payroll.prepare'));
check('only the CEO sets rates and pays', staff_can($ceo['roles'], 'payroll.rules') && !staff_can($fin['roles'], 'payroll.rules') && staff_can($ceo['roles'], 'payroll.disburse') && !staff_can($fin['roles'], 'payroll.disburse'));
check('staff can’t open payroll', !staff_can(actor('amaka')['roles'], 'payroll.read'));

$form = function (array $change = []) use ($rates): array {
    $f = ['comp_name' => [], 'comp_share' => [], 'comp_pension' => [], 'comp_nhf' => [], 'comp_active' => []];
    foreach ($rates['components'] as $i => $c) {
        $f['comp_name'][$i] = $c['name'];
        $f['comp_share'][$i] = (string) $c['share'];
        if ($c['pension']) $f['comp_pension'][$i] = '1';
        if ($c['nhf']) $f['comp_nhf'][$i] = '1';
        $f['comp_active'][$i] = '1';
    }
    foreach (['pension_pct', 'employer_pension_pct', 'nhf_pct', 'nhis_pct', 'nsitf_pct', 'itf_pct', 'rent_relief_pct', 'max_penalty_pct'] as $k) {
        $f[$k] = (string) $rates[$k];
    }
    foreach (['pension_on', 'nhf_on', 'nsitf_on', 'itf_on', 'paye_on', 'overdue_task_on'] as $k) {
        $f[$k] = '1';
    }
    $f += ['statutory_base' => 'components', 'rent_relief_cap_naira' => '500000', 'late_naira' => '2000', 'absence_naira' => '0', 'overdue_task_naira' => '4000', 'late_grace_minutes' => '10', 'work_start' => '07:45',
        'absence_rule' => 'day_pay', 'band_to' => ['800000', '3000000', '12000000', '25000000', '50000000', ''], 'band_rate' => ['0', '15', '18', '21', '23', '25'],
        'penalty_categories' => "KPI fine\nLost or damaged item\nOther", 'bonus_types' => "Performance\n13th month"];
    return array_replace($f, $change);
};
same('the start time is checked', staff_payroll_save_rates($ceo, $form(['work_start' => '7.45'])), 'Enter the time work starts, like 07:45.');
check('shares must add up to 100', str_contains((string) staff_payroll_save_rates($ceo, $form(['comp_share' => ['50', '25', '15', '5']])), '100%'));
check('bands must rise', str_contains((string) staff_payroll_save_rates($ceo, $form(['band_to' => ['800000', '700000', '', '', '', ''], 'band_rate' => ['0', '15', '25', '', '', '']])), 'above'));
check('last band has no limit', str_contains((string) staff_payroll_save_rates($ceo, $form(['band_to' => ['800000', '3000000', '', '', '', ''], 'band_rate' => ['0', '15', '', '', '', '']])), 'last tax band'));
same('duplicate component names refused', str_contains((string) staff_payroll_save_rates($ceo, $form(['comp_name' => ['Basic', 'Basic', 'Transport', 'Utility']])), 'Two components'), true);
same('good rates save', staff_payroll_save_rates($ceo, $form()), null);
same('bonus types saved', staff_payroll_rates()['bonus_types'], ['Performance', '13th month']);
same('bands saved', array_map('floatval', staff_payroll_rates()['tax_bands'][1]), [3000000.0, 15.0]);

// ---- People ---------------------------------------------------------------------------------------------
make_employee('amaka', 'Amaka Obi', 300000, '0123456789', 'amaka');
make_employee('tunde', 'Tunde Bello', 150000, '0234567891', 'tunde');
make_employee('bisi', 'Bisi Ade', 120000, null);                 // no bank details: held
make_employee('chidi', 'Chidi Eze', 100000, '0345670000');      // Paystack refuses accounts ending 0000 in practice mode
make_employee('zero', 'No Salary', 0, '0456789123');            // not on payroll (no salary)
$amaka = staff_employee('amaka');

check('RSA PIN format checked', str_contains((string) staff_payroll_save_profile($fin, $amaka, ['on_payroll' => '1', 'rsa_pin' => 'PEN12']), 'RSA PIN'));
check('own split must match the salary', str_contains((string) staff_payroll_save_profile($fin, $amaka, ['on_payroll' => '1', 'own_split' => '1', 'comp' => ['basic' => '100000']]), 'add up'));
check('switching off needs a reason', str_contains((string) staff_payroll_save_profile($fin, $amaka, ['on_payroll' => '1', 'off' => ['nhf' => '1']]), 'Say why'));
same('profile saves', staff_payroll_save_profile($fin, $amaka, ['on_payroll' => '1', 'tin' => '12345678-0001', 'rsa_pin' => 'pen100200300400', 'pfa' => 'Stanbic IBTC Pension',
    'annual_rent' => '1,200,000']), null);
same('RSA PIN kept in capitals', staff_payroll_profile('amaka')['rsa_pin'], 'PEN100200300400');

// ---- A month's run --------------------------------------------------------------------------------------
$acct = staff_acct_settings();
staff_acct_write_setting('accounting', ['start_date' => '2026-01-01'] + $acct);
staff_acct_ensure_chart();
$period = date('Y-m', strtotime('first day of last month'));
$next = date('Y-m');
check('future month refused', isset(staff_payroll_start($hr, date('Y-m', strtotime('first day of next month')))['error']));
$run = staff_payroll_start($hr, $period);
same('run started', $run['status'] ?? null, 'draft');
check('one run per month', isset(staff_payroll_start($hr, $period)['error']));
check('stage 2 waits for stage 1 review', str_contains((string) staff_payroll_calculate($hr, $period, 2), 'Review stage 1'));
check('review needs a calculation first', str_contains((string) staff_payroll_review($hr, $period, 1), 'Calculate'));
same('stage 1 calculated', staff_payroll_calculate($hr, $period, 1), null);
$run = staff_payroll_run($period);
$items = staff_payroll_items($run['id']);
same('four people on the payroll', count($items), 4);
$byName = array_column($items, null, 'employee_id');
same('no bank details: held', [$byName['bisi']['held'], $byName['bisi']['held_reason']], [1, 'No bank details']);
same('Amaka’s pension', (int) $byName['amaka']['pension_kobo'], $N(21600));
same('rates copied onto the run', $run['rates_used']['bonus_types'], ['Performance', '13th month']);

// A salary change after calculating makes the review refuse.
staff_update_employee(staff_employee('tunde'), ['salary_kobo' => $N(160000)], $fin);
check('changed salary: review refused', str_contains((string) staff_payroll_review($hr, $period, 1), 'changed'));
same('recalculated', staff_payroll_calculate($hr, $period, 1), null);
// Stored rows in another order are still the same figures.
$rows = staff_all('SELECT * FROM payroll_items WHERE run_id = ?', [$run['id']]);
staff_run('DELETE FROM payroll_items WHERE run_id = ?', [$run['id']]);
foreach (array_reverse($rows) as $row) {
    staff_insert('payroll_items', $row);
}
same('stage 1 reviewed', staff_payroll_review($hr, $period, 1), null);
same('stage 2 calculated', staff_payroll_calculate($hr, $period, 2), null);
same('Amaka’s PAYE', (int) staff_payroll_items(staff_payroll_run($period)['id'])[0]['tax_kobo'], $N(28337));
same('stage 2 reviewed', staff_payroll_review($hr, $period, 2), null);

// Stage 3: days, a penalty, a bonus.
same('days saved', staff_payroll_save_days($hr, $period, ['tunde' => '2', 'amaka' => '0'], ['tunde' => '1', 'amaka' => '0']), null);
check('days must be sensible', staff_payroll_save_days($hr, $period, ['tunde' => '40'], ['tunde' => '0']) !== null);
check('adjustment needs a reason', isset(staff_payroll_add_adjustment($fin, $period, ['kind' => 'penalty', 'employee_id' => 'tunde', 'amount' => '5000', 'category' => 'KPI fine', 'reason' => ''])['error']));
check('adjustment needs a known category', isset(staff_payroll_add_adjustment($fin, $period, ['kind' => 'penalty', 'employee_id' => 'tunde', 'amount' => '5000', 'category' => 'Made up', 'reason' => 'Late reports'])['error']));
check('not on the payroll: adjustment refused', str_contains((string) (staff_payroll_add_adjustment($fin, $period, ['kind' => 'bonus', 'employee_id' => 'zero', 'amount' => '5000', 'category' => 'Performance', 'reason' => 'Extra help'])['error'] ?? ''), 'isn’t on the payroll'));
$penalty = staff_payroll_add_adjustment($fin, $period, ['kind' => 'penalty', 'employee_id' => 'tunde', 'amount' => '5,000', 'category' => 'KPI fine', 'reason' => 'Two weekly reports missed']);
check('penalty added', is_string($penalty));
$bonus = staff_payroll_add_adjustment($hr, $period, ['kind' => 'bonus', 'employee_id' => 'amaka', 'amount' => '20000', 'category' => 'Performance', 'reason' => 'Top school feedback']);
check('bonus added', is_string($bonus));
same('stage 3 calculated', staff_payroll_calculate($hr, $period, 3), null);
$run = staff_payroll_run($period);
$byName = array_column(staff_payroll_items($run['id']), null, 'employee_id');
$t = $byName['tunde'];
$dayPay = (int) round($N(160000) / staff_payroll_working_days($period));
same('Tunde’s penalties: lateness, a day’s pay, the KPI fine', (int) $t['penalties_kobo'], $N(4000) + $dayPay + $N(5000));
same('Amaka’s bonus is not taxed', [(int) $byName['amaka']['bonus_kobo'], (int) $byName['amaka']['tax_kobo']], [$N(20000), $N(28337)]);

// A late change after stage 3 makes the review refuse; stage 3 alone is redone.
$late = staff_payroll_add_adjustment($hr, $period, ['kind' => 'waiver', 'employee_id' => 'tunde', 'amount' => '1000', 'reason' => 'One late day excused']);
same('adjustment sends the run back to stage 3', staff_payroll_run($period)['status'], 'tax_reviewed');
check('stale stage 3 refused', staff_payroll_review($hr, $period, 3) !== null);
same('stage 3 recalculated', staff_payroll_calculate($hr, $period, 3), null);
same('stage 3 reviewed', staff_payroll_review($hr, $period, 3), null);
same('waiting for approval', staff_payroll_run($period)['status'], 'defaults_reviewed');

// Approval by someone else.
check('the preparer can’t approve', str_contains((string) staff_payroll_approve($hr, $period), 'worked on'));
check('someone who entered penalties can’t approve', str_contains((string) staff_payroll_approve($fin, $period), 'penalties or bonuses'));
same('CEO approves', staff_payroll_approve($ceo, $period), null);
$run = staff_payroll_run($period);
same('approved', $run['status'], 'approved');
check('approved month takes no more adjustments', str_contains((string) (staff_payroll_add_adjustment($fin, $period, ['kind' => 'bonus', 'employee_id' => 'amaka', 'amount' => '1000', 'category' => 'Performance', 'reason' => 'More'])['error'] ?? ''), 'next month'));
check('approved run can’t be recalculated', staff_payroll_calculate($hr, $period, 1) !== null);

// The books.
check('payroll posted to the books', (bool) $run['journal_id'], $run['journal_note']);
$entry = staff_acct_entry((int) $run['journal_id']);
$tot = staff_payroll_totals(staff_payroll_items($run['id']));
$sumBy = function (array $entry, string $key, string $side): int {
    $acc = staff_acct_account($key);
    $s = 0;
    foreach ($entry['lines'] as $l) {
        if ($l['account_id'] === $acc['id']) {
            $s += (int) $l[$side . '_kobo'];
        }
    }
    return $s;
};
same('salary cost includes bonuses', $sumBy($entry, 'salaries', 'debit'), $tot['gross'] + $tot['bonus']);
same('penalties reduce salary cost', $sumBy($entry, 'salaries', 'credit'), $tot['penalties']);
same('net pay owed', $sumBy($entry, 'net_pay', 'credit'), $tot['net']);
same('PAYE owed', $sumBy($entry, 'paye', 'credit'), $tot['tax']);
same('pension owed (both shares)', $sumBy($entry, 'pension', 'credit'), $tot['pension'] + $tot['employer_pension']);
same('employer pension is a cost', $sumBy($entry, 'employer_pension', 'debit'), $tot['employer_pension']);

// Paying (Paystack practice mode on the command line).
same('practice mode without a key', staff_paystack_mode(), 'mock');
$preview = staff_payroll_pay_preview($run['id']);
same('three to pay (one held)', $preview['count'], 3);
check('wrong total refused', str_contains((string) (staff_payroll_pay($ceo, $period, '1')['error'] ?? ''), 'doesn’t match'));
$paid = staff_payroll_pay($ceo, $period, number_format($preview['total'] / 100, 2));
same('two sent, one refused by Paystack', [$paid['sent'] ?? null, $paid['failed'] ?? null], [2, 1]);
same('not fully paid yet', staff_payroll_run($period)['status'], 'approved');
check('nothing to pay twice', isset(staff_payroll_pay($ceo, $period, '0')['error']) && staff_payroll_due($run['id'])[0]['employee_id'] === 'chidi');
check('payments can’t be sent back', str_contains((string) staff_payroll_send_back($ceo, $period, 'Wrong figures'), 'already been sent'));
$bank = staff_acct_account('bank_main');
$chidiItem = array_column(staff_payroll_items($run['id']), null, 'employee_id')['chidi'];
check('outside payment needs a reference', str_contains((string) staff_payroll_record_outside($ceo, $chidiItem['id'], ['bank_reference' => '', 'paid_from' => $bank['id']]), 'reference'));
same('Chidi paid outside', staff_payroll_record_outside($ceo, $chidiItem['id'], ['bank_reference' => 'GTB-778812', 'paid_from' => $bank['id']]), null);
same('everyone due paid: run is Paid', staff_payroll_run($period)['status'], 'paid');
same('the paid run locks after its month', staff_payroll_lock_finished(), 1);
same('locked', staff_payroll_run($period)['status'], 'locked');
$bisiItem = array_column(staff_payroll_items($run['id']), null, 'employee_id')['bisi'];
same('held salary can be recorded on a locked month', staff_payroll_record_outside($ceo, $bisiItem['id'], ['bank_reference' => 'CASH-01', 'paid_from' => $bank['id']]), null);
check('no double recording', staff_payroll_record_outside($ceo, $bisiItem['id'], ['bank_reference' => 'CASH-02', 'paid_from' => $bank['id']]) !== null);
$fees = (int) staff_value("SELECT SUM(fee_kobo) FROM salary_payments WHERE status = 'success' AND method = 'paystack'");
same('Paystack fees go to their own cost', staff_acct_balance_of(staff_acct_account('paystack_fees')['id']), $fees);
same('net pay owed is cleared', staff_acct_balance_of(staff_acct_account('net_pay')['id']), 0);

// Payslips.
$slips = staff_payroll_payslips_for('amaka');
same('Amaka has one payslip', count($slips), 1);
$slip = staff_payroll_payslip($slips[0]['id']);
$pdf = staff_payslip_pdf($slip);
check('payslip is a PDF', str_starts_with($pdf, '%PDF-1.4') && str_contains($pdf, '%%EOF'));
check('payslip shows the name and net pay', str_contains($pdf, 'Amaka Obi') && str_contains($pdf, staff_pdf_money((int) $slip['net_kobo'])));
check('payslip shows the RSA PIN', str_contains($pdf, 'PEN100200300400'));
preg_match('/startxref\n(\d+)/', $pdf, $m);
check('PDF cross-reference points at xref', substr($pdf, (int) $m[1], 4) === 'xref');

// Remittances.
$rem = staff_payroll_remittance(staff_payroll_run($period));
same('PAYE schedule total', $rem['paye']['total'], $tot['tax']);
same('pension schedule has both shares', $rem['pension']['total'], $tot['pension'] + $tot['employer_pension']);
check('remittance needs an account', staff_payroll_record_remittance($fin, $period, ['kind' => 'paye', 'amount' => '100', 'paid_on' => date('Y-m-d')]) !== null);
same('PAYE remitted', staff_payroll_record_remittance($fin, $period, ['kind' => 'paye', 'amount' => number_format($tot['tax'] / 100, 2), 'paid_on' => date('Y-m-d'), 'paid_from' => $bank['id'], 'reference' => 'LIRS-1']), null);
same('PAYE owed is cleared', staff_acct_balance_of(staff_acct_account('paye')['id']), 0);

// ---- Loans and carry-forward into next month -----------------------------------------------------------
$loan = staff_payroll_add_loan($fin, ['employee_id' => 'tunde', 'kind' => 'advance', 'amount' => '30000', 'instalment' => '20000', 'start_period' => $next, 'reason' => 'School fees']);
check('loan entered', is_string($loan));
check('the person who entered it can’t approve it', str_contains((string) staff_payroll_decide_loan($fin, $loan, true, ['paid_from' => 'none']), 'someone else'));
same('CEO approves the loan, paid from the bank', staff_payroll_decide_loan($ceo, $loan, true, ['paid_from' => $bank['id']]), null);
same('loan in the books', staff_acct_balance_of(staff_acct_account('staff_loans')['id']), $N(30000));
staff_payroll_add_adjustment($fin, $next, ['kind' => 'penalty', 'employee_id' => 'tunde', 'amount' => '200000', 'category' => 'Lost or damaged item', 'reason' => 'Laptop not returned']);
staff_payroll_start($hr, $next);
foreach ([1, 2, 3] as $stage) {
    same("next month stage $stage", staff_payroll_calculate($hr, $next, $stage), null);
    same("next month stage $stage reviewed", staff_payroll_review($hr, $next, $stage), null);
}
$tn = array_column(staff_payroll_items(staff_payroll_run($next)['id']), null, 'employee_id')['tunde'];
$afterTax = (int) $tn['detail']['pay_after_tax'];
same('big penalty capped', (int) $tn['penalties_kobo'], (int) floor($afterTax * 0.5));
check('the rest carries forward', (int) $tn['carry_forward_kobo'] > 0);
same('advance repaid from what is left', (int) $tn['loans_kobo'], $N(20000));
same('CEO approves next month', staff_payroll_approve($ceo, $next), null);
same('advance balance after one month', staff_payroll_loan_balance($loan), $N(10000));
same('loan repayment credited in the books', staff_acct_balance_of(staff_acct_account('staff_loans')['id']), $N(10000));
same('send back before paying', staff_payroll_send_back($ceo, $next, 'Recheck the laptop charge'), null);
same('sent back to the start', staff_payroll_run($next)['status'], 'draft');
same('its entry is reversed', staff_acct_balance_of(staff_acct_account('staff_loans')['id']), $N(30000));
same('advance balance back', staff_payroll_loan_balance($loan), $N(30000));

// ---- Year summary ---------------------------------------------------------------------------------------
$year = staff_payroll_tax_year(substr($period, 0, 4));
$amakaYear = array_column($year, null, 'id')['amaka'] ?? null;
same('year summary has Amaka’s tax', (int) ($amakaYear['tax'] ?? 0), $N(28337));

// ---- Every page renders (no PHP warnings) -------------------------------------------------------------
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    if (str_contains($msg, 'headers already sent') || str_contains($msg, 'Cannot modify header')) {
        return true;
    }
    throw new ErrorException($msg . ' in ' . basename($file) . ':' . $line, 0, $no);
});
$render = function (callable $fn, array $args) {
    ob_start();
    try {
        $fn(...$args);
        return ob_get_clean();
    } catch (Throwable $e) {
        ob_end_clean();
        return 'ERROR ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    }
};
foreach (staff_app_routes() as $r) {
    if (str_starts_with($r[1], '#^/payroll')) {
        check('payroll route has a payroll permission: ' . $r[1], is_string($r[3]) && (str_starts_with($r[3], 'payroll.') || $r[3] === 'employees.salary.write'), $r);
    }
}
check('the menu shows Payroll to Welfare', in_array('/payroll', array_column(staff_nav_for($hr['roles']), 'path'), true));
// Next month again, ready for approval, so the approval box shows.
foreach ([1, 2, 3] as $stage) {
    staff_payroll_calculate($hr, $next, $stage);
    staff_payroll_review($hr, $next, $stage);
}
$pages = [
    'months (CEO)' => ['staff_page_payroll', [$ceo]],
    'months (Welfare)' => ['staff_page_payroll', [$hr]],
    'locked month' => ['staff_page_payroll_run', [$ceo, $period]],
    'month waiting for approval' => ['staff_page_payroll_run', [$ceo, $next]],
    'month as preparer' => ['staff_page_payroll_run', [$hr, $next]],
    'remittances' => ['staff_page_payroll_remittances', [$fin, $period]],
    'staff' => ['staff_page_payroll_staff', [$fin]],
    'person' => ['staff_page_payroll_person', [$fin, 'amaka']],
    'loans' => ['staff_page_payroll_loans', [$ceo]],
    'tax year' => ['staff_page_payroll_tax_year', [$fin]],
    'rates (CEO)' => ['staff_page_payroll_settings', [$ceo]],
    'rates (read only)' => ['staff_page_payroll_settings', [$hr]],
    'my payslips' => ['staff_page_my_payslips', [actor('amaka')]],
];
foreach ($pages as $name => [$fn, $args]) {
    $_GET = [];
    $html = $render($fn, $args);
    check("page renders: $name", str_contains($html, '</html>') && !str_starts_with($html, 'ERROR'), mb_substr($html, 0, 300));
}
$html = $render('staff_page_payroll_run', [$ceo, $next]);
check('CEO sees the Approve button', str_contains($html, 'Approve payroll'));
check('the preparer doesn’t', !str_contains($render('staff_page_payroll_run', [$hr, $next]), 'Approve payroll'));
staff_payroll_approve($ceo, $next);
$html = $render('staff_page_payroll_run', [$ceo, $next]);
check('approved month shows Pay', str_contains($html, 'Pay through Paystack') && str_contains($html, 'Practice mode'), mb_substr($html, 0, 300));
$_GET = [];
$pdfOut = $render('staff_get_payslip', [actor('amaka'), $slips[0]['id']]);
check('own payslip opens as a PDF', str_starts_with($pdfOut, '%PDF'));
$other = $render('staff_get_payslip', [actor('tunde'), $slips[0]['id']]);
check('someone else’s payslip is hidden', !str_starts_with($other, '%PDF') && str_contains($other, '</html>'));
$_GET = ['format' => 'csv'];
$csv = $render('staff_get_payroll_export', [$fin, $period]);
check('month exports to CSV', str_contains($csv, 'Amaka Obi') && str_contains($csv, 'Net pay'), mb_substr($csv, 0, 200));
$_GET = ['export' => 'pension', 'format' => 'csv'];
$csv = $render('staff_page_payroll_remittances', [$fin, $period]);
check('pension schedule exports with the RSA PIN', str_contains($csv, 'PEN100200300400'), mb_substr($csv, 0, 200));
$_GET = [];

restore_error_handler();
echo ($failures ? "$failures failed, " : '') . "$passes passed" . PHP_EOL;
exit($failures ? 1 : 0);
