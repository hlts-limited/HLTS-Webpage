<?php
/**
 * Checks for staff app Stage 3: accounting (ledger, approvals, reversals, closed months,
 * opening balances, reports, assets, bank reconciliation, spreadsheets).
 *
 *   php tests/staff-accounts.php
 *
 * Command line only. Uses a throwaway SQLite database and file folder (deleted afterwards).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$testDb = $root . '/storage/test-staffacct-' . bin2hex(random_bytes(4)) . '.sqlite';
foreach (glob($root . '/storage/test-staffacct-*.sqlite') ?: [] as $old) {
    @unlink($old);
}
putenv('HLTS_TEST_STAFF_SQLITE=' . $testDb);
$scratch = sys_get_temp_dir() . '/hlts-staffacct-' . bin2hex(random_bytes(4));
mkdir($scratch);
$filesBefore = glob($root . '/storage/staff-files/*.bin') ?: [];
register_shutdown_function(function () use ($testDb, $scratch, $root, $filesBefore) {
    @unlink($testDb);
    array_map('unlink', glob($scratch . '/*') ?: []);
    @rmdir($scratch);
    // Remove only files these tests stored.
    foreach (array_diff(glob($root . '/storage/staff-files/*.bin') ?: [], $filesBefore) as $f) {
        @unlink($f);
    }
});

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

/** A signed-in person as the code sees them (session-like array). */
function actor(string $userId): array
{
    $u = staff_find_user($userId);
    return ['user_id' => $userId, 'user' => $u, 'roles' => staff_user_roles($u), 'id' => 'sess-' . $userId, 'verified_at' => staff_now()];
}
function make_user(string $id, string $role, ?string $extra = null): void
{
    staff_insert('users', [
        'id' => $id, 'name' => ucfirst($id) . ' Okafor', 'email' => $id . '@example.test', 'username' => 'u-' . $id, 'display_username' => 'U-' . $id,
        'password_hash' => staff_hash_password('a long test password'), 'role' => $role, 'extra_roles' => $extra, 'active' => 1,
        'must_change_password' => 0, 'two_factor_enabled' => 0, 'school_id' => null, 'last_login_at' => null,
        'created_at' => staff_now(), 'updated_at' => staff_now(),
    ]);
}
function fake_upload(string $name, string $bytes): array
{
    global $scratch;
    $path = $scratch . '/' . bin2hex(random_bytes(6));
    file_put_contents($path, $bytes);
    return ['name' => $name, 'tmp_name' => $path, 'size' => strlen($bytes), 'error' => UPLOAD_ERR_OK, 'type' => 'application/octet-stream'];
}

foreach (['ceo' => 'ceo', 'fin' => 'finance_officer', 'hr' => 'welfare_hr', 'ops' => 'ops_manager', 'amaka' => 'staff', 'tunde' => 'staff', 'sup' => 'supervisor'] as $id => $role) {
    make_user($id, $role);
}
$ceo = actor('ceo');
$fin = actor('fin');
$hr = actor('hr');
$N = fn (int $naira) => $naira * 100; // kobo

// ---- Who can see accounts --------------------------------------------------------------------------
check('CEO and Finance can open Accounts', staff_can($ceo['roles'], 'accounts.read') && staff_can($fin['roles'], 'accounts.read'));
check('Welfare / HR can\'t', !staff_can($hr['roles'], 'accounts.read'));
check('only the CEO reopens a month', staff_can($ceo['roles'], 'accounts.reopen') && !staff_can($fin['roles'], 'accounts.reopen'));

// ---- Chart and settings ----------------------------------------------------------------------------
$accounts = staff_acct_accounts();
check('the starting chart is filled in', count($accounts) === count(STAFF_ACCT_DEFAULT_CHART));
check('modules can find accounts by key', staff_acct_account('paye')['code'] === '2110' && staff_acct_account('bank_main')['subtype'] === 'bank');
same('books start 1 Jan 2027 by default', staff_acct_settings()['start_date'], '2027-01-01');
same('start date must be the 1st', staff_acct_save_settings($fin, ['start_date' => '2026-01-15', 'year_start_month' => 1, 'vat_rate' => '7.5', 'wht_rate' => '5', 'approval' => '500000']), 'The start date must be the first day of a month.');
// The tests run in 2026, so start the books in January 2026 to be able to close months.
same('settings save', staff_acct_save_settings($fin, ['start_date' => '2026-01-01', 'year_start_month' => 1, 'vat_rate' => '7.5', 'wht_rate' => '5', 'approval' => '500,000']), null);
same('approval limit stored in kobo', staff_acct_settings()['approval_kobo'], 50000000);

$bank = staff_acct_account('bank_main')['id'];
$cash = staff_acct_account('cash')['id'];
$fees = staff_acct_account('income_schools')['id'];
$rent = staff_acct_account('5100')['id'];
$charges = staff_acct_account('bank_charges')['id'];
$capital = staff_acct_account('3010')['id'];
$equipment = staff_acct_account('equipment')['id'];
$payable = staff_acct_account('payable_suppliers')['id'];

same('codes are unique', staff_acct_save_account($fin, null, ['code' => '5100', 'name' => 'Dup', 'type' => 'expense', 'subtype' => 'operating']), 'Another account already uses code 5100.');
same('add an account', staff_acct_save_account($fin, null, ['code' => '5220', 'name' => 'Cleaning', 'type' => 'expense', 'subtype' => 'operating']), null);
same('app accounts can be renamed but not switched off', staff_acct_save_account($fin, staff_acct_account('paye'), ['code' => '2110', 'name' => 'PAYE payable', 'type' => 'liability', 'subtype' => 'tax', 'active' => '']), 'This account is used automatically by the app, so it can’t be switched off. You can rename it.');

// ---- Posting rules ---------------------------------------------------------------------------------
$line = fn ($acc, $d, $c) => ['account' => $acc, 'debit' => $d, 'credit' => $c];
same('must balance', staff_acct_post(['date' => '2026-02-03', 'memo' => 'x'], [$line($bank, $N(100), 0), $line($fees, 0, $N(90))], 'fin'), ['error' => 'Debits (₦100.00) and credits (₦90.00) must be equal.']);
same('one side per line', staff_acct_post(['date' => '2026-02-03', 'memo' => 'x'], [$line($bank, $N(100), $N(100)), $line($fees, 0, $N(0))], 'fin'), ['error' => 'Line 1: put an amount in either debit or credit, not both.']);
same('two lines at least', staff_acct_post(['date' => '2026-02-03', 'memo' => 'x'], [$line($bank, $N(100), 0)], 'fin'), ['error' => 'An entry needs at least two lines.']);
same('not before the books start', staff_acct_post(['date' => '2025-12-31', 'memo' => 'x'], [$line($bank, $N(1), 0), $line($fees, 0, $N(1))], 'fin')['error'] ?? null, 'The books start on 1 Jan 2026. Earlier amounts go in the opening balances.');
same('needs a memo', staff_acct_post(['date' => '2026-02-03', 'memo' => ' '], [$line($bank, $N(1), 0), $line($fees, 0, $N(1))], 'fin'), ['error' => 'Say what the entry is for (up to 300 characters).']);

// Opening balances: bank 1,000,000; cash 50,000; capital 800,000; rest to opening equity.
$open = staff_acct_save_opening($fin, [$bank => ['debit' => $N(1000000)], $cash => ['debit' => $N(50000)], $capital => ['credit' => $N(800000)]]);
check('opening balances saved', is_int($open), $open);
same('difference goes to opening equity', staff_acct_balance_of('opening_equity'), $N(250000));
same('bank opening balance', staff_acct_balance_of($bank), $N(1000000));
$open2 = staff_acct_save_opening($fin, [$bank => ['debit' => $N(1200000)], $cash => ['debit' => $N(50000)], $capital => ['credit' => $N(800000)]]);
check('opening balances can be replaced', is_int($open2) && $open2 !== $open);
same('replacing reverses the old ones', staff_acct_balance_of($bank), $N(1200000));
same('income can\'t have an opening balance', staff_acct_save_opening($fin, [$fees => ['credit' => 5]]), ['error' => 'Opening balances are for assets, liabilities and equity only.']);

// Fees in February and March, rent in February.
$feb = staff_acct_post(['date' => '2026-02-10', 'memo' => 'Term fees – Grace Schools', 'source' => 'invoice'], [$line($bank, $N(400000), 0), $line($fees, 0, $N(400000))], 'fin');
check('a balanced entry posts', is_int($feb));
same('entries are numbered', staff_acct_entry($feb)['number'], 'JE-' . str_pad((string) $feb, 6, '0', STR_PAD_LEFT));
staff_acct_post(['date' => '2026-02-20', 'memo' => 'Office rent'], [$line($rent, $N(150000), 0), $line($bank, 0, $N(150000))], 'fin');
staff_acct_post(['date' => '2026-03-05', 'memo' => 'Term fees – Bright Future', 'source' => 'invoice'], [$line($bank, $N(300000), 0), $line($fees, 0, $N(300000))], 'fin');

// ---- Manual journals and approval ------------------------------------------------------------------
$small = staff_acct_manual_journal($fin, ['date' => '2026-03-06', 'memo' => 'Cash float to office'], [$line($cash, $N(20000), 0), $line($bank, 0, $N(20000))]);
same('a small journal posts straight away', staff_acct_entry($small)['status'], 'posted');
$big = staff_acct_manual_journal($fin, ['date' => '2026-03-07', 'memo' => 'Laptops for the office'], [$line($equipment, $N(600000), 0), $line($payable, 0, $N(600000))]);
same('a big journal waits for a second person', staff_acct_entry($big)['status'], 'pending');
same('waiting journals don\'t count yet', staff_acct_balance_of($payable), 0);
check('the CEO is told', (bool) staff_value("SELECT 1 FROM notifications WHERE user_id = 'ceo' AND href = ?", ['/accounts/journals/' . $big]));
check('the writer isn\'t told about their own', !staff_value("SELECT 1 FROM notifications WHERE user_id = 'fin' AND href = ?", ['/accounts/journals/' . $big]));
same('the writer can\'t approve their own', staff_acct_decide($fin, $big, true), 'Someone else must approve a journal you wrote.');
same('rejecting needs a reason', staff_acct_decide($ceo, $big, false, ''), 'Say why it’s being rejected.');
same('the CEO approves', staff_acct_decide($ceo, $big, true), null);
same('now it counts', staff_acct_balance_of($payable), $N(600000));
same('can\'t approve twice', staff_acct_decide($ceo, $big, true), 'That entry isn’t waiting for approval.');
$lines = staff_acct_lines_from_form(['account' => [$bank, $fees, ''], 'debit' => ['1,500.50', '', ''], 'credit' => ['', '1500.50', ''], 'line_note' => ['', '', '']]);
same('form amounts are read as naira', [$lines[0]['debit'], $lines[1]['credit'], count($lines)], [150050, 150050, 2]);
same('bad amounts are caught', staff_acct_lines_from_form(['account' => [$bank], 'debit' => ['12abc'], 'credit' => ['']]), ['error' => 'Line 1: amounts must be numbers like 15000 or 15,000.50.']);

// ---- Reversal ---------------------------------------------------------------------------------------
$mistake = staff_acct_post(['date' => '2026-03-10', 'memo' => 'Rent posted twice by mistake'], [$line($rent, $N(150000), 0), $line($bank, 0, $N(150000))], 'fin');
$before = staff_acct_balance_of($bank);
$rev = staff_acct_reverse($fin, $mistake, '2026-03-11', 'posted twice');
check('a mistake is reversed', is_int($rev));
same('the reversal puts the money back', staff_acct_balance_of($bank), $before + $N(150000));
same('nothing is deleted', (int) staff_value('SELECT COUNT(*) FROM acct_entries WHERE id IN (?, ?)', [$mistake, $rev]), 2);
same('can\'t reverse twice', staff_acct_reverse($fin, $mistake, '2026-03-11', 'again')['error'] ?? null, 'This entry has already been reversed by ' . staff_acct_entry($rev)['number'] . '.');
same('can\'t reverse a reversal', staff_acct_reverse($fin, $rev, '2026-03-11', 'undo')['error'] ?? null, 'This is itself a reversal. To put the original back, post it again as a new entry.');

// ---- Reports ------------------------------------------------------------------------------------------
$tb = staff_acct_trial_balance('2026-03-31');
same('trial balance balances', $tb['debits'], $tb['credits']);
$pl = staff_acct_profit_and_loss('2026-01-01', '2026-03-31');
same('profit = fees − rent', $pl['profit'], $N(700000 - 150000));
same('income total', $pl['total_income'], $N(700000));
$bs = staff_acct_balance_sheet('2026-03-31');
same('balance sheet balances', $bs['difference'], 0);
check('this year\'s profit is shown in equity', ($bs['equity']['This year'][0]['amount'] ?? null) === $N(550000));
$cf = staff_acct_cash_flow('2026-02-01', '2026-03-31');
same('cash flow ties to the bank and cash balances', $cf['difference'], 0);
same('cash moved: +400k +300k −150k', $cf['net'], $N(550000));
check('moving cash between own accounts isn\'t a cash flow', !isset($cf['sections']['operating']['1010 Cash in hand']));
$gl = staff_acct_general_ledger($bank, '2026-03-01', '2026-03-31');
same('ledger brought forward = balance at end of February', $gl['opening'], $N(1200000 + 400000 - 150000));
same('ledger closing = balance', $gl['closing'], staff_acct_balance_of($bank, '2026-03-31'));

// Next year: earlier profit moves into retained earnings.
staff_acct_post(['date' => '2027-01-15', 'memo' => 'Fees January 2027'], [$line($bank, $N(100000), 0), $line($fees, 0, $N(100000))], 'fin');
$tb27 = staff_acct_trial_balance('2027-01-31');
same('next year\'s trial balance balances', $tb27['debits'], $tb27['credits']);
$re = array_values(array_filter($tb27['rows'], fn ($r) => $r['account']['system_key'] === 'retained_earnings'));
same('2026 profit is in retained earnings', $re[0]['credit'] ?? null, $N(550000));
same('2027 income starts again', array_values(array_filter($tb27['rows'], fn ($r) => $r['account']['id'] === $fees))[0]['credit'] ?? null, $N(100000));
same('next year\'s balance sheet balances', staff_acct_balance_sheet('2027-01-31')['difference'], 0);

// ---- Closing months -----------------------------------------------------------------------------------
same('months close in order', staff_acct_close_month($fin, '2026-02'), 'Close January 2026 first. Months close in order.');
same('close January', staff_acct_close_month($fin, '2026-01'), null);
same('close February', staff_acct_close_month($fin, '2026-02'), null);
same('nothing can be dated in a closed month', staff_acct_post(['date' => '2026-02-28', 'memo' => 'late'], [$line($bank, 1, 0), $line($fees, 0, 1)], 'fin')['error'] ?? null, 'February 2026 is closed, so nothing can be dated in it.');
same('reversals can\'t be dated in a closed month either', staff_acct_reverse($fin, $feb, '2026-02-28', 'wrong school')['error'] ?? null, 'February 2026 is closed, so nothing can be dated in it.');
$pend = staff_acct_manual_journal($fin, ['date' => '2026-03-20', 'memo' => 'Big accrual'], [$line($rent, $N(500000), 0), $line($payable, 0, $N(500000))]);
same('a month with waiting journals can\'t close', staff_acct_close_month($fin, '2026-03'), 'Some entries in this month are waiting for approval. Approve or reject them first.');
same('a waiting journal can\'t be approved into a closed month', (function () use ($ceo, $fin, $line, $N) {
    staff_run("INSERT INTO acct_periods (month, closed_at, closed_by) VALUES ('2026-03', ?, 'fin')", [staff_now()]);
    return staff_acct_decide($ceo, (int) staff_value("SELECT id FROM acct_entries WHERE status = 'pending'"), true);
})(), 'March 2026 is closed, so nothing can be dated in it.');
staff_run("DELETE FROM acct_periods WHERE month = '2026-03'");
same('reject it with a reason', staff_acct_decide($ceo, $pend, false, 'Wrong month'), null);
same('Finance can\'t reopen', staff_acct_reopen_month($fin, '2026-02', 'Need to fix rent'), 'Only the CEO can reopen a closed month.');
same('only the latest closed month reopens', staff_acct_reopen_month($ceo, '2026-01', 'Need to fix opening'), 'Only the most recently closed month can be reopened.');
same('the CEO reopens with a reason', staff_acct_reopen_month($ceo, '2026-02', 'Correcting the rent date'), null);
check('the reason is logged', (bool) staff_value("SELECT 1 FROM audit_log WHERE action = 'accounts.month_reopened' AND detail LIKE '%Correcting%'"));
same('first month closed: opening balances locked', staff_acct_save_opening($fin, [$bank => ['debit' => 1]]), ['error' => 'The first month is closed, so opening balances can’t change. Reopen it first.']);
same('start date locked once entries exist', staff_acct_save_settings($fin, ['start_date' => '2026-02-01', 'year_start_month' => 1, 'vat_rate' => '7.5', 'wht_rate' => '5', 'approval' => '500000']), 'The start date can’t change once entries have been posted.');

// ---- Fixed assets ----------------------------------------------------------------------------------------
$laptop = staff_acct_add_asset($fin, ['name' => 'Dell laptop', 'account' => $equipment, 'cost' => '360,000', 'bought_on' => '2026-03-15', 'life_months' => '36', 'paid_from' => $bank]);
check('an asset bought now posts its purchase', is_string($laptop) && (bool) staff_value("SELECT 1 FROM acct_entries WHERE source = 'asset'"));
$old = staff_acct_add_asset($fin, ['name' => 'Office generator', 'account' => $equipment, 'cost' => '1,200,000', 'bought_on' => '2024-01-10', 'life_months' => '60', 'opening_depreciation' => '480,000']);
check('an older asset needs no entry (it\'s in the opening balances)', is_string($old) && !staff_one('SELECT purchase_entry_id FROM acct_assets WHERE id = ?', [$old])['purchase_entry_id']);
$dep = staff_acct_run_depreciation($fin, '2026-03');
check('depreciation posts', is_int($dep) && $dep > 0, $dep);
same('straight line: 10,000 + 20,000', staff_acct_entry($dep)['total_kobo'], $N(10000 + 20000));
same('running it again does nothing', staff_acct_run_depreciation($fin, '2026-03'), 0);
staff_acct_reverse($fin, $dep, '2026-03-31', 'wrong month');
check('after reversing, it can run again', is_int(staff_acct_run_depreciation($fin, '2026-03')));
$assets = staff_acct_assets();
$gen = array_values(array_filter($assets, fn ($a) => $a['id'] === $old))[0];
same('book value counts earlier depreciation', $gen['book_value'], $N(1200000 - 480000 - 20000));
same('depreciation not into a closed month', staff_acct_run_depreciation($fin, '2026-01')['error'] ?? null, 'January 2026 is closed, so nothing can be dated in it.');

// ---- Spreadsheets ------------------------------------------------------------------------------------------
$csv = staff_csv([['Code', 'Account'], ['1020', '=HYPERLINK("http://x")'], ['', 1234.5]]);
check('CSV starts with a BOM for Excel', str_starts_with($csv, "\xEF\xBB\xBF"));
check('formula-looking text is made safe', str_contains($csv, "'=HYPERLINK"));
$xlsx = staff_xlsx(staff_acct_export_rows('trial-balance', $tb), 'Trial balance');
$back = staff_read_xlsx($xlsx);
same('an exported xlsx reads back', $back[2] ?? null, ['Code', 'Account', 'Debit', 'Credit']);
check('numbers stay numbers', (string) ($back[3][2] ?? $back[3][3] ?? '') !== '' && is_numeric($back[3][2] !== '' ? $back[3][2] : $back[3][3]));
$files = staff_unzip($xlsx);
check('xlsx has the parts Excel needs', isset($files['[Content_Types].xml'], $files['xl/workbook.xml'], $files['xl/styles.xml'], $files['xl/worksheets/sheet1.xml']));
check('xml parts are well formed', (bool) staff_xml($files['xl/worksheets/sheet1.xml']) && (bool) staff_xml($files['xl/styles.xml']));
same('no external entities in xml', staff_xml('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>'), null);

// ---- Bank reconciliation -------------------------------------------------------------------------------------
same('amounts: commas', staff_bank_amount('1,250.00'), 125000);
same('amounts: brackets are negative', staff_bank_amount('(1,250.00)'), -125000);
same('amounts: DR suffix', staff_bank_amount('50.00 DR'), -5000);
same('amounts: blank', staff_bank_amount(''), null);
same('dates: 05/03/2026 is 5 March', staff_bank_date('05/03/2026'), '2026-03-05');
same('dates: 05-Mar-2026', staff_bank_date('05-Mar-2026'), '2026-03-05');
same('dates: with a time', staff_bank_date('2026-03-05 14:22:10'), '2026-03-05');
same('dates: Excel serial', staff_bank_date('46086'), '2026-03-05');
same('dates: junk', staff_bank_date('Opening Balance'), null);

$statement = "Account statement,,,,,\nAccount,0123456789,,,,\n\nTrans Date,Value Date,Narration,Reference,Debit,Credit,Balance\n"
    . "05/03/2026,06/03/2026,TRF FROM BRIGHT FUTURE SCH,FT123,,\"300,000.00\",\"1,750,000.00\"\n"
    . "06/03/2026,06/03/2026,CASH WDL OFFICE FLOAT,CHQ9,\"20,000.00\",,\"1,730,000.00\"\n"
    . "07/03/2026,07/03/2026,SMS ALERT CHARGES,,50.00,,\"1,729,950.00\"\n"
    . "07/03/2026,07/03/2026,SMS ALERT CHARGES,,50.00,,\"1,729,900.00\"\n"
    . ",,Closing balance,,,,\"1,729,900.00\"\n";
$parsed = staff_bank_parse($statement);
same('statement rows found under the header', count($parsed['rows'] ?? []), 4);
same('money in is positive', $parsed['rows'][0]['amount'] ?? null, $N(300000));
same('money out is negative', $parsed['rows'][1]['amount'] ?? null, -$N(20000));
same('the transaction date is used, not the value date', $parsed['rows'][0]['date'] ?? null, '2026-03-05');
$imp = staff_bank_import($fin, $bank, fake_upload('march.csv', $statement));
same('import adds the lines', $imp['added'] ?? null, 4);
same('importing the same statement again adds nothing', staff_bank_import($fin, $bank, fake_upload('march.csv', $statement))['added'] ?? null, 0);
same('a statement for a non-bank account is refused', staff_bank_import($fin, $rent, fake_upload('x.csv', $statement)), ['error' => 'Choose the bank account this statement is for.']);
same('a file without the right columns is explained', staff_bank_parse("a,b\n1,2\n"), ['error' => 'The statement needs a header row with a date column and either an amount column or debit and credit columns.']);
$sheet = staff_xlsx([['Date', 'Description', 'Amount'], ['2026-03-05', 'TRF FROM BRIGHT FUTURE SCH', 300000.0]]);
same('Excel statements are read too', staff_bank_parse($sheet)['rows'][0]['amount'] ?? null, $N(300000));

$lines = staff_bank_lines($bank);
$feeLine = array_values(array_filter($lines, fn ($b) => (int) $b['amount_kobo'] === $N(300000)))[0];
$sug = staff_bank_suggestions($feeLine);
same('the fee payment is suggested', $sug[0]['memo'] ?? null, 'Term fees – Bright Future');
same('auto-match takes the sure ones', staff_bank_auto_match($fin, $bank), 2);
same('two identical charges stay two lines', count(array_filter(staff_bank_lines($bank), fn ($b) => (int) $b['amount_kobo'] === -5000)), 2);
$charge = array_values(array_filter(staff_bank_lines($bank), fn ($b) => (int) $b['amount_kobo'] === -5000))[0];
same('amounts must agree to match', staff_bank_match($fin, (int) $charge['id'], (int) $sug[0]['id']), 'That entry is already matched to another statement line.');
$posted = staff_bank_post_line($fin, (int) $charge['id'], $charges, 'SMS alert charges');
check('a bank charge is posted from the statement and matched', is_int($posted) && staff_one('SELECT matched_line_id FROM acct_bank_lines WHERE id = ?', [$charge['id']])['matched_line_id']);
same('the charge is an expense', staff_acct_balance_of($charges), 5000);
same('one statement line left', staff_bank_summary($bank)['statement_unmatched'], 1);
$matchedLine = staff_one('SELECT * FROM acct_bank_lines WHERE matched_line_id IS NOT NULL ORDER BY id LIMIT 1');
staff_bank_unmatch($fin, (int) $matchedLine['id']);
same('unmatching puts it back', staff_bank_summary($bank)['statement_unmatched'], 2);

// ---- Pages are wired with the right permissions --------------------------------------------------------------
$routes = staff_app_routes();
foreach ($routes as $r) {
    if (str_contains($r[1], 'accounts')) {
        check('accounts route needs an accounts permission: ' . $r[1], is_string($r[3]) && str_starts_with($r[3], 'accounts.'), $r);
    }
}
check('the menu shows Accounts to Finance', in_array('/accounts', array_column(staff_nav_for($fin['roles']), 'path'), true));

// ---- Every page renders (no PHP warnings) ------------------------------------------------------------
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    if (str_contains($msg, 'headers already sent')) {
        return true; // only because this script has printed results already
    }
    throw new ErrorException($msg . ' in ' . basename($file) . ':' . $line, 0, $no); });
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
$entryId = (string) $big;
$pages = [
    'overview' => ['staff_page_accounts', []],
    'journals' => ['staff_page_accounts_journals', []],
    'new journal' => ['staff_page_accounts_journal_new', []],
    'journal' => ['staff_page_accounts_journal', [$entryId]],
    'reversed journal' => ['staff_page_accounts_journal', [(string) $mistake]],
    'ledger (none chosen)' => ['staff_page_accounts_ledger', []],
    'bank' => ['staff_page_accounts_bank', []],
    'assets' => ['staff_page_accounts_assets', []],
    'months' => ['staff_page_accounts_months', []],
    'opening' => ['staff_page_accounts_opening', []],
    'chart' => ['staff_page_accounts_chart', []],
    'new account' => ['staff_page_accounts_account_new', []],
    'edit account' => ['staff_page_accounts_account_edit', [$bank]],
    'settings' => ['staff_page_accounts_settings', []],
];
foreach ($pages as $name => [$fn, $args]) {
    $_GET = [];
    $html = $render($fn, array_merge([$fin], $args));
    check("page renders: $name", str_contains($html, '</html>') && !str_starts_with($html, 'ERROR'), mb_substr($html, 0, 300));
}
$_GET = ['account' => $bank, 'from' => '2026-03-01', 'to' => '2026-03-31'];
$html = $render('staff_page_accounts_ledger', [$fin]);
check('page renders: ledger', str_contains($html, 'Brought forward') && str_contains($html, 'Term fees – Bright Future'), mb_substr($html, 0, 300));
foreach (array_keys(STAFF_ACCT_REPORTS) as $report) {
    $_GET = ['from' => '2026-01-01', 'to' => '2026-03-31'];
    $html = $render('staff_page_accounts_report', [$fin, $report]);
    check("page renders: $report", str_contains($html, '</html>') && !str_starts_with($html, 'ERROR'), mb_substr($html, 0, 300));
}
check('balance sheet page says it balances', str_contains($render('staff_page_accounts_report', [$fin, 'balance-sheet']), 'Assets equal liabilities plus equity.'));
$_GET = ['to' => '2026-03-31', 'export' => 'csv'];
$csvOut = $render('staff_page_accounts_report', [$fin, 'trial-balance']);
check('report downloads as CSV', str_starts_with($csvOut, "\xEF\xBB\xBF") && str_contains($csvOut, 'Bank'), mb_substr($csvOut, 0, 200));
$_GET = ['to' => '2026-03-31', 'export' => 'xlsx'];
$xOut = $render('staff_page_accounts_report', [$fin, 'balance-sheet']);
check('report downloads as Excel', str_starts_with($xOut, "PK\x03\x04") && staff_read_xlsx($xOut) !== null);
$_GET = [];
$xOut = $render('staff_page_accounts_journals', [$fin]);
$_GET = ['export' => 'xlsx'];
$xOut = $render('staff_page_accounts_journals', [$fin]);
check('journals download as Excel', str_starts_with($xOut, "PK\x03\x04"));
restore_error_handler();
$_GET = [];

echo PHP_EOL . ($failures ? "$failures failed, $passes passed" : "All $passes checks passed") . PHP_EOL;
exit($failures ? 1 : 0);
