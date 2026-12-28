<?php
/**
 * Expense claims (spending vouchers). Any staff member asks, with receipts or photos attached;
 * someone else approves (the CEO from the set amount up); Finance pays it, which posts
 * Dr the expense account, Cr the bank or cash account it was paid from.
 */

declare(strict_types=1);

const STAFF_EXP_STATUS = ['pending' => 'Waiting for approval', 'approved' => 'Approved, to pay', 'declined' => 'Turned down', 'paid' => 'Paid', 'cancelled' => 'Cancelled'];
const STAFF_EXP_FILE_TYPES = ['pdf', 'jpg', 'png', 'webp'];
const STAFF_EXP_FILE_MAX = 4000000;
/** Payroll costs are paid through payroll, and depreciation is calculated: never claimed. */
const STAFF_EXP_NOT_CLAIMABLE = ['salaries', 'employer_pension', 'nsitf_expense', 'itf_expense', 'depreciation'];

function staff_exp_accounts(): array
{
    return array_values(array_filter(staff_acct_accounts(true), fn ($a) => $a['type'] === 'expense'
        && $a['subtype'] !== 'depreciation' && !in_array($a['system_key'], STAFF_EXP_NOT_CLAIMABLE, true)));
}

function staff_exp_claim(string $id): ?array
{
    $c = staff_one('SELECT x.*, u.name AS requester_name, a.code AS account_code, a.name AS account_name, d.name AS decided_by_name,
            p.name AS paid_by_name, f.name AS paid_from_name
        FROM expense_claims x JOIN users u ON u.id = x.requested_by LEFT JOIN acct_accounts a ON a.id = x.account_id
        LEFT JOIN users d ON d.id = x.decided_by LEFT JOIN users p ON p.id = x.paid_by LEFT JOIN acct_accounts f ON f.id = x.paid_from
        WHERE x.id = ?', [$id]);
    if ($c) {
        $c['files'] = staff_all('SELECT * FROM expense_files WHERE claim_id = ? ORDER BY created_at', [$id]);
    }
    return $c;
}

/** Filters: status (or 'open' = pending + approved), mine (user id), account, q. */
function staff_exp_claims(array $f = [], int $limit = 300): array
{
    $where = ['1 = 1'];
    $params = [];
    if (($f['status'] ?? '') === 'open') {
        $where[] = "x.status IN ('pending','approved')";
    } elseif (isset(STAFF_EXP_STATUS[$f['status'] ?? ''])) {
        $where[] = 'x.status = ?';
        $params[] = $f['status'];
    }
    if (!empty($f['mine'])) {
        $where[] = 'x.requested_by = ?';
        $params[] = $f['mine'];
    }
    if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
        $where[] = '(x.number LIKE ? OR x.title LIKE ? OR u.name LIKE ? OR x.payee LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%", "%$q%");
    }
    return staff_all('SELECT x.*, u.name AS requester_name, a.name AS account_name,
            (SELECT COUNT(*) FROM expense_files f WHERE f.claim_id = x.id) AS file_count
        FROM expense_claims x JOIN users u ON u.id = x.requested_by LEFT JOIN acct_accounts a ON a.id = x.account_id
        WHERE ' . implode(' AND ', $where) . " ORDER BY CASE x.status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END, x.created_at DESC LIMIT " . (int) $limit, $params);
}

/** Who may see a claim: the person who asked, and Finance/CEO. */
function staff_exp_can_view(array $session, array $claim): bool
{
    return $claim['requested_by'] === $session['user_id']
        || staff_can($session['roles'], 'expenses.approve') || staff_can($session['roles'], 'expenses.pay');
}

/** Can this person approve this claim? Returns null if yes, or the reason not. */
function staff_exp_decide_problem(array $session, array $claim): ?string
{
    if ($claim['status'] !== 'pending') {
        return 'This claim has already been decided.';
    }
    if ($claim['requested_by'] === $session['user_id']) {
        return 'Someone else has to decide your own claim.';
    }
    if (!staff_can($session['roles'], 'expenses.approve')) {
        return 'You can’t approve expense claims.';
    }
    if ((int) $claim['needs_ceo'] && !in_array('ceo', $session['roles'], true)) {
        return 'Claims of ' . staff_naira(staff_fin_settings()['expense_ceo_kobo']) . ' or more are approved by the CEO.';
    }
    return null;
}

/** A new claim with its files. Returns the id or ['error' => …]. $files: a $_FILES entry with several files. */
function staff_exp_create(array $session, array $in, array $files = [])
{
    $title = trim((string) ($in['title'] ?? ''));
    $amount = staff_parse_naira((string) ($in['amount'] ?? ''));
    $accounts = [];
    foreach (staff_exp_accounts() as $a) {
        $accounts[$a['id']] = $a;
    }
    $account = $accounts[(string) ($in['account_id'] ?? '')] ?? null;
    $spentText = trim((string) ($in['spent_on'] ?? ''));
    $spent = $spentText === '' ? null : staff_parse_date($spentText);
    if (mb_strlen($title) < 3 || mb_strlen($title) > 160) {
        return ['error' => 'Say what the money is for.'];
    }
    if ($amount === null || $amount <= 0) {
        return ['error' => 'Enter the amount.'];
    }
    if (!$account) {
        return ['error' => 'Choose what kind of spending it is.'];
    }
    if ($spentText !== '' && (!$spent || $spent > staff_fin_today())) {
        return ['error' => 'The date you spent it must be a real date, not in the future.'];
    }
    $uploads = staff_exp_file_list($files);
    if (count($uploads) > 5) {
        return ['error' => 'Attach up to 5 files.'];
    }
    $stored = [];
    foreach ($uploads as $f) {
        $s = staff_store_upload($f, STAFF_EXP_FILE_TYPES, STAFF_EXP_FILE_MAX);
        if (isset($s['error'])) {
            foreach ($stored as $done) {
                staff_delete_file($done['stored_name']);
            }
            return ['error' => ($f['name'] ?? 'A file') . ': ' . $s['error']];
        }
        $stored[] = $s;
    }
    if ($spent && !$stored) {
        return ['error' => 'Attach the receipt (a photo is fine) for money you’ve already spent.'];
    }
    $needsCeo = $amount >= (int) staff_fin_settings()['expense_ceo_kobo'] ? 1 : 0;
    $id = staff_uuid();
    staff_fin_tx(function () use ($session, $in, $id, $title, $amount, $account, $spent, $needsCeo, $stored) {
        for ($try = 0; $try < 3; $try++) {
            try {
                staff_insert('expense_claims', [
                    'id' => $id, 'number' => staff_fin_next_number('expense_claims', 'EXP-' . date('ym') . '-'), 'requested_by' => $session['user_id'],
                    'title' => $title, 'details' => mb_substr(trim((string) ($in['details'] ?? '')), 0, 1000) ?: null, 'account_id' => $account['id'],
                    'amount_kobo' => $amount, 'payee' => mb_substr(trim((string) ($in['payee'] ?? '')), 0, 160) ?: null, 'spent_on' => $spent,
                    'status' => 'pending', 'needs_ceo' => $needsCeo, 'created_at' => staff_now(), 'updated_at' => staff_now(),
                ]);
                break;
            } catch (PDOException $e) {
                if ($try === 2) {
                    throw $e;
                }
            }
        }
        foreach ($stored as $s) {
            staff_insert('expense_files', ['id' => staff_uuid(), 'claim_id' => $id, 'original_name' => $s['original_name'], 'stored_name' => $s['stored_name'],
                'content_type' => $s['mime'], 'size_bytes' => $s['size'], 'uploaded_by' => $session['user_id'], 'created_at' => staff_now()]);
        }
        return $id;
    });
    $deciders = array_diff(staff_users_with_roles($needsCeo ? ['ceo'] : ['ceo', 'finance_officer']), [$session['user_id']]);
    staff_notify($deciders, 'Expense claim to decide: ' . $title, $session['user']['name'] . ' · ' . staff_naira($amount), '/expenses/' . $id);
    staff_audit('finance.expense_claimed', $session['user_id'], 'expense', $id, ['amount' => $amount, 'account' => $account['code']]);
    return $id;
}

/** $_FILES['files'] with several files → a list of single-file arrays (empty slots dropped). */
function staff_exp_file_list(array $files): array
{
    if (!isset($files['name'])) {
        return [];
    }
    if (!is_array($files['name'])) {
        return ($files['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE ? [] : [$files];
    }
    $out = [];
    foreach ($files['name'] as $i => $name) {
        if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $out[] = ['name' => $name, 'type' => $files['type'][$i] ?? '', 'tmp_name' => $files['tmp_name'][$i] ?? '', 'error' => $files['error'][$i] ?? 0, 'size' => $files['size'][$i] ?? 0];
    }
    return $out;
}

/** Add a receipt later (the person who asked, until it's paid). */
function staff_exp_add_file(array $session, array $claim, ?array $file): ?string
{
    if ($claim['requested_by'] !== $session['user_id'] || !in_array($claim['status'], ['pending', 'approved'], true)) {
        return 'Files can only be added by the person who asked, before it’s paid.';
    }
    if (count($claim['files']) >= 5) {
        return 'A claim can have up to 5 files.';
    }
    $s = staff_store_upload($file, STAFF_EXP_FILE_TYPES, STAFF_EXP_FILE_MAX);
    if (isset($s['error'])) {
        return $s['error'];
    }
    staff_insert('expense_files', ['id' => staff_uuid(), 'claim_id' => $claim['id'], 'original_name' => $s['original_name'], 'stored_name' => $s['stored_name'],
        'content_type' => $s['mime'], 'size_bytes' => $s['size'], 'uploaded_by' => $session['user_id'], 'created_at' => staff_now()]);
    staff_audit('finance.expense_file_added', $session['user_id'], 'expense', $claim['id']);
    return null;
}

function staff_exp_decide(array $session, string $id, bool $approve, string $note): ?string
{
    $claim = staff_exp_claim($id);
    if (!$claim) {
        return 'That claim doesn’t exist.';
    }
    if ($problem = staff_exp_decide_problem($session, $claim)) {
        return $problem;
    }
    $note = trim($note);
    if (!$approve && mb_strlen($note) < 3) {
        return 'Say why it’s being turned down.';
    }
    $done = staff_run("UPDATE expense_claims SET status = ?, decided_by = ?, decided_at = ?, decision_note = ?, updated_at = ? WHERE id = ? AND status = 'pending'",
        [$approve ? 'approved' : 'declined', $session['user_id'], staff_now(), mb_substr($note, 0, 300) ?: null, staff_now(), $id]);
    if (!$done) {
        return 'This claim has already been decided.';
    }
    staff_notify([$claim['requested_by']], 'Expense claim ' . ($approve ? 'approved' : 'turned down') . ': ' . $claim['title'], $note ?: staff_naira((int) $claim['amount_kobo']), '/expenses/' . $id);
    if ($approve) {
        $payers = array_diff(staff_users_with_roles(['finance_officer']) ?: staff_users_with_roles(['ceo']), [$session['user_id']]);
        staff_notify($payers, 'Expense claim to pay: ' . $claim['title'], $claim['requester_name'] . ' · ' . staff_naira((int) $claim['amount_kobo']), '/expenses/' . $id);
    }
    staff_audit($approve ? 'finance.expense_approved' : 'finance.expense_declined', $session['user_id'], 'expense', $id, ['note' => $note]);
    return null;
}

/** Pay an approved claim from a bank or cash account. $in: paid_from, date, reference. */
function staff_exp_pay(array $session, string $id, array $in): ?string
{
    $claim = staff_exp_claim($id);
    if (!$claim || $claim['status'] !== 'approved') {
        return 'Only an approved claim can be paid.';
    }
    $from = null;
    foreach (staff_bank_accounts() as $b) {
        if ($b['id'] === ($in['paid_from'] ?? '')) {
            $from = $b;
        }
    }
    $date = staff_parse_date($in['date'] ?? null);
    if (!$from) {
        return 'Choose the account it was paid from.';
    }
    if (!$date || $date > staff_fin_today()) {
        return 'Give the date it was paid (not in the future).';
    }
    $reference = mb_substr(trim((string) ($in['reference'] ?? '')), 0, 100) ?: null;
    $payee = $claim['payee'] ?: $claim['requester_name'];
    $r = staff_fin_tx(function () use ($session, $claim, $from, $date, $reference, $payee) {
        $entry = staff_acct_post(['date' => $date, 'memo' => 'Expense ' . $claim['number'] . ': ' . $claim['title'] . ' (' . $payee . ')', 'source' => 'expense', 'source_ref' => $claim['id']], [
            ['account' => $claim['account_id'], 'debit' => (int) $claim['amount_kobo'], 'credit' => 0, 'description' => $claim['title']],
            ['account' => $from['id'], 'debit' => 0, 'credit' => (int) $claim['amount_kobo'], 'description' => $payee . ($reference ? ' · ' . $reference : '')],
        ], $session['user_id']);
        if (is_array($entry)) {
            return $entry;
        }
        $done = staff_run("UPDATE expense_claims SET status = 'paid', paid_from = ?, paid_on = ?, paid_reference = ?, paid_by = ?, entry_id = ?, updated_at = ? WHERE id = ? AND status = 'approved'",
            [$from['id'], $date, $reference, $session['user_id'], $entry, staff_now(), $claim['id']]);
        return $done ? $entry : ['error' => 'This claim was paid meanwhile.'];
    });
    if (is_array($r)) {
        return $r['error'];
    }
    staff_notify([$claim['requested_by']], 'Expense claim paid: ' . $claim['title'], staff_naira((int) $claim['amount_kobo']) . ' from ' . $from['name'], '/expenses/' . $id);
    staff_audit('finance.expense_paid', $session['user_id'], 'expense', $id, ['entry' => $r, 'from' => $from['code']]);
    staff_budget_alerts(substr($date, 0, 7));
    return null;
}

/** The person who asked withdraws it before it's decided. */
function staff_exp_cancel(array $session, string $id): ?string
{
    $done = staff_run("UPDATE expense_claims SET status = 'cancelled', updated_at = ? WHERE id = ? AND requested_by = ? AND status = 'pending'", [staff_now(), $id, $session['user_id']]);
    if (!$done) {
        return 'Only your own claim can be cancelled, before it’s decided.';
    }
    staff_audit('finance.expense_cancelled', $session['user_id'], 'expense', $id);
    return null;
}

/** How a claim would sit against this month's budget for its account (for the approver). */
function staff_exp_budget_effect(array $claim): ?array
{
    $period = date('Y-m');
    $plan = staff_one("SELECT * FROM budget_plans WHERE period = ? AND status = 'approved'", [$period]);
    if (!$plan) {
        return null;
    }
    $budget = (int) staff_value('SELECT amount_kobo FROM budget_lines WHERE plan_id = ? AND account_id = ?', [$plan['id'], $claim['account_id']]);
    $spent = staff_budget_spent($period)[$claim['account_id']] ?? 0;
    $after = $spent + (int) $claim['amount_kobo'];
    return ['period' => $period, 'budget' => $budget, 'spent' => $spent, 'after' => $after, 'pct' => $budget > 0 ? (int) round($after * 100 / $budget) : null];
}
