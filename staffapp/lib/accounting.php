<?php
/**
 * Double-entry accounting: chart of accounts, posting, approval, reversal, closed months,
 * opening balances and settings. Amounts are whole kobo (int).
 *
 * Rules:
 * - Every entry balances (debits = credits) and has at least two lines.
 * - Nothing is ever deleted; a mistake is undone with a reversing entry.
 * - Nothing can be dated inside a closed month, or before the books start (except opening balances).
 * - Manual journals at or above the approval limit wait for a second person.
 * - Other modules post with staff_acct_post() using an account's system key, so the
 *   accountant can rename or renumber accounts without breaking them.
 */
declare(strict_types=1);

const STAFF_ACCT_TYPES = [
    'asset' => 'Assets',
    'liability' => 'Liabilities',
    'equity' => 'Equity',
    'income' => 'Income',
    'expense' => 'Expenses',
];

const STAFF_ACCT_SUBTYPES = [
    'asset' => ['cash' => 'Cash', 'bank' => 'Bank', 'receivable' => 'Money owed to us', 'current' => 'Other current asset', 'fixed_asset' => 'Fixed asset', 'accum_depr' => 'Accumulated depreciation'],
    'liability' => ['payable' => 'Money we owe', 'tax' => 'Tax and statutory', 'payroll' => 'Payroll', 'current' => 'Other current liability', 'loan' => 'Loan'],
    'equity' => ['capital' => 'Capital', 'retained' => 'Retained earnings', 'other' => 'Other equity'],
    'income' => ['operating' => 'Main income', 'other' => 'Other income'],
    'expense' => ['staff' => 'Staff costs', 'operating' => 'Running costs', 'finance' => 'Bank and payment fees', 'depreciation' => 'Depreciation', 'other' => 'Other'],
];

/** The starting chart: a standard Nigerian small-business layout. [code, name, type, subtype, system key]. */
const STAFF_ACCT_DEFAULT_CHART = [
    ['1010', 'Cash in hand', 'asset', 'cash', 'cash'],
    ['1020', 'Bank – main current account', 'asset', 'bank', 'bank_main'],
    ['1030', 'Paystack balance', 'asset', 'bank', 'paystack'],
    ['1100', 'Money owed by schools', 'asset', 'receivable', 'receivable_schools'],
    ['1110', 'Money owed by individual clients', 'asset', 'receivable', 'receivable_individuals'],
    ['1150', 'Staff loans and advances', 'asset', 'current', 'staff_loans'],
    ['1160', 'Withholding tax credits (deducted by clients)', 'asset', 'current', 'wht_receivable'],
    ['1180', 'Prepayments', 'asset', 'current', null],
    ['1500', 'Furniture and fittings', 'asset', 'fixed_asset', null],
    ['1510', 'Computers and equipment', 'asset', 'fixed_asset', 'equipment'],
    ['1520', 'Motor vehicles', 'asset', 'fixed_asset', null],
    ['1590', 'Accumulated depreciation', 'asset', 'accum_depr', 'accum_depr'],
    ['2010', 'Money owed to suppliers', 'liability', 'payable', 'payable_suppliers'],
    ['2020', 'Accrued expenses', 'liability', 'current', null],
    ['2100', 'Net salaries to pay', 'liability', 'payroll', 'net_pay'],
    ['2110', 'PAYE to remit', 'liability', 'tax', 'paye'],
    ['2120', 'Pension to remit', 'liability', 'tax', 'pension'],
    ['2130', 'NHF to remit', 'liability', 'tax', 'nhf'],
    ['2140', 'NSITF to remit', 'liability', 'tax', 'nsitf'],
    ['2150', 'ITF to remit', 'liability', 'tax', 'itf'],
    ['2160', 'Other staff deductions to pay over', 'liability', 'payroll', 'other_deductions'],
    ['2200', 'VAT to remit', 'liability', 'tax', 'vat_output'],
    ['2210', 'Withholding tax to remit (deducted from suppliers)', 'liability', 'tax', 'wht_payable'],
    ['2300', 'Fees paid in advance', 'liability', 'current', 'deferred_income'],
    ['2400', 'Loans', 'liability', 'loan', null],
    ['3010', 'Share capital', 'equity', 'capital', null],
    ['3020', 'Retained earnings', 'equity', 'retained', 'retained_earnings'],
    ['3090', 'Opening balance equity', 'equity', 'other', 'opening_equity'],
    ['4010', 'School programme fees', 'income', 'operating', 'income_schools'],
    ['4020', 'Private lessons and tutoring', 'income', 'operating', 'income_individuals'],
    ['4030', 'Training and workshops', 'income', 'operating', null],
    ['4090', 'Other income', 'income', 'other', 'other_income'],
    ['5010', 'Salaries and wages', 'expense', 'staff', 'salaries'],
    ['5020', 'Employer pension contribution', 'expense', 'staff', 'employer_pension'],
    ['5030', 'NSITF contribution', 'expense', 'staff', 'nsitf_expense'],
    ['5040', 'ITF contribution', 'expense', 'staff', 'itf_expense'],
    ['5050', 'Staff welfare', 'expense', 'staff', null],
    ['5100', 'Rent', 'expense', 'operating', null],
    ['5110', 'Electricity and fuel', 'expense', 'operating', null],
    ['5120', 'Internet and phone', 'expense', 'operating', null],
    ['5130', 'Transport and travel', 'expense', 'operating', null],
    ['5140', 'Teaching materials', 'expense', 'operating', null],
    ['5150', 'Repairs and maintenance', 'expense', 'operating', null],
    ['5160', 'Printing and stationery', 'expense', 'operating', null],
    ['5170', 'Marketing', 'expense', 'operating', null],
    ['5180', 'Professional fees', 'expense', 'operating', null],
    ['5210', 'Software subscriptions', 'expense', 'operating', null],
    ['5190', 'Bank charges', 'expense', 'finance', 'bank_charges'],
    ['5200', 'Paystack fees', 'expense', 'finance', 'paystack_fees'],
    ['5300', 'Depreciation', 'expense', 'depreciation', 'depreciation'],
    ['5900', 'Other expenses', 'expense', 'other', 'other_expenses'],
];

// ---- Settings -------------------------------------------------------------------------------------

/** Accounting settings, with the agreed defaults. The accountant confirms these on the Settings page. */
function staff_acct_settings(): array
{
    $defaults = [
        'start_date' => '2027-01-01',      // full double-entry from here; balances brought forward from 2026
        'year_start_month' => 1,           // financial year starts in January
        'vat_rate' => 7.5,                 // per cent; which services are taxable is set per service (CRM stage)
        'wht_rate' => 5.0,                 // per cent withheld by clients on services, to confirm with the accountant
        'approval_kobo' => 50000000,       // manual journals of ₦500,000 or more need a second person
        'deductions_to' => 'reduce_salary', // lateness and fines: reduce salary cost, or 'other_income'
        'confirmed' => false,              // the accountant has reviewed these
    ];
    $stored = json_decode((string) staff_value("SELECT value FROM settings WHERE name = 'accounting'"), true);
    return is_array($stored) ? array_replace($defaults, array_intersect_key($stored, $defaults)) : $defaults;
}

function staff_acct_save_settings(array $session, array $input): ?string
{
    $current = staff_acct_settings();
    $start = staff_parse_date($input['start_date'] ?? '');
    if (!$start || substr($start, 8) !== '01') {
        return 'The start date must be the first day of a month.';
    }
    if ($start !== $current['start_date'] && staff_value("SELECT 1 FROM acct_entries WHERE source <> 'opening' LIMIT 1")) {
        return 'The start date can’t change once entries have been posted.';
    }
    $month = (int) ($input['year_start_month'] ?? 1);
    $vat = staff_acct_percent($input['vat_rate'] ?? '');
    $wht = staff_acct_percent($input['wht_rate'] ?? '');
    $limit = staff_parse_naira((string) ($input['approval'] ?? ''));
    if ($month < 1 || $month > 12 || $vat === null || $wht === null || $limit === null) {
        return 'Check the numbers: rates are per cent (e.g. 7.5) and the limit is an amount in naira.';
    }
    $to = ($input['deductions_to'] ?? '') === 'other_income' ? 'other_income' : 'reduce_salary';
    $value = ['start_date' => $start, 'year_start_month' => $month, 'vat_rate' => $vat, 'wht_rate' => $wht, 'approval_kobo' => $limit, 'deductions_to' => $to, 'confirmed' => true];
    staff_acct_write_setting('accounting', $value);
    staff_audit('accounts.settings_changed', $session['user_id'], 'settings', 'accounting', ['before' => $current, 'after' => $value]);
    return null;
}

function staff_acct_percent($text): ?float
{
    $text = trim((string) $text);
    return preg_match('/^\d{1,2}(\.\d{1,2})?$/', $text) ? (float) $text : null;
}

function staff_acct_write_setting(string $name, array $value): void
{
    $json = json_encode($value, JSON_UNESCAPED_UNICODE);
    if (staff_value('SELECT 1 FROM settings WHERE name = ?', [$name])) {
        staff_run('UPDATE settings SET value = ?, updated_at = ? WHERE name = ?', [$json, staff_now(), $name]);
    } else {
        staff_insert('settings', ['name' => $name, 'value' => $json, 'updated_at' => staff_now()]);
    }
}

// ---- Chart of accounts ----------------------------------------------------------------------------

/** Fill in the starting chart the first time accounting is used. */
function staff_acct_ensure_chart(): void
{
    if (staff_value('SELECT 1 FROM acct_accounts LIMIT 1')) {
        return;
    }
    foreach (STAFF_ACCT_DEFAULT_CHART as [$code, $name, $type, $subtype, $key]) {
        staff_insert('acct_accounts', [
            'id' => staff_uuid(), 'code' => $code, 'name' => $name, 'type' => $type, 'subtype' => $subtype,
            'system_key' => $key, 'description' => null, 'active' => 1, 'created_at' => staff_now(), 'updated_at' => staff_now(),
        ]);
    }
}

function staff_acct_accounts(bool $activeOnly = false): array
{
    staff_acct_ensure_chart();
    $rows = staff_all('SELECT * FROM acct_accounts' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY code');
    $out = [];
    foreach ($rows as $r) {
        $out[$r['id']] = $r;
    }
    return $out;
}

function staff_acct_account(string $idOrKey): ?array
{
    if ($idOrKey === '') {
        return null;
    }
    return staff_acct_account_lookup($idOrKey);
}

function staff_acct_account_lookup(string $idOrKey): ?array
{
    staff_acct_ensure_chart();
    // An id, an app key (e.g. 'paye') or a code (e.g. '5100'): the three never look alike.
    return staff_one('SELECT * FROM acct_accounts WHERE id = ? OR system_key = ? OR code = ?', [$idOrKey, $idOrKey, $idOrKey]);
}

/** Asset and expense accounts grow with debits; the rest with credits. */
function staff_acct_debit_normal(string $type): bool
{
    return $type === 'asset' || $type === 'expense';
}

function staff_acct_save_account(array $session, ?array $existing, array $input): ?string
{
    $code = trim((string) ($input['code'] ?? ''));
    $name = trim((string) ($input['name'] ?? ''));
    $type = (string) ($input['type'] ?? ($existing['type'] ?? ''));
    $subtype = (string) ($input['subtype'] ?? '');
    if (!preg_match('/^\d{3,8}$/', $code)) {
        return 'The code must be 3 to 8 digits.';
    }
    if ($name === '' || mb_strlen($name) > 120) {
        return 'Give the account a name (up to 120 characters).';
    }
    if (!isset(STAFF_ACCT_TYPES[$type]) || !isset(STAFF_ACCT_SUBTYPES[$type][$subtype])) {
        return 'Choose what kind of account it is.';
    }
    $clash = staff_value('SELECT id FROM acct_accounts WHERE code = ?', [$code]);
    if ($clash && (!$existing || $clash !== $existing['id'])) {
        return 'Another account already uses code ' . $code . '.';
    }
    $active = !empty($input['active']) ? 1 : 0;
    if ($existing) {
        $used = (bool) staff_value('SELECT 1 FROM acct_lines WHERE account_id = ? LIMIT 1', [$existing['id']]);
        if ($used && $type !== $existing['type']) {
            return 'An account that has entries can’t change between assets, liabilities, equity, income and expenses.';
        }
        if (!$active && $existing['system_key']) {
            return 'This account is used automatically by the app, so it can’t be switched off. You can rename it.';
        }
        if (!$active && staff_acct_balance_of($existing['id']) !== 0) {
            return 'This account still has a balance. Move the balance first, then switch it off.';
        }
        staff_run('UPDATE acct_accounts SET code = ?, name = ?, type = ?, subtype = ?, description = ?, active = ?, updated_at = ? WHERE id = ?',
            [$code, $name, $type, $subtype, trim((string) ($input['description'] ?? '')) ?: null, $active, staff_now(), $existing['id']]);
        staff_audit('accounts.account_changed', $session['user_id'], 'account', $existing['id'], ['code' => $code, 'name' => $name, 'active' => $active]);
        return null;
    }
    $id = staff_uuid();
    staff_insert('acct_accounts', [
        'id' => $id, 'code' => $code, 'name' => $name, 'type' => $type, 'subtype' => $subtype, 'system_key' => null,
        'description' => trim((string) ($input['description'] ?? '')) ?: null, 'active' => 1, 'created_at' => staff_now(), 'updated_at' => staff_now(),
    ]);
    staff_audit('accounts.account_added', $session['user_id'], 'account', $id, ['code' => $code, 'name' => $name]);
    return null;
}

// ---- Months ----------------------------------------------------------------------------------------

function staff_acct_month_closed(string $date): bool
{
    return (bool) staff_value('SELECT 1 FROM acct_periods WHERE month = ?', [substr($date, 0, 7)]);
}

/** Why an entry can't be dated $date, or null if it can. */
function staff_acct_date_problem(string $date, bool $opening = false): ?string
{
    $start = staff_acct_settings()['start_date'];
    if (!$opening && $date < $start) {
        return 'The books start on ' . date('j M Y', strtotime($start)) . '. Earlier amounts go in the opening balances.';
    }
    if (staff_acct_month_closed($date)) {
        return date('F Y', strtotime($date)) . ' is closed, so nothing can be dated in it.';
    }
    return null;
}

/** Months from the start date to this month, newest first, with whether each is closed. */
function staff_acct_months(): array
{
    $start = new DateTimeImmutable(substr(staff_acct_settings()['start_date'], 0, 7) . '-01');
    $now = new DateTimeImmutable(date('Y-m-01'));
    $closed = [];
    foreach (staff_all('SELECT p.*, u.name AS closed_by_name FROM acct_periods p LEFT JOIN users u ON u.id = p.closed_by') as $p) {
        $closed[$p['month']] = $p;
    }
    $out = [];
    for ($m = $now; $m >= $start; $m = $m->modify('-1 month')) {
        $key = $m->format('Y-m');
        $out[] = [
            'month' => $key,
            'label' => $m->format('F Y'),
            'closed' => $closed[$key] ?? null,
            'pending' => (int) staff_value("SELECT COUNT(*) FROM acct_entries WHERE status = 'pending' AND entry_date LIKE ?", [$key . '-%']),
        ];
    }
    return $out;
}

/** Close a month. Months close in order, and not while entries in it wait for approval. */
function staff_acct_close_month(array $session, string $month): ?string
{
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
        return 'Choose a month.';
    }
    $start = substr(staff_acct_settings()['start_date'], 0, 7);
    if ($month < $start || $month >= date('Y-m')) {
        return 'Only finished months since the books started can be closed.';
    }
    if (staff_value('SELECT 1 FROM acct_periods WHERE month = ?', [$month])) {
        return 'That month is already closed.';
    }
    $previous = (new DateTimeImmutable($month . '-01'))->modify('-1 month')->format('Y-m');
    if ($month > $start && !staff_value('SELECT 1 FROM acct_periods WHERE month = ?', [$previous])) {
        return 'Close ' . date('F Y', strtotime($previous . '-01')) . ' first. Months close in order.';
    }
    if (staff_value("SELECT 1 FROM acct_entries WHERE status = 'pending' AND entry_date LIKE ?", [$month . '-%'])) {
        return 'Some entries in this month are waiting for approval. Approve or reject them first.';
    }
    staff_insert('acct_periods', ['month' => $month, 'closed_at' => staff_now(), 'closed_by' => $session['user_id']]);
    staff_audit('accounts.month_closed', $session['user_id'], 'period', $month);
    return null;
}

/** Reopen the most recently closed month (CEO only, with a reason that's logged). */
function staff_acct_reopen_month(array $session, string $month, string $reason): ?string
{
    if (!staff_can($session['roles'], 'accounts.reopen')) {
        return 'Only the CEO can reopen a closed month.';
    }
    if (mb_strlen(trim($reason)) < 10) {
        return 'Write why the month is being reopened.';
    }
    $latest = staff_value('SELECT MAX(month) FROM acct_periods');
    if ($latest !== $month) {
        return 'Only the most recently closed month can be reopened.';
    }
    staff_run('DELETE FROM acct_periods WHERE month = ?', [$month]);
    staff_audit('accounts.month_reopened', $session['user_id'], 'period', $month, ['reason' => trim($reason)]);
    return null;
}

// ---- Posting --------------------------------------------------------------------------------------

/**
 * Post an entry. $entry: date, memo, source (default manual), source_ref. $lines: each with
 * account (id or system key), debit or credit (kobo), description. Returns the entry id, or
 * ['error' => …]. $status 'pending' leaves it waiting for approval (it doesn't count yet).
 */
function staff_acct_post(array $entry, array $lines, ?string $actorId, string $status = 'posted')
{
    $date = staff_parse_date((string) ($entry['date'] ?? ''));
    $memo = trim((string) ($entry['memo'] ?? ''));
    $source = (string) ($entry['source'] ?? 'manual');
    if (!$date) {
        return ['error' => 'Choose a valid date.'];
    }
    if ($memo === '' || mb_strlen($memo) > 300) {
        return ['error' => 'Say what the entry is for (up to 300 characters).'];
    }
    if ($problem = staff_acct_date_problem($date, $source === 'opening')) {
        return ['error' => $problem];
    }
    $clean = [];
    $debits = 0;
    $credits = 0;
    foreach ($lines as $i => $l) {
        $debit = (int) ($l['debit'] ?? 0);
        $credit = (int) ($l['credit'] ?? 0);
        if ($debit === 0 && $credit === 0 && empty($l['account'])) {
            continue; // an empty row on the form
        }
        $account = !empty($l['account']) ? staff_acct_account((string) $l['account']) : null;
        if (!$account) {
            return ['error' => 'Line ' . ($i + 1) . ': choose an account.'];
        }
        if (!(int) $account['active']) {
            return ['error' => 'Line ' . ($i + 1) . ': ' . $account['name'] . ' is switched off.'];
        }
        if ($debit < 0 || $credit < 0 || ($debit > 0) === ($credit > 0)) {
            return ['error' => 'Line ' . ($i + 1) . ': put an amount in either debit or credit, not both.'];
        }
        $clean[] = ['account_id' => $account['id'], 'debit_kobo' => $debit, 'credit_kobo' => $credit, 'description' => trim((string) ($l['description'] ?? '')) ?: null];
        $debits += $debit;
        $credits += $credit;
    }
    if (count($clean) < 2) {
        return ['error' => 'An entry needs at least two lines.'];
    }
    if ($debits !== $credits) {
        return ['error' => 'Debits (' . staff_naira($debits, true) . ') and credits (' . staff_naira($credits, true) . ') must be equal.'];
    }
    $pdo = staff_db();
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        staff_insert('acct_entries', [
            'number' => 'tmp-' . bin2hex(random_bytes(5)), 'entry_date' => $date, 'memo' => $memo, 'source' => $source,
            'source_ref' => $entry['source_ref'] ?? null, 'status' => $status, 'total_kobo' => $debits, 'created_by' => $actorId,
            'created_at' => staff_now(), 'approved_by' => null, 'approved_at' => null, 'rejected_reason' => null,
            'reverses_id' => $entry['reverses_id'] ?? null, 'reversed_by_id' => null,
        ]);
        $id = (int) $pdo->lastInsertId();
        staff_run('UPDATE acct_entries SET number = ? WHERE id = ?', ['JE-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT), $id]);
        foreach ($clean as $n => $l) {
            staff_insert('acct_lines', ['entry_id' => $id, 'line_no' => $n + 1] + $l);
        }
        if ($own) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($own) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $id;
}

function staff_acct_entry(int $id): ?array
{
    $e = staff_one('SELECT e.*, c.name AS created_by_name, a.name AS approved_by_name FROM acct_entries e
        LEFT JOIN users c ON c.id = e.created_by LEFT JOIN users a ON a.id = e.approved_by WHERE e.id = ?', [$id]);
    if (!$e) {
        return null;
    }
    $e['lines'] = staff_all('SELECT l.*, a.code, a.name AS account_name, a.type FROM acct_lines l JOIN acct_accounts a ON a.id = l.account_id WHERE l.entry_id = ? ORDER BY l.line_no', [$id]);
    $e['attachments'] = staff_all('SELECT * FROM acct_attachments WHERE entry_id = ? ORDER BY created_at', [$id]);
    $e['reverses_number'] = $e['reverses_id'] ? staff_value('SELECT number FROM acct_entries WHERE id = ?', [$e['reverses_id']]) : null;
    $e['reversed_by_number'] = $e['reversed_by_id'] ? staff_value('SELECT number FROM acct_entries WHERE id = ?', [$e['reversed_by_id']]) : null;
    return $e;
}

/** Turn form rows (account, debit text, credit text, description) into posting lines. */
function staff_acct_lines_from_form(array $post): array
{
    $lines = [];
    $accounts = (array) ($post['account'] ?? []);
    foreach ($accounts as $i => $account) {
        $debitText = trim((string) ($post['debit'][$i] ?? ''));
        $creditText = trim((string) ($post['credit'][$i] ?? ''));
        if ($account === '' && $debitText === '' && $creditText === '') {
            continue;
        }
        $debit = $debitText === '' ? 0 : staff_parse_naira($debitText);
        $credit = $creditText === '' ? 0 : staff_parse_naira($creditText);
        if ($debit === null || $credit === null) {
            return ['error' => 'Line ' . ($i + 1) . ': amounts must be numbers like 15000 or 15,000.50.'];
        }
        $lines[] = ['account' => (string) $account, 'debit' => $debit, 'credit' => $credit, 'description' => (string) ($post['line_note'][$i] ?? '')];
    }
    return $lines;
}

/**
 * A manual journal from the accountant. At or over the approval limit it waits for a second
 * person; otherwise it posts straight away. Returns the entry id or ['error' => …].
 */
function staff_acct_manual_journal(array $session, array $input, array $lines, array $files = [])
{
    if (isset($lines['error'])) {
        return $lines;
    }
    $total = array_sum(array_map(fn ($l) => (int) $l['debit'], $lines));
    $needsSecond = $total >= staff_acct_settings()['approval_kobo'];
    $id = staff_acct_post(['date' => $input['date'] ?? '', 'memo' => $input['memo'] ?? '', 'source' => 'manual'], $lines, $session['user_id'], $needsSecond ? 'pending' : 'posted');
    if (is_array($id)) {
        return $id;
    }
    foreach ($files as $file) {
        $stored = staff_store_upload($file, ['pdf', 'jpg', 'png', 'webp', 'xlsx', 'csv'], STAFF_DOC_MAX_BYTES);
        if (isset($stored['error'])) {
            continue; // the entry stands; the page says which attachments didn't go up
        }
        staff_insert('acct_attachments', [
            'id' => staff_uuid(), 'entry_id' => $id, 'original_name' => $stored['original_name'], 'stored_name' => $stored['stored_name'],
            'content_type' => $stored['mime'], 'size_bytes' => $stored['size'], 'uploaded_by' => $session['user_id'], 'created_at' => staff_now(),
        ]);
    }
    staff_audit($needsSecond ? 'accounts.journal_submitted' : 'accounts.journal_posted', $session['user_id'], 'entry', (string) $id, ['total' => $total]);
    if ($needsSecond) {
        $approvers = array_diff(staff_users_with_roles(staff_permissions()['accounts.approve'] ?? []), [$session['user_id']]);
        staff_notify(array_values($approvers), 'A journal of ' . staff_naira($total) . ' is waiting for your approval', trim((string) ($input['memo'] ?? '')), '/accounts/journals/' . $id);
    }
    return $id;
}

/** Approve or reject a waiting journal. The person who wrote it can't approve it. */
function staff_acct_decide(array $session, int $id, bool $approve, string $reason = ''): ?string
{
    $e = staff_acct_entry($id);
    if (!$e || $e['status'] !== 'pending') {
        return 'That entry isn’t waiting for approval.';
    }
    if ($e['created_by'] === $session['user_id']) {
        return 'Someone else must approve a journal you wrote.';
    }
    if ($approve) {
        if ($problem = staff_acct_date_problem($e['entry_date'])) {
            return $problem;
        }
        foreach ($e['lines'] as $l) {
            if (!(int) staff_value('SELECT active FROM acct_accounts WHERE id = ?', [$l['account_id']])) {
                return $l['account_name'] . ' has been switched off since this was written. Reject it and write it again.';
            }
        }
        staff_run("UPDATE acct_entries SET status = 'posted', approved_by = ?, approved_at = ? WHERE id = ? AND status = 'pending'", [$session['user_id'], staff_now(), $id]);
        staff_audit('accounts.journal_approved', $session['user_id'], 'entry', (string) $id);
        $note = 'Your journal ' . $e['number'] . ' was approved and posted.';
    } else {
        if (mb_strlen(trim($reason)) < 5) {
            return 'Say why it’s being rejected.';
        }
        staff_run("UPDATE acct_entries SET status = 'rejected', approved_by = ?, approved_at = ?, rejected_reason = ? WHERE id = ? AND status = 'pending'", [$session['user_id'], staff_now(), mb_substr(trim($reason), 0, 300), $id]);
        staff_audit('accounts.journal_rejected', $session['user_id'], 'entry', (string) $id, ['reason' => trim($reason)]);
        $note = 'Your journal ' . $e['number'] . ' was rejected: ' . trim($reason);
    }
    if ($e['created_by']) {
        staff_notify([$e['created_by']], $note, null, '/accounts/journals/' . $id);
    }
    return null;
}

/** Undo a posted entry with an equal and opposite one. Returns the new entry id or ['error' => …]. */
function staff_acct_reverse(array $session, int $id, string $date, string $reason)
{
    $e = staff_acct_entry($id);
    if (!$e || $e['status'] !== 'posted') {
        return ['error' => 'Only posted entries can be reversed.'];
    }
    if ($e['reversed_by_id']) {
        return ['error' => 'This entry has already been reversed by ' . $e['reversed_by_number'] . '.'];
    }
    if ($e['reverses_id']) {
        return ['error' => 'This is itself a reversal. To put the original back, post it again as a new entry.'];
    }
    if (mb_strlen(trim($reason)) < 5) {
        return ['error' => 'Say why it’s being reversed.'];
    }
    $lines = array_map(fn ($l) => ['account' => $l['account_id'], 'debit' => (int) $l['credit_kobo'], 'credit' => (int) $l['debit_kobo'], 'description' => $l['description']], $e['lines']);
    $pdo = staff_db();
    $pdo->beginTransaction();
    try {
        $new = staff_acct_post([
            'date' => $date, 'memo' => 'Reversal of ' . $e['number'] . ': ' . trim($reason), 'source' => 'reversal',
            'source_ref' => (string) $id, 'reverses_id' => $id,
        ], $lines, $session['user_id']);
        if (is_array($new)) {
            $pdo->rollBack();
            return $new;
        }
        staff_run('UPDATE acct_entries SET reversed_by_id = ? WHERE id = ? AND reversed_by_id IS NULL', [$new, $id]);
        if ($e['source'] === 'depreciation') {
            // The month's charge is undone, so it can be run again.
            staff_run('DELETE FROM acct_depreciation WHERE entry_id = ?', [$id]);
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    staff_audit('accounts.entry_reversed', $session['user_id'], 'entry', (string) $id, ['reversal' => $new, 'reason' => trim($reason)]);
    return $new;
}

/** Journals list with filters: from, to, q (memo or number), status, source. */
function staff_acct_entries(array $filters, int $limit = 200): array
{
    $sql = 'SELECT e.*, u.name AS created_by_name FROM acct_entries e LEFT JOIN users u ON u.id = e.created_by WHERE 1 = 1';
    $params = [];
    if (!empty($filters['from'])) {
        $sql .= ' AND e.entry_date >= ?';
        $params[] = $filters['from'];
    }
    if (!empty($filters['to'])) {
        $sql .= ' AND e.entry_date <= ?';
        $params[] = $filters['to'];
    }
    if (!empty($filters['status'])) {
        $sql .= ' AND e.status = ?';
        $params[] = $filters['status'];
    }
    if (!empty($filters['source'])) {
        $sql .= ' AND e.source = ?';
        $params[] = $filters['source'];
    }
    if (!empty($filters['q'])) {
        $sql .= ' AND (e.memo LIKE ? OR e.number LIKE ?)';
        $params[] = '%' . $filters['q'] . '%';
        $params[] = '%' . $filters['q'] . '%';
    }
    return staff_all($sql . ' ORDER BY e.entry_date DESC, e.id DESC LIMIT ' . (int) $limit, $params);
}

// ---- Balances -------------------------------------------------------------------------------------

/** [account id => [debit, credit]] for posted entries dated from..to (either may be null). */
function staff_acct_totals(?string $from, ?string $to): array
{
    $sql = "SELECT l.account_id, SUM(l.debit_kobo) AS d, SUM(l.credit_kobo) AS c FROM acct_lines l
        JOIN acct_entries e ON e.id = l.entry_id WHERE e.status = 'posted'";
    $params = [];
    if ($from) {
        $sql .= ' AND e.entry_date >= ?';
        $params[] = $from;
    }
    if ($to) {
        $sql .= ' AND e.entry_date <= ?';
        $params[] = $to;
    }
    $out = [];
    foreach (staff_all($sql . ' GROUP BY l.account_id', $params) as $r) {
        $out[$r['account_id']] = [(int) $r['d'], (int) $r['c']];
    }
    return $out;
}

/** An account's balance as at a date, in its normal direction (assets/expenses: debit minus credit). */
function staff_acct_balance_of(string $accountId, ?string $asOf = null): int
{
    $a = staff_acct_account($accountId);
    if (!$a) {
        return 0;
    }
    $t = staff_acct_totals(null, $asOf)[$a['id']] ?? [0, 0];
    return staff_acct_debit_normal($a['type']) ? $t[0] - $t[1] : $t[1] - $t[0];
}

// ---- Opening balances -----------------------------------------------------------------------------

function staff_acct_opening_entry(): ?array
{
    $id = staff_value("SELECT id FROM acct_entries WHERE source = 'opening' AND status = 'posted' AND reversed_by_id IS NULL ORDER BY id DESC LIMIT 1");
    return $id ? staff_acct_entry((int) $id) : null;
}

/**
 * Set the balances brought forward. $balances: [account id => ['debit' => kobo, 'credit' => kobo]].
 * Any difference goes to Opening balance equity. Replacing them reverses the old opening entry.
 */
function staff_acct_save_opening(array $session, array $balances)
{
    $start = staff_acct_settings()['start_date'];
    if (staff_acct_month_closed($start)) {
        return ['error' => 'The first month is closed, so opening balances can’t change. Reopen it first.'];
    }
    $equity = staff_acct_account('opening_equity');
    $lines = [];
    $net = 0;
    foreach ($balances as $accountId => $b) {
        $d = (int) ($b['debit'] ?? 0);
        $c = (int) ($b['credit'] ?? 0);
        if ($accountId === $equity['id'] || ($d === 0 && $c === 0)) {
            continue;
        }
        $a = staff_acct_account((string) $accountId);
        if (!$a || !in_array($a['type'], ['asset', 'liability', 'equity'], true)) {
            return ['error' => 'Opening balances are for assets, liabilities and equity only.'];
        }
        if ($d > 0 && $c > 0) {
            return ['error' => $a['name'] . ': put the balance in either debit or credit.'];
        }
        $lines[] = ['account' => $a['id'], 'debit' => $d, 'credit' => $c, 'description' => 'Brought forward'];
        $net += $d - $c;
    }
    if (!$lines) {
        return ['error' => 'Enter at least one balance.'];
    }
    if ($net !== 0) {
        $lines[] = ['account' => $equity['id'], 'debit' => $net < 0 ? -$net : 0, 'credit' => $net > 0 ? $net : 0, 'description' => 'Difference brought forward'];
    }
    $pdo = staff_db();
    $pdo->beginTransaction();
    try {
        if ($old = staff_acct_opening_entry()) {
            $undo = array_map(fn ($l) => ['account' => $l['account_id'], 'debit' => (int) $l['credit_kobo'], 'credit' => (int) $l['debit_kobo'], 'description' => 'Replaced'], $old['lines']);
            $rev = staff_acct_post(['date' => $start, 'memo' => 'Opening balances replaced (' . $old['number'] . ')', 'source' => 'opening', 'reverses_id' => (int) $old['id']], $undo, $session['user_id']);
            if (is_array($rev)) {
                $pdo->rollBack();
                return $rev;
            }
            staff_run('UPDATE acct_entries SET reversed_by_id = ? WHERE id = ?', [$rev, $old['id']]);
        }
        $id = staff_acct_post(['date' => $start, 'memo' => 'Opening balances brought forward', 'source' => 'opening'], $lines, $session['user_id']);
        if (is_array($id)) {
            $pdo->rollBack();
            return $id;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    staff_audit('accounts.opening_saved', $session['user_id'], 'entry', (string) $id, ['difference_to_equity' => $net]);
    return $id;
}

// ---- Fixed assets ---------------------------------------------------------------------------------

function staff_acct_assets(): array
{
    $rows = staff_all('SELECT s.*, a.name AS account_name, a.code FROM acct_assets s JOIN acct_accounts a ON a.id = s.account_id ORDER BY s.bought_on DESC, s.name');
    foreach ($rows as &$r) {
        $r['depreciated'] = (int) $r['opening_depreciation_kobo'] + (int) staff_value('SELECT COALESCE(SUM(amount_kobo), 0) FROM acct_depreciation WHERE asset_id = ?', [$r['id']]);
        $r['book_value'] = (int) $r['cost_kobo'] - $r['depreciated'];
        $r['monthly'] = intdiv((int) $r['cost_kobo'] - (int) $r['salvage_kobo'], max(1, (int) $r['life_months']));
    }
    return $rows;
}

/**
 * Add an asset. If $input['paid_from'] is an account, the purchase is posted (debit the asset,
 * credit where the money came from). Bought before the books start: no entry (it's in the
 * opening balances) and depreciation already charged can be given.
 */
function staff_acct_add_asset(array $session, array $input)
{
    $name = trim((string) ($input['name'] ?? ''));
    $account = staff_acct_account((string) ($input['account'] ?? ''));
    $cost = staff_parse_naira((string) ($input['cost'] ?? ''));
    $salvage = trim((string) ($input['salvage'] ?? '')) === '' ? 0 : staff_parse_naira((string) $input['salvage']);
    $earlier = trim((string) ($input['opening_depreciation'] ?? '')) === '' ? 0 : staff_parse_naira((string) $input['opening_depreciation']);
    $bought = staff_parse_date($input['bought_on'] ?? '');
    $life = (int) ($input['life_months'] ?? 0);
    if ($name === '' || !$account || $account['subtype'] !== 'fixed_asset') {
        return ['error' => 'Give the asset a name and choose its asset account.'];
    }
    if (!$cost || $salvage === null || $earlier === null || $salvage >= $cost || $earlier > $cost - $salvage) {
        return ['error' => 'Check the amounts: cost must be more than the value left at the end, and earlier depreciation can’t be more than the difference.'];
    }
    if (!$bought || $life < 1 || $life > 600) {
        return ['error' => 'Give the date it was bought and how many months it will last (1 to 600).'];
    }
    $start = staff_acct_settings()['start_date'];
    $entryId = null;
    $pdo = staff_db();
    $pdo->beginTransaction();
    try {
        if ($bought >= $start) {
            $earlier = 0;
            $from = staff_acct_account((string) ($input['paid_from'] ?? ''));
            if (!$from || !in_array($from['subtype'], ['bank', 'cash', 'payable', 'current'], true)) {
                $pdo->rollBack();
                return ['error' => 'Choose where the money came from (a bank or cash account, or money owed to the supplier).'];
            }
            $entryId = staff_acct_post(['date' => $bought, 'memo' => 'Bought ' . $name, 'source' => 'asset'], [
                ['account' => $account['id'], 'debit' => $cost],
                ['account' => $from['id'], 'credit' => $cost],
            ], $session['user_id']);
            if (is_array($entryId)) {
                $pdo->rollBack();
                return $entryId;
            }
        }
        $id = staff_uuid();
        staff_insert('acct_assets', [
            'id' => $id, 'name' => mb_substr($name, 0, 160), 'account_id' => $account['id'], 'cost_kobo' => $cost, 'salvage_kobo' => $salvage,
            'opening_depreciation_kobo' => $earlier, 'bought_on' => $bought, 'life_months' => $life, 'purchase_entry_id' => $entryId,
            'disposed_on' => null, 'notes' => trim((string) ($input['notes'] ?? '')) ?: null, 'created_by' => $session['user_id'], 'created_at' => staff_now(),
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    staff_audit('accounts.asset_added', $session['user_id'], 'asset', $id, ['cost' => $cost]);
    return $id;
}

/** Stop depreciating an asset from the month after $date (the sale or write-off is a journal). */
function staff_acct_dispose_asset(array $session, string $assetId, string $date): ?string
{
    $date = staff_parse_date($date);
    $asset = staff_one('SELECT * FROM acct_assets WHERE id = ?', [$assetId]);
    if (!$asset || !$date || $date < $asset['bought_on']) {
        return 'Give the date it was sold or written off.';
    }
    staff_run('UPDATE acct_assets SET disposed_on = ? WHERE id = ?', [$date, $assetId]);
    staff_audit('accounts.asset_disposed', $session['user_id'], 'asset', $assetId, ['date' => $date]);
    return null;
}

/**
 * Post a month's depreciation for every asset (straight line, from the month it was bought,
 * the last month taking what's left). Running it twice for a month does nothing the second time.
 * Returns the entry id, 0 if there was nothing to charge, or ['error' => …].
 */
function staff_acct_run_depreciation(array $session, string $month)
{
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
        return ['error' => 'Choose a month.'];
    }
    $end = (new DateTimeImmutable($month . '-01'))->modify('last day of this month')->format('Y-m-d');
    if ($problem = staff_acct_date_problem($end)) {
        return ['error' => $problem];
    }
    $charges = [];
    foreach (staff_acct_assets() as $a) {
        $boughtMonth = substr($a['bought_on'], 0, 7);
        if ($boughtMonth > $month || ($a['disposed_on'] && substr($a['disposed_on'], 0, 7) < $month)) {
            continue;
        }
        if (staff_value('SELECT 1 FROM acct_depreciation WHERE asset_id = ? AND month = ?', [$a['id'], $month])) {
            continue;
        }
        $left = (int) $a['cost_kobo'] - (int) $a['salvage_kobo'] - $a['depreciated'];
        $amount = min($a['monthly'], $left);
        if ($amount > 0) {
            $charges[] = [$a, $amount];
        }
    }
    if (!$charges) {
        return 0;
    }
    $total = array_sum(array_column($charges, 1));
    $pdo = staff_db();
    $pdo->beginTransaction();
    try {
        $id = staff_acct_post(['date' => $end, 'memo' => 'Depreciation for ' . date('F Y', strtotime($month . '-01')), 'source' => 'depreciation', 'source_ref' => $month], [
            ['account' => 'depreciation', 'debit' => $total, 'description' => count($charges) . ' asset' . (count($charges) === 1 ? '' : 's')],
            ['account' => 'accum_depr', 'credit' => $total],
        ], $session['user_id']);
        if (is_array($id)) {
            $pdo->rollBack();
            return $id;
        }
        foreach ($charges as [$a, $amount]) {
            staff_insert('acct_depreciation', ['asset_id' => $a['id'], 'month' => $month, 'amount_kobo' => $amount, 'entry_id' => $id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    staff_audit('accounts.depreciation_posted', $session['user_id'], 'entry', (string) $id, ['month' => $month, 'total' => $total]);
    return $id;
}

// ---- Display --------------------------------------------------------------------------------------

/** 1234567 kobo → "12,345.67"; negatives in brackets, as accountants write them. */
function staff_acct_fmt(int $kobo, bool $blankZero = false): string
{
    if ($kobo === 0 && $blankZero) {
        return '';
    }
    $text = number_format(abs($kobo) / 100, 2);
    return $kobo < 0 ? '(' . $text . ')' : $text;
}

const STAFF_ACCT_SOURCES = [
    'manual' => 'Journal', 'opening' => 'Opening balances', 'reversal' => 'Reversal', 'depreciation' => 'Depreciation',
    'bank' => 'From bank statement', 'asset' => 'Asset bought', 'invoice' => 'Invoice', 'payment' => 'Payment',
    'expense' => 'Expense', 'payroll' => 'Payroll',
];

/*
 * Colour coding: 'up' (green) for whatever adds to the organisation, 'down' (orange) for
 * whatever takes away from it, '' for neither.
 */
function staff_acct_tone(int $kobo): string
{
    return $kobo > 0 ? 'up' : ($kobo < 0 ? 'down' : '');
}

/** A balance on an account: assets, income and equity add; liabilities and expenses take away. */
function staff_acct_balance_tone(string $type, int $kobo): string
{
    return staff_acct_tone(in_array($type, ['liability', 'expense'], true) ? -$kobo : $kobo);
}

/**
 * A debit or credit on an account. A debit adds to an asset or pays down a liability (good)
 * but is a cost on an expense and reduces income or equity; a credit is the opposite.
 */
function staff_acct_side_tone(string $type, string $side, int $kobo): string
{
    if ($kobo === 0) {
        return '';
    }
    $debitGood = in_array($type, ['asset', 'liability'], true);
    return ($side === 'debit') === $debitGood ? 'up' : 'down';
}
