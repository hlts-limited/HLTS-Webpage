<?php
/**
 * Checks for staff app Stage 9b: teaching — schemes of work (pasted rows), term weeks, school
 * term dates, classes, timetables and their approval, class plans, teachers' daily records (what's
 * owed, putting it off, the weekly items, filing), the clock-out rule, and every page.
 *
 *   php tests/staff-teaching.php
 *
 * Command line only. Uses a throwaway SQLite database (deleted afterwards).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
foreach (glob($root . '/storage/test-staffteach-*.sqlite') ?: [] as $old) {
    @unlink($old);
}
$testDb = $root . '/storage/test-staffteach-' . bin2hex(random_bytes(4)) . '.sqlite';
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
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    if (!(error_reporting() & $no) || str_contains($msg, 'headers already sent') || str_contains($msg, 'Cannot modify header')) {
        return true;
    }
    throw new ErrorException($msg . ' in ' . basename($file) . ':' . $line, 0, $no);
});

function make_user(string $id, string $role, bool $withEmployee = true): void
{
    staff_insert('users', [
        'id' => $id, 'name' => ucfirst($id) . ' Adeyemi', 'email' => $id . '@example.test', 'username' => 'u-' . $id, 'display_username' => 'U-' . $id,
        'password_hash' => staff_hash_password('a long test password'), 'role' => $role, 'extra_roles' => null, 'active' => 1,
        'must_change_password' => 0, 'two_factor_enabled' => 0, 'school_id' => null, 'last_login_at' => null,
        'created_at' => staff_now(), 'updated_at' => staff_now(),
    ]);
    if ($withEmployee) {
        staff_insert('employees', [
            'id' => 'e-' . $id, 'employee_code' => 'HLTS-' . strtoupper($id), 'user_id' => $id, 'full_name' => ucfirst($id) . ' Adeyemi',
            'department' => 'Teaching', 'position' => 'Teacher', 'office_role' => 'staff', 'salary_kobo' => 15000000, 'hire_date' => '2025-01-06',
            'active' => 1, 'created_at' => staff_now(), 'updated_at' => staff_now(),
        ]);
    }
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
function status_of(string $id): string
{
    return (string) staff_value('SELECT status FROM tasks WHERE id = ?', [$id]);
}



make_user('ceo', 'ceo');
make_user('ops', 'ops_manager');
make_user('sup', 'supervisor');
make_user('sup2', 'supervisor');
make_user('bola', 'staff');
make_user('kemi', 'staff');
$ceo = actor('ceo'); $ops = actor('ops'); $sup = actor('sup'); $sup2 = actor('sup2'); $bola = actor('bola'); $kemi = actor('kemi');
$today = staff_fin_today();
$now = staff_now();
$d = fn (int $n) => date('Y-m-d', strtotime("$today $n days"));
$lastMon = date('Y-m-d', strtotime('monday last week', strtotime($today)));
$lastWed = date('Y-m-d', strtotime("$lastMon +2 days"));
staff_insert('clients', ['id' => 'c-ajah', 'kind' => 'school', 'name' => 'Ajah Academy', 'active' => 1, 'supervisor_user_id' => 'sup', 'created_at' => $now, 'updated_at' => $now]);
staff_insert('clients', ['id' => 'c-lekki', 'kind' => 'school', 'name' => 'Lekki College', 'active' => 1, 'supervisor_user_id' => 'sup2', 'created_at' => $now, 'updated_at' => $now]);
staff_insert('academic_terms', ['id' => 'term-1', 'name' => 'This term', 'start_date' => $d(-60), 'end_date' => $d(60), 'created_by' => 'ceo', 'created_at' => $now]);
staff_posting_add($ops, ['employee_id' => 'e-bola', 'client_id' => 'c-ajah', 'days' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'start_date' => $d(-60)]);

// ---- Menu and permissions --------------------------------------------------------------------------------
check('Teaching is open on the menu', !empty(array_column(staff_nav(), null, 'path')['/teaching']['ready']));
check('a supervisor uses term plans; a teacher doesn’t', staff_teach_plans_user($sup) && !staff_teach_plans_user($bola));
check('Ops can open any school; a supervisor only theirs', staff_teach_can_edit_school($ops, staff_one("SELECT * FROM clients WHERE id = 'c-lekki'"))
    && staff_teach_can_edit_school($sup, staff_one("SELECT * FROM clients WHERE id = 'c-ajah'")) && !staff_teach_can_edit_school($sup, staff_one("SELECT * FROM clients WHERE id = 'c-lekki'")));
same('the supervisor sees just Ajah', array_column(staff_teach_my_schools($sup), 'name'), ['Ajah Academy']);
same('Ops sees both', array_column(staff_teach_my_schools($ops), 'name'), ['Ajah Academy', 'Lekki College']);

// ---- Weeks of term --------------------------------------------------------------------------------------
same('Monday of a Wednesday', staff_teach_monday('2030-03-06'), '2030-03-04');
same('week 1 is the resumption week', staff_teach_term_week('2030-01-08', '2030-01-07'), 1);
same('third week', staff_teach_term_week('2030-01-25', '2030-01-07'), 3);
same('before resumption', staff_teach_term_week('2030-01-04', '2030-01-07'), null);
same('a break week has no number', staff_teach_term_week('2030-01-16', '2030-01-07', ['2030-01-14']), null);
same('the week after a break carries on', staff_teach_term_week('2030-01-22', '2030-01-07', ['2030-01-17']), 2);

// ---- Pasting a scheme -----------------------------------------------------------------------------------
same('needs a header', staff_teach_parse_rows("1\tComputers")['errors'], ['No header row found. The first row needs columns named Week and Topic.']);
same('needs a week column', staff_teach_parse_rows("Topic\nComputers")['errors'], ['No “Week” column found.']);
$p = staff_teach_parse_rows("Scheme of work JSS1\nWeek\tTopic\tSub-topics\tPractical\tProject\n1\tWhat is a computer\tDefinition; Parts of a computer\tIdentify parts\t\n\tHistory of computers\t- Abacus; • Charles Babbage\t\t\n2\tInput devices\tKeyboard; Mouse\t\tDraw a keyboard\nweek 3\tOutput devices\t\t\t");
same('rows read, header found below a title', count($p['items']), 4);
same('a blank week joins the week above', $p['items'][1]['week'], 1);
same('sub-topics split, bullets dropped', $p['items'][1]['subtopics'], ['Abacus', 'Charles Babbage']);
same('“week 3” is read', $p['items'][3]['week'], 3);
same('practical and project kept', [$p['items'][0]['practical'], $p['items'][2]['project']], ['Identify parts', 'Draw a keyboard']);
same('bad week number', staff_teach_parse_rows("Week,Topic\n25,Too late")['errors'], ['Row 2: week “25” is not a number from 1 to 20.']);
same('topic missing', staff_teach_parse_rows("Week,Topic\n2,")['errors'], ['Row 2: no topic.']);
$csv = staff_teach_parse_rows("Week,Topic,Sub-topics\n1,\"Files, folders\",\"Create; Rename\"");
same('CSV with quoted commas', [$csv['items'][0]['topic'], $csv['items'][0]['subtopics']], ['Files, folders', ['Create', 'Rename']]);

// ---- Schemes of work ------------------------------------------------------------------------------------
same('a name is needed', staff_teach_template_save($ops, null, ['title' => 'J', 'level' => 'JSS1'])['error'] ?? null, 'Give the plan a name, e.g. “JSS1 ICT”.');
same('a level is needed', staff_teach_template_save($ops, null, ['title' => 'JSS1 ICT'])['error'] ?? null, 'Which class level is it for, e.g. “JSS1”?');
$tpl = staff_teach_template_save($ops, null, ['title' => 'JSS1 ICT', 'level' => 'JSS1']);
check('scheme created', is_string($tpl));
$scheme = "Week\tTopic\tSub-topics\tPractical\tProject\n";
for ($w = 1; $w <= 12; $w++) {
    $scheme .= "$w\tTopic $w\tPart A; Part B\t" . ($w % 2 ? "Practical $w" : '') . "\t\n";
}
same('a bad paste saves nothing', staff_teach_save_items($ops, 'scheme_items', $tpl, "Week\tTopic\nx\tOops"), 'Nothing was saved. Row 2: week “x” is not a number from 1 to 20.');
same('the weeks saved', staff_teach_save_items($ops, 'scheme_items', $tpl, $scheme), null);
same('12 topics', count(staff_teach_template_items($tpl)), 12);
same('back to text for editing', explode("\n", staff_teach_items_text(staff_teach_template_items($tpl)))[1], "1\tTopic 1\tPart A; Part B\tPractical 1\t");
same('listed with weeks', [staff_teach_templates()[0]['weeks'], staff_teach_templates()[0]['items']], [12, 12]);

// ---- Term dates, classes, timetable ----------------------------------------------------------------------
$resumes = date('Y-m-d', strtotime("$lastMon -14 days"));
same('a real date', staff_teach_school_term_save($ops, 'c-ajah', 'term-1', 'soon', ''), 'Enter the date the school resumes.');
same('break weeks must be dates', staff_teach_school_term_save($ops, 'c-ajah', 'term-1', $resumes, 'midterm'), 'Break weeks are dates like 2027-02-15, separated by commas.');
same('term dates saved', staff_teach_school_term_save($ops, 'c-ajah', 'term-1', $resumes, ''), null);
same('a class needs a level', staff_teach_class_save($sup, 'c-ajah', null, ['name' => 'JSS1 Gold']), 'Which level is it, e.g. “JSS1”?');
same('JSS1 Gold', staff_teach_class_save($sup, 'c-ajah', null, ['name' => 'JSS1 Gold', 'level' => 'JSS1']), null);
same('JSS1 Blue', staff_teach_class_save($sup, 'c-ajah', null, ['name' => 'JSS1 Blue', 'level' => 'JSS1']), null);
same('JSS2 Gold', staff_teach_class_save($sup, 'c-ajah', null, ['name' => 'JSS2 Gold', 'level' => 'JSS2']), null);
same('no duplicate names', staff_teach_class_save($sup, 'c-ajah', null, ['name' => 'jss1 gold', 'level' => 'JSS1']), 'This school already has a class with that name.');
$cls = array_column(staff_teach_classes('c-ajah'), 'id', 'name');
same('Kemi isn’t posted here', staff_teach_slot_add($sup, 'c-ajah', ['class_id' => $cls['JSS1 Gold'], 'employee_id' => 'e-kemi', 'weekdays' => ['mon']]), 'Only staff posted to this school can be on its timetable. Post them first.');
same('a day is needed', staff_teach_slot_add($sup, 'c-ajah', ['class_id' => $cls['JSS1 Gold'], 'employee_id' => 'e-bola', 'weekdays' => []]), 'Tick the day or days.');
same('JSS1 Gold Mon and Wed', staff_teach_slot_add($sup, 'c-ajah', ['class_id' => $cls['JSS1 Gold'], 'employee_id' => 'e-bola', 'weekdays' => ['mon', 'wed'], 'period' => 'Period 2']), null);
same('JSS2 Gold Wed', staff_teach_slot_add($sup, 'c-ajah', ['class_id' => $cls['JSS2 Gold'], 'employee_id' => 'e-bola', 'weekdays' => ['wed'], 'period' => 'Period 4']), null);
same('not twice', staff_teach_slot_add($sup, 'c-ajah', ['class_id' => $cls['JSS2 Gold'], 'employee_id' => 'e-bola', 'weekdays' => ['wed'], 'period' => 'Period 4']), 'That lesson is already on the timetable.');
same('3 lessons, draft', [count(staff_teach_slots('c-ajah')), staff_teach_review('c-ajah')['status']], [3, 'draft']);
same('no records before approval', staff_teach_context('e-bola')['schools'], []);
$ajah = staff_one("SELECT * FROM clients WHERE id = 'c-ajah'");
same('Ops can’t approve a draft', staff_teach_review_timetable($ops, $ajah, true, ''), 'There’s no timetable waiting for approval at this school.');
same('sent', staff_teach_submit($sup, $ajah), null);
check('Ops is told', in_array('Timetable to approve: Ajah Academy', notes_for('ops'), true));
same('returning needs a note', staff_teach_review_timetable($ops, $ajah, false, ''), 'Say what needs changing.');
same('returned', staff_teach_review_timetable($ops, $ajah, false, 'Add JSS1 Blue'), null);
check('the supervisor is told', in_array('Timetable returned: Ajah Academy', notes_for('sup'), true));
same('sent again', staff_teach_submit($sup, $ajah), null);
same('approved', staff_teach_review_timetable($ops, $ajah, true, ''), null);
same('records start today', staff_teach_review('c-ajah')['records_from'], $today);
check('Bola is told records start', in_array('Daily teaching records start at Ajah Academy', notes_for('bola'), true));
same('a change goes back to draft but records continue', [staff_teach_class_save($sup, 'c-ajah', null, ['name' => 'JSS3 Gold', 'level' => 'JSS3']), staff_teach_review('c-ajah')['status'], staff_teach_review('c-ajah')['records_from']], [null, 'draft', $today]);
staff_teach_class_archive($sup, 'c-ajah', array_column(staff_teach_classes('c-ajah'), 'id', 'name')['JSS3 Gold']);
same('archived class gone from the list', count(staff_teach_classes('c-ajah')), 3);

// ---- Class plans ----------------------------------------------------------------------------------------
same('a scheme with no weeks can’t be copied', staff_teach_plan_assign($ops, $cls['JSS2 Gold'], 'term-1', staff_teach_template_save($ops, null, ['title' => 'JSS2 ICT', 'level' => 'JSS2']))['error'] ?? null, 'That master plan has no weeks yet. Fill it in first.');
$plan = staff_teach_plan_assign($ops, $cls['JSS1 Gold'], 'term-1', $tpl);
check('JSS1 Gold has a copy', is_string($plan) && count(staff_teach_plan_items($plan)) === 12);
same('copy to every JSS1 class: Blue copied, Gold kept', staff_teach_plan_assign_level($ops, $tpl, 'term-1'), [1, 1]);
same('adjust Gold’s copy only', staff_teach_save_items($ops, 'class_plan_items', $plan, "Week\tTopic\tSub-topics\tPractical\tProject\n1\tIntro\t\t\t\n2\tParts\t\tTake a PC apart\tPoster\n3\tKeyboarding\tHome row\t\t"), null);
same('the master is untouched', count(staff_teach_template_items($tpl)), 12);
same('school plans per class', count(staff_teach_school_plans('c-ajah', 'term-1')), 2);

// ---- What's owed ----------------------------------------------------------------------------------------
staff_run('UPDATE timetable_reviews SET records_from = ? WHERE client_id = ?', [date('Y-m-d', strtotime("$lastMon -7 days")), 'c-ajah']);
foreach ([$lastMon, $lastWed] as $day) {
    staff_insert('attendance', ['id' => staff_uuid(), 'employee_id' => 'e-bola', 'work_date' => $day, 'clock_in' => $day . ' 06:40:00', 'clock_out' => $day . ' 15:00:00', 'status' => 'present', 'created_at' => $now, 'updated_at' => $now]);
}
$ctx = staff_teach_context('e-bola');
same('owed: last Monday and Wednesday (clocked in, timetabled)', array_column($ctx['owed'], 'date'), [$lastMon, $lastWed]);
same('the week before wasn’t clocked in, so nothing owed', in_array(date('Y-m-d', strtotime("$lastMon -7 days")), array_column($ctx['owed'], 'date'), true), false);
check('2 earlier days owed: no more putting it off', !$ctx['can_skip']);
check('Wednesday is Bola’s last school day', staff_teach_is_last_day($lastWed, $ctx['weekdays']) && !staff_teach_is_last_day($lastMon, $ctx['weekdays']));
$week = staff_teach_term_week($lastMon, $resumes);
same('last week was week 3 of term', $week, 3);
$f = staff_teach_form('e-bola', $ctx, 'c-ajah', $lastMon);
same('Monday’s form: JSS1 Gold, Period 2', [array_column($f['lessons'], 'class_name'), $f['lessons'][0]['period']], [['JSS1 Gold'], 'Period 2']);
same('week 3 of Gold’s own plan', array_column($f['lessons'][0]['plan'], 'topic'), ['Keyboarding']);
same('weekly needs: assignment and notes (no practical in week 3)', $f['needs'][$cls['JSS1 Gold']], ['assignment', 'notes']);

// Teachers can't clock out until it's filed.
staff_att_clock($bola, 'in', null);
same('clock-out waits for the records', staff_att_clock($bola, 'out', null)['error'] ?? null, 'File your teaching record first, then clock out.');
$html = (function () use ($bola) { ob_start(); staff_page_home($bola); return ob_get_clean(); })();
check('the clock card says so', str_contains($html, 'File your teaching record'));

// ---- Filing ---------------------------------------------------------------------------------------------
$gold = $cls['JSS1 Gold'];
same('not owed', staff_teach_file($bola, 'c-ajah', $d(-200), ['lessons' => []])['error'] ?? null, 'That record was already filed or isn’t due. Refresh and try again.');
same('every timetabled class is needed', staff_teach_file($bola, 'c-ajah', $lastMon, ['lessons' => []])['error'] ?? null, 'Include JSS1 Gold. There are no classes in this record.');
same('say what was taught', staff_teach_file($bola, 'c-ajah', $lastMon, ['lessons' => [['class_id' => $gold, 'scheduled' => '1', 'taught' => '1']]])['error'] ?? null, 'JSS1 Gold: say what you taught.');
same('or why not', staff_teach_file($bola, 'c-ajah', $lastMon, ['lessons' => [['class_id' => $gold, 'scheduled' => '1', 'taught' => '0']]])['error'] ?? null, 'JSS1 Gold: say why the class wasn’t taught.');
same('a class from elsewhere is refused', staff_teach_file($bola, 'c-ajah', $lastMon, ['lessons' => [['class_id' => 'nope', 'taught' => '1']]])['error'] ?? null, 'One of the classes isn’t at this school.');
$mon = staff_teach_file($bola, 'c-ajah', $lastMon, ['note' => 'Projector was down.', 'lessons' => [
    ['class_id' => $gold, 'scheduled' => '1', 'period' => 'Period 2', 'taught' => '1', 'topics' => ['Keyboarding', 'Keyboarding: Home row'], 'topic_other' => "Typing game", 'done' => ['assignment']],
    ['class_id' => $cls['JSS1 Blue'], 'scheduled' => '0', 'taught' => '1', 'topic_other' => 'Covered for Kemi: files', 'done' => []],
]]);
check('Monday filed', is_string($mon), $mon);
$rec = staff_teach_record($mon);
same('filed late (after the day)', (int) $rec['late'], 1);
same('two lessons, the extra one marked', [count($rec['lessons']), (int) $rec['lessons'][1]['scheduled']], [2, 0]);
same('topics kept', $rec['lessons'][0]['topics'], ['Keyboarding', 'Keyboarding: Home row', 'Typing game']);
same('done kept', $rec['lessons'][0]['done'], ['assignment']);
same('can’t file Monday twice', staff_teach_file($bola, 'c-ajah', $lastMon, ['lessons' => []])['error'] ?? null, 'That record was already filed or isn’t due. Refresh and try again.');

// Wednesday is the last day of the week: anything outstanding needs a reason.
$ctx = staff_teach_context('e-bola');
$fw = staff_teach_form('e-bola', $ctx, 'c-ajah', $lastWed);
same('Wednesday: both classes', array_column($fw['lessons'], 'class_name'), ['JSS1 Gold', 'JSS2 Gold']);
same('assignment counts as done for Gold this week', $fw['done_before'][$gold], ['assignment']);
$wed = ['lessons' => [
    ['class_id' => $gold, 'scheduled' => '1', 'taught' => '1', 'topics' => ['Keyboarding']],
    ['class_id' => $cls['JSS2 Gold'], 'scheduled' => '1', 'taught' => '0', 'reason' => 'Exams'],
]];
same('outstanding items need a reason', staff_teach_file($bola, 'c-ajah', $lastWed, $wed)['error'] ?? null,
    'JSS1 Gold: lesson notes marked is still outstanding this week. Say why. JSS2 Gold: assignment given is still outstanding this week. Say why. JSS2 Gold: lesson notes marked is still outstanding this week. Say why.');
$wed['lessons'][0]['reasons'] = ['notes' => 'Books collected Friday'];
$wed['lessons'][1]['reasons'] = ['assignment' => 'Exams week', 'notes' => 'Exams week'];
$w = staff_teach_file($bola, 'c-ajah', $lastWed, $wed);
check('Wednesday filed with reasons', is_string($w), $w);
same('reasons kept', staff_teach_record($w)['lessons'][0]['reasons'], ['notes' => 'Books collected Friday']);

$ctx = staff_teach_context('e-bola');
if ($ctx['today_owed']) {
    $ft = staff_teach_form('e-bola', $ctx, 'c-ajah', $today);
    $lessons = [];
    foreach ($ft['lessons'] as $l) {
        $lessons[] = ['class_id' => $l['class_id'], 'scheduled' => '1', 'taught' => '0', 'reason' => 'Assembly', 'reasons' => ['assignment' => 'x', 'notes' => 'x', 'practical' => 'x', 'project' => 'x']];
    }
    check('today’s record filed', is_string(staff_teach_file($bola, 'c-ajah', $today, ['lessons' => $lessons])));
}
check('now Bola can clock out', isset(staff_att_clock($bola, 'out', null)['ok']));

// ---- Who sees records -----------------------------------------------------------------------------------
$rec = staff_teach_record($mon);
check('Bola, her supervisor and Ops see it; Kemi and the other supervisor don’t',
    staff_teach_can_see_record($bola, $rec) && staff_teach_can_see_record($sup, $rec) && staff_teach_can_see_record($ops, $rec)
    && !staff_teach_can_see_record($kemi, $rec) && !staff_teach_can_see_record($sup2, $rec));
same('records at Ajah', count(staff_teach_records(['client' => 'c-ajah'])), 2 + ($ctx['today_owed'] ? 1 : 0));

// ---- Every page renders --------------------------------------------------------------------------------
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
$_SERVER['REQUEST_URI'] = '/teaching';
// Owe one more day so the form renders.
$extraDay = date('Y-m-d', strtotime("$lastMon -7 days"));
staff_insert('attendance', ['id' => staff_uuid(), 'employee_id' => 'e-bola', 'work_date' => $extraDay, 'clock_in' => $extraDay . ' 06:40:00', 'status' => 'present', 'created_at' => $now, 'updated_at' => $now]);
$pages = [
    'teaching (teacher owing a record)' => ['staff_page_teaching', [$bola]],
    'teaching (not on a timetable)' => ['staff_page_teaching', [$kemi]],
    'teaching (supervisor)' => ['staff_page_teaching', [$sup]],
    'one record (teacher)' => ['staff_page_teaching_record', [$bola, $mon]],
    'one record (supervisor)' => ['staff_page_teaching_record', [$sup, $w]],
    'records' => ['staff_page_teaching_records', [$sup]],
    'term plans (Ops)' => ['staff_page_teaching_schools', [$ops]],
    'term plans (supervisor)' => ['staff_page_teaching_schools', [$sup], ['term' => 'term-1']],
    'a school (supervisor)' => ['staff_page_teaching_school', [$sup, 'c-ajah']],
    'a school (Ops)' => ['staff_page_teaching_school', [$ops, 'c-ajah']],
    'schemes' => ['staff_page_teaching_plans', [$ops]],
    'one scheme' => ['staff_page_teaching_plan', [$ops, $tpl]],
    'a class plan (Ops)' => ['staff_page_teaching_class_plan', [$ops, $plan]],
    'a class plan (supervisor)' => ['staff_page_teaching_class_plan', [$sup, $plan]],
    'home (teacher)' => ['staff_page_home', [$bola]],
];
foreach ($pages as $name => $spec) {
    $html = $render($spec[0], $spec[1], $spec[2] ?? []);
    check("page renders: $name", str_contains($html, '</html>') && !str_starts_with($html, 'ERROR'), mb_substr($html, 0, 300));
}
$html = $render('staff_page_teaching', [$bola]);
check('the owed form shows the week’s plan', str_contains($html, 'File record') && str_contains($html, 'JSS1 Gold'));
$html = $render('staff_page_teaching_record', [$kemi, $mon]);
check('Kemi can’t open Bola’s record', !str_contains($html, 'Projector was down'));
$html = $render('staff_page_teaching_school', [$sup, 'c-lekki']);
check('a supervisor can’t open another school', !str_contains($html, 'Lekki College</'));
$html = $render('staff_page_teaching_school', [$sup, 'c-ajah']);
check('the supervisor can add lessons but not copy plans', str_contains($html, 'Add lesson') && !str_contains($html, 'Copy plan'));
$html = $render('staff_page_teaching', [$bola]);
check('no manager tabs for a teacher', !str_contains($html, '/teaching/schools"'));

echo ($failures ? "$failures FAILED, " : '') . "$passes passed" . PHP_EOL;
exit($failures ? 1 : 0);
