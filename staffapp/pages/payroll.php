<?php
/**
 * Payroll pages: months (runs), each run's three stages, approval and paying, staff payroll details,
 * loans and advances, remittances, the year's tax summary, rates, and everyone's own payslips.
 */

declare(strict_types=1);

function staff_payroll_view(array $session, string $view, string $title, string $tab, array $vars = [], int $status = 200): void
{
    staff_app_view($session, $view, $vars + [
        'title' => $title,
        'current' => '/payroll',
        'tab' => $tab,
        'rates' => staff_payroll_rates(),
        'flash' => staff_take_flash($session),
    ], $status);
}

function staff_payroll_back(array $session, string $to, ?string $error, string $ok): void
{
    staff_flash($session, $error ?? $ok);
    staff_redirect($to);
}

// ---- Months ---------------------------------------------------------------------------------------------

function staff_page_payroll(array $session, array $vars = [], int $status = 200): void
{
    staff_payroll_lock_finished();
    $runs = staff_payroll_runs();
    $have = array_column($runs, 'period');
    $startable = [];
    for ($i = 0; $i < 6; $i++) {
        $p = date('Y-m', strtotime(date('Y-m-01') . " -$i month"));
        if (!in_array($p, $have, true)) {
            $startable[] = $p;
        }
    }
    staff_payroll_view($session, 'payroll', 'Payroll', 'months', $vars + [
        'runs' => $runs,
        'startable' => $startable,
        'pendingLoans' => (int) staff_value("SELECT COUNT(*) FROM staff_loans WHERE status = 'pending'"),
        'heldCount' => count(array_filter(staff_payroll_people(), fn ($p) => $p['held_reason'] && ($p['on_payroll'] === null || (int) $p['on_payroll'] === 1) && (int) $p['salary_kobo'] > 0)),
    ], $status);
}

function staff_post_payroll_start(array $session): void
{
    $period = (string) ($_POST['period'] ?? '');
    $r = staff_payroll_start($session, $period);
    if (isset($r['error'])) {
        staff_page_payroll($session, ['error' => $r['error']], 422);
        return;
    }
    staff_flash($session, staff_payroll_label($period) . ' started. Calculate stage 1 when salaries and bank details are up to date.');
    staff_redirect('/payroll/' . $period);
}

// ---- One month ------------------------------------------------------------------------------------------

function staff_page_payroll_run(array $session, string $period, array $vars = [], int $status = 200): void
{
    $run = staff_payroll_run($period);
    if (!$run) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    $items = staff_payroll_items($run['id']);
    $final = in_array($run['status'], STAFF_PAYROLL_FINAL, true);
    $people = [];
    if (!$final) {
        foreach (staff_payroll_staff_for($period) as $e) {
            $people[] = ['id' => $e['id'], 'name' => $e['full_name'], 'code' => $e['employee_code']];
        }
    }
    $days = [];
    foreach (staff_all('SELECT * FROM payroll_days WHERE period = ?', [$period]) as $d) {
        $days[$d['employee_id']] = $d;
    }
    $names = [];
    foreach (staff_all('SELECT id, name FROM users') as $u) {
        $names[$u['id']] = $u['name'];
    }
    $prev = staff_one("SELECT * FROM payroll_runs WHERE period < ? AND status IN ('approved','paid','locked') ORDER BY period DESC LIMIT 1", [$period]);
    staff_payroll_view($session, 'payroll-run', staff_payroll_label($period) . ' payroll', 'months', $vars + [
        'run' => $run,
        'items' => $items,
        'totals' => staff_payroll_totals($items),
        'shown' => staff_payroll_stage_shown($run),
        'adjustments' => staff_payroll_adjustments($period),
        'people' => $people,
        'days' => $days,
        'names' => $names,
        'prevNet' => $prev ? staff_payroll_totals(staff_payroll_items($prev['id']))['net_payable'] : null,
        'prevPeriod' => $prev['period'] ?? null,
        'payments' => $final ? staff_payroll_payments($run['id']) : [],
        'preview' => in_array($run['status'], ['approved', 'paid'], true) && staff_can($session['roles'], 'payroll.disburse') ? staff_payroll_pay_preview($run['id']) : null,
        'bankAccounts' => array_values(array_filter(staff_bank_accounts(), fn ($a) => $a['system_key'] !== 'paystack')),
        'workingDays' => staff_payroll_working_days($period),
    ], $status);
}

function staff_post_payroll_calculate(array $session, string $period): void
{
    $stage = (int) ($_POST['stage'] ?? 0);
    staff_payroll_back($session, '/payroll/' . $period . '#stage-' . $stage, staff_payroll_calculate($session, $period, $stage), 'Stage ' . $stage . ' calculated. Check the figures, then mark it reviewed.');
}

function staff_post_payroll_review(array $session, string $period): void
{
    $stage = (int) ($_POST['stage'] ?? 0);
    $ok = $stage === 3 ? 'Stage 3 reviewed. The run is now waiting for approval by someone who didn’t prepare it.' : 'Stage ' . $stage . ' reviewed.';
    staff_payroll_back($session, '/payroll/' . $period . '#stage-' . ($stage + 1), staff_payroll_review($session, $period, $stage), $ok);
}

function staff_post_payroll_days(array $session, string $period): void
{
    $error = staff_payroll_save_days($session, $period, (array) ($_POST['late'] ?? []), (array) ($_POST['absent'] ?? []));
    staff_payroll_back($session, '/payroll/' . $period . '#days', $error, 'Late and absent days saved. Calculate stage 3 again.');
}

function staff_post_payroll_adjustment(array $session, string $period): void
{
    $r = staff_payroll_add_adjustment($session, $period, $_POST);
    if (is_array($r)) {
        staff_page_payroll_run($session, $period, ['adjError' => $r['error'], 'adjInput' => $_POST], 422);
        return;
    }
    staff_payroll_back($session, '/payroll/' . $period . '#adjustments', null, 'Added. Calculate stage 3 again.');
}

function staff_post_payroll_adjustment_remove(array $session, string $id): void
{
    $period = (string) staff_value('SELECT period FROM payroll_adjustments WHERE id = ?', [$id]);
    staff_payroll_back($session, $period ? '/payroll/' . $period . '#adjustments' : '/payroll', staff_payroll_remove_adjustment($session, $id), 'Removed. Calculate stage 3 again.');
}

function staff_post_payroll_approve(array $session, string $period): void
{
    if (!staff_require_recent($session, 15, '/payroll/' . $period)) {
        return;
    }
    staff_payroll_back($session, '/payroll/' . $period, staff_payroll_approve($session, $period), staff_payroll_label($period) . ' payroll approved and posted to the books.');
}

function staff_post_payroll_send_back(array $session, string $period): void
{
    staff_payroll_back($session, '/payroll/' . $period, staff_payroll_send_back($session, $period, (string) ($_POST['note'] ?? '')), 'Sent back to be prepared again.');
}

function staff_post_payroll_pay(array $session, string $period): void
{
    if (!staff_require_recent($session, 10, '/payroll/' . $period . '#pay')) {
        return;
    }
    $r = staff_payroll_pay($session, $period, (string) ($_POST['confirm_total'] ?? ''));
    if (isset($r['error'])) {
        staff_page_payroll_run($session, $period, ['payError' => $r['error']], 422);
        return;
    }
    $msg = $r['sent'] . ' salar' . ($r['sent'] === 1 ? 'y' : 'ies') . ' sent (' . staff_naira($r['total'], true) . ')' . ($r['mode'] === 'mock' ? ' in practice mode: no money moved' : '') . '.';
    if ($r['failed']) {
        $msg .= ' ' . $r['failed'] . ' couldn’t be sent; see Payments below.';
    }
    staff_payroll_back($session, '/payroll/' . $period . '#payments', null, $msg);
}

function staff_post_payroll_refresh(array $session, string $period): void
{
    $r = staff_payroll_refresh($session, $period);
    staff_payroll_back($session, '/payroll/' . $period . '#payments', null, $r['checked'] ? 'Checked ' . $r['checked'] . ' waiting transfer(s); ' . $r['changed'] . ' changed.' : 'No transfers are waiting.');
}

function staff_post_payroll_outside(array $session, string $itemId): void
{
    $period = (string) staff_value('SELECT r.period FROM payroll_items i JOIN payroll_runs r ON r.id = i.run_id WHERE i.id = ?', [$itemId]);
    staff_payroll_back($session, $period ? '/payroll/' . $period . '#payments' : '/payroll', staff_payroll_record_outside($session, $itemId, $_POST), 'Recorded as paid.');
}

/** The month as a spreadsheet, one row per person. */
function staff_get_payroll_export(array $session, string $period): void
{
    $run = staff_payroll_run($period);
    if (!$run) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    $n = fn (int $k) => round($k / 100, 2);
    $rows = [['Staff code', 'Name', 'Gross', 'Pension', 'NHF', 'NHIS', 'PAYE', 'Penalties', 'Carried to next month', 'Loans', 'Bonus', 'Net pay', 'Held',
        'Employer pension', 'NSITF', 'ITF']];
    foreach (staff_payroll_items($run['id']) as $i) {
        $rows[] = [$i['employee_code'], $i['full_name'], $n((int) $i['gross_kobo']), $n((int) $i['pension_kobo']), $n((int) $i['nhf_kobo']), $n((int) $i['nhis_kobo']),
            $n((int) $i['tax_kobo']), $n((int) $i['penalties_kobo']), $n((int) $i['carry_forward_kobo']), $n((int) $i['loans_kobo']), $n((int) $i['bonus_kobo']),
            $n((int) $i['net_kobo']), (int) $i['held'] ? (string) $i['held_reason'] : '', $n((int) $i['employer_pension_kobo']), $n((int) $i['nsitf_kobo']), $n((int) $i['itf_kobo'])];
    }
    staff_audit('payroll.exported', $session['user_id'], 'payroll_run', $period);
    staff_send_sheet($rows, 'Payroll ' . $period, ($_GET['format'] ?? '') === 'csv' ? 'csv' : 'xlsx');
}

// ---- Remittances ----------------------------------------------------------------------------------------

function staff_page_payroll_remittances(array $session, string $period, array $vars = [], int $status = 200): void
{
    $run = staff_payroll_run($period);
    if (!$run || !in_array($run['status'], STAFF_PAYROLL_FINAL, true)) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    $schedules = staff_payroll_remittance($run);
    $kind = (string) ($_GET['export'] ?? '');
    if (isset($schedules[$kind])) {
        $n = fn (?int $k) => $k === null ? '' : round($k / 100, 2);
        $rows = $kind === 'pension'
            ? [['PFA', 'RSA PIN', 'Name', 'Staff code', 'Gross', 'Staff share', 'Employer share', 'Total']]
            : [['Name', 'Staff code', 'TIN', 'Gross', 'Amount']];
        foreach ($schedules[$kind]['rows'] as $r) {
            $rows[] = $kind === 'pension'
                ? [(string) $r['pfa'], (string) $r['rsa_pin'], $r['name'], $r['code'], $n($r['gross']), $n($r['staff_part']), $n($r['employer_part']), $n($r['amount'])]
                : [$r['name'], $r['code'], (string) $r['tin'], $n($r['gross']), $n($r['amount'])];
        }
        staff_audit('payroll.remittance_exported', $session['user_id'], 'payroll_run', $period, ['kind' => $kind]);
        staff_send_sheet($rows, strtoupper($kind) . ' ' . $period, ($_GET['format'] ?? '') === 'csv' ? 'csv' : 'xlsx');
        return;
    }
    staff_payroll_view($session, 'payroll-remittances', 'Remittances, ' . staff_payroll_label($period), 'months', $vars + [
        'run' => $run, 'schedules' => $schedules, 'paid' => staff_payroll_remittances_paid($period), 'bankAccounts' => staff_bank_accounts(),
    ], $status);
}

function staff_post_payroll_remittance(array $session, string $period): void
{
    $error = staff_payroll_record_remittance($session, $period, $_POST);
    if ($error) {
        staff_page_payroll_remittances($session, $period, ['error' => $error, 'input' => $_POST], 422);
        return;
    }
    staff_payroll_back($session, '/payroll/' . $period . '/remittances', null, 'Payment recorded and posted to the books.');
}

// ---- Staff payroll details --------------------------------------------------------------------------------

function staff_page_payroll_staff(array $session): void
{
    staff_payroll_view($session, 'payroll-staff', 'Payroll: staff', 'staff', ['people' => staff_payroll_people()]);
}

function staff_page_payroll_person(array $session, string $id, array $vars = [], int $status = 200): void
{
    $e = staff_employee($id);
    if (!$e) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    $profile = staff_payroll_profile($id);
    $rates = staff_payroll_rates();
    staff_payroll_view($session, 'payroll-person', $e['full_name'] . ': payroll', 'staff', $vars + [
        'employee' => $e, 'profile' => $profile, 'preview' => staff_payroll_statutory((int) $e['salary_kobo'], $rates, $profile),
    ], $status);
}

function staff_post_payroll_person(array $session, string $id): void
{
    $e = staff_employee($id);
    if (!$e) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    $error = staff_payroll_save_profile($session, $e, $_POST);
    if ($error) {
        staff_page_payroll_person($session, $id, ['error' => $error, 'input' => $_POST], 422);
        return;
    }
    staff_payroll_back($session, '/payroll/staff/' . $id, null, 'Saved. Months still being prepared go back to stage 1.');
}

// ---- Loans ----------------------------------------------------------------------------------------------

function staff_page_payroll_loans(array $session, array $vars = [], int $status = 200): void
{
    $people = staff_all('SELECT id, full_name, employee_code FROM employees WHERE deleted_at IS NULL AND active = 1 ORDER BY full_name');
    staff_payroll_view($session, 'payroll-loans', 'Loans and advances', 'loans', $vars + [
        'loans' => staff_payroll_loans(), 'people' => $people, 'bankAccounts' => staff_bank_accounts(),
    ], $status);
}

function staff_post_payroll_loans(array $session): void
{
    $r = staff_payroll_add_loan($session, $_POST);
    if (is_array($r)) {
        staff_page_payroll_loans($session, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    staff_payroll_back($session, '/payroll/loans', null, 'Entered. Someone else approves it before repayments start.');
}

function staff_post_payroll_loan_decide(array $session, string $id): void
{
    $approve = ($_POST['decision'] ?? '') === 'approve';
    staff_payroll_back($session, '/payroll/loans', staff_payroll_decide_loan($session, $id, $approve, $_POST), $approve ? 'Approved. Repayments come off pay from the month chosen.' : 'Turned down.');
}

function staff_post_payroll_loan_stop(array $session, string $id): void
{
    staff_payroll_back($session, '/payroll/loans', staff_payroll_cancel_loan($session, $id, (string) ($_POST['note'] ?? '')), 'Stopped. No more repayments will be taken.');
}

// ---- Year summary and rates -------------------------------------------------------------------------------

function staff_page_payroll_tax_year(array $session): void
{
    $year = preg_match('/^20\d\d$/', (string) ($_GET['year'] ?? '')) ? $_GET['year'] : date('Y');
    $rows = staff_payroll_tax_year($year);
    if (in_array($_GET['format'] ?? '', ['csv', 'xlsx'], true)) {
        $n = fn ($k) => round((int) $k / 100, 2);
        $out = [['Name', 'Staff code', 'TIN', 'Months', 'Gross', 'Pension', 'NHF', 'NHIS', 'PAYE', 'Penalties', 'Bonuses', 'Net pay']];
        foreach ($rows as $r) {
            $out[] = [$r['full_name'], $r['employee_code'], (string) $r['tin'], (int) $r['months'], $n($r['gross']), $n($r['pension']), $n($r['nhf']), $n($r['nhis']),
                $n($r['tax']), $n($r['penalties']), $n($r['bonus']), $n($r['net'])];
        }
        staff_audit('payroll.tax_year_exported', $session['user_id'], 'payroll', $year);
        staff_send_sheet($out, 'Tax year ' . $year, $_GET['format']);
        return;
    }
    $years = array_unique(array_merge([date('Y')], array_map(fn ($p) => substr($p, 0, 4), array_column(staff_all('SELECT period FROM payroll_runs'), 'period'))));
    rsort($years);
    staff_payroll_view($session, 'payroll-tax-year', 'Tax year ' . $year, 'year', ['year' => $year, 'years' => $years, 'rows' => $rows]);
}

function staff_page_payroll_settings(array $session, array $vars = [], int $status = 200): void
{
    if (staff_can($session['roles'], 'payroll.rules') && $status === 200 && !staff_require_recent($session, 15, '/payroll/settings')) {
        return;
    }
    staff_payroll_view($session, 'payroll-settings', 'Payroll rates', 'settings', $vars + ['canEdit' => staff_can($session['roles'], 'payroll.rules')], $status);
}

function staff_post_payroll_settings(array $session): void
{
    if (!staff_require_recent($session, 15, '/payroll/settings')) {
        return;
    }
    $error = staff_payroll_save_rates($session, $_POST);
    if ($error) {
        staff_page_payroll_settings($session, ['error' => $error, 'input' => $_POST], 422);
        return;
    }
    staff_payroll_back($session, '/payroll/settings', null, 'Rates saved. Months still being prepared go back to stage 1.');
}

// ---- Everyone's own payslips ------------------------------------------------------------------------------

function staff_page_my_payslips(array $session): void
{
    $employee = staff_employee_for_user($session['user_id']);
    staff_app_view($session, 'me-payslips', [
        'title' => 'My payslips',
        'current' => '/me',
        'employee' => $employee,
        'slips' => $employee ? staff_payroll_payslips_for($employee['id']) : [],
    ]);
}

/** A payslip PDF: your own, or anyone's for people who can read payroll. */
function staff_get_payslip(array $session, string $itemId): void
{
    $slip = staff_payroll_payslip($itemId);
    $mine = $slip && $slip['user_id'] && $slip['user_id'] === $session['user_id'];
    if (!$slip || !in_array($slip['run_status'], STAFF_PAYROLL_FINAL, true) || (!$mine && !staff_can($session['roles'], 'payroll.read'))) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    $bytes = staff_payslip_pdf($slip);
    if (!$mine) {
        staff_audit('payroll.payslip_opened', $session['user_id'], 'payroll_item', $itemId);
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (isset($_GET['download']) ? 'attachment' : 'inline') . '; filename="payslip-' . $slip['period'] . '-' . preg_replace('/[^A-Za-z0-9-]/', '', $slip['employee_code']) . '.pdf"');
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
}
