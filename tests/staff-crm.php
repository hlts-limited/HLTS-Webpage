<?php
/**
 * Checks for staff app Stage 6: clients (CRM) — one client list shared with Finance, people at each
 * client, the leads pipeline (move, lose, reopen, win into a new or existing client), the activity log
 * with follow-ups, school terms, contracts and each term's draft invoices, daily follow-up and renewal
 * reminders, the price guide and calculator, and what hltsltd.com sends (signed forms, CVs, course fees).
 *
 *   php tests/staff-crm.php
 *
 * Command line only. Uses a throwaway SQLite database (deleted afterwards).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
foreach (glob($root . '/storage/test-staffcrm-*.sqlite') ?: [] as $old) {
    @unlink($old);
}
$testDb = $root . '/storage/test-staffcrm-' . bin2hex(random_bytes(4)) . '.sqlite';
putenv('HLTS_TEST_STAFF_SQLITE=' . $testDb);
putenv('HLTS_APP_SYNC_SECRET=' . (getenv('HLTS_APP_SYNC_SECRET') ?: 'test-website-key-' . bin2hex(random_bytes(8))));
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
function notes_for(string $userId): array
{
    return array_column(staff_all('SELECT title FROM notifications WHERE user_id = ? ORDER BY id', [$userId]), 'title');
}
function fake_upload(string $name, string $bytes): array
{
    $path = tempnam(sys_get_temp_dir(), 'crm');
    file_put_contents($path, $bytes);
    return ['name' => $name, 'tmp_name' => $path, 'size' => strlen($bytes), 'error' => UPLOAD_ERR_OK, 'type' => 'application/octet-stream'];
}
$N = fn (int $naira) => $naira * 100;
$day = fn (int $offset) => date('Y-m-d', strtotime(staff_fin_today() . " $offset days"));

make_user('ceo', 'ceo');
make_user('ops', 'ops_manager');
make_user('fin', 'finance_officer');
make_user('hr', 'welfare_hr');
make_user('amaka', 'staff');
$ceo = actor('ceo');
$ops = actor('ops');
$fin = actor('fin');
$hr = actor('hr');
$amaka = actor('amaka');
staff_acct_ensure_chart();
staff_acct_write_setting('accounting', ['start_date' => '2026-01-01'] + staff_acct_settings());
staff_insert('employees', ['id' => 'emp-tobi', 'employee_code' => 'HLTS-T1', 'full_name' => 'Tobi Okafor', 'active' => 1, 'created_at' => staff_now(), 'updated_at' => staff_now()]);
$today = staff_fin_today();

// ---- Permissions ----------------------------------------------------------------------------------------
check('Clients is on the menu now', STAFF_BUILT_STAGE >= 6 && in_array('/clients', array_column(staff_nav_for($ops['roles']), 'path'), true));
check('ops can work leads', staff_can($ops['roles'], 'crm.write'));
check('Finance can see clients but not work leads', staff_can($fin['roles'], 'crm.read') && !staff_can($fin['roles'], 'crm.write'));
check('staff can’t see clients', !staff_can($amaka['roles'], 'crm.read'));
check('only the CEO changes prices', staff_can($ceo['roles'], 'prices.manage') && !staff_can($ops['roles'], 'prices.manage'));
check('ops sees the price guide', staff_can($ops['roles'], 'sales.guide'));
check('Finance writes contracts, ops doesn’t', staff_can($fin['roles'], 'contracts.write') && !staff_can($ops['roles'], 'contracts.write'));
check('Finance and ops can edit client details', staff_crm_can_edit_client($fin) && staff_crm_can_edit_client($ops) && !staff_crm_can_edit_client($hr));
same('owners are the CEO and ops', array_keys(staff_crm_owners()), ['ceo', 'ops']);
foreach (staff_app_routes() as $r) {
    if (str_starts_with($r[1], '#^/clients')) {
        check('client route needs a permission: ' . $r[1], is_string($r[3]) && $r[3] !== '', $r);
    }
}

// ---- Clients and the people there -------------------------------------------------------------------------
same('Finance still saves plain clients', is_string(staff_fin_save_client($fin, null, ['name' => 'Kings College', 'kind' => 'school'])), true);
same('the new kind is known', STAFF_FIN_KINDS['organisation'] ?? null, 'Organisation');
same('unknown owner refused', staff_crm_save_client($ops, null, ['name' => 'Nazareth School', 'kind' => 'school', 'owner_id' => 'amaka'])['error'] ?? null, 'Choose who looks after this client.');
same('bad code refused', staff_crm_save_client($ops, null, ['name' => 'Nazareth School', 'kind' => 'school', 'code' => 'n z'])['error'] ?? null, 'A short code uses letters, numbers and dashes only (e.g. NAZ).');
$naz = staff_crm_save_client($ops, null, ['name' => 'Nazareth School', 'kind' => 'school', 'code' => 'naz', 'owner_id' => 'ops', 'email' => 'bursar@nazareth.test', 'phone' => '0803 123 4567', 'service' => 'ICT teaching', 'learners' => 'ignored for schools']);
check('school added', is_string($naz), $naz);
$c = staff_crm_client($naz);
same('code is upper case, owner and service kept, learners dropped', [$c['code'], $c['owner_name'], $c['service'], $c['learners']], ['NAZ', 'Ops Adeyemi', 'ICT teaching', null]);
same('code must be unique', staff_crm_save_client($ops, null, ['name' => 'Other', 'kind' => 'school', 'code' => 'NAZ'])['error'] ?? null, 'Another client already uses the code NAZ.');
same('unknown teacher refused', staff_crm_save_client($ops, null, ['name' => 'Tolu Bello', 'kind' => 'individual', 'teacher_id' => 'nobody'])['error'] ?? null, 'Choose the teacher from the list.');
$tolu = staff_crm_save_client($ops, null, ['name' => 'Tolu Bello', 'kind' => 'individual', 'learners' => 'Ada (JSS2)', 'schedule' => 'Tue and Thu, 4pm', 'teacher_id' => 'emp-tobi']);
$t = staff_crm_client($tolu);
same('individual keeps learners, schedule and teacher', [$t['learners'], $t['schedule'], $t['teacher_name']], ['Ada (JSS2)', 'Tue and Thu, 4pm', 'Tobi Okafor']);
same('the receivable follows the kind', staff_fin_receivable_key(staff_fin_client($tolu)['kind']), 'receivable_individuals');
same('a school can be marked inactive', staff_crm_save_client($ops, staff_fin_client($naz), ['name' => 'Nazareth School', 'kind' => 'school', 'code' => 'NAZ', 'owner_id' => 'ops', 'inactive' => '1']), $naz);
same('inactive', (int) staff_fin_client($naz)['active'], 0);
staff_crm_save_client($ops, staff_fin_client($naz), ['name' => 'Nazareth School', 'kind' => 'school', 'code' => 'NAZ', 'owner_id' => 'ops', 'email' => 'bursar@nazareth.test', 'phone' => '0803 123 4567']);
same('active list', array_column(staff_crm_clients(), 'name'), ['Kings College', 'Nazareth School', 'Tolu Bello']);
same('search by code', array_column(staff_crm_clients(['q' => 'naz']), 'name'), ['Nazareth School']);
same('filter by kind', array_column(staff_crm_clients(['kind' => 'individual']), 'name'), ['Tolu Bello']);
same('filter by owner', array_column(staff_crm_clients(['owner' => 'ops']), 'name'), ['Nazareth School']);

same('contact needs a name', staff_crm_save_contact($ops, $naz, null, ['name' => '', 'phone' => '1']), 'Give the person’s name.');
same('contact needs a way to reach them', staff_crm_save_contact($ops, $naz, null, ['name' => 'Mrs Obi']), 'Give a phone number or an email address.');
same('contact bad email', staff_crm_save_contact($ops, $naz, null, ['name' => 'Mrs Obi', 'email' => 'nope']), 'That email address doesn’t look right.');
same('contact added', staff_crm_save_contact($ops, $naz, null, ['name' => 'Mrs Obi', 'role_title' => 'Bursar', 'email' => 'obi@nazareth.test']), null);
$cid = (string) staff_value('SELECT id FROM client_contacts WHERE client_id = ?', [$naz]);
same('contact changed', staff_crm_save_contact($ops, $naz, $cid, ['name' => 'Mrs Obi', 'role_title' => 'Head Bursar', 'phone' => '0803 000 0000']), null);
same('change kept', staff_crm_client($naz)['contacts'][0]['role_title'], 'Head Bursar');
same('a contact of another client can’t be changed', staff_crm_save_contact($ops, $tolu, $cid, ['name' => 'Mr Someone', 'phone' => '0803 111 1111']), 'That person is no longer on the list.');
staff_crm_save_contact($ops, $naz, null, ['name' => 'Mr Eze', 'phone' => '0803 999 9999']);
$eze = (string) staff_value("SELECT id FROM client_contacts WHERE name = 'Mr Eze'");
same('contact removed', staff_crm_remove_contact($ops, $naz, $eze), null);
same('removed once', staff_crm_remove_contact($ops, $naz, $eze), 'That person is no longer on the list.');

// ---- Leads ---------------------------------------------------------------------------------------------
same('lead needs a name', staff_crm_save_lead($ops, null, ['kind' => 'school'])['error'] ?? null, 'Give the person’s name or the school / organisation.');
same('school lead needs the school', staff_crm_save_lead($ops, null, ['kind' => 'school', 'name' => 'Mr Ade', 'phone' => '1'])['error'] ?? null, 'Give the name of the school or organisation.');
same('lead needs a way to reach them', staff_crm_save_lead($ops, null, ['kind' => 'school', 'organisation' => 'Grace Academy'])['error'] ?? null, 'Give a phone number or an email address, so we can reach them.');
same('bad value refused', staff_crm_save_lead($ops, null, ['kind' => 'school', 'organisation' => 'Grace Academy', 'phone' => '0803', 'value' => 'lots'])['error'] ?? null, 'Check the value per term.');
same('only CEO or ops can own a lead', staff_crm_save_lead($ops, null, ['kind' => 'school', 'organisation' => 'Grace Academy', 'phone' => '0803', 'owner_id' => 'fin'])['error'] ?? null, 'Choose who is following this up.');
staff_run('DELETE FROM notifications');
$grace = staff_crm_save_lead($ops, null, ['kind' => 'school', 'organisation' => 'Grace Academy', 'name' => 'Mr Ade', 'phone' => '0803 555 0000', 'value' => '1,200,000', 'owner_id' => 'ceo', 'summary' => 'ICT teacher from next term']);
check('lead added', is_string($grace), $grace);
$g = staff_crm_lead($grace);
same('new, manual, valued', [$g['stage'], $g['source'], (int) $g['value_kobo'], $g['title']], ['new', 'manual', $N(1200000), 'Grace Academy']);
check('the new owner is told', in_array('Lead for you: Grace Academy', notes_for('ceo'), true), notes_for('ceo'));
same('pipeline counts it', staff_crm_pipeline()['new'], ['count' => 1, 'value' => $N(1200000)]);

same('can’t move to won directly', staff_crm_move_lead($ops, $grace, 'won'), 'Choose a stage.');
same('a note doesn’t count as contact', staff_crm_log($ops, 'lead', $grace, ['kind' => 'note', 'summary' => 'Found them on Facebook', 'happened_on' => $today]), null);
same('still new', staff_crm_lead($grace)['stage'], 'new');
same('log needs a kind', staff_crm_log($ops, 'lead', $grace, ['kind' => 'smoke', 'summary' => 'Hello', 'happened_on' => $today]), 'Choose what kind of contact it was.');
same('log needs words', staff_crm_log($ops, 'lead', $grace, ['kind' => 'call', 'summary' => '', 'happened_on' => $today]), 'Write what was said or agreed.');
same('no future log', staff_crm_log($ops, 'lead', $grace, ['kind' => 'call', 'summary' => 'Hello', 'happened_on' => $day(1)]), 'Give the date it happened (not in the future).');
same('no past follow-up', staff_crm_log($ops, 'lead', $grace, ['kind' => 'call', 'summary' => 'Hello', 'happened_on' => $today, 'follow_up_on' => $day(-1)]), 'The follow-up date must be today or later.');
same('a call is logged with a follow-up', staff_crm_log($ops, 'lead', $grace, ['kind' => 'call', 'summary' => 'Spoke to Mr Ade; send the proposal', 'happened_on' => $today, 'follow_up_on' => $today]), null);
same('a call moves it to contacted', staff_crm_lead($grace)['stage'], 'contacted');
same('the owner stays', staff_crm_lead($grace)['owner_id'], 'ceo');
same('moved to proposal', staff_crm_move_lead($ops, $grace, 'proposal'), null);
$list = staff_crm_leads();
same('open list shows its follow-up', [$list[0]['id'], $list[0]['next_follow_up'], $list[0]['last_contact']], [$grace, $today, $today]);
same('my follow-ups (ops logged it)', count(staff_crm_follow_ups('ops')), 1);
same('the owner sees it too', count(staff_crm_follow_ups('ceo')), 1);
same('Finance has none', count(staff_crm_follow_ups('fin')), 0);

// Daily reminders: once each.
staff_run('DELETE FROM notifications');
$d = staff_crm_daily($today);
same('one follow-up reminder', $d['follow_ups'], 1);
check('the logger and the owner are reminded', in_array('Follow up today: Grace Academy', notes_for('ops'), true) && in_array('Follow up today: Grace Academy', notes_for('ceo'), true));
same('not reminded twice', staff_crm_daily($today)['follow_ups'], 0);
$act = (string) staff_value('SELECT id FROM crm_activities WHERE follow_up_on IS NOT NULL');
same('follow-up done', staff_crm_follow_up_done($ops, $act), null);
same('done once', staff_crm_follow_up_done($ops, $act), 'That follow-up is already done.');
same('nothing due now', count(staff_crm_follow_ups()), 0);

// Lost and reopened.
staff_crm_log($ops, 'lead', $grace, ['kind' => 'visit', 'summary' => 'Visited; they will decide next week', 'happened_on' => $today, 'follow_up_on' => $day(5)]);
same('lost needs a reason', staff_crm_lose_lead($ops, $grace, ''), 'Say why it was lost (e.g. price, chose another provider, no reply).');
same('lost', staff_crm_lose_lead($ops, $grace, 'Chose another provider'), null);
same('its follow-ups close', count(staff_crm_follow_ups(null, $day(30))), 0);
same('a lost lead can’t be moved', staff_crm_move_lead($ops, $grace, 'contacted'), 'Only an open lead can be moved.');
same('no follow-up on a lost lead', staff_crm_log($ops, 'lead', $grace, ['kind' => 'call', 'summary' => 'Try again?', 'happened_on' => $today, 'follow_up_on' => $day(3)]), 'This lead is closed. Log follow-ups on the client instead.');
same('only lost leads reopen', staff_crm_reopen_lead($ops, $naz), 'Only a lost lead can be reopened.');
same('reopened', staff_crm_reopen_lead($ops, $grace), null);
same('back to contacted, reason cleared', [staff_crm_lead($grace)['stage'], staff_crm_lead($grace)['lost_reason']], ['contacted', null]);

// Price it, then win it as a new client.
same('priced from the calculator', staff_crm_set_lead_value($ops, $grace, $N(1500000), 'Professional, 120 pupils'), null);
same('value saved', [(int) staff_crm_lead($grace)['value_kobo'], staff_crm_lead($grace)['quote_note']], [$N(1500000), 'Professional, 120 pupils']);
staff_run('DELETE FROM notifications');
$won = staff_crm_win_lead($ops, $grace, []);
check('won into a new client', is_string($won), $won);
$gc = staff_crm_client($won);
same('client made from the lead', [$gc['name'], $gc['kind'], $gc['contact_person'], $gc['phone'], $gc['owner_id'], $gc['lead_id']], ['Grace Academy', 'school', 'Mr Ade', '0803 555 0000', 'ceo', $grace]);
same('lead closed as won', [staff_crm_lead($grace)['stage'], staff_crm_lead($grace)['client_id']], ['won', $won]);
same('its history moved to the client', count(staff_crm_activities('client', $won)), 3);
check('CEO and Finance told', in_array('Won: Grace Academy', notes_for('ceo'), true) && in_array('Won: Grace Academy', notes_for('fin'), true));
same('won once', staff_crm_win_lead($ops, $grace, [])['error'] ?? null, 'Only an open lead can be won.');
same('results this year', staff_crm_results(date('Y') . '-01-01'), ['won' => 1, 'lost' => 0, 'won_value' => $N(1500000)]);

// A lead that matches an existing client joins it.
$again = staff_crm_save_lead($ops, null, ['kind' => 'school', 'organisation' => 'nazareth school ', 'email' => 'obi@nazareth.test']);
same('match by name', array_column(staff_crm_matches(staff_crm_lead($again)), 'name'), ['Nazareth School']);
$byPhone = staff_crm_save_lead($ops, null, ['kind' => 'individual', 'name' => 'Someone', 'phone' => '+234 803 123 4567']);
same('match by phone', array_column(staff_crm_matches(staff_crm_lead($byPhone)), 'name'), ['Nazareth School']);
same('unknown client refused', staff_crm_win_lead($ops, $again, ['client_id' => 'nobody'])['error'] ?? null, 'Choose the client from the list.');
same('state unchanged after a refused win', staff_crm_lead($again)['stage'], 'new');
same('joins the existing client', staff_crm_win_lead($ops, $again, ['client_id' => $naz]), $naz);
same('no new client made', (int) staff_value("SELECT COUNT(*) FROM clients WHERE LOWER(name) LIKE 'nazareth%'"), 1);
same('client log is separate from leads', staff_crm_log($ops, 'client', $naz, ['kind' => 'meeting', 'summary' => 'Term review with the bursar', 'happened_on' => $today, 'follow_up_on' => $day(2)]), null);
same('client list shows it', [staff_crm_clients(['q' => 'NAZ'])[0]['last_contact'], staff_crm_clients(['q' => 'NAZ'])[0]['next_follow_up']], [$today, $day(2)]);
same('lead filter: won', count(staff_crm_leads(['stage' => 'won'])), 2);
same('lead filter: nobody following up', array_column(staff_crm_leads(['owner' => 'none']), 'title'), ['Someone']);

// ---- Terms ----------------------------------------------------------------------------------------------
same('term needs a name', staff_crm_save_term($ops, null, ['name' => 'x', 'start_date' => $day(-30), 'end_date' => $day(60)]), 'Name the term (e.g. 2026/27 Second term).');
same('term needs dates', staff_crm_save_term($ops, null, ['name' => 'Second term', 'start_date' => '', 'end_date' => $day(60)]), 'Give the first and last day of the term.');
same('term ends after it starts', staff_crm_save_term($ops, null, ['name' => 'Second term', 'start_date' => $day(60), 'end_date' => $day(-30)]), 'The term must end after it starts.');
same('term saved', staff_crm_save_term($ops, null, ['name' => 'Second term', 'start_date' => $day(-30), 'end_date' => $day(60)]), null);
same('names are unique', staff_crm_save_term($ops, null, ['name' => 'second TERM', 'start_date' => $day(70), 'end_date' => $day(150)]), 'There is already a term called second TERM.');
same('terms can’t overlap', staff_crm_save_term($ops, null, ['name' => 'Third term', 'start_date' => $day(50), 'end_date' => $day(150)]), 'Those dates overlap Second term.');
same('next term saved', staff_crm_save_term($ops, null, ['name' => 'Third term', 'start_date' => $day(75), 'end_date' => $day(160)]), null);
$term = staff_crm_current_term();
same('current term', $term['name'], 'Second term');
same('a term can be edited without clashing with itself', staff_crm_save_term($ops, $term['id'], ['name' => 'Second term', 'start_date' => $day(-30), 'end_date' => $day(61)]), null);

// ---- Contracts ------------------------------------------------------------------------------------------
$k = fn (array $x = []) => $x + ['start_date' => $day(-60), 'end_date' => $day(20), 'fee' => '900,000', 'staff_count' => '2', 'instalments' => '3', 'services' => 'Professional package'];
same('contract needs dates', staff_crm_save_contract($fin, $naz, null, $k(['start_date' => '']))['error'] ?? null, 'Give the start and end dates.');
same('contract ends after it starts', staff_crm_save_contract($fin, $naz, null, $k(['end_date' => $day(-90)]))['error'] ?? null, 'The contract must end after it starts.');
same('contract needs a fee', staff_crm_save_contract($fin, $naz, null, $k(['fee' => '']))['error'] ?? null, 'Enter the fee per term.');
same('contract needs a staff count', staff_crm_save_contract($fin, $naz, null, $k(['staff_count' => '']))['error'] ?? null, 'Give the number of our staff at the school (0 if none).');
same('1 to 3 instalments', staff_crm_save_contract($fin, $naz, null, $k(['instalments' => '4']))['error'] ?? null, 'Each term is paid in 1 to 3 instalments.');
$kNaz = staff_crm_save_contract($fin, $naz, null, $k());
check('contract saved', is_string($kNaz), $kNaz);
same('no overlapping contracts', staff_crm_save_contract($fin, $naz, null, $k(['start_date' => $day(10), 'end_date' => $day(200)]))['error'] ?? null, 'This client already has a contract for some of those dates. Change that one, or start this one after it ends.');
$kTolu = staff_crm_save_contract($fin, $tolu, null, $k(['fee' => '150000', 'staff_count' => '1', 'instalments' => '1', 'services' => 'Maths lessons', 'end_date' => $day(300)]));
$kGrace = staff_crm_save_contract($fin, $won, null, $k(['start_date' => $day(100), 'end_date' => $day(400), 'instalments' => '1']));
same('live contracts', count(staff_crm_contracts(['live' => 1])), 2);
same('ending within 30 days', array_column(staff_crm_contracts(['ending' => 1]), 'client_name'), ['Nazareth School']);
$bill = staff_crm_term_billing($term['id']);
same('this term bills the two running contracts', array_column($bill['contracts'], 'client_name'), ['Nazareth School', 'Tolu Bello']);

// Instalments.
$s = staff_crm_split($N(900000) + 1, 3, '2027-01-05', '2027-04-05');
same('instalments add up to the fee', array_sum(array_column($s, 'amount')), $N(900000) + 1);
same('whole naira except the last', [$s[0]['amount'], $s[1]['amount']], [$N(300000), $N(300000)]);
same('first due 14 days in, last 14 days before the end', [$s[0]['due'], $s[2]['due']], ['2027-01-19', '2027-03-23']);
same('paid in full: due 30 days in', staff_crm_split($N(100), 1, '2027-01-05', '2027-04-05'), [['amount' => $N(100), 'due' => '2027-02-04', 'label' => '']]);

// Raising the term's invoices.
staff_run('DELETE FROM notifications');
$r = staff_crm_raise_term_invoices($ops, $term['id']);
same('raised as drafts', $r, ['raised' => 2, 'invoices' => 4, 'skipped' => 0]);
$drafts = staff_all("SELECT * FROM invoices WHERE contract_term_key IS NOT NULL ORDER BY contract_term_key");
same('all drafts, no numbers', array_unique(array_column($drafts, 'status')), ['draft']);
same('school fee split in 3', array_sum(array_map(fn ($i) => (int) $i['total_kobo'], array_filter($drafts, fn ($i) => $i['client_id'] === $naz))), $N(900000));
$toluInv = array_values(array_filter($drafts, fn ($i) => $i['client_id'] === $tolu))[0];
same('individual on tutoring income', staff_value('SELECT account_id FROM invoice_lines WHERE invoice_id = ?', [$toluInv['id']]), staff_acct_account('income_individuals')['id']);
same('issue date is the term start', $toluInv['issue_date'], $term['start_date']);
check('Finance and the CEO told', in_array('4 draft invoices for Second term', notes_for('fin'), true) && in_array('4 draft invoices for Second term', notes_for('ceo'), true));
same('running it again bills nobody twice', staff_crm_raise_term_invoices($ops, $term['id']), ['raised' => 0, 'invoices' => 0, 'skipped' => 2]);
same('still four', (int) staff_value('SELECT COUNT(*) FROM invoices WHERE contract_term_key IS NOT NULL'), 4);
same('billing shows them raised', array_map(fn ($c) => count($c['raised']), staff_crm_term_billing($term['id'])['contracts']), [3, 1]);
same('Finance can issue a raised draft', staff_fin_issue_invoice($fin, $toluInv['id']), null);
same('invoiced contract can’t be removed', staff_crm_remove_contract($fin, $kNaz), 'Invoices have been raised from this contract, so it stays on record. To stop it, change its end date.');
same('contract with no invoices can be removed', staff_crm_remove_contract($fin, $kGrace), null);
same('gone', staff_crm_contract($kGrace), null);
same('unknown term', staff_crm_raise_term_invoices($ops, 'nope'), ['error' => 'That term no longer exists.']);

// Renewals: once, and not for a client already renewed.
staff_run('DELETE FROM notifications');
same('one renewal alert', staff_crm_daily($today)['renewals'], 1);
check('CEO and ops told', in_array('Nazareth School’s contract ends ' . date('j M Y', strtotime($day(20))), notes_for('ceo'), true) && in_array('Nazareth School’s contract ends ' . date('j M Y', strtotime($day(20))), notes_for('ops'), true), notes_for('ceo'));
same('not twice', staff_crm_daily($today)['renewals'], 0);
staff_crm_save_contract($fin, $naz, staff_crm_contract($kNaz), $k(['end_date' => $day(25)]));
same('changing the end date allows a fresh alert', staff_crm_daily($today)['renewals'], 1);
staff_crm_save_contract($fin, $naz, staff_crm_contract($kNaz), $k(['end_date' => $day(26)]));
staff_crm_save_contract($fin, $naz, null, $k(['start_date' => $day(27), 'end_date' => $day(400)]));
same('no alert once renewed', staff_crm_daily($today)['renewals'], 0);
same('daily jobs include the CRM', array_keys(staff_daily_jobs()['crm'] ?? []), ['follow_ups', 'renewals']);

// ---- Price guide ------------------------------------------------------------------------------------------
$p = staff_prices();
same('defaults', [$p['packages']['professional']['base'], $p['full_time'][2]['premium'], $p['part_time'][1]], [$N(350000), $N(3000000), $N(400000)]);
$q = staff_price_quote(['basis' => 'pupils', 'package' => 'professional', 'pupils' => '100']);
same('per pupil: base + pupils × fee', $q['total'], $N(350000) + 100 * $N(6500));
same('never below the minimum', staff_price_quote(['basis' => 'pupils', 'package' => 'professional', 'pupils' => '10'])['total'], $N(600000));
same('needs pupils', staff_price_quote(['basis' => 'pupils', 'package' => 'basic', 'pupils' => ''])['total'], null);
same('full-time from the table', staff_price_quote(['basis' => 'fulltime', 'package' => 'basic', 'teachers' => '3'])['total'], $N(2450000));
same('4 teachers is a custom quote', staff_price_quote(['basis' => 'fulltime', 'package' => 'basic', 'teachers' => '4'])['total'], null);
same('part-time', staff_price_quote(['basis' => 'parttime', 'teachers' => '2'])['total'], $N(750000));
same('add-ons are listed, not added', staff_price_quote(['basis' => 'parttime', 'teachers' => '2', 'add_ons' => ['CBT setup', 'Robotics programme', 'made up']])['add_ons'], ['CBT setup: ' . staff_naira($N(100000)) . ' to ' . staff_naira($N(200000)) . ' per term', 'Robotics programme: custom quote']);

$form = ['packages' => [], 'full_time' => [], 'part_time' => [], 'add_ons' => [['name' => 'CBT setup', 'from' => '120,000', 'to' => '220,000', 'unit' => 'per term'], ['name' => 'Robotics', 'from' => '', 'to' => '', 'unit' => ''], ['name' => '', 'from' => '5', 'to' => '']]];
foreach (STAFF_PRICE_PACKAGES as $key => $label) {
    $form['packages'][$key] = ['base' => staff_acct_fmt($p['packages'][$key]['base']), 'per_pupil' => staff_acct_fmt($p['packages'][$key]['per_pupil']), 'minimum' => staff_acct_fmt($p['packages'][$key]['minimum'])];
    foreach (STAFF_PRICE_COUNTS as $n) {
        $form['full_time'][$n][$key] = staff_acct_fmt($p['full_time'][$n][$key]);
    }
}
foreach (STAFF_PRICE_COUNTS as $n) {
    $form['part_time'][$n] = staff_acct_fmt($p['part_time'][$n]);
}
$bad = $form;
$bad['packages']['basic']['base'] = 'free';
same('every price must be a number', staff_save_prices($ceo, $bad), 'Check Basic base fee.');
$bad = $form;
$bad['packages']['premium']['minimum'] = '100';
same('minimum at least the base', staff_save_prices($ceo, $bad), 'The Premium minimum can’t be below its base fee.');
$bad = $form;
$bad['add_ons'][0]['to'] = '';
same('add-on needs both ends', staff_save_prices($ceo, $bad), 'For CBT setup, give both “from” and “to” (to at least from), or leave both blank for a custom quote.');
$form['packages']['professional']['base'] = '375,000';
same('prices saved', staff_save_prices($ceo, $form), null);
$p = staff_prices();
same('new base fee used', $p['packages']['professional']['base'], $N(375000));
same('add-ons replaced; blank rows dropped', array_map(fn ($a) => [$a['name'], $a['from'], $a['unit']], $p['add_ons']), [['CBT setup', $N(120000), 'per term'], ['Robotics', null, 'custom']]);
$w = staff_prices_for_website();
same('website format', [$w['ok'], $w['v'], $w['packages']['professional']['name'], $w['packages']['professional']['base'], $w['full_time'][1]['basic'], $w['add_ons'][1]], [true, 1, 'Professional', $N(375000), $N(900000), ['name' => 'Robotics', 'from' => null, 'to' => null]]);
check('the website reads whole kobo numbers', is_int($w['part_time'][5]) && is_int($w['packages']['basic']['minimum']));

// ---- What the website sends --------------------------------------------------------------------------------
$secret = staff_web_secret();
check('the shared key is set up', $secret !== '');
$sign = fn (string $ts, string $payload, ?string $file = null) => hash_hmac('sha256', $ts . '.' . $payload . '.' . ($file ? hash_file('sha256', $file) : ''), $secret);
$now = time();
$pl = '{"x":1}';
check('a good signature passes', staff_web_verify((string) $now, $sign((string) $now, $pl), $pl, null));
check('a changed body fails', !staff_web_verify((string) $now, $sign((string) $now, $pl), '{"x":2}', null));
check('an old one fails', !staff_web_verify((string) ($now - 700), $sign((string) ($now - 700), $pl), $pl, null));
check('a junk timestamp fails', !staff_web_verify('soon', $sign('soon', $pl), $pl, null));
$cvFile = fake_upload('cv.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
check('the file is part of the signature', staff_web_verify((string) $now, $sign((string) $now, $pl, $cvFile['tmp_name']), $pl, $cvFile['tmp_name']) && !staff_web_verify((string) $now, $sign((string) $now, $pl), $pl, $cvFile['tmp_name']));

$send = fn (array $body, ?array $file = null) => staff_web_receive(json_encode($body), $file);
$base = ['submittedAt' => date('c'), 'consent' => ['at' => date('c'), 'version' => '2026-09'], 'fields' => [['key' => 'msg', 'label' => 'Message', 'value' => 'Hello']]];
same('bad JSON', staff_web_receive('{', null)[0], 400);
same('unknown form refused', $send(['source' => 'school:1', 'form' => 'pizza'] + $base)[0], 422);
same('bad source refused', $send(['source' => 'nope', 'form' => 'school'] + $base)[0], 422);
staff_run('DELETE FROM notifications');
[$st, $body] = $send(['source' => 'pricing:7', 'form' => 'pricing', 'name' => 'Mrs Bello', 'organisation' => 'Bright Stars School', 'email' => 'HEAD@brightstars.test', 'phone' => '0809 111 2222',
    'summary' => 'Quote for 200 pupils', 'data' => ['basis' => 'pupils', 'package' => 'basic', 'pupils' => 200, 'add_ons' => ['CBT setup']]] + $base);
same('enquiry accepted', [$st, $body['ok'], $body['duplicate']], [200, true, false]);
$sub = staff_one('SELECT * FROM website_submissions WHERE source_ref = ?', ['pricing:7']);
same('kept under enquiries with consent', [$sub['area'], $sub['email'], $sub['consent_version'], $sub['status']], ['enquiries', 'head@brightstars.test', '2026-09', 'new']);
$lead = staff_crm_lead((string) $sub['lead_id']);
same('it became a new school lead', [$lead['source'], $lead['form'], $lead['kind'], $lead['stage'], $lead['title']], ['website', 'pricing', 'school', 'new', 'Bright Stars School']);
same('valued with the price guide', (int) $lead['value_kobo'], $N(250000) + 200 * $N(4000));
check('the quote is noted with the add-on', str_contains((string) $lead['quote_note'], 'CBT setup'), $lead['quote_note']);
same('the form’s answers are on the lead', $lead['details_list'][0]['label'], 'Message');
check('CEO and ops told', in_array('School price quote: Mrs Bello', notes_for('ceo'), true) && in_array('School price quote: Mrs Bello', notes_for('ops'), true));
check('Finance not told about enquiries', !notes_for('fin'));
same('a resend is ignored', $send(['source' => 'pricing:7', 'form' => 'pricing', 'organisation' => 'Bright Stars School'] + $base)[1]['duplicate'] ?? null, true);
same('still one lead from it', (int) staff_value("SELECT COUNT(*) FROM crm_leads WHERE source_ref = 'pricing:7'"), 1);

$send(['source' => 'newsletter:1', 'form' => 'newsletter', 'email' => 'reader@example.test'] + $base);
staff_run("UPDATE website_submissions SET status = 'done' WHERE source_ref = 'newsletter:1'");
same('a newsletter address is not added twice', $send(['source' => 'newsletter:2', 'form' => 'newsletter', 'email' => 'Reader@example.test'] + $base)[1]['duplicate'] ?? null, true);
same('…but switched back on', staff_value("SELECT status FROM website_submissions WHERE source_ref = 'newsletter:1'"), 'new');

$cvGood = fake_upload('Ngozi CV.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
[$st] = $send(['source' => 'career:3', 'form' => 'career', 'name' => 'Ngozi Ade', 'email' => 'ngozi@example.test'] + $base, $cvGood);
$cv = staff_one("SELECT * FROM website_submissions WHERE source_ref = 'career:3'");
same('job application kept for Recruitment with its CV', [$st, $cv['area'], $cv['file_name'], $cv['lead_id']], [200, 'recruitment', 'Ngozi CV.pdf', null]);
check('the CV file is stored', $cv['file_stored'] && is_file(staff_files_dir() . '/' . $cv['file_stored']));
check('Welfare told about the job seeker', in_array('Job application: Ngozi Ade', notes_for('hr'), true));
$send(['source' => 'candidate:4', 'form' => 'candidate', 'name' => 'Bad File'] + $base, fake_upload('cv.exe', 'MZ binary'));
check('a bad CV is noted, the form kept', str_contains((string) staff_value("SELECT notes FROM website_submissions WHERE source_ref = 'candidate:4'"), 'not accepted'));
$send(['source' => 'contact:5', 'form' => 'contact', 'topic' => 'school', 'organisation' => 'Hope School', 'email' => 'hope@example.test'] + $base);
same('a contact message about schools is an enquiry', staff_value("SELECT area FROM website_submissions WHERE source_ref = 'contact:5'"), 'enquiries');
$send(['source' => 'contact:6', 'form' => 'contact', 'topic' => 'other', 'name' => 'Visitor', 'email' => 'v@example.test'] + $base);
same('other messages are general', staff_value("SELECT area FROM website_submissions WHERE source_ref = 'contact:6'"), 'general');
same('a support request', $send(['source' => 'support:8', 'form' => 'support', 'name' => 'Mr Okon', 'email' => 'okon@example.test'] + $base)[0], 200);

// Who sees what.
same('Welfare sees only job seekers', staff_web_areas_for($hr['roles']), ['recruitment']);
same('ops sees enquiries, support and general', staff_web_areas_for($ops['roles']), ['enquiries', 'support', 'general']);
same('ops counts', staff_web_counts($ops['roles']), ['enquiries' => 2, 'support' => 1, 'general' => 1]);
same('Welfare can’t open an enquiry', staff_web_submission($hr['roles'], $sub['id']), null);
check('Welfare can open the application', staff_web_submission($hr['roles'], $cv['id']) !== null);
// Job seekers move straight into Recruitment, so their forms are already dealt with here.
same('Welfare has no new forms waiting', staff_web_list($hr['roles']), []);
$welfareList = array_column(staff_web_list($hr['roles'], ['status' => 'all']), 'name');
sort($welfareList);
same('Welfare’s list', $welfareList, ['Bad File', 'Ngozi Ade']);
same('a filter can’t widen access', count(staff_web_list($hr['roles'], ['area' => 'enquiries', 'status' => 'all'])), 2);
same('status changed', staff_web_set_status($ops, $sub['id'], 'done', 'Lead created'), null);
same('Welfare can’t change an enquiry', staff_web_set_status($hr, $sub['id'], 'spam', ''), 'That form is no longer here.');
same('bad status refused', staff_web_set_status($ops, $sub['id'], 'gone', ''), 'Choose a status.');
same('done list', array_column(staff_web_list($ops['roles'], ['status' => 'done']), 'organisation'), ['Bright Stars School']);

// Course fees paid on the website.
$pay = ['kind' => 'payment', 'reference' => 'T123456789', 'amountKobo' => $N(45000), 'paidAt' => date('c'), 'name' => 'Chidi Obi', 'email' => 'chidi@example.test', 'course' => 'Python for teens', 'plan' => 'full', 'channel' => 'card'];
same('bad payment refused', $send(['amountKobo' => '45000'] + $pay)[0], 422);
$paystackBefore = staff_acct_balance_of('paystack');
staff_run('DELETE FROM notifications');
same('payment recorded', $send($pay), [200, ['ok' => true, 'duplicate' => false]]);
same('posted to Paystack', staff_acct_balance_of('paystack') - $paystackBefore, $N(45000));
$wp = staff_one("SELECT * FROM website_payments WHERE reference = 'T123456789'");
check('linked to its journal', (int) $wp['entry_id'] > 0 && $wp['note'] === null, $wp);
same('income in training', (int) staff_value('SELECT credit_kobo FROM acct_lines WHERE entry_id = ? AND credit_kobo > 0', [$wp['entry_id']]), $N(45000));
check('Finance told', in_array('Course fee received: ' . staff_naira($N(45000)), notes_for('fin'), true), notes_for('fin'));
same('the same payment again is ignored', $send($pay)[1]['duplicate'] ?? null, true);
same('posted once', staff_acct_balance_of('paystack') - $paystackBefore, $N(45000));
same('a payment before the books start is kept, not posted', $send(['reference' => 'OLD-1', 'paidAt' => '2025-06-01T10:00:00+01:00'] + $pay)[0], 200);
check('with a note', str_starts_with((string) staff_value("SELECT note FROM website_payments WHERE reference = 'OLD-1'"), 'Not posted'));

// ---- Every page renders --------------------------------------------------------------------------------
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    if (!(error_reporting() & $no) || str_contains($msg, 'headers already sent') || str_contains($msg, 'Cannot modify header')) {
        return true;
    }
    throw new ErrorException($msg . ' in ' . basename($file) . ':' . $line, 0, $no);
});
$render = function (callable $fn, array $args, array $get = []) {
    $_GET = $get;
    ob_start();
    try {
        $fn(...$args);
        return ob_get_clean();
    } catch (Throwable $e) {
        ob_end_clean();
        return 'ERROR ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    }
};
$openLead = staff_crm_save_lead($ops, null, ['kind' => 'organisation', 'organisation' => 'Delta Ventures', 'email' => 'hi@delta.test']);
staff_crm_log($ops, 'lead', $openLead, ['kind' => 'email', 'summary' => 'Sent the brochure', 'happened_on' => $today, 'follow_up_on' => $today]);
$pages = [
    'overview (CEO)' => ['staff_page_crm', [$ceo]],
    'overview (Finance)' => ['staff_page_crm', [$fin]],
    'leads' => ['staff_page_crm_leads', [$ops]],
    'leads: won' => ['staff_page_crm_leads', [$ops], ['stage' => 'won']],
    'new lead' => ['staff_page_crm_lead_new', [$ops]],
    'open lead with a quote' => ['staff_page_crm_lead', [$ops, $openLead], ['basis' => 'pupils', 'package' => 'basic', 'pupils' => '50']],
    'website lead' => ['staff_page_crm_lead', [$ceo, $lead['id']]],
    'won lead' => ['staff_page_crm_lead', [$fin, $grace]],
    'clients' => ['staff_page_crm_clients', [$fin]],
    'new client' => ['staff_page_crm_client_new', [$fin], ['invoice' => '1']],
    'school' => ['staff_page_crm_client', [$fin, $naz]],
    'school (ops)' => ['staff_page_crm_client', [$ops, $naz]],
    'individual' => ['staff_page_crm_client', [$ceo, $tolu]],
    'contracts (Finance)' => ['staff_page_crm_contracts', [$fin]],
    'terms (ops)' => ['staff_page_crm_contracts', [$ops]],
    'price guide' => ['staff_page_crm_prices', [$ops], ['basis' => 'fulltime', 'package' => 'premium', 'teachers' => '2', 'add_ons' => ['CBT setup']]],
    'edit prices' => ['staff_page_crm_prices_edit', [$ceo]],
    'website forms (ops)' => ['staff_page_crm_website', [$ops]],
    'website forms (Welfare)' => ['staff_page_crm_website', [$hr]],
    'website forms with payments (CEO)' => ['staff_page_crm_website', [$ceo], ['area' => 'community', 'status' => 'all']],
    'one website form' => ['staff_page_crm_website_one', [$hr, $cv['id']]],
];
foreach ($pages as $name => $spec) {
    $html = $render($spec[0], $spec[1], $spec[2] ?? []);
    check("page renders: $name", str_contains($html, '</html>') && !str_starts_with($html, 'ERROR'), mb_substr($html, 0, 300));
}
$html = $render('staff_page_crm_client', [$ops, $naz]);
check('ops doesn’t see invoices or money owed', !str_contains($html, 'Owes us'));
check('ops can’t change contracts', !str_contains($html, 'Add a contract'));
$html = $render('staff_page_crm_client', [$fin, $naz]);
check('Finance sees invoices and can add contracts', str_contains($html, 'Owes us') && str_contains($html, 'Add a contract'));
check('Finance can’t log calls', !str_contains($html, 'Add to the log'));
$html = $render('staff_page_crm_lead', [$ops, $openLead], ['basis' => 'pupils', 'package' => 'basic', 'pupils' => '50']);
check('the quote shows on the lead', str_contains($html, 'Use this as the lead’s value') && str_contains($html, staff_naira($N(450000))), mb_substr(strip_tags($html), 0, 200));
$html = $render('staff_page_crm_website', [$hr]);
check('Welfare sees no CRM tabs', !str_contains($html, '/clients/leads'));
check('Welfare doesn’t see enquiries', !str_contains($html, 'Bright Stars'));
$routes = array_column(array_map(fn ($r) => [$r[1], $r[3]], staff_app_routes()), 1, 0);
same('client pages need crm.read', $routes['#^/clients/([0-9a-f-]{36})$#'] ?? null, 'crm.read');
same('Finance can’t open a website form', str_contains($render('staff_page_crm_website_one', [$fin, $sub['id']]), 'Bright Stars'), false);
$html = $render('staff_page_crm', [$ceo]);
check('overview shows the follow-up and new lead', str_contains($html, 'Delta Ventures') && str_contains($html, 'Bright Stars School'));

// ---- The books still balance --------------------------------------------------------------------------
$tb = staff_acct_trial_balance($today);
same('trial balance balances', $tb['debits'], $tb['credits']);

echo ($failures ? "$failures FAILED, " : '') . "$passes passed" . PHP_EOL;
exit($failures ? 1 : 0);
