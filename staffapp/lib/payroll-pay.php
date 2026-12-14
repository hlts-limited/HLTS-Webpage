<?php
/**
 * Payroll after the three stages: approval by someone who didn't prepare it, posting to the books,
 * paying through Paystack (or recording a payment made outside the app), locking, loans,
 * remittance schedules, payslips and the year's tax summary.
 */

declare(strict_types=1);

// ---- Approval -----------------------------------------------------------------------------------------

function staff_payroll_approve(array $session, string $period): ?string
{
    $run = staff_payroll_run($period);
    if (!$run || $run['status'] !== 'defaults_reviewed') {
        return 'This run isn’t waiting for approval.';
    }
    if (in_array($session['user_id'], $run['preparers'], true)) {
        return 'You worked on this run’s stages, so you can’t approve it. Someone who didn’t prepare it must approve.';
    }
    if (staff_value('SELECT 1 FROM payroll_adjustments WHERE period = ? AND by_id = ?', [$period, $session['user_id']])) {
        return 'You entered penalties or bonuses for this month, so you can’t approve its payroll. Someone else must approve.';
    }
    if (!staff_payroll_still_current($run, 3)) {
        return 'Something has changed since stage 3 was reviewed (salaries, bank details, days, penalties, bonuses or loans). Send it back so it can be calculated again.';
    }
    $now = staff_now();
    staff_run('UPDATE payroll_runs SET status = ?, approved_by = ?, approved_at = ?, sent_back_note = NULL, updated_at = ? WHERE id = ?', ['approved', $session['user_id'], $now, $now, $run['id']]);
    staff_audit('payroll.approved', $session['user_id'], 'payroll_run', $period, staff_payroll_totals(staff_payroll_items($run['id'])));
    staff_payroll_post_run(staff_payroll_run($period), $session['user_id']);
    // Loans paid off by this run are cleared.
    foreach (staff_all('SELECT DISTINCT loan_id FROM payroll_loan_repayments WHERE run_id = ?', [$run['id']]) as $l) {
        if (!staff_payroll_loan_balance($l['loan_id'])) {
            staff_run("UPDATE staff_loans SET status = 'cleared' WHERE id = ? AND status = 'active'", [$l['loan_id']]);
        }
    }
    $payers = staff_users_with_roles(['ceo']);
    staff_notify($payers, staff_payroll_label($period) . ' payroll is approved', 'It’s ready to pay.', '/payroll/' . $period);
    return null;
}

function staff_payroll_send_back(array $session, string $period, string $note): ?string
{
    $note = trim($note);
    if (mb_strlen($note) < 5) {
        return 'Say what needs changing.';
    }
    $run = staff_payroll_run($period);
    if (!$run || !in_array($run['status'], ['defaults_reviewed', 'approved'], true)) {
        return 'Only a run waiting for approval, or approved but not paid, can be sent back.';
    }
    if (staff_value('SELECT 1 FROM salary_payments p JOIN payroll_items i ON i.id = p.item_id WHERE i.run_id = ?', [$run['id']])) {
        return 'Payments have already been sent or recorded for this run, so it can’t go back.';
    }
    if ($run['journal_id']) {
        $rev = staff_acct_reverse($session, (int) $run['journal_id'], staff_payroll_entry_date($period), 'payroll for ' . staff_payroll_label($period) . ' sent back');
        if (is_array($rev)) {
            return 'The payroll entry in the books couldn’t be reversed: ' . $rev['error'];
        }
    }
    // Loans cleared by this run are open again.
    foreach (staff_all('SELECT DISTINCT loan_id FROM payroll_loan_repayments WHERE run_id = ?', [$run['id']]) as $l) {
        staff_run("UPDATE staff_loans SET status = 'active' WHERE id = ? AND status = 'cleared'", [$l['loan_id']]);
    }
    $user = staff_find_user($session['user_id']);
    staff_run('UPDATE payroll_runs SET status = ?, sent_back_note = ?, approved_by = NULL, approved_at = NULL, journal_id = NULL, journal_note = NULL,
        statutory_by = NULL, statutory_at = NULL, tax_calc_at = NULL, tax_by = NULL, tax_at = NULL, defaults_calc_at = NULL, defaults_by = NULL, defaults_at = NULL, updated_at = ? WHERE id = ?',
        ['draft', mb_substr($note, 0, 340) . ' (' . ($user['name'] ?? 'someone') . ')', staff_now(), $run['id']]);
    staff_audit('payroll.sent_back', $session['user_id'], 'payroll_run', $period, ['note' => $note]);
    $back = array_values(array_diff($run['preparers'], [$session['user_id']]));
    staff_notify($back, staff_payroll_label($period) . ' payroll was sent back', $note, '/payroll/' . $period);
    return null;
}

// ---- The books ----------------------------------------------------------------------------------------

/** Payroll entries are dated on the month's last day, or today if that is still to come. */
function staff_payroll_entry_date(string $period): string
{
    return min(date('Y-m-t', strtotime($period . '-01')), date('Y-m-d'));
}

/**
 * The month's payroll in the books: salary cost and employer costs against what is owed to staff and
 * to the tax and pension offices. Deductions reduce salary cost or go to other income (Accounts setting).
 * If the books can't take it (not started yet, month closed) the reason is kept on the run instead.
 */
function staff_payroll_post_run(array $run, ?string $actorId): void
{
    $t = staff_payroll_totals(staff_payroll_items($run['id']));
    $deductionsTo = staff_acct_settings()['deductions_to'] === 'other_income' ? 'other_income' : 'salaries';
    $label = staff_payroll_label($run['period']);
    $lines = [];
    $add = function (string $account, int $debit, int $credit, string $desc) use (&$lines) {
        if ($debit > 0 || $credit > 0) {
            $lines[] = ['account' => $account, 'debit' => $debit, 'credit' => $credit, 'description' => $desc];
        }
    };
    $add('salaries', $t['gross'] + $t['bonus'], 0, 'Gross salaries' . ($t['bonus'] ? ' and bonuses' : ''));
    $add('employer_pension', $t['employer_pension'], 0, 'Employer pension');
    $add('nsitf_expense', $t['nsitf'], 0, 'NSITF');
    $add('itf_expense', $t['itf'], 0, 'ITF');
    $add('net_pay', 0, $t['net'], 'Net pay owed to staff');
    $add('paye', 0, $t['tax'], 'PAYE');
    $add('pension', 0, $t['pension'] + $t['employer_pension'], 'Pension (staff and employer)');
    $add('nhf', 0, $t['nhf'], 'NHF');
    $add('other_deductions', 0, $t['nhis'], 'NHIS');
    $add('nsitf', 0, $t['nsitf'], 'NSITF');
    $add('itf', 0, $t['itf'], 'ITF');
    $add($deductionsTo, 0, $t['penalties'], 'Penalties deducted');
    $add('staff_loans', 0, $t['loans'], 'Loan and advance repayments');
    staff_acct_ensure_chart();
    $result = staff_acct_post(['date' => staff_payroll_entry_date($run['period']), 'memo' => 'Payroll for ' . $label, 'source' => 'payroll', 'source_ref' => $run['id']], $lines, $actorId);
    if (is_array($result)) {
        staff_run('UPDATE payroll_runs SET journal_note = ? WHERE id = ?', ['Not posted to the books: ' . mb_substr($result['error'], 0, 260), $run['id']]);
    } else {
        staff_run('UPDATE payroll_runs SET journal_id = ?, journal_note = NULL WHERE id = ?', [$result, $run['id']]);
    }
}

/** Post paid salaries: net pay owed goes down, the Paystack balance or bank goes down, Paystack fees are their own cost. */
function staff_payroll_post_payments(array $paymentIds, ?string $actorId): void
{
    if (!$paymentIds) {
        return;
    }
    $marks = implode(',', array_fill(0, count($paymentIds), '?'));
    $rows = staff_all("SELECT p.*, r.period FROM salary_payments p JOIN payroll_items i ON i.id = p.item_id JOIN payroll_runs r ON r.id = i.run_id
        WHERE p.id IN ($marks) AND p.status = 'success' AND p.journal_id IS NULL", $paymentIds);
    $groups = [];
    foreach ($rows as $p) {
        $from = $p['method'] === 'paystack' ? 'paystack' : ($p['paid_from'] ?: 'bank_main');
        $groups[$p['period'] . '|' . $from][] = $p;
    }
    foreach ($groups as $key => $ps) {
        [$period, $from] = explode('|', $key, 2);
        $net = array_sum(array_column($ps, 'amount_kobo'));
        $fees = array_sum(array_column($ps, 'fee_kobo'));
        $lines = [['account' => 'net_pay', 'debit' => $net, 'credit' => 0, 'description' => count($ps) . ' salar' . (count($ps) === 1 ? 'y' : 'ies') . ' paid']];
        if ($fees) {
            $lines[] = ['account' => 'paystack_fees', 'debit' => $fees, 'credit' => 0, 'description' => 'Paystack transfer fees'];
        }
        $lines[] = ['account' => $from, 'debit' => 0, 'credit' => $net + $fees, 'description' => $from === 'paystack' ? 'Paystack transfers' : 'Paid by bank transfer'];
        $result = staff_acct_post(['date' => date('Y-m-d'), 'memo' => staff_payroll_label($period) . ' salaries paid', 'source' => 'payroll', 'source_ref' => 'pay:' . $period], $lines, $actorId);
        if (!is_array($result)) {
            staff_run('UPDATE salary_payments SET journal_id = ? WHERE id IN (' . implode(',', array_fill(0, count($ps), '?')) . ')', array_merge([$result], array_column($ps, 'id')));
        }
    }
}

// ---- Paystack -------------------------------------------------------------------------------------------

/** live / test with a key; mock on a computer without a key (nothing real is sent); off on the server without a key. */
function staff_paystack_mode(): string
{
    $key = trim((string) config('paystack.secret_key', ''));
    if ($key === '') {
        return in_array(PHP_SAPI, ['cli', 'cli-server'], true) ? 'mock' : 'off';
    }
    return str_starts_with($key, 'sk_live_') ? 'live' : 'test';
}

function staff_paystack_call(string $method, string $path, ?array $body = null): array
{
    $mode = staff_paystack_mode();
    if ($mode === 'off') {
        return ['error' => 'Salary payments need the Paystack secret key in the server settings.'];
    }
    $ch = curl_init('https://api.paystack.co' . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . config('paystack.secret_key'), 'Content-Type: application/json', 'Accept: application/json'],
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($json) || $code >= 400 || empty($json['status'])) {
        return ['error' => 'Paystack: ' . (is_array($json) && !empty($json['message']) ? $json['message'] : 'no answer (' . $code . ')')];
    }
    return ['data' => $json['data'] ?? null];
}

/** Paystack's fee for one transfer: ₦10 up to ₦5,000, ₦25 up to ₦50,000, ₦50 above. */
function staff_paystack_fee(int $kobo): int
{
    return $kobo <= 500000 ? 1000 : ($kobo <= 5000000 ? 2500 : 5000);
}

function staff_paystack_balance(): ?int
{
    if (staff_paystack_mode() === 'mock') {
        return 5000000000; // ₦50m pretend balance on a computer
    }
    $r = staff_paystack_call('GET', '/balance');
    if (isset($r['error'])) {
        return null;
    }
    foreach ((array) $r['data'] as $b) {
        if (($b['currency'] ?? '') === 'NGN') {
            return (int) $b['balance'];
        }
    }
    return 0;
}

/** A transfer recipient for the person's verified account, made once and reused until the account changes. */
function staff_paystack_recipient(array $employee): array
{
    if (empty($employee['bank_account_enc']) || empty($employee['bank_verified_at']) || empty($employee['bank_code'])) {
        return ['error' => 'Bank details not verified'];
    }
    $account = (string) staff_decrypt($employee['bank_account_enc']);
    $name = (string) staff_decrypt($employee['bank_account_name_enc']);
    $mode = staff_paystack_mode();
    $for = $mode . ':' . substr(hash('sha256', $account . '|' . $employee['bank_code']), 0, 24);
    if ($employee['paystack_recipient_code'] && $employee['paystack_recipient_for'] === $for) {
        return ['code' => $employee['paystack_recipient_code']];
    }
    if ($mode === 'mock') {
        if (str_ends_with($account, '0000')) {
            return ['error' => 'Paystack couldn’t add this account (practice refusal for accounts ending 0000)'];
        }
        $code = 'RCP_mock_' . substr($account, -4);
    } else {
        $r = staff_paystack_call('POST', '/transferrecipient', ['type' => 'nuban', 'name' => $name, 'account_number' => $account, 'bank_code' => $employee['bank_code'], 'currency' => 'NGN']);
        if (isset($r['error'])) {
            return $r;
        }
        $code = (string) ($r['data']['recipient_code'] ?? '');
    }
    staff_run('UPDATE employees SET paystack_recipient_code = ?, paystack_recipient_for = ?, updated_at = ? WHERE id = ?', [$code, $for, staff_now(), $employee['id']]);
    return ['code' => $code];
}

/** Up to 100 transfers. Returns [reference => [status, transfer_code, reason]] or ['error' => …]. */
function staff_paystack_bulk(array $transfers): array
{
    if (staff_paystack_mode() === 'mock') {
        $out = [];
        foreach ($transfers as $t) {
            $out[$t['reference']] = ['status' => 'success', 'transfer_code' => 'TRF_mock_' . substr($t['reference'], -6), 'reason' => null];
        }
        return $out;
    }
    $r = staff_paystack_call('POST', '/transfer/bulk', ['currency' => 'NGN', 'source' => 'balance', 'transfers' => array_map(fn ($t) => [
        'amount' => $t['amount'], 'recipient' => $t['recipient'], 'reference' => $t['reference'], 'reason' => $t['reason'],
    ], $transfers)]);
    if (isset($r['error'])) {
        return $r;
    }
    $by = [];
    foreach ((array) $r['data'] as $d) {
        $by[$d['reference'] ?? ''] = $d;
    }
    $out = [];
    foreach ($transfers as $t) {
        $s = $by[$t['reference']]['status'] ?? '';
        $out[$t['reference']] = ['status' => $s === 'success' ? 'success' : ($s === 'failed' ? 'failed' : 'pending'), 'transfer_code' => $by[$t['reference']]['transfer_code'] ?? null, 'reason' => null];
    }
    return $out;
}

function staff_paystack_verify(string $reference): array
{
    if (staff_paystack_mode() === 'mock') {
        return ['status' => 'success', 'reason' => null];
    }
    $r = staff_paystack_call('GET', '/transfer/verify/' . rawurlencode($reference));
    if (isset($r['error'])) {
        return ['status' => 'pending', 'reason' => null];
    }
    $s = (string) ($r['data']['status'] ?? '');
    return ['status' => $s === 'success' ? 'success' : (in_array($s, ['failed', 'reversed'], true) ? 'failed' : 'pending'), 'reason' => $r['data']['reason'] ?? null];
}

// ---- Paying ---------------------------------------------------------------------------------------------

/** Salaries to pay now: not held, above zero, with no payment waiting or done. */
function staff_payroll_due(string $runId): array
{
    return staff_all("SELECT i.*, e.full_name FROM payroll_items i JOIN employees e ON e.id = i.employee_id
        WHERE i.run_id = ? AND i.held = 0 AND i.net_kobo > 0
          AND NOT EXISTS (SELECT 1 FROM salary_payments p WHERE p.item_id = i.id AND p.status IN ('pending','success'))
        ORDER BY e.employee_code", [$runId]);
}

function staff_payroll_pay_preview(string $runId): array
{
    $due = staff_payroll_due($runId);
    $total = array_sum(array_map(fn ($i) => (int) $i['net_kobo'], $due));
    $fees = array_sum(array_map(fn ($i) => staff_paystack_fee((int) $i['net_kobo']), $due));
    return ['count' => count($due), 'total' => $total, 'fees' => $fees, 'mode' => staff_paystack_mode(), 'balance' => $due ? staff_paystack_balance() : null];
}

function staff_payroll_reference(string $period, string $itemId, int $attempt): string
{
    return 'hlts_sal_' . str_replace('-', '', $period) . '_' . substr(str_replace('-', '', $itemId), 0, 10) . '_' . $attempt;
}

/**
 * Pay every due salary through Paystack. The total must be typed again; if the balance is short nothing is
 * sent. Each payment row is written before sending and (item, attempt) is unique, so nobody is paid twice.
 */
function staff_payroll_pay(array $session, string $period, string $typedTotal): array
{
    $run = staff_payroll_run($period);
    if (!$run || !in_array($run['status'], ['approved', 'paid'], true)) {
        return ['error' => 'Approve the run before paying.'];
    }
    $mode = staff_paystack_mode();
    if ($mode === 'off') {
        return ['error' => 'Paystack isn’t connected on this server, so salaries can’t be sent from here. Pay by bank transfer and record each payment.'];
    }
    $due = staff_payroll_due($run['id']);
    if (!$due) {
        return ['error' => 'Everyone due has been paid, or is waiting for Paystack.'];
    }
    $total = array_sum(array_map(fn ($i) => (int) $i['net_kobo'], $due));
    if (staff_parse_naira($typedTotal) !== $total) {
        return ['error' => 'The total you typed doesn’t match. Type ' . staff_naira($total, true) . ' exactly to confirm.'];
    }
    $fees = array_sum(array_map(fn ($i) => staff_paystack_fee((int) $i['net_kobo']), $due));
    $balance = staff_paystack_balance();
    if ($balance === null) {
        return ['error' => 'Paystack didn’t answer when asked for the balance. Nothing was sent. Try again shortly.'];
    }
    if ($balance < $total + $fees) {
        return ['error' => 'The Paystack balance is ' . staff_naira($balance, true) . ', short by ' . staff_naira($total + $fees - $balance, true) . '. Top it up, then press Pay again. Nothing was sent.'];
    }
    $rows = [];
    $failed = 0;
    foreach ($due as $it) {
        $attempt = (int) staff_value('SELECT COUNT(*) FROM salary_payments WHERE item_id = ?', [$it['id']]) + 1;
        $ref = staff_payroll_reference($period, $it['id'], $attempt);
        $base = ['id' => staff_uuid(), 'item_id' => $it['id'], 'attempt' => $attempt, 'reference' => $ref, 'amount_kobo' => (int) $it['net_kobo'],
            'fee_kobo' => 0, 'method' => 'paystack', 'mode' => $mode, 'recorded_by' => $session['user_id'], 'created_at' => staff_now(), 'updated_at' => staff_now()];
        $recipient = staff_paystack_recipient(staff_employee($it['employee_id']) ?? []);
        if (isset($recipient['error'])) {
            staff_insert('salary_payments', $base + ['status' => 'failed', 'fail_reason' => mb_substr($recipient['error'] . '. Pay by bank transfer and record it, or fix the bank details.', 0, 300)]);
            $failed++;
            continue;
        }
        try {
            staff_insert('salary_payments', $base + ['status' => 'pending']);
        } catch (PDOException $e) {
            continue; // someone else is paying this one right now
        }
        $rows[] = ['id' => $base['id'], 'reference' => $ref, 'amount' => (int) $it['net_kobo'], 'recipient' => $recipient['code'], 'reason' => staff_payroll_label($period) . ' salary'];
    }
    $sent = 0;
    $succeeded = [];
    foreach (array_chunk($rows, 100) as $batch) {
        $results = staff_paystack_bulk($batch);
        if (isset($results['error'])) {
            foreach ($batch as $b) {
                staff_run("UPDATE salary_payments SET status = 'failed', fail_reason = ?, updated_at = ? WHERE id = ?", [mb_substr($results['error'], 0, 300), staff_now(), $b['id']]);
            }
            $failed += count($batch);
            continue;
        }
        foreach ($batch as $b) {
            $res = $results[$b['reference']] ?? ['status' => 'pending', 'transfer_code' => null, 'reason' => null];
            $fee = $res['status'] === 'failed' ? 0 : staff_paystack_fee($b['amount']);
            staff_run('UPDATE salary_payments SET status = ?, transfer_code = ?, fail_reason = ?, fee_kobo = ?, updated_at = ? WHERE id = ?',
                [$res['status'], $res['transfer_code'], $res['reason'], $fee, staff_now(), $b['id']]);
            if ($res['status'] === 'failed') {
                $failed++;
            } else {
                $sent++;
                if ($res['status'] === 'success') {
                    $succeeded[] = $b['id'];
                }
            }
        }
    }
    staff_payroll_post_payments($succeeded, $session['user_id']);
    staff_audit('payroll.paid', $session['user_id'], 'payroll_run', $period, ['sent' => $sent, 'failed' => $failed, 'total' => $total, 'mode' => $mode]);
    staff_payroll_settle($run['id']);
    return ['sent' => $sent, 'failed' => $failed, 'total' => $total, 'mode' => $mode];
}

/** A salary paid by the organisation's own bank transfer (or one Paystack couldn't send, or a held one). */
function staff_payroll_record_outside(array $session, string $itemId, array $in): ?string
{
    $ref = trim((string) ($in['bank_reference'] ?? ''));
    if ($ref === '' || mb_strlen($ref) > 80) {
        return 'Type the bank’s reference for the transfer.';
    }
    $from = staff_acct_account((string) ($in['paid_from'] ?? ''));
    if (!$from || !in_array($from['subtype'], ['bank', 'cash'], true) || $from['system_key'] === 'paystack') {
        return 'Choose the bank account it was paid from.';
    }
    $it = staff_one('SELECT i.*, r.period, r.status AS run_status FROM payroll_items i JOIN payroll_runs r ON r.id = i.run_id WHERE i.id = ?', [$itemId]);
    if (!$it || !in_array($it['run_status'], STAFF_PAYROLL_FINAL, true) || (int) $it['net_kobo'] <= 0) {
        return 'Only an approved salary that is due can be recorded as paid.';
    }
    if (staff_value("SELECT 1 FROM salary_payments WHERE item_id = ? AND status IN ('pending','success')", [$itemId])) {
        return 'This salary has already been paid, or is waiting for Paystack.';
    }
    $attempt = (int) staff_value('SELECT COUNT(*) FROM salary_payments WHERE item_id = ?', [$itemId]) + 1;
    $id = staff_uuid();
    staff_insert('salary_payments', ['id' => $id, 'item_id' => $itemId, 'attempt' => $attempt, 'reference' => staff_payroll_reference($it['period'], $itemId, $attempt),
        'amount_kobo' => (int) $it['net_kobo'], 'fee_kobo' => 0, 'status' => 'success', 'method' => 'outside', 'mode' => null, 'bank_reference' => $ref,
        'paid_from' => $from['id'], 'recorded_by' => $session['user_id'], 'created_at' => staff_now(), 'updated_at' => staff_now()]);
    staff_audit('payroll.paid_outside', $session['user_id'], 'payroll_item', $itemId, ['reference' => $ref, 'amount' => (int) $it['net_kobo']]);
    staff_payroll_post_payments([$id], $session['user_id']);
    staff_payroll_settle($it['run_id']);
    return null;
}

/** Ask Paystack about transfers still waiting. */
function staff_payroll_refresh(array $session, string $period): array
{
    $run = staff_payroll_run($period);
    if (!$run) {
        return ['checked' => 0, 'changed' => 0];
    }
    $pending = staff_all("SELECT p.* FROM salary_payments p JOIN payroll_items i ON i.id = p.item_id WHERE i.run_id = ? AND p.status = 'pending' AND p.method = 'paystack'", [$run['id']]);
    $changed = 0;
    $succeeded = [];
    foreach ($pending as $p) {
        $r = staff_paystack_verify($p['reference']);
        if ($r['status'] !== 'pending') {
            staff_run('UPDATE salary_payments SET status = ?, fail_reason = ?, fee_kobo = ?, updated_at = ? WHERE id = ?',
                [$r['status'], $r['status'] === 'failed' ? mb_substr((string) ($r['reason'] ?: 'Paystack reports this transfer failed'), 0, 300) : null, $r['status'] === 'success' ? (int) $p['fee_kobo'] : 0, staff_now(), $p['id']]);
            $changed++;
            if ($r['status'] === 'success') {
                $succeeded[] = $p['id'];
            }
        }
    }
    staff_payroll_post_payments($succeeded, $session['user_id']);
    staff_payroll_settle($run['id']);
    return ['checked' => count($pending), 'changed' => $changed];
}

/** When every payable salary has been paid, the run is Paid and staff are told their payslip is ready. */
function staff_payroll_settle(string $runId): void
{
    $run = staff_one('SELECT * FROM payroll_runs WHERE id = ?', [$runId]);
    if (!$run || $run['status'] !== 'approved') {
        return;
    }
    $toPay = staff_all('SELECT i.id, e.user_id FROM payroll_items i JOIN employees e ON e.id = i.employee_id WHERE i.run_id = ? AND i.held = 0 AND i.net_kobo > 0', [$runId]);
    if (!$toPay) {
        return;
    }
    foreach ($toPay as $i) {
        if (!staff_value("SELECT 1 FROM salary_payments WHERE item_id = ? AND status = 'success'", [$i['id']])) {
            return;
        }
    }
    staff_run("UPDATE payroll_runs SET status = 'paid', paid_at = ?, updated_at = ? WHERE id = ?", [staff_now(), staff_now(), $runId]);
    staff_notify(array_values(array_filter(array_column($toPay, 'user_id'))), 'Salary paid', 'Your ' . staff_payroll_label($run['period']) . ' salary has been paid. Your payslip is under Me › Payslips.', '/me/payslips');
}

/** Paid runs lock once their month is over. */
function staff_payroll_lock_finished(): int
{
    return staff_run("UPDATE payroll_runs SET status = 'locked', locked_at = ?, updated_at = ? WHERE status = 'paid' AND period < ?", [staff_now(), staff_now(), date('Y-m')]);
}

function staff_payroll_payments(string $runId): array
{
    return staff_all('SELECT p.*, e.full_name, e.employee_code, a.name AS paid_from_name FROM salary_payments p JOIN payroll_items i ON i.id = p.item_id
        JOIN employees e ON e.id = i.employee_id LEFT JOIN acct_accounts a ON a.id = p.paid_from WHERE i.run_id = ? ORDER BY p.created_at DESC, e.full_name', [$runId]);
}

// ---- Loans and advances ---------------------------------------------------------------------------------

function staff_payroll_loan_balance(string $loanId): int
{
    $l = staff_one('SELECT principal_kobo FROM staff_loans WHERE id = ?', [$loanId]);
    $repaid = (int) staff_value("SELECT COALESCE(SUM(x.amount_kobo), 0) FROM payroll_loan_repayments x JOIN payroll_runs r ON r.id = x.run_id
        WHERE x.loan_id = ? AND r.status IN ('approved','paid','locked')", [$loanId]);
    return $l ? max(0, (int) $l['principal_kobo'] - $repaid) : 0;
}

function staff_payroll_loans(): array
{
    $rows = staff_all('SELECT l.*, e.full_name, e.employee_code, c.name AS created_by_name, d.name AS decided_by_name FROM staff_loans l
        JOIN employees e ON e.id = l.employee_id LEFT JOIN users c ON c.id = l.created_by LEFT JOIN users d ON d.id = l.decided_by
        ORDER BY CASE l.status WHEN \'pending\' THEN 0 WHEN \'active\' THEN 1 ELSE 2 END, l.created_at DESC');
    foreach ($rows as &$r) {
        $r['balance_kobo'] = in_array($r['status'], ['active', 'cleared'], true) ? staff_payroll_loan_balance($r['id']) : (int) $r['principal_kobo'];
    }
    return $rows;
}

function staff_payroll_add_loan(array $session, array $in)
{
    $employee = staff_employee((string) ($in['employee_id'] ?? ''));
    if (!$employee) {
        return ['error' => 'Choose the staff member.'];
    }
    $kind = ($in['kind'] ?? '') === 'advance' ? 'advance' : 'loan';
    $principal = staff_parse_naira((string) ($in['amount'] ?? ''));
    $instalment = staff_parse_naira((string) ($in['instalment'] ?? ''));
    if (!$principal || $principal <= 0) {
        return ['error' => 'Enter the amount given.'];
    }
    if (!$instalment || $instalment <= 0 || $instalment > $principal) {
        return ['error' => 'The monthly repayment must be above zero and no more than the amount.'];
    }
    $start = (string) ($in['start_period'] ?? '');
    if (!staff_payroll_period_ok($start)) {
        return ['error' => 'Choose the first month to repay.'];
    }
    $startRun = staff_payroll_run($start);
    if ($startRun && !in_array($startRun['status'], STAFF_PAYROLL_OPEN, true)) {
        return ['error' => staff_payroll_label($start) . ' payroll is already approved. Start repayments the month after.'];
    }
    $reason = trim((string) ($in['reason'] ?? ''));
    if (mb_strlen($reason) < 3 || mb_strlen($reason) > 300) {
        return ['error' => 'Say what it is for.'];
    }
    $id = staff_uuid();
    staff_insert('staff_loans', ['id' => $id, 'employee_id' => $employee['id'], 'kind' => $kind, 'principal_kobo' => $principal, 'instalment_kobo' => $instalment,
        'start_period' => $start, 'reason' => $reason, 'status' => 'pending', 'created_by' => $session['user_id'], 'created_at' => staff_now()]);
    staff_audit('payroll.loan_requested', $session['user_id'], 'staff_loan', $id, ['amount' => $principal, 'employee' => $employee['id']]);
    $others = array_values(array_diff(staff_users_with_roles(['ceo', 'finance_officer']), [$session['user_id']]));
    staff_notify($others, 'A staff ' . $kind . ' needs approval', $employee['full_name'] . ': ' . staff_naira($principal), '/payroll/loans');
    return $id;
}

/**
 * Approve (and record where the money came from) or reject a loan. The person who entered it can't approve it.
 * paid_from: a bank or cash account (posts Dr staff loans, Cr that account), or 'none' if it is already in the books.
 */
function staff_payroll_decide_loan(array $session, string $id, bool $approve, array $in): ?string
{
    $l = staff_one('SELECT * FROM staff_loans WHERE id = ?', [$id]);
    if (!$l || $l['status'] !== 'pending') {
        return 'That loan isn’t waiting for a decision.';
    }
    if ($l['created_by'] === $session['user_id']) {
        return 'You entered this loan, so someone else must decide on it.';
    }
    $note = trim((string) ($in['note'] ?? ''));
    if (!$approve) {
        if (mb_strlen($note) < 3) {
            return 'Say why it’s being turned down.';
        }
        staff_run("UPDATE staff_loans SET status = 'rejected', decided_by = ?, decided_at = ?, decision_note = ? WHERE id = ?", [$session['user_id'], staff_now(), mb_substr($note, 0, 300), $id]);
        staff_audit('payroll.loan_rejected', $session['user_id'], 'staff_loan', $id, ['note' => $note]);
        return null;
    }
    $journal = null;
    $paidFrom = (string) ($in['paid_from'] ?? '');
    if ($paidFrom !== 'none') {
        $from = staff_acct_account($paidFrom);
        if (!$from || !in_array($from['subtype'], ['bank', 'cash'], true)) {
            return 'Choose the account the money was paid from, or “Already in the books”.';
        }
        $e = staff_employee($l['employee_id']);
        $r = staff_acct_post(['date' => date('Y-m-d'), 'memo' => ucfirst($l['kind']) . ' to ' . ($e['full_name'] ?? 'staff'), 'source' => 'payroll', 'source_ref' => 'loan:' . $id], [
            ['account' => 'staff_loans', 'debit' => (int) $l['principal_kobo'], 'credit' => 0, 'description' => $l['reason']],
            ['account' => $from['id'], 'debit' => 0, 'credit' => (int) $l['principal_kobo'], 'description' => 'Paid out'],
        ], $session['user_id']);
        if (is_array($r)) {
            return 'It couldn’t be recorded in the books: ' . $r['error'];
        }
        $journal = $r;
    }
    staff_run("UPDATE staff_loans SET status = 'active', paid_from = ?, journal_id = ?, decided_by = ?, decided_at = ?, decision_note = ? WHERE id = ?",
        [$paidFrom === 'none' ? null : $paidFrom, $journal, $session['user_id'], staff_now(), $note ?: null, $id]);
    staff_audit('payroll.loan_approved', $session['user_id'], 'staff_loan', $id, ['journal' => $journal]);
    staff_payroll_reset_open('tax_reviewed');
    return null;
}

function staff_payroll_cancel_loan(array $session, string $id, string $note): ?string
{
    $l = staff_one('SELECT * FROM staff_loans WHERE id = ?', [$id]);
    if (!$l || !in_array($l['status'], ['pending', 'active'], true)) {
        return 'Only a pending or active loan can be stopped.';
    }
    if (mb_strlen(trim($note)) < 3) {
        return 'Say why it’s being stopped.';
    }
    staff_run("UPDATE staff_loans SET status = 'cancelled', decision_note = ?, decided_by = ?, decided_at = ? WHERE id = ?", [mb_substr(trim($note), 0, 300), $session['user_id'], staff_now(), $id]);
    staff_audit('payroll.loan_cancelled', $session['user_id'], 'staff_loan', $id, ['note' => $note, 'balance' => staff_payroll_loan_balance($id)]);
    staff_payroll_reset_open('tax_reviewed');
    return null;
}

// ---- Remittances ----------------------------------------------------------------------------------------

const STAFF_PAYROLL_REMIT = [
    'paye' => ['PAYE (Lagos State IRS)', 'paye'],
    'pension' => ['Pension (to each PFA)', 'pension'],
    'nhf' => ['NHF (Federal Mortgage Bank)', 'nhf'],
    'nhis' => ['NHIS', 'other_deductions'],
    'nsitf' => ['NSITF', 'nsitf'],
    'itf' => ['ITF', 'itf'],
];

/** Who is owed what for a month: [kind => [rows, total, paid]]. */
function staff_payroll_remittance(array $run): array
{
    $items = staff_all('SELECT i.*, e.full_name, e.employee_code, p.tin, p.rsa_pin, p.pfa FROM payroll_items i JOIN employees e ON e.id = i.employee_id
        LEFT JOIN payroll_profiles p ON p.employee_id = e.id WHERE i.run_id = ? ORDER BY e.full_name', [$run['id']]);
    $out = [];
    foreach (STAFF_PAYROLL_REMIT as $kind => [$label]) {
        $rows = [];
        foreach ($items as $i) {
            $amount = match ($kind) {
                'paye' => (int) $i['tax_kobo'],
                'pension' => (int) $i['pension_kobo'] + (int) $i['employer_pension_kobo'],
                'nhf' => (int) $i['nhf_kobo'], 'nhis' => (int) $i['nhis_kobo'], 'nsitf' => (int) $i['nsitf_kobo'], 'itf' => (int) $i['itf_kobo'],
            };
            if ($amount > 0) {
                $rows[] = ['name' => $i['full_name'], 'code' => $i['employee_code'], 'tin' => $i['tin'], 'rsa_pin' => $i['rsa_pin'], 'pfa' => $i['pfa'],
                    'gross' => (int) $i['gross_kobo'], 'staff_part' => $kind === 'pension' ? (int) $i['pension_kobo'] : null,
                    'employer_part' => $kind === 'pension' ? (int) $i['employer_pension_kobo'] : null, 'amount' => $amount];
            }
        }
        if ($kind === 'pension') {
            usort($rows, fn ($a, $b) => [(string) $a['pfa'], $a['name']] <=> [(string) $b['pfa'], $b['name']]);
        }
        $paid = (int) staff_value('SELECT COALESCE(SUM(amount_kobo), 0) FROM payroll_remittances WHERE period = ? AND kind = ?', [$run['period'], $kind]);
        $out[$kind] = ['label' => $label, 'rows' => $rows, 'total' => array_sum(array_column($rows, 'amount')), 'paid' => $paid];
    }
    return $out;
}

function staff_payroll_record_remittance(array $session, string $period, array $in): ?string
{
    $run = staff_payroll_run($period);
    if (!$run || !in_array($run['status'], STAFF_PAYROLL_FINAL, true)) {
        return 'Remittances are recorded once the month’s payroll is approved.';
    }
    $kind = (string) ($in['kind'] ?? '');
    if (!isset(STAFF_PAYROLL_REMIT[$kind])) {
        return 'Choose what was paid.';
    }
    $amount = staff_parse_naira((string) ($in['amount'] ?? ''));
    if (!$amount || $amount <= 0) {
        return 'Enter the amount paid.';
    }
    $date = staff_parse_date((string) ($in['paid_on'] ?? ''));
    if (!$date || $date > date('Y-m-d')) {
        return 'Choose the date it was paid (not in the future).';
    }
    $from = staff_acct_account((string) ($in['paid_from'] ?? ''));
    if (!$from || !in_array($from['subtype'], ['bank', 'cash'], true)) {
        return 'Choose the account it was paid from.';
    }
    $ref = mb_substr(trim((string) ($in['reference'] ?? '')), 0, 80) ?: null;
    [$label, $liability] = STAFF_PAYROLL_REMIT[$kind];
    $r = staff_acct_post(['date' => $date, 'memo' => $label . ' for ' . staff_payroll_label($period) . ' paid' . ($ref ? ' (' . $ref . ')' : ''), 'source' => 'payroll', 'source_ref' => 'remit:' . $period . ':' . $kind], [
        ['account' => $liability, 'debit' => $amount, 'credit' => 0, 'description' => $label],
        ['account' => $from['id'], 'debit' => 0, 'credit' => $amount, 'description' => $ref],
    ], $session['user_id']);
    if (is_array($r)) {
        return 'It couldn’t be recorded in the books: ' . $r['error'];
    }
    staff_insert('payroll_remittances', ['id' => staff_uuid(), 'period' => $period, 'kind' => $kind, 'amount_kobo' => $amount, 'paid_on' => $date, 'paid_from' => $from['id'],
        'reference' => $ref, 'journal_id' => $r, 'by_id' => $session['user_id'], 'created_at' => staff_now()]);
    staff_audit('payroll.remitted', $session['user_id'], 'payroll_run', $period, ['kind' => $kind, 'amount' => $amount, 'journal' => $r]);
    return null;
}

function staff_payroll_remittances_paid(string $period): array
{
    return staff_all('SELECT r.*, a.name AS account_name, u.name AS by_name FROM payroll_remittances r LEFT JOIN acct_accounts a ON a.id = r.paid_from
        LEFT JOIN users u ON u.id = r.by_id WHERE r.period = ? ORDER BY r.paid_on DESC', [$period]);
}

// ---- Payslips and the year's summary --------------------------------------------------------------------

/** A person's payslips: approved, paid or locked months, newest first. */
function staff_payroll_payslips_for(string $employeeId): array
{
    return staff_all("SELECT i.*, r.period, r.status AS run_status,
        (SELECT COUNT(*) FROM salary_payments p WHERE p.item_id = i.id AND p.status = 'success') AS paid
        FROM payroll_items i JOIN payroll_runs r ON r.id = i.run_id WHERE i.employee_id = ? AND r.status IN ('approved','paid','locked') ORDER BY r.period DESC", [$employeeId]);
}

/** One payslip with everything the PDF needs, or null. */
function staff_payroll_payslip(string $itemId): ?array
{
    $it = staff_one("SELECT i.*, r.period, r.status AS run_status, e.full_name, e.employee_code, e.position, e.user_id, e.bank_last4, e.bank_name_enc,
        p.tin, p.rsa_pin, p.pfa FROM payroll_items i JOIN payroll_runs r ON r.id = i.run_id JOIN employees e ON e.id = i.employee_id
        LEFT JOIN payroll_profiles p ON p.employee_id = e.id WHERE i.id = ?", [$itemId]);
    if (!$it) {
        return null;
    }
    $it['detail'] = json_decode((string) $it['detail'], true) ?: [];
    $it['bank_name'] = $it['bank_name_enc'] ? staff_decrypt($it['bank_name_enc']) : null;
    unset($it['bank_name_enc']);
    $year = substr($it['period'], 0, 4);
    $it['ytd'] = staff_one("SELECT COALESCE(SUM(i.gross_kobo),0) AS gross, COALESCE(SUM(i.pension_kobo),0) AS pension, COALESCE(SUM(i.tax_kobo),0) AS tax, COALESCE(SUM(i.net_kobo),0) AS net
        FROM payroll_items i JOIN payroll_runs r ON r.id = i.run_id WHERE i.employee_id = ? AND r.period BETWEEN ? AND ? AND r.status IN ('approved','paid','locked')",
        [$it['employee_id'], $year . '-01', $it['period']]);
    $it['payment'] = staff_one("SELECT * FROM salary_payments WHERE item_id = ? AND status = 'success' ORDER BY updated_at DESC LIMIT 1", [$itemId]);
    return $it;
}

/** Each person's totals for a calendar year (approved months only). */
function staff_payroll_tax_year(string $year): array
{
    return staff_all("SELECT e.id, e.full_name, e.employee_code, p.tin, COUNT(*) AS months, SUM(i.gross_kobo) AS gross, SUM(i.pension_kobo) AS pension, SUM(i.nhf_kobo) AS nhf,
        SUM(i.nhis_kobo) AS nhis, SUM(i.tax_kobo) AS tax, SUM(i.penalties_kobo) AS penalties, SUM(i.bonus_kobo) AS bonus, SUM(i.net_kobo) AS net
        FROM payroll_items i JOIN payroll_runs r ON r.id = i.run_id JOIN employees e ON e.id = i.employee_id LEFT JOIN payroll_profiles p ON p.employee_id = e.id
        WHERE r.period BETWEEN ? AND ? AND r.status IN ('approved','paid','locked')
        GROUP BY e.id, e.full_name, e.employee_code, p.tin ORDER BY e.full_name", [$year . '-01', $year . '-12']);
}
