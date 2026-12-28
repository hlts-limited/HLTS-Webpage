<?php
/**
 * Finance pages: overview, invoices and receipts, clients, money owed, expense claims (everyone's
 * own claims live at /expenses), budgets and settings, plus the public pay link for clients.
 */

declare(strict_types=1);

function staff_fin_view(array $session, string $view, string $title, string $tab, array $vars = [], int $status = 200): void
{
    staff_app_view($session, $view, $vars + [
        'title' => $title,
        'current' => '/finance',
        'tab' => $tab,
        'flash' => staff_take_flash($session),
    ], $status);
}

function staff_fin_back(array $session, string $to, ?string $error, string $ok): void
{
    staff_flash($session, $error ?? $ok);
    staff_redirect($to);
}

function staff_fin_missing(array $session): void
{
    staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
}

// ---- Overview -------------------------------------------------------------------------------------------

function staff_page_finance(array $session): void
{
    staff_daily_jobs();
    $overdue = array_slice(staff_fin_invoices(['state' => 'overdue']), 0, 8);
    staff_fin_view($session, 'finance', 'Finance', 'overview', [
        'o' => staff_fin_overview(),
        'overdueList' => $overdue,
        'recent' => staff_fin_recent_payments(8),
        'budget' => staff_budget_month(date('Y-m')),
        'settings' => staff_fin_settings(),
    ]);
}

// ---- Invoices -------------------------------------------------------------------------------------------

function staff_page_fin_invoices(array $session): void
{
    $f = ['state' => (string) ($_GET['state'] ?? ''), 'client' => (string) ($_GET['client'] ?? ''), 'q' => (string) ($_GET['q'] ?? ''),
        'from' => (string) ($_GET['from'] ?? ''), 'to' => (string) ($_GET['to'] ?? '')];
    staff_fin_view($session, 'finance-invoices', 'Invoices', 'invoices', ['filters' => $f, 'invoices' => staff_fin_invoices($f), 'clients' => staff_fin_clients()]);
}

function staff_page_fin_invoice_form(array $session, ?string $id = null, array $vars = [], int $status = 200): void
{
    $inv = $id ? staff_fin_invoice($id) : null;
    if ($id && (!$inv || $inv['status'] !== 'draft')) {
        $inv ? staff_redirect('/finance/invoices/' . $id) : staff_fin_missing($session);
        return;
    }
    $settings = staff_fin_settings();
    $input = $vars['input'] ?? ($inv ? [
        'client_id' => $inv['client_id'], 'issue_date' => $inv['issue_date'], 'due_date' => $inv['due_date'], 'notes' => $inv['notes'], 'vat' => (int) $inv['vat_bp'] > 0,
        'description' => array_column($inv['lines'], 'description'), 'quantity' => array_column($inv['lines'], 'quantity'),
        'unit' => array_map(fn ($l) => number_format($l['unit_kobo'] / 100, 2, '.', ''), $inv['lines']), 'account' => array_column($inv['lines'], 'account_id'),
    ] : ['client_id' => (string) ($_GET['client'] ?? ''), 'issue_date' => staff_fin_today(), 'due_date' => date('Y-m-d', strtotime('+' . (int) $settings['due_days'] . ' days'))]);
    staff_fin_view($session, 'finance-invoice-form', $inv ? 'Edit draft invoice' : 'New invoice', 'invoices', $vars + [
        'invoice' => $inv, 'input' => $input, 'clients' => staff_fin_clients('', '', true), 'income' => staff_fin_income_accounts(),
        'vatRate' => staff_acct_settings()['vat_rate'],
    ], $status);
}

function staff_page_fin_invoice_new(array $session): void
{
    staff_page_fin_invoice_form($session);
}

function staff_post_fin_invoice_new(array $session): void
{
    $r = staff_fin_save_invoice($session, null, $_POST);
    if (is_array($r)) {
        staff_page_fin_invoice_form($session, null, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    staff_flash($session, 'Draft saved. Check it, then issue it to give it a number and put it in the books.');
    staff_redirect('/finance/invoices/' . $r);
}

function staff_page_fin_invoice_edit(array $session, string $id): void
{
    staff_page_fin_invoice_form($session, $id);
}

function staff_post_fin_invoice_edit(array $session, string $id): void
{
    $inv = staff_fin_invoice($id);
    if (!$inv) {
        staff_fin_missing($session);
        return;
    }
    $r = staff_fin_save_invoice($session, $inv, $_POST);
    if (is_array($r)) {
        staff_page_fin_invoice_form($session, $id, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    staff_fin_back($session, '/finance/invoices/' . $id, null, 'Draft saved.');
}

function staff_page_fin_invoice(array $session, string $id, array $vars = [], int $status = 200): void
{
    $inv = staff_fin_invoice($id);
    if (!$inv) {
        staff_fin_missing($session);
        return;
    }
    $names = [];
    foreach (staff_all('SELECT id, name FROM users') as $u) {
        $names[$u['id']] = $u['name'];
    }
    $entries = [];
    foreach (array_filter([$inv['entry_id'], $inv['void_entry_id']]) as $e) {
        $entries[] = staff_one('SELECT id, number FROM acct_entries WHERE id = ?', [$e]);
    }
    staff_fin_view($session, 'finance-invoice', ($inv['number'] ?: 'Draft invoice') . ' · ' . $inv['client_name'], 'invoices', $vars + [
        'invoice' => $inv, 'names' => $names, 'entries' => array_filter($entries), 'settings' => staff_fin_settings(),
        'bankAccounts' => staff_bank_accounts(), 'payUrl' => $inv['pay_token'] ? staff_fin_pay_url($inv['pay_token']) : null,
        'whtRate' => staff_acct_settings()['wht_rate'], 'paystackMode' => staff_paystack_mode(),
    ], $status);
}

function staff_post_fin_invoice_issue(array $session, string $id): void
{
    staff_fin_back($session, '/finance/invoices/' . $id, staff_fin_issue_invoice($session, $id), 'Invoice issued and posted to the books. Send it, or copy the pay link for WhatsApp.');
}

function staff_post_fin_invoice_delete(array $session, string $id): void
{
    $error = staff_fin_delete_draft($session, $id);
    staff_fin_back($session, $error ? '/finance/invoices/' . $id : '/finance/invoices', $error, 'Draft deleted.');
}

function staff_post_fin_invoice_void(array $session, string $id): void
{
    staff_fin_back($session, '/finance/invoices/' . $id, staff_fin_void_invoice($session, $id, (string) ($_POST['reason'] ?? '')), 'Invoice voided. A reversing entry was posted; it stays on record.');
}

function staff_post_fin_invoice_payment(array $session, string $id): void
{
    $r = staff_fin_record_payment($session, $id, $_POST);
    if (is_array($r)) {
        staff_page_fin_invoice($session, $id, ['error' => $r['error'], 'payInput' => $_POST], 422);
        return;
    }
    staff_fin_back($session, '/finance/invoices/' . $id . '#payments', null, 'Payment recorded and posted. The receipt is ready to download.');
}

function staff_post_fin_invoice_send(array $session, string $id): void
{
    $r = staff_fin_send_invoice($session, $id, (string) ($_POST['to'] ?? ''));
    staff_fin_back($session, '/finance/invoices/' . $id, $r['error'] ?? null, 'Emailed to ' . ($r['to'] ?? '') . ' with the pay link.');
}

function staff_post_fin_invoice_link(array $session, string $id): void
{
    $r = staff_fin_share_link($session, $id);
    staff_fin_back($session, '/finance/invoices/' . $id . '#share', is_array($r) ? $r['error'] : null, 'Pay link ready: copy it below and send it to the client.');
}

function staff_get_fin_invoice_pdf(array $session, string $id): void
{
    $inv = staff_fin_invoice($id);
    if (!$inv) {
        staff_fin_missing($session);
        return;
    }
    staff_fin_send_pdf(staff_invoice_pdf($inv, staff_fin_settings(), $inv['pay_token'] ? staff_fin_pay_url($inv['pay_token']) : null), 'HLTS-' . ($inv['number'] ?: 'draft') . '.pdf');
}

function staff_post_fin_payment_void(array $session, string $id): void
{
    $p = staff_one('SELECT invoice_id FROM invoice_payments WHERE id = ?', [$id]);
    if (!$p) {
        staff_fin_missing($session);
        return;
    }
    staff_fin_back($session, '/finance/invoices/' . $p['invoice_id'] . '#payments', staff_fin_void_payment($session, $id, (string) ($_POST['reason'] ?? '')), 'Payment voided. The invoice owes that amount again.');
}

function staff_get_fin_receipt(array $session, string $id): void
{
    $p = staff_fin_payment($id);
    if (!$p || !$p['invoice']) {
        staff_fin_missing($session);
        return;
    }
    staff_fin_send_pdf(staff_receipt_pdf($p), 'HLTS-' . $p['number'] . '.pdf');
}

function staff_fin_send_pdf(string $bytes, string $name): void
{
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '-', $name) . '"');
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
}

// ---- Clients --------------------------------------------------------------------------------------------

function staff_page_fin_clients(array $session): void
{
    $q = trim((string) ($_GET['q'] ?? ''));
    $kind = (string) ($_GET['kind'] ?? '');
    staff_fin_view($session, 'finance-clients', 'Clients', 'clients', ['clients' => staff_fin_clients($q, $kind), 'q' => $q, 'kind' => $kind]);
}

function staff_page_fin_client_new(array $session, array $vars = [], int $status = 200): void
{
    staff_fin_view($session, 'finance-client-form', 'New client', 'clients', $vars + ['client' => null, 'input' => $vars['input'] ?? ['kind' => 'school']], $status);
}

function staff_post_fin_client_new(array $session): void
{
    $r = staff_fin_save_client($session, null, $_POST);
    if (is_array($r)) {
        staff_page_fin_client_new($session, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    staff_flash($session, 'Client added.');
    staff_redirect(!empty($_POST['then_invoice']) ? '/finance/invoices/new?client=' . $r : '/finance/clients/' . $r);
}

function staff_page_fin_client(array $session, string $id, array $vars = [], int $status = 200): void
{
    $c = staff_fin_client($id);
    if (!$c) {
        staff_fin_missing($session);
        return;
    }
    $invoices = staff_fin_invoices(['client' => $id], 500);
    $payments = staff_all('SELECT p.*, i.number AS invoice_number FROM invoice_payments p JOIN invoices i ON i.id = p.invoice_id WHERE i.client_id = ? ORDER BY p.paid_on DESC', [$id]);
    $owed = array_sum(array_map(fn ($i) => $i['status'] === 'issued' ? $i['balance_kobo'] : 0, $invoices));
    staff_fin_view($session, 'finance-client', $c['name'], 'clients', $vars + [
        'client' => $c, 'invoices' => $invoices, 'payments' => $payments, 'owed' => $owed, 'input' => $vars['input'] ?? $c,
    ], $status);
}

function staff_post_fin_client(array $session, string $id): void
{
    $c = staff_fin_client($id);
    if (!$c) {
        staff_fin_missing($session);
        return;
    }
    $r = staff_fin_save_client($session, $c, $_POST);
    if (is_array($r)) {
        staff_page_fin_client($session, $id, ['error' => $r['error'], 'input' => $_POST + ['id' => $id]], 422);
        return;
    }
    staff_fin_back($session, '/finance/clients/' . $id, null, 'Client saved.');
}

// ---- Money owed ---------------------------------------------------------------------------------------

function staff_page_fin_owed(array $session): void
{
    $kind = (string) ($_GET['kind'] ?? '');
    $aged = staff_fin_aged($kind);
    $format = (string) ($_GET['format'] ?? '');
    if (in_array($format, ['csv', 'xlsx'], true)) {
        $rows = [['Money owed to ' . config('site_name', 'HLTS Limited') . ' as at ' . date('j M Y', strtotime($aged['as_of']))], [],
            array_merge(['Client', 'Type'], array_values(STAFF_FIN_AGE_BUCKETS), ['Total'])];
        foreach ($aged['clients'] as $c) {
            $row = [$c['name'], STAFF_FIN_KINDS[$c['kind']] ?? $c['kind']];
            foreach (array_keys(STAFF_FIN_AGE_BUCKETS) as $b) {
                $row[] = staff_acct_cell($c[$b]);
            }
            $rows[] = array_merge($row, [staff_acct_cell($c['total'])]);
        }
        $total = ['Total', ''];
        foreach (array_keys(STAFF_FIN_AGE_BUCKETS) as $b) {
            $total[] = staff_acct_cell($aged['totals'][$b]);
        }
        $rows[] = array_merge($total, [staff_acct_cell($aged['totals']['total'])]);
        staff_audit('finance.owed_exported', $session['user_id'], 'report', 'owed');
        staff_send_sheet($rows, 'money-owed-' . $aged['as_of'], $format);
        return;
    }
    staff_fin_view($session, 'finance-owed', 'Money owed to us', 'owed', ['aged' => $aged, 'kind' => $kind]);
}

// ---- Expense claims -----------------------------------------------------------------------------------

/** Finance's list of everyone's claims. */
function staff_page_fin_expenses(array $session): void
{
    $status = (string) ($_GET['status'] ?? 'open');
    staff_fin_view($session, 'finance-expenses', 'Expense claims', 'expenses', [
        'claims' => staff_exp_claims(['status' => $status, 'q' => (string) ($_GET['q'] ?? '')]), 'status' => $status, 'q' => (string) ($_GET['q'] ?? ''),
        'limit' => (int) staff_fin_settings()['expense_ceo_kobo'],
    ]);
}

/** Everyone's own claims, and the form to ask. */
function staff_page_my_expenses(array $session, array $vars = [], int $status = 200): void
{
    staff_app_view($session, 'me-expenses', $vars + [
        'title' => 'My expense claims', 'current' => '/me', 'flash' => staff_take_flash($session),
        'claims' => staff_exp_claims(['mine' => $session['user_id']]), 'accounts' => staff_exp_accounts(),
    ], $status);
}

function staff_post_my_expenses(array $session): void
{
    $r = staff_exp_create($session, $_POST, $_FILES['files'] ?? []);
    if (is_array($r)) {
        staff_page_my_expenses($session, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    staff_flash($session, 'Claim sent for approval. You’ll be told when it’s decided and when it’s paid.');
    staff_redirect('/expenses/' . $r);
}

function staff_page_expense(array $session, string $id, array $vars = [], int $status = 200): void
{
    $c = staff_exp_claim($id);
    if (!$c || !staff_exp_can_view($session, $c)) {
        staff_fin_missing($session);
        return;
    }
    $finance = staff_can($session['roles'], 'finance.read');
    staff_app_view($session, 'expense', $vars + [
        'title' => $c['number'] . ' · ' . $c['title'], 'current' => $finance ? '/finance' : '/me', 'flash' => staff_take_flash($session),
        'claim' => $c, 'decideProblem' => staff_exp_decide_problem($session, $c), 'budget' => $c['status'] === 'pending' || $c['status'] === 'approved' ? staff_exp_budget_effect($c) : null,
        'bankAccounts' => staff_bank_accounts(), 'entryNumber' => $c['entry_id'] ? staff_value('SELECT number FROM acct_entries WHERE id = ?', [$c['entry_id']]) : null,
    ], $status);
}

function staff_post_expense_decide(array $session, string $id): void
{
    $approve = ($_POST['decision'] ?? '') === 'approve';
    staff_fin_back($session, '/expenses/' . $id, staff_exp_decide($session, $id, $approve, (string) ($_POST['note'] ?? '')), $approve ? 'Approved. Finance has been asked to pay it.' : 'Turned down. They’ve been told why.');
}

function staff_post_expense_pay(array $session, string $id): void
{
    staff_fin_back($session, '/expenses/' . $id, staff_exp_pay($session, $id, $_POST), 'Marked as paid and posted to the books.');
}

function staff_post_expense_cancel(array $session, string $id): void
{
    staff_fin_back($session, '/expenses/' . $id, staff_exp_cancel($session, $id), 'Claim cancelled.');
}

function staff_post_expense_file(array $session, string $id): void
{
    $c = staff_exp_claim($id);
    if (!$c || !staff_exp_can_view($session, $c)) {
        staff_fin_missing($session);
        return;
    }
    staff_fin_back($session, '/expenses/' . $id, staff_exp_add_file($session, $c, $_FILES['file'] ?? null), 'File added.');
}

function staff_get_expense_file(array $session, string $id): void
{
    $f = staff_one('SELECT * FROM expense_files WHERE id = ?', [$id]);
    $c = $f ? staff_exp_claim($f['claim_id']) : null;
    if (!$c || !staff_exp_can_view($session, $c)) {
        staff_fin_missing($session);
        return;
    }
    staff_send_file($f['stored_name'], $f['original_name'], $f['content_type']);
}

// ---- Budget ---------------------------------------------------------------------------------------------

function staff_page_fin_budget(array $session, array $vars = [], int $status = 200): void
{
    $period = (string) ($_GET['period'] ?? $_POST['period'] ?? date('Y-m'));
    if (!staff_budget_period_ok($period)) {
        $period = date('Y-m');
    }
    $plans = staff_all('SELECT period, status, closed_at FROM budget_plans ORDER BY period DESC LIMIT 24');
    staff_fin_view($session, 'finance-budget', 'Budget · ' . staff_budget_label($period), 'budget', $vars + [
        'm' => staff_budget_month($period), 'plans' => $plans, 'accounts' => staff_budget_accounts(), 'buffer' => (int) staff_fin_settings()['budget_buffer'],
    ], $status);
}

function staff_post_fin_budget(array $session, string $action): void
{
    $period = (string) ($_POST['period'] ?? '');
    $to = '/finance/budget?period=' . rawurlencode($period);
    $need = ['start' => 'budget.write', 'save' => 'budget.write', 'submit' => 'budget.write', 'topup' => 'budget.write', 'review' => 'budget.write',
        'approve' => 'budget.approve', 'send-back' => 'budget.approve', 'close' => 'budget.approve'][$action] ?? null;
    if (!$need || !staff_can($session['roles'], $need)) {
        staff_app_view($session, 'denied', ['title' => 'No access'], 403);
        return;
    }
    [$error, $ok] = match ($action) {
        'start' => [staff_budget_start($session, $period, (string) ($_POST['source'] ?? 'blank')), 'Budget started. Enter or adjust the amounts, then send it to the CEO.'],
        'save' => [staff_budget_save($session, $period, (array) ($_POST['amount'] ?? [])), 'Budget saved.'],
        'submit' => [staff_budget_save($session, $period, (array) ($_POST['amount'] ?? [])) ?? staff_budget_submit($session, $period), 'Sent to the CEO for approval.'],
        'approve' => [staff_budget_approve($session, $period), 'Budget approved. It can now only change through top-ups.'],
        'send-back' => [staff_budget_send_back($session, $period, (string) ($_POST['comment'] ?? '')), 'Sent back to Finance.'],
        'topup' => [staff_budget_request_topup($session, $period, $_POST), 'Top-up requested from the CEO.'],
        'review' => [staff_budget_review($session, $period, (string) ($_POST['note'] ?? '')), 'Review saved.'],
        'close' => [staff_budget_close($session, $period), 'Month closed.'],
    };
    staff_fin_back($session, $to, $error, $ok);
}

function staff_post_fin_budget_topup(array $session, string $id): void
{
    $t = staff_one('SELECT p.period FROM budget_topups t JOIN budget_plans p ON p.id = t.plan_id WHERE t.id = ?', [$id]);
    if (!$t) {
        staff_fin_missing($session);
        return;
    }
    $approve = ($_POST['decision'] ?? '') === 'approve';
    staff_fin_back($session, '/finance/budget?period=' . $t['period'], staff_budget_decide_topup($session, $id, $approve, (string) ($_POST['note'] ?? '')), $approve ? 'Top-up approved and added.' : 'Top-up turned down.');
}

// ---- Settings -------------------------------------------------------------------------------------------

function staff_page_fin_settings(array $session, array $vars = [], int $status = 200): void
{
    staff_fin_view($session, 'finance-settings', 'Finance settings', 'settings', $vars + ['settings' => $vars['input'] ?? staff_fin_settings(), 'mode' => staff_paystack_mode()], $status);
}

function staff_post_fin_settings(array $session): void
{
    if (!staff_require_recent($session, 15, '/finance/settings')) {
        return;
    }
    $error = staff_fin_save_settings($session, $_POST);
    if ($error) {
        staff_page_fin_settings($session, ['error' => $error, 'input' => array_replace(staff_fin_settings(), $_POST)], 422);
        return;
    }
    staff_fin_back($session, '/finance/settings', null, 'Finance settings saved.');
}

// ---- The client's pay link (public) ---------------------------------------------------------------------

function staff_pay_headers(): void
{
    // same-origin, not no-referrer: the pay form's own post must still show it came from this
    // site (browsers send "Origin: null" under no-referrer), while other sites never see the link.
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
}

function staff_page_pay(string $token, array $vars = [], int $status = 200): void
{
    staff_pay_headers();
    if (!staff_rate_limit('pay-view|' . staff_client_ip(), 120, 600)) {
        staff_view('pay-gone', ['text' => 'Too many requests. Wait a few minutes and try again.'], 429);
        return;
    }
    $inv = staff_fin_invoice_by_token($token);
    if (!$inv || !staff_fin_link_active($inv)) {
        staff_view('pay-gone', [], 404);
        return;
    }
    staff_view('pay', $vars + ['invoice' => $inv, 'settings' => staff_fin_settings(), 'mode' => staff_paystack_mode(), 'token' => $token], $status);
}

function staff_get_pay_pdf(string $token): void
{
    staff_pay_headers();
    $inv = staff_fin_invoice_by_token($token);
    if (!$inv || !staff_fin_link_active($inv)) {
        staff_view('pay-gone', [], 404);
        return;
    }
    staff_fin_send_pdf(staff_invoice_pdf($inv, staff_fin_settings(), staff_fin_pay_url($token)), 'HLTS-' . $inv['number'] . '.pdf');
}

function staff_post_pay_checkout(string $token): void
{
    staff_pay_headers();
    $inv = staff_fin_invoice_by_token($token);
    if (!$inv || !staff_fin_link_active($inv)) {
        staff_view('pay-gone', [], 404);
        return;
    }
    if (!staff_rate_limit('pay-checkout|' . $token, 10, 3600) || !staff_rate_limit('pay-checkout-ip|' . staff_client_ip(), 20, 3600)) {
        staff_page_pay($token, ['error' => 'Too many attempts. Please wait a while, or pay by bank transfer.'], 429);
        return;
    }
    $r = staff_fin_checkout($inv, (string) ($_POST['email'] ?? ''));
    if (isset($r['error'])) {
        staff_page_pay($token, ['error' => $r['error'], 'email' => (string) ($_POST['email'] ?? '')], 422);
        return;
    }
    staff_redirect($r['url']);
}

function staff_page_pay_done(string $token): void
{
    $reference = (string) ($_GET['reference'] ?? $_GET['trxref'] ?? '');
    if (!preg_match('/^hlts_inv_[0-9a-f]{20}$/', $reference) || !staff_value('SELECT 1 FROM invoice_checkouts c JOIN invoices i ON i.id = c.invoice_id WHERE c.reference = ? AND i.pay_token = ?', [$reference, $token])) {
        staff_redirect('/pay/' . rawurlencode($token));
        return;
    }
    $r = staff_fin_apply_charge($reference);
    staff_page_pay($token, $r['ok'] ? ['paid' => $r['amount']] : ['error' => $r['reason']]);
}

function staff_api_paystack_webhook(): void
{
    $raw = (string) file_get_contents('php://input');
    $code = staff_fin_webhook($raw, (string) ($_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? ''));
    staff_json(['ok' => $code === 200], $code);
}
