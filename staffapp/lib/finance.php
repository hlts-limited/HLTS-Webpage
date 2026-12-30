<?php
/**
 * Finance on top of the books: clients, invoices, payments (receipts), money owed, the overview
 * and the jobs that run once a day. Amounts are whole kobo.
 *
 * Every money step posts a journal through staff_acct_post():
 *  - issuing an invoice:  Dr money owed by the client, Cr income (per line), Cr VAT to remit;
 *  - a payment:           Dr bank/cash/Paystack, Dr tax withheld, Dr Paystack fee, Cr money owed
 *                         (anything paid above the balance: Cr fees paid in advance);
 *  - voiding either:      an equal and opposite entry. Nothing is ever deleted except drafts.
 */

declare(strict_types=1);

const STAFF_FIN_METHODS = ['transfer' => 'Bank transfer', 'cash' => 'Cash', 'cheque' => 'Cheque', 'pos' => 'POS / card', 'paystack' => 'Paystack (online)'];
/** Kinds of client. Organisations (companies, churches, NGOs) share the schools' part of the books. */
const STAFF_FIN_KINDS = ['school' => 'School', 'organisation' => 'Organisation', 'individual' => 'Individual'];
/** Days a pay link keeps working after its invoice is paid in full or voided. */
const STAFF_FIN_LINK_DAYS = 90;

// ---- Settings ------------------------------------------------------------------------------------------

function staff_fin_settings(): array
{
    $defaults = [
        'bank_name' => '', 'account_name' => '', 'account_number' => '', // where clients pay, shown on invoices
        'due_days' => 14,                    // default days to pay
        'invoice_note' => '',                // printed at the foot of every invoice
        'expense_ceo_kobo' => 10000000,      // claims of ₦100,000 or more need the CEO
        'budget_buffer' => 10,               // per cent added to suggested budgets
    ];
    $stored = json_decode((string) staff_value("SELECT value FROM settings WHERE name = 'finance'"), true);
    return is_array($stored) ? array_replace($defaults, array_intersect_key($stored, $defaults)) : $defaults;
}

/** CEO only (route), after a recent password check: changing the bank account redirects client payments. */
function staff_fin_save_settings(array $session, array $in): ?string
{
    $before = staff_fin_settings();
    $bank = trim((string) ($in['bank_name'] ?? ''));
    $name = trim((string) ($in['account_name'] ?? ''));
    $number = preg_replace('/\s+/', '', (string) ($in['account_number'] ?? ''));
    if (($bank !== '' || $name !== '' || $number !== '') && ($bank === '' || $name === '' || !preg_match('/^\d{10}$/', $number))) {
        return 'Give the bank, the account name and the 10-digit account number (or leave all three blank).';
    }
    $days = (int) ($in['due_days'] ?? 0);
    $limit = staff_parse_naira((string) ($in['expense_ceo'] ?? ''));
    $buffer = (int) ($in['budget_buffer'] ?? -1);
    if ($days < 0 || $days > 120) {
        return 'Days to pay must be 0 to 120.';
    }
    if ($limit === null) {
        return 'Enter the amount from which expense claims need the CEO.';
    }
    if ($buffer < 0 || $buffer > 50) {
        return 'The budget buffer must be 0 to 50 per cent.';
    }
    $value = ['bank_name' => mb_substr($bank, 0, 80), 'account_name' => mb_substr($name, 0, 120), 'account_number' => $number,
        'due_days' => $days, 'invoice_note' => mb_substr(trim((string) ($in['invoice_note'] ?? '')), 0, 300), 'expense_ceo_kobo' => $limit, 'budget_buffer' => $buffer];
    staff_acct_write_setting('finance', $value);
    $bankChanged = [$before['bank_name'], $before['account_number']] !== [$value['bank_name'], $value['account_number']];
    staff_audit('finance.settings_changed', $session['user_id'], 'settings', 'finance', [
        'bank_from' => $before['account_number'] ? $before['bank_name'] . ' …' . substr($before['account_number'], -4) : null,
        'bank_to' => $value['account_number'] ? $value['bank_name'] . ' …' . substr($value['account_number'], -4) : null,
        'due_days' => $days, 'expense_ceo_kobo' => $limit, 'budget_buffer' => $buffer,
    ]);
    if ($bankChanged) {
        // Where clients send money just changed: tell the CEO and Finance at once, so a change
        // nobody expected (a taken-over account) is caught before a client pays.
        $title = 'The bank account on invoices was changed';
        $body = ($value['account_number'] ? 'Now ' . $value['bank_name'] . ', account ending ' . substr($value['account_number'], -4) : 'Now blank')
            . '. Changed by ' . $session['user']['name'] . ($before['account_number'] ? '; was ' . $before['bank_name'] . ' ending ' . substr($before['account_number'], -4) : '') . '.';
        $people = staff_users_with_roles(['ceo', 'finance_officer']);
        staff_notify($people, $title, $body, '/finance/settings');
        foreach ($people as $id) {
            $u = staff_find_user($id);
            staff_mail($u['email'] ?? null, 'HLTS: ' . $title, $body . "\n\nIf you didn't expect this, change it back in Finance > Settings at once and change the CEO password.");
        }
    }
    return null;
}

/** The address of the staff app, for links in emails and pay links. */
function staff_fin_base_url(): string
{
    return rtrim((string) config('staff.url', 'https://staff.hltsltd.com'), '/');
}

// ---- Shared helpers ------------------------------------------------------------------------------------

/** Today in Lagos. */
function staff_fin_today(): string
{
    return date('Y-m-d');
}

/** The next number in a series such as INV-2027-0001 or RCPT-2701-0001. */
function staff_fin_next_number(string $table, string $prefix, int $width = 4): string
{
    $last = (string) staff_value("SELECT number FROM $table WHERE number LIKE ? ORDER BY number DESC LIMIT 1", [$prefix . '%']);
    $n = $last !== '' ? (int) substr($last, strlen($prefix)) + 1 : 1;
    return $prefix . str_pad((string) $n, $width, '0', STR_PAD_LEFT);
}

/**
 * Undo a posted entry with an equal and opposite one, inside the caller's transaction.
 * Returns the new entry id or ['error' => …].
 */
function staff_fin_reverse(int $entryId, string $date, string $memo, ?string $actorId)
{
    $e = staff_acct_entry($entryId);
    if (!$e || $e['status'] !== 'posted' || $e['reversed_by_id']) {
        return ['error' => 'The original entry can’t be reversed (it may already be).'];
    }
    $lines = array_map(fn ($l) => ['account' => $l['account_id'], 'debit' => (int) $l['credit_kobo'], 'credit' => (int) $l['debit_kobo'], 'description' => $l['description']], $e['lines']);
    $new = staff_acct_post(['date' => $date, 'memo' => mb_substr($memo, 0, 300), 'source' => 'reversal', 'source_ref' => (string) $entryId, 'reverses_id' => $entryId], $lines, $actorId);
    if (is_int($new)) {
        staff_run('UPDATE acct_entries SET reversed_by_id = ? WHERE id = ? AND reversed_by_id IS NULL', [$new, $entryId]);
    }
    return $new;
}

/** A date for a correcting entry: today, or the original date if today is before the books start. */
function staff_fin_correction_date(string $original): string
{
    $today = staff_fin_today();
    return $today < $original ? $original : $today;
}

/** Run $fn inside a database transaction; an ['error'] result or an exception rolls it back. */
function staff_fin_tx(callable $fn)
{
    $pdo = staff_db();
    $pdo->beginTransaction();
    try {
        $r = $fn();
        if (is_array($r) && isset($r['error'])) {
            $pdo->rollBack();
            return $r;
        }
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// ---- Clients -------------------------------------------------------------------------------------------

function staff_fin_client(string $id): ?array
{
    return staff_one('SELECT * FROM clients WHERE id = ?', [$id]);
}

/** Clients with what each owes (issued invoices, unpaid part). */
function staff_fin_clients(string $q = '', string $kind = '', bool $activeOnly = false): array
{
    $where = ['1 = 1'];
    $params = [];
    if ($q !== '') {
        $where[] = '(c.name LIKE ? OR c.contact_person LIKE ? OR c.email LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%");
    }
    if (isset(STAFF_FIN_KINDS[$kind])) {
        $where[] = 'c.kind = ?';
        $params[] = $kind;
    }
    if ($activeOnly) {
        $where[] = 'c.active = 1';
    }
    $today = staff_fin_today();
    return staff_all("SELECT c.*,
            COALESCE((SELECT SUM(i.total_kobo - i.paid_kobo) FROM invoices i WHERE i.client_id = c.id AND i.status = 'issued'), 0) AS owed_kobo,
            COALESCE((SELECT SUM(i.total_kobo - i.paid_kobo) FROM invoices i WHERE i.client_id = c.id AND i.status = 'issued' AND i.due_date < ?), 0) AS overdue_kobo,
            (SELECT COUNT(*) FROM invoices i WHERE i.client_id = c.id AND i.status <> 'draft' AND i.deleted_at IS NULL) AS invoice_count
        FROM clients c WHERE " . implode(' AND ', $where) . ' ORDER BY c.active DESC, c.name', array_merge([$today], $params));
}

/** Create ($existing null) or update a client. Returns the id or ['error' => …]. */
function staff_fin_save_client(array $session, ?array $existing, array $in)
{
    $name = trim((string) ($in['name'] ?? ''));
    $kind = (string) ($in['kind'] ?? 'school');
    $email = trim((string) ($in['email'] ?? ''));
    if (mb_strlen($name) < 2 || mb_strlen($name) > 160) {
        return ['error' => 'Give the client’s name.'];
    }
    if (!isset(STAFF_FIN_KINDS[$kind])) {
        return ['error' => 'Choose the type of client.'];
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'That email address doesn’t look right.'];
    }
    $dupe = staff_value('SELECT id FROM clients WHERE LOWER(name) = LOWER(?) AND id <> ?', [$name, $existing['id'] ?? '']);
    if ($dupe) {
        return ['error' => 'There is already a client called ' . $name . '.'];
    }
    $row = [
        'kind' => $kind, 'name' => $name,
        'contact_person' => mb_substr(trim((string) ($in['contact_person'] ?? '')), 0, 120) ?: null,
        'email' => $email ?: null,
        'phone' => mb_substr(trim((string) ($in['phone'] ?? '')), 0, 40) ?: null,
        'address' => mb_substr(trim((string) ($in['address'] ?? '')), 0, 300) ?: null,
        'notes' => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 500) ?: null,
        'updated_at' => staff_now(),
    ];
    if ($existing) {
        if (staff_fin_receivable_key($existing['kind']) !== staff_fin_receivable_key($kind) && staff_value("SELECT 1 FROM invoices WHERE client_id = ? AND status <> 'draft' AND deleted_at IS NULL", [$existing['id']])) {
            return ['error' => 'A client with invoices can’t change between school and individual (their invoices are in that part of the books).'];
        }
        $row['active'] = empty($in['inactive']) ? 1 : 0;
        $sets = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($row)));
        staff_run("UPDATE clients SET $sets WHERE id = ?", array_merge(array_values($row), [$existing['id']]));
        staff_audit('finance.client_changed', $session['user_id'], 'client', $existing['id'], ['name' => $name]);
        return $existing['id'];
    }
    $id = staff_uuid();
    staff_insert('clients', ['id' => $id, 'active' => 1, 'created_by' => $session['user_id'], 'created_at' => staff_now()] + $row);
    staff_audit('finance.client_added', $session['user_id'], 'client', $id, ['name' => $name, 'kind' => $kind]);
    return $id;
}

// ---- Invoices ------------------------------------------------------------------------------------------

/** Income accounts an invoice line can be earned in. */
function staff_fin_income_accounts(): array
{
    return array_values(array_filter(staff_acct_accounts(true), fn ($a) => $a['type'] === 'income'));
}

function staff_fin_receivable_key(string $kind): string
{
    return $kind === 'individual' ? 'receivable_individuals' : 'receivable_schools';
}

function staff_fin_balance(array $inv): int
{
    return max(0, (int) $inv['total_kobo'] - (int) $inv['paid_kobo']);
}

/** draft, void, paid, part_paid, overdue or open. */
function staff_fin_state(array $inv, ?string $today = null): string
{
    if ($inv['status'] !== 'issued') {
        return $inv['status'];
    }
    if (staff_fin_balance($inv) === 0) {
        return 'paid';
    }
    if ($inv['due_date'] < ($today ?? staff_fin_today())) {
        return 'overdue';
    }
    return (int) $inv['paid_kobo'] > 0 ? 'part_paid' : 'open';
}

const STAFF_FIN_STATE_LABELS = ['draft' => 'Draft', 'open' => 'Unpaid', 'part_paid' => 'Part paid', 'overdue' => 'Overdue', 'paid' => 'Paid', 'void' => 'Void'];

function staff_fin_invoice(string $id): ?array
{
    $inv = staff_one('SELECT i.*, c.kind, c.contact_person, c.email AS client_email, c.phone AS client_phone, c.address AS client_address
        FROM invoices i JOIN clients c ON c.id = i.client_id WHERE i.id = ? AND i.deleted_at IS NULL', [$id]);
    if (!$inv) {
        return null;
    }
    $inv['lines'] = staff_all('SELECT l.*, a.code, a.name AS account_name FROM invoice_lines l LEFT JOIN acct_accounts a ON a.id = l.account_id WHERE l.invoice_id = ? ORDER BY l.line_no', [$id]);
    $inv['payments'] = staff_all('SELECT p.*, a.name AS account_name, u.name AS created_by_name FROM invoice_payments p
        LEFT JOIN acct_accounts a ON a.id = p.account_id LEFT JOIN users u ON u.id = p.created_by WHERE p.invoice_id = ? ORDER BY p.paid_on, p.created_at', [$id]);
    $inv['state'] = staff_fin_state($inv);
    $inv['balance_kobo'] = staff_fin_balance($inv);
    return $inv;
}

/** Filters: state (draft/open/overdue/paid/void/unpaid), client, q (number or client), from, to. */
function staff_fin_invoices(array $f = [], int $limit = 300): array
{
    $where = ['i.deleted_at IS NULL'];
    $params = [];
    $today = staff_fin_today();
    switch ($f['state'] ?? '') {
        case 'draft':
        case 'void':
            $where[] = 'i.status = ?';
            $params[] = $f['state'];
            break;
        case 'unpaid':
            $where[] = "i.status = 'issued' AND i.paid_kobo < i.total_kobo";
            break;
        case 'overdue':
            $where[] = "i.status = 'issued' AND i.paid_kobo < i.total_kobo AND i.due_date < ?";
            $params[] = $today;
            break;
        case 'paid':
            $where[] = "i.status = 'issued' AND i.paid_kobo >= i.total_kobo";
            break;
    }
    if (!empty($f['client'])) {
        $where[] = 'i.client_id = ?';
        $params[] = $f['client'];
    }
    if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
        $where[] = '(i.number LIKE ? OR i.client_name LIKE ?)';
        array_push($params, "%$q%", "%$q%");
    }
    if ($from = staff_parse_date($f['from'] ?? null)) {
        $where[] = 'i.issue_date >= ?';
        $params[] = $from;
    }
    if ($to = staff_parse_date($f['to'] ?? null)) {
        $where[] = 'i.issue_date <= ?';
        $params[] = $to;
    }
    $rows = staff_all('SELECT i.* FROM invoices i WHERE ' . implode(' AND ', $where) . ' ORDER BY i.issue_date DESC, i.number DESC LIMIT ' . (int) $limit, $params);
    foreach ($rows as &$r) {
        $r['state'] = staff_fin_state($r, $today);
        $r['balance_kobo'] = staff_fin_balance($r);
    }
    return $rows;
}

/** Turn the form's line rows into clean lines, or ['error' => …]. */
function staff_fin_lines_from_form(array $in): array
{
    $income = [];
    foreach (staff_fin_income_accounts() as $a) {
        $income[$a['id']] = $a;
    }
    $default = staff_acct_account('income_schools');
    $lines = [];
    $desc = (array) ($in['description'] ?? []);
    foreach ($desc as $i => $d) {
        $d = trim((string) $d);
        $qtyText = trim((string) (($in['quantity'] ?? [])[$i] ?? ''));
        $unitText = trim((string) (($in['unit'] ?? [])[$i] ?? ''));
        if ($d === '' && $unitText === '') {
            continue;
        }
        $n = count($lines) + 1;
        $qty = $qtyText === '' ? 1 : (ctype_digit($qtyText) ? (int) $qtyText : 0);
        $unit = staff_parse_naira($unitText);
        $account = (string) (($in['account'] ?? [])[$i] ?? '');
        if (!isset($income[$account])) {
            $account = $default['id'] ?? '';
        }
        if ($d === '' || mb_strlen($d) > 200) {
            return ['error' => "Line $n: describe the service (up to 200 characters)."];
        }
        if ($qty < 1 || $qty > 10000) {
            return ['error' => "Line $n: the quantity must be a whole number from 1."];
        }
        if ($unit === null || $unit <= 0) {
            return ['error' => "Line $n: enter the price."];
        }
        if (!isset($income[$account])) {
            return ['error' => "Line $n: choose what income it is."];
        }
        $lines[] = ['description' => $d, 'quantity' => $qty, 'unit_kobo' => $unit, 'amount_kobo' => $unit * $qty, 'account_id' => $account];
    }
    if (!$lines) {
        return ['error' => 'Add at least one line.'];
    }
    if (count($lines) > 30) {
        return ['error' => 'An invoice can have up to 30 lines.'];
    }
    return ['lines' => $lines];
}

/** VAT in kobo for a subtotal at a rate in hundredths of a per cent, rounded to the nearest kobo. */
function staff_fin_vat(int $subtotal, int $bp): int
{
    return (int) round($subtotal * $bp / 10000);
}

/** Create or update a draft. Returns the id or ['error' => …]. */
function staff_fin_save_invoice(array $session, ?array $existing, array $in)
{
    if ($existing && $existing['status'] !== 'draft') {
        return ['error' => 'Only a draft can be changed. Void the invoice and raise a new one instead.'];
    }
    $client = staff_fin_client((string) ($in['client_id'] ?? ''));
    if (!$client) {
        return ['error' => 'Choose the client.'];
    }
    $issue = staff_parse_date($in['issue_date'] ?? null);
    $due = staff_parse_date($in['due_date'] ?? null);
    if (!$issue || !$due) {
        return ['error' => 'Give the invoice date and the due date.'];
    }
    if ($due < $issue) {
        return ['error' => 'The due date can’t be before the invoice date.'];
    }
    $parsed = staff_fin_lines_from_form($in);
    if (isset($parsed['error'])) {
        return $parsed;
    }
    $lines = $parsed['lines'];
    $bp = !empty($in['vat']) ? (int) round(staff_acct_settings()['vat_rate'] * 100) : 0;
    $subtotal = array_sum(array_column($lines, 'amount_kobo'));
    $vat = staff_fin_vat($subtotal, $bp);
    $row = [
        'client_id' => $client['id'], 'client_name' => $client['name'], 'issue_date' => $issue, 'due_date' => $due,
        'vat_bp' => $bp, 'subtotal_kobo' => $subtotal, 'vat_kobo' => $vat, 'total_kobo' => $subtotal + $vat,
        'notes' => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 500) ?: null, 'updated_at' => staff_now(),
    ];
    return staff_fin_tx(function () use ($session, $existing, $row, $lines) {
        if ($existing) {
            $id = $existing['id'];
            $sets = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($row)));
            $changed = staff_run("UPDATE invoices SET $sets WHERE id = ? AND status = 'draft'", array_merge(array_values($row), [$id]));
            if (!$changed) {
                return ['error' => 'This invoice was issued meanwhile, so it can’t be changed.'];
            }
            staff_run('DELETE FROM invoice_lines WHERE invoice_id = ?', [$id]);
        } else {
            $id = staff_uuid();
            staff_insert('invoices', ['id' => $id, 'number' => null, 'status' => 'draft', 'paid_kobo' => 0, 'created_by' => $session['user_id'], 'created_at' => staff_now()] + $row);
        }
        foreach ($lines as $n => $l) {
            staff_insert('invoice_lines', ['invoice_id' => $id, 'line_no' => $n + 1] + $l);
        }
        staff_audit($existing ? 'finance.invoice_draft_changed' : 'finance.invoice_drafted', $session['user_id'], 'invoice', $id, ['client' => $row['client_name'], 'total' => $row['total_kobo']]);
        return $id;
    });
}

/** Give a draft its number and post it to the books. */
function staff_fin_issue_invoice(array $session, string $id): ?string
{
    $inv = staff_fin_invoice($id);
    if (!$inv || $inv['status'] !== 'draft') {
        return 'Only a draft can be issued.';
    }
    if ($problem = staff_acct_date_problem($inv['issue_date'])) {
        return 'The invoice date doesn’t work: ' . $problem;
    }
    $receivable = staff_acct_account(staff_fin_receivable_key($inv['kind']));
    $lines = [['account' => $receivable['id'], 'debit' => (int) $inv['total_kobo'], 'credit' => 0, 'description' => $inv['client_name']]];
    foreach ($inv['lines'] as $l) {
        $lines[] = ['account' => $l['account_id'], 'debit' => 0, 'credit' => (int) $l['amount_kobo'], 'description' => $l['description']];
    }
    if ((int) $inv['vat_kobo'] > 0) {
        $lines[] = ['account' => 'vat_output', 'debit' => 0, 'credit' => (int) $inv['vat_kobo'], 'description' => 'VAT ' . ($inv['vat_bp'] / 100) . '%'];
    }
    for ($try = 0; $try < 3; $try++) {
        try {
            $r = staff_fin_tx(function () use ($session, $inv, $lines) {
                $number = staff_fin_next_number('invoices', 'INV-' . substr($inv['issue_date'], 0, 4) . '-');
                $entry = staff_acct_post(['date' => $inv['issue_date'], 'memo' => 'Invoice ' . $number . ' to ' . $inv['client_name'], 'source' => 'invoice', 'source_ref' => $inv['id']], $lines, $session['user_id']);
                if (is_array($entry)) {
                    return $entry;
                }
                $done = staff_run("UPDATE invoices SET status = 'issued', number = ?, entry_id = ?, issued_by = ?, updated_at = ? WHERE id = ? AND status = 'draft'",
                    [$number, $entry, $session['user_id'], staff_now(), $inv['id']]);
                if (!$done) {
                    return ['error' => 'This invoice was already issued.'];
                }
                return $number;
            });
        } catch (PDOException $e) {
            $msg = strtolower($e->getMessage());
            if ($try < 2 && (str_contains($msg, 'unique') || str_contains($msg, 'duplicate'))) {
                continue; // someone took that number at the same moment
            }
            throw $e;
        }
        if (is_array($r)) {
            return $r['error'];
        }
        staff_audit('finance.invoice_issued', $session['user_id'], 'invoice', $inv['id'], ['number' => $r, 'total' => (int) $inv['total_kobo']]);
        return null;
    }
    return 'Try again.';
}

/** A draft raised by mistake is removed (it was never in the books). */
function staff_fin_delete_draft(array $session, string $id): ?string
{
    $done = staff_run("UPDATE invoices SET deleted_at = ?, updated_at = ? WHERE id = ? AND status = 'draft' AND deleted_at IS NULL", [staff_now(), staff_now(), $id]);
    if (!$done) {
        return 'Only a draft can be deleted. An issued invoice is voided instead.';
    }
    staff_audit('finance.invoice_draft_deleted', $session['user_id'], 'invoice', $id);
    return null;
}

/** Cancel an issued invoice: its entry is reversed. Payments on it must be voided first. */
function staff_fin_void_invoice(array $session, string $id, string $reason): ?string
{
    $reason = trim($reason);
    if (mb_strlen($reason) < 5) {
        return 'Say why it’s being voided.';
    }
    $inv = staff_fin_invoice($id);
    if (!$inv || $inv['status'] !== 'issued') {
        return 'Only an issued invoice can be voided.';
    }
    if (array_filter($inv['payments'], fn ($p) => $p['status'] === 'posted')) {
        return 'This invoice has payments on it. Void those first (or leave the invoice and record a credit), so the money trail stays complete.';
    }
    $r = staff_fin_tx(function () use ($session, $inv, $reason) {
        $rev = staff_fin_reverse((int) $inv['entry_id'], staff_fin_correction_date($inv['issue_date']), 'Void invoice ' . $inv['number'] . ': ' . $reason, $session['user_id']);
        if (is_array($rev)) {
            return $rev;
        }
        staff_run("UPDATE invoices SET status = 'void', void_entry_id = ?, void_reason = ?, voided_by = ?, voided_at = ?, settled_at = ?, updated_at = ? WHERE id = ? AND status = 'issued'",
            [$rev, mb_substr($reason, 0, 300), $session['user_id'], staff_now(), staff_now(), staff_now(), $inv['id']]);
        return $rev;
    });
    if (is_array($r)) {
        return $r['error'];
    }
    staff_audit('finance.invoice_voided', $session['user_id'], 'invoice', $inv['id'], ['number' => $inv['number'], 'reason' => $reason]);
    return null;
}

/**
 * Record money received against an invoice (and any tax the client withheld). Posts the entry and
 * moves the invoice's paid amount in one step. Returns the payment id or ['error' => …].
 * $in: amount, wht, date, method, account (bank or cash account id), reference.
 */
function staff_fin_record_payment(array $session, string $invoiceId, array $in)
{
    $inv = staff_fin_invoice($invoiceId);
    if (!$inv || $inv['status'] !== 'issued') {
        return ['error' => 'Only an issued invoice can take payments.'];
    }
    $amount = staff_parse_naira((string) ($in['amount'] ?? ''));
    $whtText = trim((string) ($in['wht'] ?? ''));
    $wht = $whtText === '' ? 0 : staff_parse_naira($whtText);
    $date = staff_parse_date($in['date'] ?? null);
    $method = (string) ($in['method'] ?? '');
    if ($amount === null || $amount < 0 || $wht === null || $wht < 0 || $amount + $wht <= 0) {
        return ['error' => 'Enter the amount received.'];
    }
    if (!$date) {
        return ['error' => 'Give the date the money arrived.'];
    }
    if ($date > staff_fin_today()) {
        return ['error' => 'The date can’t be in the future.'];
    }
    if (!isset(STAFF_FIN_METHODS[$method]) || $method === 'paystack') {
        return ['error' => 'Choose how it was paid. Online payments record themselves.'];
    }
    $account = null;
    foreach (staff_bank_accounts() as $b) {
        if ($b['id'] === ($in['account'] ?? '')) {
            $account = $b;
        }
    }
    if (!$account) {
        return ['error' => 'Choose the account the money went into.'];
    }
    if ($amount + $wht > staff_fin_balance($inv)) {
        return ['error' => 'That’s more than the ' . staff_naira(staff_fin_balance($inv), true) . ' still owed.'];
    }
    if ($problem = staff_acct_date_problem($date)) {
        return ['error' => $problem];
    }
    return staff_fin_apply_payment($inv, [
        'paid_on' => $date, 'amount_kobo' => $amount, 'wht_kobo' => $wht, 'fee_kobo' => 0, 'excess_kobo' => 0,
        'method' => $method, 'account_id' => $account['id'], 'reference' => mb_substr(trim((string) ($in['reference'] ?? '')), 0, 100) ?: null,
        'paystack_reference' => null,
    ], $session['user_id']);
}

/**
 * Post one payment and move the invoice, in one transaction. $p has paid_on, amount_kobo,
 * wht_kobo, fee_kobo, excess_kobo, method, account_id, reference, paystack_reference.
 */
function staff_fin_apply_payment(array $inv, array $p, ?string $actorId)
{
    $credit = $p['amount_kobo'] + $p['wht_kobo'] - $p['excess_kobo']; // what comes off the balance
    $receivable = staff_acct_account(staff_fin_receivable_key($inv['kind']));
    $what = $inv['number'] ? 'invoice ' . $inv['number'] : 'a voided invoice';
    $lines = [];
    if ($p['amount_kobo'] - $p['fee_kobo'] > 0) {
        $lines[] = ['account' => $p['account_id'], 'debit' => $p['amount_kobo'] - $p['fee_kobo'], 'credit' => 0, 'description' => $inv['client_name']];
    }
    if ($p['fee_kobo'] > 0) {
        $lines[] = ['account' => 'paystack_fees', 'debit' => $p['fee_kobo'], 'credit' => 0, 'description' => 'Paystack fee'];
    }
    if ($p['wht_kobo'] > 0) {
        $lines[] = ['account' => 'wht_receivable', 'debit' => $p['wht_kobo'], 'credit' => 0, 'description' => 'Tax withheld by ' . $inv['client_name']];
    }
    if ($credit > 0) {
        $lines[] = ['account' => $receivable['id'], 'debit' => 0, 'credit' => $credit, 'description' => $inv['client_name']];
    }
    if ($p['excess_kobo'] > 0) {
        $lines[] = ['account' => 'deferred_income', 'debit' => 0, 'credit' => $p['excess_kobo'], 'description' => 'Paid above the balance of ' . $what];
    }
    for ($try = 0; $try < 3; $try++) {
        try {
            $r = staff_fin_tx(function () use ($inv, $p, $credit, $lines, $actorId, $what) {
                $number = staff_fin_next_number('invoice_payments', 'RCPT-' . substr(str_replace('-', '', $p['paid_on']), 2, 4) . '-');
                $entry = staff_acct_post(['date' => $p['paid_on'], 'memo' => 'Receipt ' . $number . ' from ' . $inv['client_name'] . ' for ' . $what, 'source' => 'receipt', 'source_ref' => $inv['id']], $lines, $actorId);
                if (is_array($entry)) {
                    return $entry;
                }
                if ($credit > 0) {
                    // Never past the total, even if two payments are saved at the same moment.
                    $moved = staff_run("UPDATE invoices SET paid_kobo = paid_kobo + ?, updated_at = ?, settled_at = CASE WHEN paid_kobo + ? >= total_kobo THEN ? ELSE settled_at END
                        WHERE id = ? AND status = 'issued' AND paid_kobo + ? <= total_kobo", [$credit, staff_now(), $credit, staff_now(), $inv['id'], $credit]);
                    if (!$moved) {
                        return ['error' => 'That’s more than is still owed (another payment was just recorded). Reload and check.'];
                    }
                }
                $id = staff_uuid();
                staff_insert('invoice_payments', ['id' => $id, 'number' => $number, 'invoice_id' => $inv['id'], 'entry_id' => $entry, 'status' => 'posted',
                    'void_reason' => null, 'void_entry_id' => null, 'voided_by' => null, 'voided_at' => null, 'created_by' => $actorId, 'created_at' => staff_now()] + $p);
                return $id;
            });
        } catch (PDOException $e) {
            $msg = strtolower($e->getMessage());
            if ((str_contains($msg, 'unique') || str_contains($msg, 'duplicate')) && str_contains($msg, 'paystack')) {
                return ['error' => 'already', 'already' => true];
            }
            if ($try < 2 && (str_contains($msg, 'unique') || str_contains($msg, 'duplicate'))) {
                if ($p['paystack_reference'] && staff_value('SELECT 1 FROM invoice_payments WHERE paystack_reference = ?', [$p['paystack_reference']])) {
                    return ['error' => 'already', 'already' => true];
                }
                continue;
            }
            throw $e;
        }
        if (is_string($r)) {
            staff_audit('finance.payment_recorded', $actorId, 'invoice', $inv['id'], ['payment' => $r, 'amount' => $p['amount_kobo'], 'wht' => $p['wht_kobo'], 'method' => $p['method']]);
        }
        return $r;
    }
    return ['error' => 'Try again.'];
}

/** Undo a payment recorded by mistake: its entry is reversed and the invoice owes it again. */
function staff_fin_void_payment(array $session, string $paymentId, string $reason): ?string
{
    $reason = trim($reason);
    if (mb_strlen($reason) < 5) {
        return 'Say why it’s being voided.';
    }
    $p = staff_one('SELECT * FROM invoice_payments WHERE id = ?', [$paymentId]);
    if (!$p || $p['status'] !== 'posted') {
        return 'Only a recorded payment can be voided.';
    }
    $credit = (int) $p['amount_kobo'] + (int) $p['wht_kobo'] - (int) $p['excess_kobo'];
    $r = staff_fin_tx(function () use ($session, $p, $credit, $reason) {
        $rev = staff_fin_reverse((int) $p['entry_id'], staff_fin_correction_date($p['paid_on']), 'Void receipt ' . $p['number'] . ': ' . $reason, $session['user_id']);
        if (is_array($rev)) {
            return $rev;
        }
        staff_run("UPDATE invoice_payments SET status = 'void', void_reason = ?, void_entry_id = ?, voided_by = ?, voided_at = ? WHERE id = ? AND status = 'posted'",
            [mb_substr($reason, 0, 300), $rev, $session['user_id'], staff_now(), $p['id']]);
        staff_run("UPDATE invoices SET paid_kobo = paid_kobo - ?, settled_at = CASE WHEN status = 'void' THEN settled_at ELSE NULL END, updated_at = ? WHERE id = ?", [$credit, staff_now(), $p['invoice_id']]);
        return $rev;
    });
    if (is_array($r)) {
        return $r['error'];
    }
    staff_audit('finance.payment_voided', $session['user_id'], 'invoice', $p['invoice_id'], ['receipt' => $p['number'], 'reason' => $reason]);
    return null;
}

function staff_fin_payment(string $id): ?array
{
    $p = staff_one('SELECT p.*, a.name AS account_name FROM invoice_payments p LEFT JOIN acct_accounts a ON a.id = p.account_id WHERE p.id = ?', [$id]);
    if (!$p) {
        return null;
    }
    $p['invoice'] = staff_fin_invoice($p['invoice_id']);
    return $p;
}

/** Recent payments, newest first. */
function staff_fin_recent_payments(int $limit = 10): array
{
    return staff_all('SELECT p.*, i.number AS invoice_number, i.client_name FROM invoice_payments p JOIN invoices i ON i.id = p.invoice_id
        ORDER BY p.paid_on DESC, p.created_at DESC LIMIT ' . (int) $limit);
}

// ---- Pay links and sending ----------------------------------------------------------------------------

/** The invoice's pay-link token, made the first time it's needed. */
function staff_fin_pay_token(string $invoiceId): string
{
    $token = (string) staff_value('SELECT pay_token FROM invoices WHERE id = ?', [$invoiceId]);
    if ($token !== '') {
        return $token;
    }
    $token = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    staff_run('UPDATE invoices SET pay_token = ? WHERE id = ? AND pay_token IS NULL', [$token, $invoiceId]);
    return (string) staff_value('SELECT pay_token FROM invoices WHERE id = ?', [$invoiceId]);
}

function staff_fin_pay_url(string $token): string
{
    return staff_fin_base_url() . '/pay/' . $token;
}

/** Open invoices always; paid or voided ones for 90 days. */
function staff_fin_link_active(array $inv): bool
{
    if ($inv['status'] === 'draft' || !empty($inv['deleted_at'])) {
        return false;
    }
    if (!$inv['settled_at']) {
        return true;
    }
    return strtotime($inv['settled_at'] . ' UTC') > time() - STAFF_FIN_LINK_DAYS * 86400;
}

/** The pay link for sharing (WhatsApp etc.). Sharing counts as sending. */
function staff_fin_share_link(array $session, string $id)
{
    $inv = staff_fin_invoice($id);
    if (!$inv || $inv['status'] !== 'issued') {
        return ['error' => 'Only an issued invoice has a pay link.'];
    }
    $token = staff_fin_pay_token($id);
    staff_run('UPDATE invoices SET sent_at = COALESCE(sent_at, ?) WHERE id = ?', [staff_now(), $id]);
    staff_audit('finance.invoice_link_shared', $session['user_id'], 'invoice', $id);
    return staff_fin_pay_url($token);
}

/** Email the invoice's pay link (the page has the PDF) to the client or a typed address. */
function staff_fin_send_invoice(array $session, string $id, string $to = ''): array
{
    $inv = staff_fin_invoice($id);
    if (!$inv || $inv['status'] !== 'issued') {
        return ['error' => 'Only an issued invoice can be sent.'];
    }
    $to = trim($to) ?: (string) $inv['client_email'];
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'This client has no email address. Add one on the client’s page, type an address, or copy the pay link for WhatsApp.'];
    }
    $link = staff_fin_pay_url(staff_fin_pay_token($id));
    $due = date('j F Y', strtotime($inv['due_date']));
    $name = (string) config('site_name', 'HLTS Limited');
    $body = 'Dear ' . ($inv['contact_person'] ?: $inv['client_name']) . ",\n\n"
        . 'Please find invoice ' . $inv['number'] . ' for ' . staff_naira($inv['balance_kobo'], true) . ', due ' . $due . ".\n\n"
        . "View it, download it as a PDF, or pay online by card, transfer or USSD here:\n" . $link . "\n\n"
        . 'Or pay by bank transfer to the account on the invoice, using ' . $inv['number'] . " as the reference.\n\nThank you,\n" . $name;
    staff_fin_mail_client($to, 'Invoice ' . $inv['number'] . ' from ' . $name . ': ' . staff_naira($inv['balance_kobo'], true) . ' due ' . $due, $body);
    staff_run('UPDATE invoices SET sent_at = COALESCE(sent_at, ?) WHERE id = ?', [staff_now(), $id]);
    staff_audit('finance.invoice_sent', $session['user_id'], 'invoice', $id, ['to' => $to]);
    return ['to' => $to];
}

/** Email to a client: no staff-app footer. Not sent from tests or to practice addresses. */
function staff_fin_mail_client(string $to, string $subject, string $body): void
{
    if (PHP_SAPI === 'cli' || str_ends_with(strtolower($to), '.test')) {
        return;
    }
    require_once APP_ROOT . '/lib/mailer.php';
    try {
        send_mail($to, $subject, $body);
    } catch (Throwable $e) {
        error_log('[finance mail] ' . $e->getMessage());
    }
}

// ---- Money owed and the overview ----------------------------------------------------------------------

const STAFF_FIN_AGE_BUCKETS = ['current' => 'Not yet due', 'd30' => '1–30 days late', 'd60' => '31–60 days', 'd90' => '61–90 days', 'older' => 'Over 90 days'];

/** Unpaid issued invoices grouped by client and by how late they are, as of today. */
function staff_fin_aged(?string $kind = null): array
{
    $today = staff_fin_today();
    $sql = "SELECT i.*, c.kind FROM invoices i JOIN clients c ON c.id = i.client_id WHERE i.status = 'issued' AND i.paid_kobo < i.total_kobo";
    $params = [];
    if (isset(STAFF_FIN_KINDS[(string) $kind])) {
        $sql .= ' AND c.kind = ?';
        $params[] = $kind;
    }
    $clients = [];
    $totals = array_fill_keys(array_keys(STAFF_FIN_AGE_BUCKETS), 0) + ['total' => 0];
    foreach (staff_all($sql . ' ORDER BY i.client_name, i.due_date', $params) as $inv) {
        $late = (int) floor((strtotime($today) - strtotime($inv['due_date'])) / 86400);
        $bucket = $late <= 0 ? 'current' : ($late <= 30 ? 'd30' : ($late <= 60 ? 'd60' : ($late <= 90 ? 'd90' : 'older')));
        $bal = staff_fin_balance($inv);
        $c = &$clients[$inv['client_id']];
        $c ??= ['client_id' => $inv['client_id'], 'name' => $inv['client_name'], 'kind' => $inv['kind'], 'invoices' => []] + array_fill_keys(array_keys(STAFF_FIN_AGE_BUCKETS), 0) + ['total' => 0];
        $c[$bucket] += $bal;
        $c['total'] += $bal;
        $c['invoices'][] = ['id' => $inv['id'], 'number' => $inv['number'], 'due_date' => $inv['due_date'], 'days_late' => max(0, $late), 'balance' => $bal];
        $totals[$bucket] += $bal;
        $totals['total'] += $bal;
        unset($c);
    }
    usort($clients, fn ($a, $b) => $b['total'] <=> $a['total']);
    return ['as_of' => $today, 'clients' => $clients, 'totals' => $totals];
}

/** The Finance home page figures. */
function staff_fin_overview(): array
{
    $today = staff_fin_today();
    $monthStart = substr($today, 0, 7) . '-01';
    $totals = staff_acct_totals(null, null);
    $bal = fn (array $a) => staff_acct_signed($a, $totals[$a['id']] ?? [0, 0]);
    $cash = 0;
    $accounts = [];
    $weOwe = 0;
    foreach (staff_acct_accounts(true) as $a) {
        if ($a['type'] === 'asset' && in_array($a['subtype'], ['bank', 'cash'], true)) {
            $cash += $bal($a);
            $accounts[] = ['account' => $a, 'balance' => $bal($a)];
        } elseif ($a['type'] === 'liability' && in_array($a['subtype'], ['payable', 'tax', 'payroll'], true)) {
            $weOwe += $bal($a);
        }
    }
    $owed = (int) staff_value("SELECT COALESCE(SUM(total_kobo - paid_kobo), 0) FROM invoices WHERE status = 'issued'");
    $overdue = staff_one("SELECT COUNT(*) AS n, COALESCE(SUM(total_kobo - paid_kobo), 0) AS kobo FROM invoices WHERE status = 'issued' AND paid_kobo < total_kobo AND due_date < ?", [$today]);
    $pl = staff_acct_profit_and_loss($monthStart, $today);
    $lastMonth = date('Y-m', strtotime($monthStart . ' -1 month'));
    return [
        'cash' => $cash, 'accounts' => $accounts, 'owed' => $owed, 'overdue_count' => (int) $overdue['n'], 'overdue' => (int) $overdue['kobo'],
        'we_owe' => $weOwe, 'income' => $pl['total_income'], 'expense' => $pl['total_expense'], 'profit' => $pl['profit'],
        'last_month' => $lastMonth, 'last_month_closed' => staff_acct_month_closed($lastMonth . '-01'),
        'drafts' => (int) staff_value("SELECT COUNT(*) FROM invoices WHERE status = 'draft' AND deleted_at IS NULL"),
        'claims_waiting' => (int) staff_value("SELECT COUNT(*) FROM expense_claims WHERE status = 'pending'"),
        'claims_to_pay' => (int) staff_value("SELECT COUNT(*) FROM expense_claims WHERE status = 'approved'"),
    ];
}

// ---- Once a day ----------------------------------------------------------------------------------------

/**
 * Overdue alerts to Finance and the CEO, reminder emails to clients (a week before the due date
 * and once overdue, each sent once), and budget alerts. Safe to run more than once a day.
 */
function staff_fin_daily(?string $today = null): array
{
    $today ??= staff_fin_today();
    $out = ['overdue' => 0, 'reminders' => 0, 'budget' => 0];
    $finance = staff_users_with_roles(['ceo', 'finance_officer']);
    foreach (staff_all("SELECT i.*, c.email, c.contact_person FROM invoices i JOIN clients c ON c.id = i.client_id
        WHERE i.status = 'issued' AND i.paid_kobo < i.total_kobo AND i.due_date <= ?", [date('Y-m-d', strtotime($today . ' +7 days'))]) as $inv) {
        $bal = staff_fin_balance($inv);
        $late = $inv['due_date'] < $today;
        if ($late && !$inv['overdue_noted_at']) {
            staff_run('UPDATE invoices SET overdue_noted_at = ? WHERE id = ?', [staff_now(), $inv['id']]);
            staff_notify($finance, $inv['client_name'] . ': invoice ' . $inv['number'] . ' is overdue', staff_naira($bal) . ' was due ' . date('j M', strtotime($inv['due_date'])) . '.', '/finance/invoices/' . $inv['id']);
            $out['overdue']++;
        }
        // Client reminders only for invoices that were actually sent and have a pay link.
        if (!$inv['sent_at'] || !$inv['pay_token'] || !$inv['email']) {
            continue;
        }
        $column = $late ? 'reminded_late_at' : 'reminded_soon_at';
        if ($inv[$column]) {
            continue;
        }
        $due = date('j F Y', strtotime($inv['due_date']));
        $link = staff_fin_pay_url($inv['pay_token']);
        $name = (string) config('site_name', 'HLTS Limited');
        $text = 'Dear ' . ($inv['contact_person'] ?: $inv['client_name']) . ",\n\n"
            . ($late ? 'Invoice ' . $inv['number'] . ' was due on ' . $due . ' and ' . staff_naira($bal, true) . ' is still outstanding.'
                : 'This is a friendly reminder that invoice ' . $inv['number'] . ' for ' . staff_naira($bal, true) . ' is due on ' . $due . '.')
            . "\n\nYou can pay online here:\n" . $link . "\n\nor by bank transfer using " . $inv['number'] . " as the reference. If you have already paid, thank you, and please ignore this email.\n\n" . $name;
        staff_fin_mail_client($inv['email'], ($late ? 'Overdue: invoice ' . $inv['number'] : 'Reminder: invoice ' . $inv['number'] . ' is due ' . $due), $text);
        staff_run("UPDATE invoices SET $column = ? WHERE id = ?", [staff_now(), $inv['id']]);
        staff_audit('finance.invoice_reminder', null, 'invoice', $inv['id'], ['kind' => $late ? 'overdue' : 'due_soon']);
        $out['reminders']++;
    }
    $out['budget'] = staff_budget_alerts(substr($today, 0, 7));
    return $out;
}

/** Runs the daily jobs the first time anyone uses the app each day (a server cron job can also run bin/staff-daily.php). */
function staff_daily_jobs(bool $force = false): ?array
{
    $today = staff_fin_today();
    $last = json_decode((string) staff_value("SELECT value FROM settings WHERE name = 'daily_jobs'"), true);
    if (!$force && ($last['date'] ?? '') === $today) {
        return null;
    }
    staff_acct_write_setting('daily_jobs', ['date' => $today, 'at' => staff_now()]);
    try {
        $r = staff_fin_daily($today);
        $r['payroll_locked'] = staff_payroll_lock_finished();
        $r['crm'] = staff_crm_daily($today);
        $r['recruitment'] = staff_rec_daily($today);
        $r['tasks'] = staff_task_daily($today);
        $r['attendance'] = staff_att_daily($today);
        return $r;
    } catch (Throwable $e) {
        error_log('[staff daily] ' . $e->getMessage());
        return ['error' => $e->getMessage()];
    }
}
