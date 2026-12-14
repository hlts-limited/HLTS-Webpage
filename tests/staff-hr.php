<?php
/**
 * Checks for staff app Stage 2: HR (records, sign-ins, documents, salary accounts) and Messages.
 *
 *   php tests/staff-hr.php
 *
 * Command line only. Uses a throwaway SQLite database and file folder (deleted afterwards).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$testDb = $root . '/storage/test-staffhr-' . bin2hex(random_bytes(4)) . '.sqlite';
foreach (glob($root . '/storage/test-staffhr-*.sqlite') ?: [] as $old) {
    @unlink($old);
}
putenv('HLTS_TEST_STAFF_SQLITE=' . $testDb);
$scratch = sys_get_temp_dir() . '/hlts-staffhr-' . bin2hex(random_bytes(4));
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
$ops = actor('ops');

// ---- Money, dates, ids ------------------------------------------------------------------------
same('naira from kobo', staff_naira(8500000), '₦85,000');
same('parse naira with commas', staff_parse_naira('1,250,000.5'), 125000050);
same('reject non-money', staff_parse_naira('12abc'), null);
same('date check', staff_parse_date('2026-02-30'), null);
check('uuid format', staff_is_uuid(staff_uuid()));

// ---- Bank checks ------------------------------------------------------------------------------
$base = '012345678';
$weights = [3, 7, 3, 3, 7, 3, 3, 7, 3, 3, 7, 3];
$sum = 0;
foreach (str_split('058' . $base) as $i => $d) {
    $sum += (int) $d * $weights[$i];
}
$good = $base . ((10 - $sum % 10) % 10);
same('NUBAN: right check digit passes', staff_nuban_check('058', $good), true);
same('NUBAN: wrong check digit fails', staff_nuban_check('058', $base . ((((10 - $sum % 10) % 10) + 1) % 10)), false);
same('NUBAN: fintech banks can\'t be checked offline', staff_nuban_check('999992', $good), null);
same('NUBAN: 9 digits fails', staff_nuban_check('058', '123456789'), false);
check('names match with two names in common', staff_names_match('Amaka Grace Okafor', 'OKAFOR AMAKA'));
check('names don\'t match a stranger', !staff_names_match('Amaka Okafor', 'John Bello'));

// ---- Staff records --------------------------------------------------------------------------------
[$v, $err] = staff_employee_input(['full_name' => 'Amaka Okafor', 'email' => 'AMAKA@example.test', 'salary' => '85,000'], true);
same('input ok', $err, null);
same('email lower-cased', $v['email'], 'amaka@example.test');
same('salary in kobo', $v['salary_kobo'], 8500000);
[$v2] = staff_employee_input(['full_name' => 'Amaka Okafor', 'salary' => '999999'], false);
check('salary ignored without permission', !array_key_exists('salary_kobo', $v2));
same('bad email refused', staff_employee_input(['full_name' => 'X Person', 'email' => 'nope'], false)[1], 'That email address doesn’t look right.');
$amakaEmp = staff_create_employee($v, $hr);
same('first code', staff_employee($amakaEmp)['employee_code'], 'HLTS-001');
staff_run('UPDATE employees SET user_id = ? WHERE id = ?', ['amaka', $amakaEmp]);
same('duplicate email refused', staff_employee_input(['full_name' => 'Someone Else', 'email' => 'amaka@example.test'], false)[1], 'Another staff record already uses that email.');
[$vt] = staff_employee_input(['full_name' => 'Tunde Bello', 'email' => 'tunde@example.test'], false);
$tundeEmp = staff_create_employee($vt, $hr);
same('codes go up', staff_employee($tundeEmp)['employee_code'], 'HLTS-002');
staff_run('UPDATE employees SET user_id = ? WHERE id = ?', ['tunde', $tundeEmp]);
[$vn] = staff_employee_input(['full_name' => 'Ngozi New', 'email' => 'ngozi@example.test'], false);
$newEmp = staff_create_employee($vn, $hr);
[$vf] = staff_employee_input(['full_name' => 'Fin Okafor', 'email' => 'fin@example.test'], false);
$finEmp = staff_create_employee($vf, $hr);
staff_run('UPDATE employees SET user_id = ? WHERE id = ?', ['fin', $finEmp]);

staff_update_employee(staff_employee($amakaEmp), ['full_name' => 'Amaka G. Okafor'] + $v, $hr);
same('renaming the record renames the sign-in', staff_find_user('amaka')['name'], 'Amaka G. Okafor');
$list = staff_employee_list('', '', 'active');
same('list shows everyone active', count($list), 4);
same('missing documents listed', staff_employee_list('ngozi')[0]['missing_docs'], STAFF_REQUIRED_DOCS);
same('search by code', count(staff_employee_list('hlts-002')), 1);

// ---- Sign-ins -------------------------------------------------------------------------------------
$res = staff_create_account(staff_employee($newEmp), 'ceo', $hr);
same('Welfare can\'t hand out the CEO role', $res['error'] ?? null, 'Only the CEO can give this role.');
$res = staff_create_account(staff_employee($newEmp), 'supervisor', $hr);
check('sign-in created with a temporary password', isset($res['password']) && strlen($res['password']) >= 10);
$newUser = staff_find_user(staff_employee($newEmp)['user_id']);
same('sign-in uses the staff code', $newUser['username'], 'hlts-003');
same('must choose own password', (int) $newUser['must_change_password'], 1);
check('temporary password works', password_verify($res['password'], $newUser['password_hash']));
same('no second sign-in', staff_create_account(staff_employee($newEmp), 'staff', $hr)['error'] ?? null, 'This person already has a sign-in.');

same('only the CEO changes roles', staff_change_role($newUser, 'ops_manager', [], $hr), 'Only the CEO can change roles.');
same('nobody changes their own role', staff_change_role(staff_find_user('ceo'), 'staff', [], $ceo), 'You can’t change your own role.');
same('CEO changes a role', staff_change_role($newUser, 'ops_manager', ['community_leader', 'ops_manager', 'wizard'], $ceo), null);
same('extra roles cleaned', json_decode(staff_find_user($newUser['id'])['extra_roles'], true), ['community_leader']);

check('Welfare can\'t reset Finance', isset(staff_reset_password(staff_find_user('fin'), $hr)['error']));
check('Ops can\'t reset passwords', isset(staff_reset_password(staff_find_user('amaka'), $ops)['error']));
$reset = staff_reset_password(staff_find_user('amaka'), $hr);
check('Welfare resets a teacher', isset($reset['password']) && (int) staff_find_user('amaka')['must_change_password'] === 1);
same('can\'t switch yourself off', staff_set_account_active(staff_find_user('hr'), false, $hr), 'You can’t switch off your own sign-in.');
staff_insert('sessions', ['id' => str_repeat('a', 64), 'user_id' => 'tunde', 'created_at' => staff_now(), 'last_seen_at' => staff_now(), 'expires_at' => staff_now(600), 'verified_at' => staff_now(), 'method' => 'password', 'ip' => null, 'user_agent' => null]);
same('switch off a sign-in', staff_set_account_active(staff_find_user('tunde'), false, $hr), null);
same('switching off signs them out', staff_value('SELECT COUNT(*) FROM sessions WHERE user_id = ?', ['tunde']), 0);
staff_set_account_active(staff_find_user('tunde'), true, $hr);

// ---- Documents --------------------------------------------------------------------------------------
$pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
$png = "\x89PNG\r\n\x1A\n" . str_repeat("\0", 40);
same('PDF recognised', staff_sniff_file(fake_upload('a.pdf', $pdf)['tmp_name'], STAFF_DOC_TYPES), ['application/pdf', 'pdf']);
same('a script renamed .pdf is refused', staff_sniff_file(fake_upload('cv.pdf', '<?php system($_GET[1]);')['tmp_name'], STAFF_DOC_TYPES), null);
same('an image is refused in chat', staff_sniff_file(fake_upload('x.png', $png)['tmp_name'], STAFF_CHAT_FILE_TYPES), null);
same('an empty file is refused', staff_sniff_file(fake_upload('x.pdf', '')['tmp_name'], STAFF_DOC_TYPES), null);
$big = fake_upload('big.pdf', $pdf . str_repeat('x', STAFF_DOC_MAX_BYTES));
same('too big refused', staff_store_upload($big, STAFF_DOC_TYPES, STAFF_DOC_MAX_BYTES)['error'] ?? null, 'That file is too big. The limit is 4 MB.');

$amaka = actor('amaka');
same('staff upload their own CV', staff_add_document(staff_employee($amakaEmp), 'cv', '', null, fake_upload('My CV.pdf', $pdf), $amaka), null);
$doc = staff_one('SELECT * FROM employee_documents WHERE employee_id = ?', [$amakaEmp]);
same('title defaults to the kind', $doc['title'], 'CV / résumé');
check('file stored outside the web folder', is_file(STORAGE_DIR . '/staff-files/' . $doc['stored_name']) && !str_contains(realpath(STORAGE_DIR), realpath($root . '/staff')));
check('Welfare told about it', (bool) staff_value("SELECT 1 FROM notifications WHERE user_id = 'hr' AND href = '/hr/documents'"));
check('owner can open it', staff_can_open_document($amaka, $doc, staff_employee($amakaEmp)));
check('another teacher can\'t open it', !staff_can_open_document(actor('tunde'), $doc, staff_employee($amakaEmp)));
check('Finance can\'t open staff documents', !staff_can_open_document($fin, $doc, staff_employee($amakaEmp)));
check('Welfare can open it', staff_can_open_document($hr, $doc, staff_employee($amakaEmp)));
same('sending back needs a reason', staff_review_document($doc, false, '', $hr), 'Say why, so the person can send the right document.');
same('staff can\'t review', staff_review_document($doc, true, '', $amaka), 'You can’t review documents.');
same('Welfare accepts', staff_review_document($doc, true, '', $hr), null);
same('reviewed once only', staff_review_document(staff_one('SELECT * FROM employee_documents WHERE id = ?', [$doc['id']]), true, '', $ceo), 'This document has already been reviewed.');
check('owner told it was accepted', (bool) staff_value("SELECT 1 FROM notifications WHERE user_id = 'amaka' AND title = 'Document accepted'"));
same('owner can\'t remove an accepted document', staff_remove_document(staff_one('SELECT * FROM employee_documents WHERE id = ?', [$doc['id']]), staff_employee($amakaEmp), $amaka), 'You can’t remove this document.');
staff_add_document(staff_employee($finEmp), 'valid_id', 'NIN', null, fake_upload('nin.pdf', $pdf), $fin);
$finDoc = staff_one("SELECT * FROM employee_documents WHERE employee_id = ?", [$finEmp]);
staff_run("UPDATE users SET extra_roles = '[\"welfare_hr\"]' WHERE id = 'fin'");
same('nobody reviews their own document', staff_review_document($finDoc, true, '', actor('fin')), 'Someone else has to review your own documents.');
staff_run("UPDATE users SET extra_roles = NULL WHERE id = 'fin'");
$stored = $finDoc['stored_name'];
same('HR removes a document', staff_remove_document($finDoc, staff_employee($finEmp), $hr), null);
check('removed file is deleted', !is_file(STORAGE_DIR . '/staff-files/' . $stored));

// ---- Profile photos ----------------------------------------------------------------------------------
$amakaRow = staff_employee($amakaEmp);
same('no photo yet: initials', staff_avatar_for_user('amaka', 'Amaka G. Okafor'), '<span class="avatar" aria-hidden="true">AG</span>');
same('another teacher can\'t change her photo', staff_set_photo(actor('tunde'), $amakaRow, fake_upload('me.png', $png)), 'You can only change your own photo.');
same('only photos', staff_set_photo($amaka, $amakaRow, fake_upload('me.png', $pdf)), 'Please use a JPG, PNG or WebP photo.');
same('not too big', staff_set_photo($amaka, $amakaRow, fake_upload('me.png', $png . str_repeat("\0", STAFF_PHOTO_MAX_BYTES))), 'That photo is too large. Please choose a smaller one.');
same('she sets her own photo', staff_set_photo($amaka, $amakaRow, fake_upload('me.png', $png)), null);
$firstPhoto = staff_employee($amakaEmp)['photo_name'];
$url = staff_photo_url_for_user('amaka');
check('photo shown wherever she appears', is_string($url) && str_starts_with($url, '/photos/' . $amakaEmp . '?v=') && str_contains(staff_avatar_for_user('amaka', 'Amaka'), '<img src="' . $url));
same('same photo by staff record', staff_photo_url_for_employee($amakaEmp), $url);
same('HR can change it too', staff_set_photo($hr, staff_employee($amakaEmp), fake_upload('new.png', $png)), null);
check('the old file is removed', !is_file(staff_files_dir() . '/' . $firstPhoto));
check('a new photo gets a new address (so phones refresh it)', staff_photo_url_for_user('amaka') !== $url);
check('changes are logged', (int) staff_value("SELECT COUNT(*) FROM audit_log WHERE action = 'employee.photo_changed'") === 2);
$second = staff_employee($amakaEmp)['photo_name'];
same('remove it', staff_remove_photo($amaka, staff_employee($amakaEmp)), null);
check('removed: file gone, initials back', !is_file(staff_files_dir() . '/' . $second) && staff_photo_url_for_user('amaka') === null);
staff_set_photo($amaka, staff_employee($amakaEmp), fake_upload('me.png', $png));
check('photo route is signed-in only', in_array(['GET', '#^/photos/([0-9a-f-]{36})$#', 'staff_page_photo', null], staff_app_routes(), true));

// ---- Salary accounts -----------------------------------------------------------------------------
$amaka = actor('amaka');
$req = staff_request_bank_change(staff_employee($amakaEmp), ['bank_code' => '058', 'account_number' => $base . ((((10 - $sum % 10) % 10) + 1) % 10), 'account_name' => 'Okafor Amaka'], $amaka);
check('a failing check digit asks to confirm', !empty($req['check']));
$req = staff_request_bank_change(staff_employee($amakaEmp), ['bank_code' => '058', 'account_number' => $good, 'account_name' => 'Okafor Amaka Grace'], $amaka);
same('request sent', $req, ['ok' => true]);
$row = staff_one("SELECT * FROM bank_change_requests WHERE employee_id = ? AND status = 'pending'", [$amakaEmp]);
check('account number stored encrypted', !str_contains(json_encode($row), $good) && staff_decrypt($row['account_number_enc']) === $good);
same('pay record unchanged until verified', staff_employee($amakaEmp)['bank_verified_at'], null);
check('Finance told', (bool) staff_value("SELECT 1 FROM notifications WHERE user_id = 'fin' AND href = '/hr/bank'"));
staff_request_bank_change(staff_employee($amakaEmp), ['bank_code' => 'other', 'other_bank' => 'Small MFB', 'account_number' => '1234567890', 'account_name' => 'Amaka Okafor'], $amaka);
same('a new request replaces the old one', (int) staff_value("SELECT COUNT(*) FROM bank_change_requests WHERE employee_id = ? AND status = 'pending'", [$amakaEmp]), 1);
$pending = staff_pending_bank_requests()[0];
same('Finance sees the full number to check', $pending['account_number'], '1234567890');
same('only Finance or the CEO verify', staff_review_bank_change($pending['id'], true, '', $hr), 'Only Finance or the CEO can verify bank details.');
same('declining needs a reason', staff_review_bank_change($pending['id'], false, '', $fin), 'Say why, so the staff member can correct it.');
same('Finance verifies', staff_review_bank_change($pending['id'], true, '', $fin), null);
$emp = staff_employee($amakaEmp);
check('verified details copied to the record', $emp['bank_last4'] === '7890' && $emp['bank_verified_at'] !== null && staff_decrypt($emp['bank_name_enc']) === 'Small MFB');
same('can\'t verify twice', staff_review_bank_change($pending['id'], true, '', $ceo), 'This change has already been handled.');
staff_request_bank_change(staff_employee($finEmp), ['bank_code' => '058', 'account_number' => $good, 'account_name' => 'Fin Okafor'], $fin);
$own = staff_one("SELECT id FROM bank_change_requests WHERE employee_id = ? AND status = 'pending'", [$finEmp]);
same('Finance can\'t verify their own account', staff_review_bank_change($own['id'], true, '', $fin), 'Someone else has to verify your own bank details.');
same('the CEO can', staff_review_bank_change($own['id'], true, '', $ceo), null);

// ---- Exits --------------------------------------------------------------------------------------
staff_set_employee_exit(staff_employee($tundeEmp), '2026-12-31', 'resigned_notice', $hr);
check('exit switches off the sign-in', (int) staff_find_user('tunde')['active'] === 0 && (int) staff_employee($tundeEmp)['active'] === 0);
same('left staff drop off the active list', count(staff_employee_list('tunde', '', 'active')), 0);
staff_set_employee_exit(staff_employee($tundeEmp), null, null, $hr);
staff_run("UPDATE users SET active = 1 WHERE id = 'tunde'");

// ---- Messages -------------------------------------------------------------------------------------
$chat = staff_direct_conversation('amaka', 'tunde');
check('direct chat made', is_string($chat) && staff_is_uuid($chat));
same('the same pair gets the same chat', staff_direct_conversation('tunde', 'amaka'), $chat);
same('no chat with yourself', staff_direct_conversation('amaka', 'amaka'), null);
$m1 = staff_send_message($chat, 'amaka', "Hello Tunde\nSee you at 9", null);
check('message sent', is_int($m1));
same('outsiders can\'t send', staff_send_message($chat, 'ops', 'hi', null), ['error' => 'You aren’t in this chat.']);
same('empty message refused', staff_send_message($chat, 'amaka', '   ', null), ['error' => 'Write a message or attach a document.']);
same('unread for Tunde', staff_unread_total('tunde'), 1);
same('nothing unread for the sender', staff_unread_total('amaka'), 0);
staff_mark_read($chat, 'tunde');
same('read clears it', staff_unread_total('tunde'), 0);

$csv = fake_upload('timetable.csv', "day,period\nMon,1\n");
$m2 = staff_send_message($chat, 'tunde', '', $csv);
$f = staff_one('SELECT * FROM message_files WHERE message_id = ?', [$m2]);
same('CSV kept as CSV', [$f['content_type'], $f['original_name']], ['text/csv', 'timetable.csv']);
check('members can download it', staff_can_open_chat_file($f, 'amaka'));
check('others can\'t', !staff_can_open_chat_file($f, 'ops'));
same('photos refused in chat', staff_send_message($chat, 'tunde', 'pic', fake_upload('me.png', $png))['error'] ?? null, 'That kind of file isn’t allowed here. Allowed: PDF, DOCX, XLSX, PPTX, CSV, TXT.');
same('PDF over 2 MB refused', staff_send_message($chat, 'tunde', '', fake_upload('a.pdf', $pdf . str_repeat('x', 2000001)))['error'] ?? null, 'That file is too big. The limit is 2 MB.');
/** A minimal zip (stored, no compression), built by hand so the check works with or without PHP's zip add-on. */
function tiny_zip(array $names): string
{
    $out = '';
    $central = '';
    foreach ($names as $name) {
        $data = '<x/>';
        $crc = crc32($data);
        $offset = strlen($out);
        $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, strlen($data), strlen($data), strlen($name), 0) . $name . $data;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0, $crc, strlen($data), strlen($data), strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
    }
    return $out . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($names), count($names), strlen($central), strlen($out), 0);
}
same('Word file recognised', staff_sniff_file(fake_upload('a.docx', tiny_zip(['[Content_Types].xml', 'word/document.xml']))['tmp_name'], STAFF_CHAT_FILE_TYPES)[1] ?? null, 'docx');
same('PowerPoint recognised', staff_sniff_file(fake_upload('a.pptx', tiny_zip(['[Content_Types].xml', 'ppt/presentation.xml']))['tmp_name'], STAFF_CHAT_FILE_TYPES)[1] ?? null, 'pptx');
same('Excel with macros refused', staff_sniff_file(fake_upload('a.xlsx', tiny_zip(['[Content_Types].xml', 'xl/workbook.xml', 'xl/vbaProject.bin']))['tmp_name'], STAFF_CHAT_FILE_TYPES), null);
same('a plain zip refused', staff_sniff_file(fake_upload('a.docx', tiny_zip(['secret.exe']))['tmp_name'], STAFF_CHAT_FILE_TYPES), null);
$m3 = staff_send_message($chat, 'amaka', 'Lesson plan attached', fake_upload('Plan week 3.docx', tiny_zip(['[Content_Types].xml', 'word/document.xml'])));
check('a Word document sends', is_int($m3), $m3);

same('can\'t delete someone else\'s message', staff_delete_message($m1, 'tunde'), 'You can only delete your own messages.');
same('delete your own', staff_delete_message($m2, 'tunde'), null);
check('deleted file is gone', !is_file(STORAGE_DIR . '/staff-files/' . $f['stored_name']) && !staff_one('SELECT id FROM message_files WHERE id = ?', [$f['id']]));

$group = staff_create_group('amaka', 'Lekki team', ['tunde', 'ops', 'nobody']);
check('group made', is_string($group));
same('group members', array_column(staff_conversation_members($group), 'id'), ['amaka', 'ops', 'tunde']);
same('a group needs a name', staff_create_group('amaka', ' ', ['tunde']), ['error' => 'Give the group a name.']);
staff_send_message($group, 'amaka', 'Before Sup joined', null);
same('only the admin adds people', staff_add_group_members(staff_one('SELECT * FROM conversations WHERE id = ?', [$group]), 'tunde', ['sup']), 'Only the group’s admin can add people.');
same('admin adds someone', staff_add_group_members(staff_one('SELECT * FROM conversations WHERE id = ?', [$group]), 'amaka', ['sup']), null);
$supSees = array_column(staff_conversation_messages($group, (int) staff_membership($group, 'sup')['first_visible_id']), 'body');
check('new members don\'t see earlier messages', !in_array('Before Sup joined', $supSees, true) && in_array('Amaka G. Okafor added Sup Okafor.', $supSees, true), $supSees);
same('leaving works', staff_leave_group(staff_one('SELECT * FROM conversations WHERE id = ?', [$group]), 'amaka'), null);
check('admin passes on when the admin leaves', (bool) staff_value('SELECT 1 FROM conversation_members WHERE conversation_id = ? AND is_admin = 1 AND left_at IS NULL', [$group]));
same('people who left can\'t send', staff_send_message($group, 'amaka', 'hi', null), ['error' => 'You aren’t in this chat.']);
$direct = array_values(array_filter(staff_my_conversations('tunde'), fn ($c) => $c['kind'] === 'direct'));
same('chat list title for a direct chat is the other person', $direct[0]['title'] ?? null, 'Amaka G. Okafor');

// ---- Ticks, replies, forwarding --------------------------------------------------------------------
$t1 = staff_send_message($chat, 'amaka', 'Did you get the timetable?', null);
same('just sent: no ticks from Tunde yet', staff_receipt_marks($chat, 'amaka')[1] < $t1, true);
check('not delivered before Tunde\'s app checks in', staff_receipt_marks($chat, 'amaka')[0] < $t1);
staff_mark_delivered('tunde');
check('delivered once Tunde\'s app checks in', staff_receipt_marks($chat, 'amaka')[0] >= $t1);
check('still not read', staff_receipt_marks($chat, 'amaka')[1] < $t1);
staff_mark_read($chat, 'tunde');
check('read once Tunde opens the chat', staff_receipt_marks($chat, 'amaka')[1] >= $t1);
$t2 = staff_send_message($chat, 'tunde', 'Yes, got it', null, $t1);
$rows = staff_conversation_messages($chat, 0, $t1);
same('a reply points at the message', $rows[0]['reply']['body'] ?? null, 'Did you get the timetable?');
$bad = staff_send_message($chat, 'tunde', 'reply to a chat I\'m not in', null, (int) staff_value('SELECT MAX(id) FROM messages WHERE conversation_id = ?', [$group]));
same('replying to a message from another chat is ignored', staff_value('SELECT reply_to_id FROM messages WHERE id = ?', [$bad]), null);
$before = (int) staff_value('SELECT COUNT(*) FROM messages WHERE conversation_id = ?', [$group]);
same('forwarding into a chat you left is refused', staff_forward_messages([$t1], 'amaka', [$group], []), ['error' => 'Choose who to forward to.']);
same('forward to someone new makes the chat', staff_forward_messages([$t1, $m3], 'amaka', [], ['ops']), 1);
$opsChat = staff_direct_conversation('amaka', 'ops');
$fw = staff_conversation_messages($opsChat, 0);
check('forwarded copies are marked', count($fw) === 2 && (int) $fw[0]['forwarded'] === 1 && $fw[0]['sender_id'] === 'amaka', $fw);
same('forwarded in the original order', array_column($fw, 'body'), ['Lesson plan attached', 'Did you get the timetable?']);
check('the document is copied with it', count($fw[0]['files']) === 1 && is_file(staff_files_dir() . '/' . $fw[0]['files'][0]['stored_name']) && $fw[0]['files'][0]['stored_name'] !== staff_value('SELECT stored_name FROM message_files WHERE message_id = ?', [$m3]));
same('can\'t forward messages you can\'t see', staff_forward_messages([$t1], 'ops', [$opsChat], []), ['error' => 'Choose messages to forward.']);
same('group membership unchanged by forwarding', (int) staff_value('SELECT COUNT(*) FROM messages WHERE conversation_id = ?', [$group]), $before);
same('delete several: only your own go', staff_delete_messages([$t1, $t2], 'amaka'), 1);
check('Tunde\'s message stays', staff_value('SELECT deleted_at FROM messages WHERE id = ?', [$t2]) === null);
check('the forwarded copy stays when the original goes', staff_value('SELECT deleted_at FROM messages WHERE id = ?', [$fw[1]['id']]) === null);

check('chat lists know the other person (for the photo)', array_values(array_filter(staff_my_conversations('tunde'), fn ($c) => $c['kind'] === 'direct'))[0]['other_id'] === 'amaka');
check('a direct chat shows her photo', str_contains(staff_chat_avatar(['kind' => 'direct', 'title' => 'Amaka', 'other_id' => 'amaka']), '<img'));

// ---- Investigation -------------------------------------------------------------------------------
$ceoS = actor('ceo');
same('only the CEO investigates', staff_open_investigation($chat, $hr, 'A formal complaint was made about this.'), 'Only the CEO can open a chat for an investigation.');
same('a reason is required', staff_open_investigation($chat, $ceoS, 'because'), 'Write the reason for the investigation (at least a sentence).');
check('no access before opening', !staff_has_investigation_access($chat, 'ceo'));
same('CEO opens with a reason', staff_open_investigation($chat, $ceoS, 'Formal complaint HR-2026-04 about messages sent.'), null);
check('access for 24 hours', staff_has_investigation_access($chat, 'ceo'));
check('the chat is told', (bool) staff_value("SELECT 1 FROM messages WHERE conversation_id = ? AND sender_id IS NULL AND body LIKE '%formal investigation%'", [$chat]));
check('the reason is logged', (bool) staff_value("SELECT 1 FROM audit_log WHERE action = 'chat.investigation_opened' AND detail LIKE '%HR-2026-04%'"));
same('the CEO still can\'t send', staff_send_message($chat, 'ceo', 'hi', null), ['error' => 'You aren’t in this chat.']);
staff_run('UPDATE investigation_access SET expires_at = ?', [staff_now(-1)]);
check('access ends', !staff_has_investigation_access($chat, 'ceo'));

// ---- Routes and permissions -----------------------------------------------------------------------
foreach (staff_app_routes() as [$method, $pattern, $handler, $permission]) {
    check("route handler exists: $handler", function_exists($handler));
    check("route permission exists: $pattern", $permission === null || isset(staff_permissions()[$permission]));
}
check('teachers can\'t open HR', !staff_can(['staff'], 'employees.read'));
check('Finance can verify bank details', staff_can(['finance_officer'], 'bank.approve'));
check('everyone can use Messages', staff_can(['staff'], 'messages.use') && staff_can(['supervisor'], 'messages.use'));
check('the recent-password check', staff_recently_verified(['verified_at' => staff_now(-60)], 15) && !staff_recently_verified(['verified_at' => staff_now(-3600)], 15));

echo PHP_EOL . ($failures ? "$failures failed, $passes passed" : "All $passes checks passed") . PHP_EOL;
exit($failures ? 1 : 0);
