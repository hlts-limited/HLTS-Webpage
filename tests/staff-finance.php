<?php
/**
 * Checks for staff app Stage 5: finance (clients, invoices and their journals, payments with tax
 * withheld, voids, pay links and Paystack in practice mode, money owed, daily reminders, expense
 * claims with approval, monthly budgets with alerts and top-ups, PDFs, settings).
 *
 *   php tests/staff-finance.php
 *
 * Command line only. Uses a throwaway SQLite database (deleted afterwards).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
foreach (glob($root . '/storage/test-stafffin-*.sqlite') ?: [] as $old) {
    @unlink($old);
}
$testDb = $root . '/storage/test-stafffin-' . bin2hex(random_bytes(4)) . '.sqlite';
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
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
set_error_handler(function ($no, $str) {
    return str_contains($str, 'headers already sent') || str_contains($str, 'Cannot modify header');
});

function make_user(string $id, string $role): void
{
    staff_insert('users', [
        'id' => $id, 'name' => ucfirst($id) . ' Adeyemi', 'email' => $id . '@example.test', 'username' => 'u-' . $id, 'display_username' => 'U-' . $id,
        'password_hash' => staff_hash_password('a long test password'), 'role' => $role, 'extra_roles' => null, 'active' => 1,
        'must_change_password' => 0, 'two_factor_enabled' => 0, 'school_id' => null, 'last_login_at' => null,
        'created_at' => staff_now(), 'updated_at' => staff_now(),
    ]);
}
function actor(string $userId): array
{
    $u = staff_find_user($userId);
    return ['user_id' => $userId, 'user' => $u, 'roles' => staff_user_roles($u), 'id' => 'sess-' . $userId, 'verified_at' => staff_now()];
}
function fake_upload(string $name, string $bytes): array
{
    $path = tempnam(sys_get_temp_dir(), 'fin');
    file_put_contents($path, $bytes);
    return ['name' => $name, 'tmp_name' => $path, 'size' => strlen($bytes), 'error' => UPLOAD_ERR_OK, 'type' => 'application/octet-stream'];
}
function notes_for(string $userId): array
{
    return array_column(staff_all('SELECT title FROM notifications WHERE user_id = ? ORDER BY id', [$userId]), 'title');
}
function bal(string $key): int
{
    return staff_acct_balance_of($key);
}
$N = fn (int $naira) => $naira * 100;

make_user('ceo', 'ceo');
make_user('fin', 'finance_officer');
make_user('amaka', 'staff');
make_user('ops', 'ops_manager');
$ceo = actor('ceo');
$fin = actor('fin');
$amaka = actor('amaka');
$ops = actor('ops');
staff_acct_ensure_chart();
staff_acct_write_setting('accounting', ['start_date' => '2026-01-01'] + staff_acct_settings());
$today = date('Y-m-d');

// ---- Permissions ----------------------------------------------------------------------------------------
check('staff can claim expenses', staff_can($amaka['roles'], 'expenses.request'));
check('staff can’t see Finance', !staff_can($amaka['roles'], 'finance.read'));
check('ops can’t see Finance', !staff_can($ops['roles'], 'finance.read'));
check('Finance can raise invoices', staff_can($fin['roles'], 'invoices.write'));
check('only the CEO approves budgets', staff_can($ceo['roles'], 'budget.approve') && !staff_can($fin['roles'], 'budget.approve'));
check('Finance is on the menu now', in_array('/finance', array_column(staff_nav_for($fin['roles']), 'path'), true) && STAFF_BUILT_STAGE >= 5);

// ---- Clients --------------------------------------------------------------------------------------------
same('client needs a name', staff_fin_save_client($fin, null, ['name' => 'x'])['error'] ?? null, 'Give the client’s name.');
same('bad email refused', staff_fin_save_client($fin, null, ['name' => 'Nazareth School', 'email' => 'nope'])['error'] ?? null, 'That email address doesn’t look right.');
$naz = staff_fin_save_client($fin, null, ['name' => 'Nazareth School', 'kind' => 'school', 'contact_person' => 'Mrs Obi', 'email' => 'bursar@nazareth.test']);
check('school added', is_string($naz));
same('duplicate name refused', staff_fin_save_client($fin, null, ['name' => 'nazareth school'])['error'] ?? null, 'There is already a client called nazareth school.');
$tolu = staff_fin_save_client($fin, null, ['name' => 'Tolu Bello', 'kind' => 'individual', 'email' => 'tolu@example.test']);
$kings = staff_fin_save_client($fin, null, ['name' => 'Kings College', 'kind' => 'school']);

// ---- Invoices: drafts -----------------------------------------------------------------------------------
$income = staff_acct_account('income_schools');
$tutoring = staff_acct_account('income_individuals');
$form = fn (string $client, array $lines, array $extra = []) => $extra + [
    'client_id' => $client, 'issue_date' => $today, 'due_date' => date('Y-m-d', strtotime($today . ' +14 days')),
    'description' => array_column($lines, 0), 'quantity' => array_column($lines, 1), 'unit' => array_column($lines, 2), 'account' => array_column($lines, 3),
];
same('needs a line', staff_fin_save_invoice($fin, null, $form($naz, []))['error'] ?? null, 'Add at least one line.');
same('line needs a price', staff_fin_save_invoice($fin, null, $form($naz, [['Coding club', '1', '', $income['id']]]))['error'] ?? null, 'Line 1: enter the price.');
same('due date before invoice date refused', staff_fin_save_invoice($fin, null, $form($naz, [['Coding club', '1', '100', $income['id']]], ['due_date' => date('Y-m-d', strtotime($today . ' -1 day'))]))['error'] ?? null, 'The due date can’t be before the invoice date.');
same('unknown client refused', staff_fin_save_invoice($fin, null, $form('nobody', [['Coding club', '1', '100', $income['id']]]))['error'] ?? null, 'Choose the client.');
$inv1 = staff_fin_save_invoice($fin, null, $form($naz, [['Coding club, 2nd term', '3', '150,000', $income['id']], ['Robotics kits', '2', '25000.50', 'not-an-account']], ['vat' => '1']));
check('draft saved', is_string($inv1), $inv1);
$i1 = staff_fin_invoice($inv1);
same('draft has no number', $i1['number'], null);
same('subtotal adds the lines', (int) $i1['subtotal_kobo'], $N(450000) + 5000100);
same('unknown income account falls back to school fees', $i1['lines'][1]['account_id'], $income['id']);
same('VAT at 7.5%', (int) $i1['vat_kobo'], (int) round(($N(450000) + 5000100) * 0.075));
same('total = subtotal + VAT', (int) $i1['total_kobo'], (int) $i1['subtotal_kobo'] + (int) $i1['vat_kobo']);
same('draft state', $i1['state'], 'draft');
check('nothing in the books yet', bal('receivable_schools') === 0);
same('a draft can be edited', staff_fin_save_invoice($fin, $i1, $form($naz, [['Coding club, 2nd term', '3', '150000', $income['id']]])), $inv1);
$i1 = staff_fin_invoice($inv1);
same('edit replaced the lines and VAT', [(int) $i1['total_kobo'], count($i1['lines']), (int) $i1['vat_kobo']], [$N(450000), 1, 0]);

// ---- Issuing --------------------------------------------------------------------------------------------
same('issue', staff_fin_issue_invoice($fin, $inv1), null);
$i1 = staff_fin_invoice($inv1);
same('numbered by year', $i1['number'], 'INV-' . substr($today, 0, 4) . '-0001');
same('issued state', $i1['state'], 'open');
same('money owed by schools went up', bal('receivable_schools'), $N(450000));
same('school fees earned', bal('income_schools'), $N(450000));
same('entry source', staff_value('SELECT source FROM acct_entries WHERE id = ?', [$i1['entry_id']]), 'invoice');
same('can’t issue twice', staff_fin_issue_invoice($fin, $inv1), 'Only a draft can be issued.');
same('an issued invoice can’t be edited', staff_fin_save_invoice($fin, $i1, $form($naz, [['x', '1', '1', $income['id']]]))['error'] ?? null, 'Only a draft can be changed. Void the invoice and raise a new one instead.');
same('an issued invoice can’t be deleted', staff_fin_delete_draft($fin, $inv1), 'Only a draft can be deleted. An issued invoice is voided instead.');
$inv2 = staff_fin_save_invoice($fin, null, $form($tolu, [['Home tutoring, December', '8', '7500', $tutoring['id']]], ['vat' => '1']));
same('second issue', staff_fin_issue_invoice($fin, $inv2), null);
$i2 = staff_fin_invoice($inv2);
same('next number', $i2['number'], 'INV-' . substr($today, 0, 4) . '-0002');
same('individuals go to their own receivable', bal('receivable_individuals'), (int) $i2['total_kobo']);
same('VAT to remit', bal('vat_output'), (int) $i2['vat_kobo']);
$draft = staff_fin_save_invoice($fin, null, $form($kings, [['Trial lesson', '1', '10000', $income['id']]]));
same('draft deleted', staff_fin_delete_draft($fin, $draft), null);
same('deleted draft is gone', staff_fin_invoice($draft), null);
$old = staff_fin_save_invoice($fin, null, $form($kings, [['Old work', '1', '10000', $income['id']]], ['issue_date' => '2025-12-01', 'due_date' => '2025-12-15']));
check('dated before the books start can’t be issued', str_contains((string) staff_fin_issue_invoice($fin, $old), 'The books start'));

// ---- Payments -------------------------------------------------------------------------------------------
$bank = staff_acct_account('bank_main');
$pay = fn (array $over = []) => $over + ['amount' => '200,000', 'wht' => '', 'date' => $today, 'method' => 'transfer', 'account' => $bank['id'], 'reference' => 'GTB-123'];
same('more than owed refused', staff_fin_record_payment($fin, $inv1, $pay(['amount' => '450000.01']))['error'] ?? null, 'That’s more than the ₦450,000.00 still owed.');
same('future date refused', staff_fin_record_payment($fin, $inv1, $pay(['date' => date('Y-m-d', strtotime('+2 days'))]))['error'] ?? null, 'The date can’t be in the future.');
same('Paystack can’t be typed in', staff_fin_record_payment($fin, $inv1, $pay(['method' => 'paystack']))['error'] ?? null, 'Choose how it was paid. Online payments record themselves.');
same('must go into a bank or cash account', staff_fin_record_payment($fin, $inv1, $pay(['account' => staff_acct_account('salaries')['id']]))['error'] ?? null, 'Choose the account the money went into.');
same('draft takes no payments', staff_fin_record_payment($fin, $old, $pay())['error'] ?? null, 'Only an issued invoice can take payments.');
$p1 = staff_fin_record_payment($fin, $inv1, $pay(['amount' => '190000', 'wht' => '10,000']));
check('payment recorded', is_string($p1), $p1);
$i1 = staff_fin_invoice($inv1);
same('paid counts money and tax withheld', (int) $i1['paid_kobo'], $N(200000));
same('part paid', $i1['state'], 'part_paid');
same('bank up by the money', bal('bank_main'), $N(190000));
same('tax credit recorded', bal('wht_receivable'), $N(10000));
same('owed by schools down', bal('receivable_schools'), $N(250000));
$rc = staff_fin_payment($p1);
check('receipt number', (bool) preg_match('/^RCPT-\d{4}-0001$/', $rc['number']), $rc['number']);
same('void invoice with payments refused', substr((string) staff_fin_void_invoice($fin, $inv1, 'Raised in error'), 0, 33), 'This invoice has payments on it. ');
same('void payment needs a reason', staff_fin_void_payment($fin, $p1, 'x'), 'Say why it’s being voided.');
same('payment voided', staff_fin_void_payment($fin, $p1, 'Wrong invoice'), null);
$i1 = staff_fin_invoice($inv1);
same('invoice owes it again', [(int) $i1['paid_kobo'], $i1['state']], [0, 'open']);
same('bank back to nothing', bal('bank_main'), 0);
same('tax credit back to nothing', bal('wht_receivable'), 0);
same('owed back in full', bal('receivable_schools'), $N(450000));
same('a voided payment can’t be voided again', staff_fin_void_payment($fin, $p1, 'Again please'), 'Only a recorded payment can be voided.');
check('reversal entry linked', (bool) staff_value('SELECT 1 FROM acct_entries WHERE reverses_id = ?', [$rc['entry_id']]));
$p2 = staff_fin_record_payment($fin, $inv1, $pay(['amount' => '450000']));
$i1 = staff_fin_invoice($inv1);
same('paid in full', [$i1['state'], $i1['balance_kobo']], ['paid', 0]);
check('settled time set', $i1['settled_at'] !== null);
check('second receipt number', str_ends_with(staff_fin_payment($p2)['number'], '-0002'));

// ---- Voiding an invoice -------------------------------------------------------------------------------
$inv3 = staff_fin_save_invoice($fin, null, $form($kings, [['STEM day', '1', '80000', $income['id']]]));
staff_fin_issue_invoice($fin, $inv3);
same('void needs a reason', staff_fin_void_invoice($fin, $inv3, 'no'), 'Say why it’s being voided.');
same('voided', staff_fin_void_invoice($fin, $inv3, 'School cancelled the event'), null);
$i3 = staff_fin_invoice($inv3);
same('void state', $i3['state'], 'void');
same('owed by schools excludes it', bal('receivable_schools'), 0);
same('can’t void twice', staff_fin_void_invoice($fin, $inv3, 'Again please'), 'Only an issued invoice can be voided.');

// ---- Overdue and money owed ---------------------------------------------------------------------------
$late = staff_fin_save_invoice($fin, null, $form($kings, [['Coding club, 1st term', '1', '300000', $income['id']]], ['issue_date' => '2026-06-01', 'due_date' => '2026-06-30']));
staff_fin_issue_invoice($fin, $late);
$lateInv = staff_fin_invoice($late);
same('overdue state', $lateInv['state'], 'overdue');
same('overdue filter', array_column(staff_fin_invoices(['state' => 'overdue']), 'id'), [$late]);
same('unpaid filter', count(staff_fin_invoices(['state' => 'unpaid'])), 2);
$aged = staff_fin_aged();
same('owed in total', $aged['totals']['total'], $N(300000) + (int) $i2['total_kobo']);
same('over 90 days bucket', $aged['totals']['older'], $N(300000));
same('not yet due bucket', $aged['totals']['current'], (int) $i2['total_kobo']);
same('biggest debtor first', $aged['clients'][0]['name'], 'Kings College');
same('filter by individuals', staff_fin_aged('individual')['totals']['total'], (int) $i2['total_kobo']);
$o = staff_fin_overview();
same('overview owed', $o['owed'], $aged['totals']['total']);
same('overview overdue', [$o['overdue_count'], $o['overdue']], [1, $N(300000)]);
same('overview cash', $o['cash'], $N(450000));
$c = array_values(array_filter(staff_fin_clients(), fn ($x) => $x['id'] === $kings))[0];
same('client list shows what they owe', [(int) $c['owed_kobo'], (int) $c['overdue_kobo']], [$N(300000), $N(300000)]);
same('a school with invoices can’t become an individual', staff_fin_save_client($fin, staff_fin_client($kings), ['name' => 'Kings College', 'kind' => 'individual'])['error'] ?? null,
    'A client with invoices can’t change between school and individual (their invoices are in that part of the books).');

// ---- Daily jobs: overdue alerts and reminders ---------------------------------------------------------
$r = staff_fin_daily($today);
same('one overdue alert', $r['overdue'], 1);
check('CEO and Finance told', in_array('Kings College: invoice ' . $lateInv['number'] . ' is overdue', notes_for('ceo'), true) && in_array('Kings College: invoice ' . $lateInv['number'] . ' is overdue', notes_for('fin'), true));
same('no reminders for an invoice never sent', $r['reminders'], 0);
staff_run('UPDATE clients SET email = ? WHERE id = ?', ['accounts@kings.test', $kings]);
check('pay link made', str_starts_with((string) staff_fin_share_link($fin, $late), staff_fin_base_url() . '/pay/'));
$r = staff_fin_daily($today);
same('alert not repeated', $r['overdue'], 0);
same('overdue reminder emailed once', $r['reminders'], 1);
same('…and not again', staff_fin_daily($today)['reminders'], 0);
$soon = staff_fin_invoice($inv2);
staff_fin_share_link($fin, $inv2);
same('due-soon reminder within a week', staff_fin_daily(date('Y-m-d', strtotime($soon['due_date'] . ' -5 days')))['reminders'], 1);
check('daily jobs run once a day', staff_daily_jobs() !== null && staff_daily_jobs() === null);

// ---- Pay link and Paystack (practice mode) ------------------------------------------------------------
same('practice mode on the command line', staff_paystack_mode(), 'mock');
$token = staff_fin_pay_token($late);
same('same token every time', staff_fin_pay_token($late), $token);
same('found by token', staff_fin_invoice_by_token($token)['id'] ?? null, $late);
same('nonsense token', staff_fin_invoice_by_token('../../etc'), null);
check('open invoice link works', staff_fin_link_active(staff_fin_invoice($late)));
same('checkout needs an email', staff_fin_checkout(staff_fin_invoice($late), 'nope')['error'] ?? null, 'Enter an email address for your Paystack receipt.');
$co = staff_fin_checkout(staff_fin_invoice($late), 'bursar@kings.test');
check('practice checkout returns to the done page', str_starts_with($co['url'] ?? '', '/pay/' . $token . '/done?reference=hlts_inv_'), $co);
parse_str((string) parse_url($co['url'], PHP_URL_QUERY), $q);
$ref = $q['reference'];
same('checkout remembers the balance', (int) staff_value('SELECT amount_kobo FROM invoice_checkouts WHERE reference = ?', [$ref]), $N(300000));
$before = bal('paystack');
$a = staff_fin_apply_charge($ref);
same('charge applied', [$a['ok'], $a['amount'], $a['already']], [true, $N(300000), false]);
$lateInv = staff_fin_invoice($late);
same('online payment settles the invoice', $lateInv['state'], 'paid');
$op = $lateInv['payments'][0];
check('Paystack fee taken', (int) $op['fee_kobo'] > 0);
same('Paystack balance gets the money less the fee', bal('paystack') - $before, $N(300000) - (int) $op['fee_kobo']);
same('fee is an expense', bal('paystack_fees'), (int) $op['fee_kobo']);
same('second confirmation does nothing', staff_fin_apply_charge($ref)['already'] ?? null, true);
same('only one payment recorded', count(staff_fin_invoice($late)['payments']), 1);
check('Finance told about the online payment', in_array('Kings College paid ₦300,000 online', notes_for('fin'), true), notes_for('fin'));
same('unknown reference refused', staff_fin_apply_charge('hlts_inv_00000000000000000000')['ok'], false);
same('nothing to pay on a paid invoice', staff_fin_checkout(staff_fin_invoice($late), 'a@b.test')['error'] ?? null, 'There is nothing left to pay on this invoice.');
staff_run('UPDATE invoices SET settled_at = ? WHERE id = ?', [staff_now(-91 * 86400), $late]);
check('link stops 90 days after it’s paid', !staff_fin_link_active(staff_fin_invoice($late)));
// Paid more than the balance: someone recorded a transfer after the client opened Paystack.
$t2 = staff_fin_pay_token($inv2);
$co2 = staff_fin_checkout(staff_fin_invoice($inv2), 'tolu@example.test');
parse_str((string) parse_url($co2['url'], PHP_URL_QUERY), $q2);
staff_fin_record_payment($fin, $inv2, $pay(['amount' => '10000']));
$a2 = staff_fin_apply_charge($q2['reference']);
check('overpayment still recorded', $a2['ok'] === true);
$p = staff_one('SELECT * FROM invoice_payments WHERE paystack_reference = ?', [$q2['reference']]);
same('excess kept as fees paid in advance', [(int) $p['excess_kobo'], bal('deferred_income')], [$N(10000), $N(10000)]);
same('invoice not taken past its total', staff_fin_invoice($inv2)['state'], 'paid');
// Paid on an invoice voided meanwhile.
$inv4 = staff_fin_save_invoice($fin, null, $form($naz, [['Holiday camp', '1', '50000', $income['id']]]));
staff_fin_issue_invoice($fin, $inv4);
staff_fin_pay_token($inv4);
$co4 = staff_fin_checkout(staff_fin_invoice($inv4), 'bursar@nazareth.test');
parse_str((string) parse_url($co4['url'], PHP_URL_QUERY), $q4);
staff_fin_void_invoice($fin, $inv4, 'Camp cancelled');
check('money on a voided invoice is still recorded', staff_fin_apply_charge($q4['reference'])['ok'] === true);
same('…all of it held as paid in advance', bal('deferred_income'), $N(60000));
same('webhook without a valid signature refused', staff_fin_webhook('{"event":"charge.success"}', 'abc'), 401);

// ---- PDFs ---------------------------------------------------------------------------------------------
$pdf = staff_invoice_pdf(staff_fin_invoice($inv1), staff_fin_settings(), staff_fin_pay_url(staff_fin_pay_token($inv1)));
check('invoice PDF', str_starts_with($pdf, '%PDF-1.4') && str_contains($pdf, staff_fin_invoice($inv1)['number']) && str_contains($pdf, '%%EOF'));
$long = staff_fin_save_invoice($fin, null, $form($naz, array_fill(0, 30, [str_repeat('Very long description of the service ', 5), '1', '1000', $income['id']])));
check('long invoice runs onto more pages', substr_count(staff_invoice_pdf(staff_fin_invoice($long), staff_fin_settings(), null), '/Type /Page ') >= 2);
$rpdf = staff_receipt_pdf(staff_fin_payment($p2));
check('receipt PDF', str_starts_with($rpdf, '%PDF-1.4') && str_contains($rpdf, 'RECEIPT'));

// ---- Settings -----------------------------------------------------------------------------------------
$set = fn (array $over = []) => $over + ['bank_name' => 'GTBank', 'account_name' => 'HLTS LTD', 'account_number' => '0123456789', 'due_days' => '14', 'invoice_note' => 'RC 123', 'expense_ceo' => '100,000', 'budget_buffer' => '10'];
same('bank details must be whole', staff_fin_save_settings($ceo, $set(['account_number' => '123'])), 'Give the bank, the account name and the 10-digit account number (or leave all three blank).');
same('settings saved', staff_fin_save_settings($ceo, $set()), null);
same('bank kept', staff_fin_settings()['account_number'], '0123456789');
check('bank change told to CEO and Finance', in_array('The bank account on invoices was changed', notes_for('fin'), true) && in_array('The bank account on invoices was changed', notes_for('ceo'), true));
staff_run('DELETE FROM notifications');
staff_fin_save_settings($ceo, $set(['due_days' => '21']));
same('no bank alert when the bank didn’t change', notes_for('fin'), []);

// ---- Expense claims -----------------------------------------------------------------------------------
$fuel = staff_acct_account('5130');
check('payroll costs can’t be claimed', !in_array('salaries', array_column(staff_exp_accounts(), 'system_key'), true));
same('claim needs a kind of spending', staff_exp_create($amaka, ['title' => 'Fuel', 'amount' => '5000'])['error'] ?? null, 'Choose what kind of spending it is.');
same('already spent needs a receipt', staff_exp_create($amaka, ['title' => 'Fuel for visits', 'amount' => '5000', 'account_id' => $fuel['id'], 'spent_on' => $today])['error'] ?? null,
    'Attach the receipt (a photo is fine) for money you’ve already spent.');
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$files = ['name' => ['receipt.png', ''], 'tmp_name' => [fake_upload('receipt.png', $png)['tmp_name'], ''], 'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE], 'size' => [strlen($png), 0], 'type' => ['image/png', '']];
$x1 = staff_exp_create($amaka, ['title' => 'Fuel for school visits', 'amount' => '18,500', 'account_id' => $fuel['id'], 'spent_on' => $today], $files);
check('claim made', is_string($x1), $x1);
$c1 = staff_exp_claim($x1);
same('receipt kept', count($c1['files']), 1);
same('small claim doesn’t need the CEO', (int) $c1['needs_ceo'], 0);
check('number', (bool) preg_match('/^EXP-\d{4}-0001$/', $c1['number']));
check('approvers told', in_array('Expense claim to decide: Fuel for school visits', notes_for('fin'), true));
check('staff can see their own claim', staff_exp_can_view($amaka, $c1));
check('ops can’t see someone else’s claim', !staff_exp_can_view($ops, $c1));
same('can’t approve your own', staff_exp_decide_problem($amaka, $c1), 'Someone else has to decide your own claim.');
same('turning down needs a reason', staff_exp_decide($fin, $x1, false, ''), 'Say why it’s being turned down.');
same('paying before approval refused', staff_exp_pay($fin, $x1, ['paid_from' => $bank['id'], 'date' => $today]), 'Only an approved claim can be paid.');
same('Finance approves', staff_exp_decide($fin, $x1, true, ''), null);
same('can’t decide twice', staff_exp_decide($ceo, $x1, true, ''), 'This claim has already been decided.');
check('staff told it’s approved', in_array('Expense claim approved: Fuel for school visits', notes_for('amaka'), true));
same('cancel after approval refused', staff_exp_cancel($amaka, $x1), 'Only your own claim can be cancelled, before it’s decided.');
same('pay needs an account', staff_exp_pay($fin, $x1, ['paid_from' => 'x', 'date' => $today]), 'Choose the account it was paid from.');
$bankBefore = bal('bank_main');
same('paid', staff_exp_pay($fin, $x1, ['paid_from' => $bank['id'], 'date' => $today, 'reference' => 'TRF-9']), null);
same('expense in the books', bal('5130'), $N(18500));
same('bank down', $bankBefore - bal('bank_main'), $N(18500));
same('status paid', staff_exp_claim($x1)['status'], 'paid');
$x2 = staff_exp_create($ops, ['title' => 'New projector for training', 'amount' => '250000', 'account_id' => staff_acct_account('5150')['id']]);
$c2 = staff_exp_claim($x2);
same('big claim needs the CEO', (int) $c2['needs_ceo'], 1);
same('Finance can’t approve a big claim', staff_exp_decide($fin, $x2, true, ''), 'Claims of ₦100,000 or more are approved by the CEO.');
check('only the CEO was asked', in_array('Expense claim to decide: New projector for training', notes_for('ceo'), true) && !in_array('Expense claim to decide: New projector for training', notes_for('fin'), true));
same('CEO turns it down', staff_exp_decide($ceo, $x2, false, 'Use the old one this term'), null);
$x3 = staff_exp_create($amaka, ['title' => 'Printer ink', 'amount' => '9000', 'account_id' => staff_acct_account('5160')['id']]);
same('someone else can’t cancel it', staff_exp_cancel($fin, $x3), 'Only your own claim can be cancelled, before it’s decided.');
same('own cancel', staff_exp_cancel($amaka, $x3), null);
same('add file to a cancelled claim refused', staff_exp_add_file($amaka, staff_exp_claim($x3), fake_upload('r.png', $png)), 'Files can only be added by the person who asked, before it’s paid.');
$bad = ['name' => 'evil.png', 'tmp_name' => fake_upload('evil.png', '<?php echo 1;')['tmp_name'], 'error' => UPLOAD_ERR_OK, 'size' => 13];
check('a disguised file is refused', isset(staff_exp_create($amaka, ['title' => 'Snacks', 'amount' => '2000', 'account_id' => $fuel['id']], $bad)['error']));
same('my claims', count(staff_exp_claims(['mine' => 'amaka'])), 2);
same('open claims for Finance', count(staff_exp_claims(['status' => 'open'])), 0);

// ---- Budgets ------------------------------------------------------------------------------------------
$month = date('Y-m');
same('can’t start a past month', staff_budget_start($fin, date('Y-m', strtotime($month . '-01 -1 month')), 'blank'), 'A budget can only be started for this month or a later one.');
same('nothing to copy yet', staff_budget_start($fin, $month, 'copy'), 'There’s no earlier budget to copy.');
same('started blank', staff_budget_start($fin, $month, 'blank'), null);
same('only once', staff_budget_start($fin, $month, 'blank'), staff_budget_label($month) . ' already has a budget.');
same('submitting an empty budget refused', staff_budget_submit($fin, $month), 'Enter at least one amount first.');
same('bad amount refused', staff_budget_save($fin, $month, [$fuel['id'] => 'lots']), 'Check the amount for ' . $fuel['name'] . '.');
same('saved', staff_budget_save($fin, $month, [$fuel['id'] => '20,000', staff_acct_account('5160')['id'] => '50000']), null);
$m = staff_budget_month($month);
$fuelLine = array_values(array_filter($m['lines'], fn ($l) => $l['account']['id'] === $fuel['id']))[0];
same('spending read from the books', [$fuelLine['budget'], $fuelLine['spent'], $fuelLine['pct']], [$N(20000), $N(18500), 93]);
same('submitted', staff_budget_submit($fin, $month), null);
same('a submitted budget can’t be edited', staff_budget_save($fin, $month, [$fuel['id'] => '1']), 'Only a draft budget can be changed.');
same('sent back needs a reason', staff_budget_send_back($ceo, $month, ''), 'Say what needs changing.');
same('sent back', staff_budget_send_back($ceo, $month, 'Ink is too high'), null);
same('back to draft with the comment', [staff_budget_plan($month)['status'], staff_budget_plan($month)['comment']], ['draft', 'Ink is too high']);
staff_budget_submit($fin, $month);
staff_run('DELETE FROM notifications');
same('CEO approves', staff_budget_approve($ceo, $month), null);
check('80% warning to Finance on approval', in_array($fuel['name'] . ' budget 92% used', notes_for('fin'), true), notes_for('fin'));
check('no warning to the CEO at 80%', !in_array($fuel['name'] . ' budget 92% used', notes_for('ceo'), true));
same('warning not repeated', staff_budget_alerts($month), 0);
$x4 = staff_exp_create($amaka, ['title' => 'Taxi to Kings College', 'amount' => '4000', 'account_id' => $fuel['id']]);
$eff = staff_exp_budget_effect(staff_exp_claim($x4));
same('approver sees the budget effect', [$eff['budget'], $eff['after'], $eff['pct']], [$N(20000), $N(22500), 113]);
staff_exp_decide($fin, $x4, true, '');
staff_exp_pay($ceo, $x4, ['paid_from' => $bank['id'], 'date' => $today]);
check('over-budget alert to the CEO', in_array($fuel['name'] . ' budget exceeded', notes_for('ceo'), true), notes_for('ceo'));
same('top-up needs a reason', staff_budget_request_topup($fin, $month, ['account_id' => $fuel['id'], 'amount' => '10000', 'reason' => '']), 'Give a reason.');
same('top-up requested', staff_budget_request_topup($fin, $month, ['account_id' => $fuel['id'], 'amount' => '10,000', 'reason' => 'More school visits this month']), null);
$tid = (string) staff_value('SELECT id FROM budget_topups');
same('own top-up can’t be decided', staff_budget_decide_topup($fin, $tid, true, ''), 'Someone else has to decide your own request.');
same('CEO approves the top-up', staff_budget_decide_topup($ceo, $tid, true, 'OK'), null);
same('budget raised', (int) staff_value('SELECT amount_kobo FROM budget_lines WHERE account_id = ? AND plan_id = ?', [$fuel['id'], staff_budget_plan($month)['id']]), $N(30000));
same('alerts can go out again', staff_value('SELECT over_at FROM budget_lines WHERE account_id = ? AND plan_id = ?', [$fuel['id'], staff_budget_plan($month)['id']]), null);
same('review only after the month', staff_budget_review($fin, $month, 'All fine this month'), 'The review is written once the month is over.');
same('close needs the review', staff_budget_close($ceo, $month), 'Finance needs to write the month-end review first.');
staff_insert('budget_plans', ['id' => staff_uuid(), 'period' => '2026-01', 'status' => 'approved', 'created_at' => staff_now()]);
same('review a past month', staff_budget_review($fin, '2026-01', 'Fuel ran over because of extra visits.'), null);
same('CEO closes it', staff_budget_close($ceo, '2026-01'), null);
same('no top-ups on a closed month', staff_budget_request_topup($fin, '2026-01', ['account_id' => $fuel['id'], 'amount' => '1', 'reason' => 'Too late now']), 'Top-ups are only for an approved month that isn’t closed.');
same('copy from the latest budget', staff_budget_start($fin, date('Y-m', strtotime($month . '-01 +1 month')), 'copy'), null);
same('copied amounts include the top-up', (int) staff_value('SELECT l.amount_kobo FROM budget_lines l JOIN budget_plans p ON p.id = l.plan_id WHERE p.period = ? AND l.account_id = ?', [date('Y-m', strtotime($month . '-01 +1 month')), $fuel['id']]), $N(30000));
same('suggestion rounds up with the buffer', staff_budget_suggest($N(18500), 10), $N(21000));

// ---- The books still balance --------------------------------------------------------------------------
$tb = staff_acct_trial_balance($today);
same('trial balance balances', $tb['debits'], $tb['credits']);
$unbalanced = staff_value('SELECT e.number FROM acct_entries e JOIN acct_lines l ON l.entry_id = e.id GROUP BY e.id, e.number HAVING SUM(l.debit_kobo) <> SUM(l.credit_kobo) LIMIT 1');
same('every entry balances', $unbalanced, null);

echo ($failures ? "$failures FAILED, " : '') . "$passes passed" . PHP_EOL;
exit($failures ? 1 : 0);
