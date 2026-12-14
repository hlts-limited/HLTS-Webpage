<?php
/**
 * Accounts pages (CEO and Finance): overview, journals, ledger, reports, bank reconciliation,
 * fixed assets, closing months, opening balances, chart of accounts and settings.
 */

declare(strict_types=1);

/** Shared values for every Accounts page. */
function staff_acct_view(array $session, string $view, string $title, string $tab, array $vars = [], int $status = 200): void
{
    staff_acct_ensure_chart();
    staff_app_view($session, $view, $vars + [
        'title' => $title,
        'current' => '/accounts',
        'tab' => $tab,
        'settings' => staff_acct_settings(),
        'flash' => staff_take_flash($session),
    ], $status);
}

/** A date from the address, or the default. */
function staff_acct_query_date(string $name, string $default): string
{
    return staff_parse_date((string) ($_GET[$name] ?? '')) ?? $default;
}

/** Download the report instead of showing it, when ?export=csv or xlsx. */
function staff_acct_maybe_export(array $session, string $report, array $data, string $name): bool
{
    $format = $_GET['export'] ?? '';
    if (!in_array($format, ['csv', 'xlsx'], true)) {
        return false;
    }
    staff_audit('accounts.exported', $session['user_id'], 'report', $report, ['format' => $format]);
    staff_send_sheet(staff_acct_export_rows($report, $data), $name, $format);
    return true;
}

// ---- Overview -----------------------------------------------------------------------------------

function staff_page_accounts(array $session): void
{
    $today = date('Y-m-d');
    $yearStart = staff_acct_year_start(max($today, staff_acct_settings()['start_date']));
    $cashAccounts = [];
    foreach (staff_bank_accounts() as $a) {
        $cashAccounts[] = ['account' => $a, 'balance' => staff_acct_balance_of($a['id']), 'unmatched' => (int) staff_value('SELECT COUNT(*) FROM acct_bank_lines WHERE account_id = ? AND matched_line_id IS NULL', [$a['id']])];
    }
    $sumSubtype = function (string $subtype): int {
        $t = 0;
        foreach (staff_acct_accounts() as $a) {
            if ($a['subtype'] === $subtype) {
                $t += staff_acct_balance_of($a['id']);
            }
        }
        return $t;
    };
    $months = staff_acct_months();
    $openMonths = array_values(array_filter($months, fn ($m) => !$m['closed'] && $m['month'] < date('Y-m')));
    staff_acct_view($session, 'accounts', 'Accounts', 'overview', [
        'cashAccounts' => $cashAccounts,
        'owedToUs' => $sumSubtype('receivable'),
        'weOwe' => $sumSubtype('payable'),
        'taxOwed' => $sumSubtype('tax'),
        'profitYear' => staff_acct_profit($yearStart, $today),
        'yearStart' => $yearStart,
        'pending' => staff_acct_entries(['status' => 'pending'], 20),
        'recent' => staff_acct_entries([], 8),
        'openMonths' => $openMonths,
        'started' => $today >= staff_acct_settings()['start_date'],
        'hasOpening' => (bool) staff_acct_opening_entry(),
    ]);
}

// ---- Journals -----------------------------------------------------------------------------------

function staff_page_accounts_journals(array $session): void
{
    $filters = [
        'from' => staff_parse_date((string) ($_GET['from'] ?? '')),
        'to' => staff_parse_date((string) ($_GET['to'] ?? '')),
        'status' => in_array($_GET['status'] ?? '', ['posted', 'pending', 'rejected'], true) ? $_GET['status'] : '',
        'source' => preg_match('/^[a-z]{2,24}$/', (string) ($_GET['source'] ?? '')) ? $_GET['source'] : '',
        'q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80),
    ];
    $rows = staff_acct_entries($filters, isset($_GET['export']) ? 5000 : 200);
    if (isset($_GET['export'])) {
        $full = array_map(fn ($e) => staff_acct_entry((int) $e['id']), $rows);
        if (staff_acct_maybe_export($session, 'journals', $full, 'Journals')) {
            return;
        }
    }
    staff_acct_view($session, 'accounts-journals', 'Journals', 'journals', ['rows' => $rows, 'filters' => $filters]);
}

function staff_page_accounts_journal_new(array $session, array $vars = [], int $status = 200): void
{
    staff_acct_view($session, 'accounts-journal-form', 'New journal', 'journals', $vars + [
        'accounts' => staff_acct_accounts(true),
        'input' => $vars['input'] ?? ['date' => date('Y-m-d')],
    ], $status);
}

function staff_post_accounts_journal_new(array $session): void
{
    $lines = staff_acct_lines_from_form($_POST);
    $files = [];
    foreach ((array) ($_FILES['files']['name'] ?? []) as $i => $name) {
        if (($_FILES['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $files[] = ['name' => $name, 'tmp_name' => $_FILES['files']['tmp_name'][$i], 'size' => $_FILES['files']['size'][$i], 'error' => $_FILES['files']['error'][$i]];
        }
    }
    $result = staff_acct_manual_journal($session, $_POST, $lines, array_slice($files, 0, 5));
    if (is_array($result)) {
        staff_page_accounts_journal_new($session, ['error' => $result['error'], 'input' => $_POST], 422);
        return;
    }
    $e = staff_acct_entry($result);
    $attached = count($e['attachments']);
    $note = $e['status'] === 'pending'
        ? $e['number'] . ' is waiting for a second person to approve it (it’s ' . staff_naira((int) $e['total_kobo']) . ', at or over the approval limit).'
        : $e['number'] . ' posted.';
    if ($attached < count($files)) {
        $note .= ' ' . (count($files) - $attached) . ' attachment(s) weren’t added: use PDF, JPG, PNG, WebP, Excel or CSV up to 4 MB.';
    }
    staff_flash($session, $note);
    staff_redirect('/accounts/journals/' . $result);
}

function staff_page_accounts_journal(array $session, string $id, array $vars = [], int $status = 200): void
{
    $entry = staff_acct_entry((int) $id);
    if (!$entry) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    staff_acct_view($session, 'accounts-journal', $entry['number'], 'journals', $vars + ['entry' => $entry], $status);
}

function staff_post_accounts_journal_decide(array $session, string $id): void
{
    $approve = ($_POST['decision'] ?? '') === 'approve';
    $error = staff_acct_decide($session, (int) $id, $approve, (string) ($_POST['reason'] ?? ''));
    if ($error) {
        staff_page_accounts_journal($session, $id, ['error' => $error], 422);
        return;
    }
    staff_flash($session, $approve ? 'Approved and posted.' : 'Rejected. The writer has been told.');
    staff_redirect('/accounts/journals/' . (int) $id);
}

function staff_post_accounts_journal_reverse(array $session, string $id): void
{
    $result = staff_acct_reverse($session, (int) $id, (string) ($_POST['date'] ?? ''), (string) ($_POST['reason'] ?? ''));
    if (is_array($result)) {
        staff_page_accounts_journal($session, $id, ['error' => $result['error']], 422);
        return;
    }
    staff_flash($session, 'Reversed by ' . staff_acct_entry($result)['number'] . '.');
    staff_redirect('/accounts/journals/' . $result);
}

function staff_get_accounts_attachment(array $session, string $id): void
{
    $a = staff_one('SELECT * FROM acct_attachments WHERE id = ?', [$id]);
    if (!$a) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    staff_audit('accounts.attachment_opened', $session['user_id'], 'attachment', $id);
    staff_send_file($a['stored_name'], $a['original_name'], (string) $a['content_type']);
}

// ---- Ledger and reports ---------------------------------------------------------------------------

function staff_page_accounts_ledger(array $session): void
{
    $settings = staff_acct_settings();
    $from = staff_acct_query_date('from', max($settings['start_date'], date('Y-m-01')));
    $to = staff_acct_query_date('to', date('Y-m-d'));
    $accounts = staff_acct_accounts();
    $accountId = (string) ($_GET['account'] ?? '');
    $data = isset($accounts[$accountId]) ? staff_acct_general_ledger($accountId, $from, $to) : null;
    if ($data && staff_acct_maybe_export($session, 'ledger', $data, 'Ledger ' . $data['account']['code'])) {
        return;
    }
    staff_acct_view($session, 'accounts-ledger', 'General ledger', 'ledger', ['accounts' => $accounts, 'accountId' => $accountId, 'from' => $from, 'to' => $to, 'data' => $data]);
}

const STAFF_ACCT_REPORTS = [
    'trial-balance' => 'Trial balance',
    'profit-loss' => 'Profit and loss',
    'balance-sheet' => 'Balance sheet',
    'cash-flow' => 'Cash flow',
];

function staff_page_accounts_report(array $session, string $report): void
{
    $settings = staff_acct_settings();
    $today = date('Y-m-d');
    $to = staff_acct_query_date('to', $today);
    $from = staff_acct_query_date('from', staff_acct_year_start(max($to, $settings['start_date'])));
    if ($from > $to) {
        [$from, $to] = [$to, $from];
    }
    switch ($report) {
        case 'trial-balance':
            $data = staff_acct_trial_balance($to);
            break;
        case 'profit-loss':
            $data = staff_acct_profit_and_loss($from, $to);
            break;
        case 'balance-sheet':
            $data = staff_acct_balance_sheet($to);
            break;
        default:
            $data = staff_acct_cash_flow($from, $to);
    }
    if (staff_acct_maybe_export($session, $report, $data, STAFF_ACCT_REPORTS[$report] . ' ' . $to)) {
        return;
    }
    staff_acct_view($session, 'accounts-report', STAFF_ACCT_REPORTS[$report], 'reports', [
        'report' => $report, 'data' => $data, 'from' => $from, 'to' => $to,
        'period' => in_array($report, ['profit-loss', 'cash-flow'], true),
    ]);
}

function staff_page_accounts_reports(array $session): void
{
    staff_redirect('/accounts/reports/profit-loss');
}

// ---- Bank reconciliation ---------------------------------------------------------------------------

function staff_page_accounts_bank(array $session, array $vars = [], int $status = 200): void
{
    $banks = staff_bank_accounts();
    // Open on the main bank account: cash in hand never has a statement.
    $default = staff_acct_account('bank_main');
    $accountId = (string) ($_GET['account'] ?? $vars['accountId'] ?? ($default && (int) $default['active'] ? $default['id'] : ($banks[0]['id'] ?? '')));
    $account = staff_acct_account($accountId);
    if (!$account || !in_array($account['subtype'], ['bank', 'cash'], true)) {
        $account = $banks[0] ?? null;
    }
    $show = in_array($_GET['show'] ?? '', ['matched', 'all'], true) ? $_GET['show'] : 'unmatched';
    $lines = $account ? staff_bank_lines($account['id'], $show) : [];
    foreach ($lines as &$l) {
        $l['suggestions'] = $l['matched_line_id'] ? [] : array_slice(staff_bank_suggestions($l), 0, 3);
    }
    unset($l);
    staff_acct_view($session, 'accounts-bank', 'Bank reconciliation', 'bank', $vars + [
        'banks' => $banks,
        'account' => $account,
        'show' => $show,
        'lines' => $lines,
        'summary' => $account ? staff_bank_summary($account['id']) : null,
        'bookOnly' => $account ? array_slice(staff_bank_unmatched_ledger($account['id'], staff_acct_settings()['start_date']), 0, 50) : [],
        'accounts' => staff_acct_accounts(true),
    ], $status);
}

function staff_acct_bank_back(string $accountId, string $show = ''): string
{
    return '/accounts/bank?account=' . rawurlencode($accountId) . ($show !== '' ? '&show=' . rawurlencode($show) : '');
}

function staff_post_accounts_bank_import(array $session): void
{
    $accountId = (string) ($_POST['account'] ?? '');
    $result = staff_bank_import($session, $accountId, $_FILES['statement'] ?? null);
    if (isset($result['error'])) {
        $_GET['account'] = $accountId;
        staff_page_accounts_bank($session, ['error' => $result['error']], 422);
        return;
    }
    $note = $result['added'] . ' line' . ($result['added'] === 1 ? '' : 's') . ' brought in.';
    if ($result['duplicates']) {
        $note .= ' ' . $result['duplicates'] . ' were already here and were skipped.';
    }
    staff_flash($session, $note);
    staff_redirect(staff_acct_bank_back($accountId));
}

function staff_post_accounts_bank_match(array $session): void
{
    $accountId = (string) ($_POST['account'] ?? '');
    $error = staff_bank_match($session, (int) ($_POST['bank_line'] ?? 0), (int) ($_POST['ledger_line'] ?? 0));
    staff_flash($session, $error ?? 'Matched.');
    staff_redirect(staff_acct_bank_back($accountId));
}

function staff_post_accounts_bank_unmatch(array $session): void
{
    $accountId = (string) ($_POST['account'] ?? '');
    staff_bank_unmatch($session, (int) ($_POST['bank_line'] ?? 0));
    staff_flash($session, 'Unmatched.');
    staff_redirect(staff_acct_bank_back($accountId, 'matched'));
}

function staff_post_accounts_bank_auto(array $session): void
{
    $accountId = (string) ($_POST['account'] ?? '');
    $n = staff_bank_auto_match($session, $accountId);
    staff_flash($session, $n ? $n . ' line' . ($n === 1 ? '' : 's') . ' matched. Check the rest one by one.' : 'No sure matches found. Match the rest one by one.');
    staff_redirect(staff_acct_bank_back($accountId));
}

function staff_post_accounts_bank_post_line(array $session): void
{
    $accountId = (string) ($_POST['account'] ?? '');
    $result = staff_bank_post_line($session, (int) ($_POST['bank_line'] ?? 0), (string) ($_POST['other_account'] ?? ''), (string) ($_POST['memo'] ?? ''));
    staff_flash($session, is_array($result) ? $result['error'] : 'Posted as ' . staff_acct_entry($result)['number'] . ' and matched.');
    staff_redirect(staff_acct_bank_back($accountId));
}

// ---- Fixed assets ----------------------------------------------------------------------------------

function staff_page_accounts_assets(array $session, array $vars = [], int $status = 200): void
{
    $accounts = staff_acct_accounts(true);
    staff_acct_view($session, 'accounts-assets', 'Fixed assets', 'assets', $vars + [
        'assets' => staff_acct_assets(),
        'assetAccounts' => array_filter($accounts, fn ($a) => $a['subtype'] === 'fixed_asset'),
        'payAccounts' => array_filter($accounts, fn ($a) => in_array($a['subtype'], ['bank', 'cash', 'payable', 'current'], true) && $a['type'] !== 'equity'),
        'input' => $vars['input'] ?? [],
        'lastMonth' => date('Y-m', strtotime('first day of last month')),
    ], $status);
}

function staff_post_accounts_assets(array $session): void
{
    $result = staff_acct_add_asset($session, $_POST);
    if (is_array($result)) {
        staff_page_accounts_assets($session, ['error' => $result['error'], 'input' => $_POST], 422);
        return;
    }
    staff_flash($session, 'Asset added.');
    staff_redirect('/accounts/assets');
}

function staff_post_accounts_depreciate(array $session): void
{
    $result = staff_acct_run_depreciation($session, (string) ($_POST['month'] ?? ''));
    staff_flash($session, is_array($result) ? $result['error'] : ($result === 0 ? 'Nothing to charge for that month (already done, or no assets).' : 'Depreciation posted as ' . staff_acct_entry($result)['number'] . '.'));
    staff_redirect('/accounts/assets');
}

function staff_post_accounts_asset_dispose(array $session, string $id): void
{
    $error = staff_acct_dispose_asset($session, $id, (string) ($_POST['date'] ?? ''));
    staff_flash($session, $error ?? 'Marked as sold or written off. Post the sale or write-off as a journal.');
    staff_redirect('/accounts/assets');
}

// ---- Months, opening balances, chart, settings ---------------------------------------------------------

function staff_page_accounts_months(array $session, array $vars = [], int $status = 200): void
{
    staff_acct_view($session, 'accounts-months', 'Closing months', 'months', $vars + ['months' => staff_acct_months()], $status);
}

function staff_post_accounts_month_close(array $session): void
{
    $error = staff_acct_close_month($session, (string) ($_POST['month'] ?? ''));
    if ($error) {
        staff_page_accounts_months($session, ['error' => $error], 422);
        return;
    }
    staff_flash($session, 'Closed. Nothing can be dated in that month now.');
    staff_redirect('/accounts/months');
}

function staff_post_accounts_month_reopen(array $session): void
{
    $error = staff_acct_reopen_month($session, (string) ($_POST['month'] ?? ''), (string) ($_POST['reason'] ?? ''));
    if ($error) {
        staff_page_accounts_months($session, ['error' => $error], 422);
        return;
    }
    staff_flash($session, 'Reopened. The reason has been logged.');
    staff_redirect('/accounts/months');
}

function staff_page_accounts_opening(array $session, array $vars = [], int $status = 200): void
{
    if ($status === 200 && !staff_require_recent($session, 15, '/accounts/opening')) {
        return; // changes here need the password again
    }
    $openingNow = [];
    if ($entry = staff_acct_opening_entry()) {
        foreach ($entry['lines'] as $l) {
            $openingNow[$l['account_id']] = ['debit' => (int) $l['debit_kobo'], 'credit' => (int) $l['credit_kobo']];
        }
    }
    staff_acct_view($session, 'accounts-opening', 'Opening balances', 'settings', $vars + [
        'accounts' => array_filter(staff_acct_accounts(true), fn ($a) => in_array($a['type'], ['asset', 'liability', 'equity'], true)),
        'openingNow' => $openingNow,
        'entry' => $entry,
        'locked' => staff_acct_month_closed(staff_acct_settings()['start_date']),
    ], $status);
}

function staff_post_accounts_opening(array $session): void
{
    if (!staff_require_recent($session, 15, '/accounts/opening')) {
        return;
    }
    $balances = [];
    foreach ((array) ($_POST['debit'] ?? []) as $id => $text) {
        $d = trim((string) $text) === '' ? 0 : staff_parse_naira((string) $text);
        $cText = trim((string) ($_POST['credit'][$id] ?? ''));
        $c = $cText === '' ? 0 : staff_parse_naira($cText);
        if ($d === null || $c === null) {
            staff_page_accounts_opening($session, ['error' => 'Amounts must be numbers like 15000 or 15,000.50.'], 422);
            return;
        }
        $balances[(string) $id] = ['debit' => $d, 'credit' => $c];
    }
    $result = staff_acct_save_opening($session, $balances);
    if (is_array($result)) {
        staff_page_accounts_opening($session, ['error' => $result['error']], 422);
        return;
    }
    staff_flash($session, 'Opening balances saved as ' . staff_acct_entry($result)['number'] . '.');
    staff_redirect('/accounts/opening');
}

function staff_page_accounts_chart(array $session): void
{
    $balances = [];
    $totals = staff_acct_totals(null, null);
    foreach (staff_acct_accounts() as $id => $a) {
        $balances[$id] = staff_acct_signed($a, $totals[$id] ?? [0, 0]);
    }
    staff_acct_view($session, 'accounts-chart', 'Chart of accounts', 'chart', ['accounts' => staff_acct_accounts(), 'balances' => $balances]);
}

function staff_page_accounts_account_form(array $session, string $id = '', array $vars = [], int $status = 200): void
{
    $account = $id !== '' ? staff_acct_account($id) : null;
    if ($id !== '' && !$account) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    staff_acct_view($session, 'accounts-account-form', $account ? 'Edit ' . $account['code'] : 'New account', 'chart', $vars + [
        'account' => $account,
        'input' => $vars['input'] ?? ($account ?? ['type' => 'expense', 'active' => 1]),
        'used' => $account ? (bool) staff_value('SELECT 1 FROM acct_lines WHERE account_id = ? LIMIT 1', [$account['id']]) : false,
    ], $status);
}

function staff_page_accounts_account_new(array $session): void
{
    staff_page_accounts_account_form($session);
}

function staff_page_accounts_account_edit(array $session, string $id): void
{
    staff_page_accounts_account_form($session, $id);
}

function staff_post_accounts_account(array $session, string $id = ''): void
{
    $account = $id !== '' ? staff_acct_account($id) : null;
    $error = staff_acct_save_account($session, $account, $_POST);
    if ($error) {
        staff_page_accounts_account_form($session, $id, ['error' => $error, 'input' => $_POST + ['active' => 0]], 422);
        return;
    }
    staff_flash($session, $account ? 'Account updated.' : 'Account added.');
    staff_redirect('/accounts/chart');
}

function staff_post_accounts_account_new(array $session): void
{
    staff_post_accounts_account($session);
}

function staff_page_accounts_settings(array $session, array $vars = [], int $status = 200): void
{
    if ($status === 200 && !staff_require_recent($session, 15, '/accounts/settings')) {
        return; // changes here need the password again
    }
    staff_acct_view($session, 'accounts-settings', 'Accounting settings', 'settings', $vars + [
        'locked' => (bool) staff_value("SELECT 1 FROM acct_entries WHERE source <> 'opening' LIMIT 1"),
    ], $status);
}

function staff_post_accounts_settings(array $session): void
{
    if (!staff_require_recent($session, 15, '/accounts/settings')) {
        return;
    }
    $error = staff_acct_save_settings($session, $_POST);
    if ($error) {
        staff_page_accounts_settings($session, ['error' => $error], 422);
        return;
    }
    staff_flash($session, 'Settings saved.');
    staff_redirect('/accounts/settings');
}
