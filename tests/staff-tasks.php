<?php
/**
 * Checks for staff app Stage 8: tasks — setting tasks and keeping your own to-dos, who sees and
 * changes what, progress and notes, cancelling, reopening, excusing a deadline, repeating tasks,
 * reminders, the missed-task fine in payroll, and every page rendering.
 *
 *   php tests/staff-tasks.php
 *
 * Command line only. Uses a throwaway SQLite database (deleted afterwards).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
foreach (glob($root . '/storage/test-stafftask-*.sqlite') ?: [] as $old) {
    @unlink($old);
}
$testDb = $root . '/storage/test-stafftask-' . bin2hex(random_bytes(4)) . '.sqlite';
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
make_user('hr', 'welfare_hr');
make_user('fin', 'finance_officer');
make_user('bola', 'staff');
make_user('kemi', 'staff');
make_user('dev', 'developer', false);   // signs in, but isn't on the staff list
$ceo = actor('ceo');
$ops = actor('ops');
$sup = actor('sup');
$hr = actor('hr');
$fin = actor('fin');
$bola = actor('bola');
$kemi = actor('kemi');
$dev = actor('dev');
$today = staff_fin_today();
$day = fn (int $offset) => date('Y-m-d', strtotime("$today $offset days"));

// ---- Permissions ----------------------------------------------------------------------------------------
check('Tasks is on the menu now', STAFF_BUILT_STAGE >= 8 && in_array('/tasks', array_column(staff_nav_for($bola['roles']), 'path'), true));
check('everyone keeps tasks', staff_can($bola['roles'], 'tasks.self') && staff_can($fin['roles'], 'tasks.self'));
check('managers set tasks', staff_can($sup['roles'], 'tasks.assign') && staff_can($hr['roles'], 'tasks.assign') && staff_can($ops['roles'], 'tasks.assign'));
check('staff and Finance don’t', !staff_can($bola['roles'], 'tasks.assign') && !staff_can($fin['roles'], 'tasks.assign'));
check('the CEO and Ops see everyone’s', staff_can($ceo['roles'], 'tasks.readAll') && staff_can($ops['roles'], 'tasks.readAll') && !staff_can($sup['roles'], 'tasks.readAll'));
$routes = [];
foreach (staff_app_routes() as [$m, $pattern, , $perm]) {
    $routes["$m $pattern"] = $perm;
}
same('my tasks for everyone', $routes['GET #^/tasks$#'] ?? 'missing', 'tasks.self');
same('tasks I set: managers', $routes['GET #^/tasks/set$#'] ?? 'missing', 'tasks.assign');
same('everyone’s: CEO and Ops', $routes['GET #^/tasks/all$#'] ?? 'missing', 'tasks.readAll');
same('repeating: managers', $routes['GET #^/tasks/repeating$#'] ?? 'missing', 'tasks.assign');

// ---- Setting a task -------------------------------------------------------------------------------------
same('a title is needed', staff_task_create($sup, ['title' => 'x', 'assignee' => 'e-bola', 'due_on' => $day(3)])['error'] ?? null, 'Say what needs doing, e.g. “Send the Ajah replacement list”.');
same('a person is needed', staff_task_create($sup, ['title' => 'Mark JSS2 tests', 'assignee' => 'nobody', 'due_on' => $day(3)])['error'] ?? null, 'Choose who it’s for.');
same('a due date is needed for someone else', staff_task_create($sup, ['title' => 'Mark JSS2 tests', 'assignee' => 'e-bola'])['error'] ?? null, 'Give a due date so they know when it’s needed.');
same('not in the past', staff_task_create($sup, ['title' => 'Mark JSS2 tests', 'assignee' => 'e-bola', 'due_on' => $day(-1)])['error'] ?? null, 'That date has passed.');
same('a real date', staff_task_create($sup, ['title' => 'Mark JSS2 tests', 'assignee' => 'e-bola', 'due_on' => '2027-02-30'])['error'] ?? null, 'Enter the due date as a date.');
same('a known priority', staff_task_create($sup, ['title' => 'Mark JSS2 tests', 'assignee' => 'e-bola', 'due_on' => $day(3), 'priority' => 'urgent'])['error'] ?? null, 'Choose a priority.');
$t1 = staff_task_create($sup, ['title' => 'Mark JSS2 tests', 'assignee' => 'e-bola', 'due_on' => $day(3), 'priority' => 'high', 'description' => 'All three arms.', 'link' => '/teaching']);
check('task set', is_string($t1));
$t = staff_task($t1);
same('for Bola, set by the supervisor, not personal', [$t['assignee_name'], $t['created_by'], (int) $t['personal'], $t['status'], $t['from']], ['Bola Adeyemi', 'sup', 0, 'todo', 'From Sup Adeyemi']);
same('the link is kept', $t['link'], '/teaching');
same('a bad link is dropped', staff_task(staff_task_create($sup, ['title' => 'Check the link', 'assignee' => 'e-kemi', 'due_on' => $day(3), 'link' => 'https://evil.example/x']))['link'], null);
check('Bola is told', in_array('New task: Mark JSS2 tests', notes_for('bola'), true));
check('the supervisor isn’t told about their own task', notes_for('sup') === []);

// Staff can't set tasks for others: it becomes their own to-do.
$own = staff_task_create($bola, ['title' => 'Print the SS1 handouts', 'assignee' => 'e-kemi', 'due_on' => $day(2)]);
$o = staff_task($own);
same('a staff member’s task is a personal to-do for themselves', [$o['assignee_employee_id'], (int) $o['personal'], $o['from']], ['e-bola', 1, 'Your own']);
check('Kemi isn’t told', !in_array('New task: Print the SS1 handouts', notes_for('kemi'), true));
same('a to-do needs no date', is_string(staff_task_create($bola, ['title' => 'Call the bank'])), true);
same('someone not on the staff list can’t keep tasks', staff_task_create($dev, ['title' => 'Check the server'])['error'] ?? null, 'You aren’t on the staff list, so you can’t keep tasks for yourself here.');
$mgrTodo = staff_task_create($sup, ['title' => 'Plan next week', 'assignee' => 'me']);
same('a manager can choose “Just me”', (int) staff_task($mgrTodo)['personal'], 1);

// ---- Who sees what --------------------------------------------------------------------------------------
$see = fn (array $who, string $id) => staff_task_can_see($who, staff_task($id));
check('Bola sees hers', $see($bola, $t1));
check('the setter sees it', $see($sup, $t1));
check('the CEO and Ops see it', $see($ceo, $t1) && $see($ops, $t1));
check('Kemi and HR don’t', !$see($kemi, $t1) && !$see($hr, $t1));
check('nobody else sees a personal to-do, not even the CEO', $see($bola, $own) && !$see($ceo, $own) && !$see($ops, $own));
same('my list', array_column(staff_tasks($bola, ['view' => 'mine']), 'title'), ['Print the SS1 handouts', 'Mark JSS2 tests', 'Call the bank']);
same('tasks I set (no to-dos)', array_column(staff_tasks($sup, ['view' => 'set']), 'title'), ['Mark JSS2 tests', 'Check the link']);
check('everyone’s (CEO) leaves out others’ to-dos', !in_array('Print the SS1 handouts', array_column(staff_tasks($ceo, ['view' => 'all']), 'title'), true)
    && in_array('Mark JSS2 tests', array_column(staff_tasks($ceo, ['view' => 'all']), 'title'), true));
same('a supervisor asking for everyone’s just gets their own', array_column(staff_tasks($sup, ['view' => 'all']), 'title'), ['Plan next week']);
same('search', array_column(staff_tasks($ceo, ['view' => 'all', 'q' => 'jss2']), 'title'), ['Mark JSS2 tests']);
same('filter by person', count(staff_tasks($ceo, ['view' => 'all', 'person' => 'e-kemi'])), 1);
same('counts', array_intersect_key(staff_task_counts($bola), ['mine' => 1, 'mine_overdue' => 1]), ['mine' => 3, 'mine_overdue' => 0]);

// ---- Progress and notes ---------------------------------------------------------------------------------
staff_run('DELETE FROM notifications');
$t = staff_task($t1);
same('only Bola updates progress', staff_task_progress($sup, $t, 'in_progress', 50, ''), 'Only the person doing this task can update its progress. Add a note instead.');
same('progress 0–100', staff_task_progress($bola, $t, 'in_progress', 120, ''), 'Progress is from 0 to 100%.');
same('100% means done', staff_task_progress($bola, $t, 'in_progress', 100, ''), 'At 100%, mark it done.');
same('a % moves it to in progress', [staff_task_progress($bola, $t, 'todo', 40, ''), status_of($t1), (int) staff_task($t1)['progress']], [null, 'in_progress', 40]);
same('stuck needs a reason', staff_task_progress($bola, staff_task($t1), 'blocked', '', ''), 'Say what’s holding it up, so it can be sorted.');
same('stuck', staff_task_progress($bola, staff_task($t1), 'blocked', '', 'Waiting for the answer sheets'), null);
check('the setter hears it’s stuck', in_array('Stuck: Mark JSS2 tests', notes_for('sup'), true));
same('the setter’s count shows it', staff_task_counts($sup)['set_stuck'], 1);
same('a note from the setter', staff_task_note($sup, staff_task($t1), 'Ask Mrs Okafor for them.'), null);
check('Bola hears about the note', in_array('Note on: Mark JSS2 tests', notes_for('bola'), true));
same('an empty note', staff_task_note($sup, staff_task($t1), '  '), 'Write the note.');
same('done', staff_task_progress($bola, staff_task($t1), 'done', '', 'All marked.'), null);
$t = staff_task($t1);
same('done at 100%, time recorded, not late', [$t['status'], (int) $t['progress'], $t['completed_at'] !== null, $t['late']], ['done', 100, true, false]);
check('the setter hears it’s done', in_array('Done: Mark JSS2 tests', notes_for('sup'), true));
same('history kept', array_column(staff_task_updates($t1), 'kind'), ['change', 'status', 'status', 'note', 'status']);
same('can’t update a closed task', staff_task_progress($bola, $t, 'in_progress', 50, ''), 'This task is closed. Reopen it first.');
same('Bola can reopen something she marked done by mistake', staff_task_reopen($bola, $t), null);
same('back in progress at 90%', [status_of($t1), (int) staff_task($t1)['progress'], staff_task($t1)['completed_at']], ['in_progress', 90, null]);
staff_task_progress($bola, staff_task($t1), 'done', '', '');

// ---- Changing and cancelling ----------------------------------------------------------------------------
staff_run('DELETE FROM notifications');
$t2 = staff_task_create($sup, ['title' => 'Send the Ajah list', 'assignee' => 'e-kemi', 'due_on' => $day(5)]);
same('Kemi can’t change it', staff_task_edit($kemi, staff_task($t2), ['title' => 'Something else', 'due_on' => $day(9), 'priority' => 'low']), 'Only the person who set this task (or the CEO or Ops) can change it.');
same('another supervisor can’t either', staff_task_edit(array_merge($sup, ['user_id' => 'hr']), staff_task($t2), ['title' => 'x y z', 'due_on' => $day(9), 'priority' => 'low']), 'Only the person who set this task (or the CEO or Ops) can change it.');
same('the setter moves the date', staff_task_edit($sup, staff_task($t2), ['title' => 'Send the Ajah list', 'assignee' => 'e-kemi', 'due_on' => $day(7), 'priority' => 'medium']), null);
same('moved', staff_task($t2)['due_on'], $day(7));
check('Kemi is told what changed', in_array('Task changed: Send the Ajah list', notes_for('kemi'), true));
same('someone else’s task can’t lose its date', staff_task_edit($sup, staff_task($t2), ['title' => 'Send the Ajah list', 'assignee' => 'e-kemi', 'due_on' => '', 'priority' => 'medium']), 'Give a due date so they know when it’s needed.');
same('give it to someone else', staff_task_edit($ops, staff_task($t2), ['title' => 'Send the Ajah list', 'assignee' => 'e-bola', 'due_on' => $day(7), 'priority' => 'medium']), null);
check('Bola gets it as new', in_array('New task: Send the Ajah list', notes_for('bola'), true));
same('cancelling needs a reason', staff_task_cancel($sup, staff_task($t2), ''), 'Say briefly why it’s no longer needed.');
same('cancel', staff_task_cancel($sup, staff_task($t2), 'Ajah sorted it themselves'), null);
same('cancelled', status_of($t2), 'cancelled');
same('Bola can’t bring back a cancelled task', staff_task_reopen($bola, staff_task($t2)), 'Only the person who set it can bring back a cancelled task.');
same('Kemi (not involved) can’t reopen anything', staff_task_reopen($kemi, staff_task($t2)), 'Only the person who set it, or who did it, can reopen it.');
same('the setter can', staff_task_reopen($sup, staff_task($t2)), null);
same('back to do', status_of($t2), 'todo');
same('only to-dos are deleted', staff_task_delete($bola, staff_task($t2)), 'Only your own to-dos can be deleted. Cancel a task instead.');
same('delete a to-do', staff_task_delete($bola, staff_task($own)), null);
same('gone', staff_task($own), null);
same('a to-do can be cancelled without a reason', staff_task_cancel($bola, staff_task((string) staff_value("SELECT id FROM tasks WHERE title = 'Call the bank'")), ''), null);

// ---- Overdue, excusing, and the payroll fine -------------------------------------------------------------
// Tasks due earlier this month (made "in the past" directly).
$period = substr($today, 0, 7);
$mkPast = function (string $title, string $who, string $due, string $status = 'todo', ?string $doneOn = null, int $personal = 0) {
    $id = staff_uuid();
    staff_insert('tasks', ['id' => $id, 'title' => $title, 'assignee_employee_id' => $who, 'created_by' => 'sup', 'personal' => $personal, 'due_on' => $due,
        'priority' => 'medium', 'status' => $status, 'progress' => $status === 'done' ? 100 : 0,
        'completed_at' => $doneOn ? (new DateTimeImmutable("$doneOn 12:00", new DateTimeZone('Africa/Lagos')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null,
        'excused' => 0, 'created_at' => staff_now(), 'updated_at' => staff_now()]);
    return $id;
};
$first = $period . '-01';
$lateOpen = $mkPast('Submit the scheme of work', 'e-kemi', $first);
$doneLate = $mkPast('Upload first-aid certificate', 'e-kemi', $first, 'done', $period . '-02');
$doneOnTime = $mkPast('Fill the class register', 'e-kemi', $first, 'done', $first);
$cancelled = $mkPast('Old request', 'e-kemi', $first, 'cancelled');
$personalLate = $mkPast('My own thing', 'e-kemi', $first, 'todo', null, 1);
$lastMonth = $mkPast('Last month’s report', 'e-kemi', date('Y-m-d', strtotime("$first -3 days")));
$lateNow = $today > $first;
same('open and past due is late (if today is past the 1st)', staff_task($lateOpen)['late'], $lateNow);
same('done the day after is late', staff_task($doneLate)['late'], true);
same('done on the day is fine', staff_task($doneOnTime)['late'], false);
same('cancelled never counts', staff_task($cancelled)['late'], false);
same('personal never counts', staff_task($personalLate)['late'], false);
$forPay = staff_task_late_for_payroll($period);
same('payroll counts this month’s missed tasks only', $forPay['e-kemi'] ?? [], array_values(array_filter(['Submit the scheme of work', 'Upload first-aid certificate'], fn ($x) => $x !== 'Submit the scheme of work' || $lateNow)));
same('last month’s missed task counts on last month', staff_task_late_for_payroll(date('Y-m', strtotime("$first -3 days")))['e-kemi'] ?? [], ['Last month’s report']);

same('Ops can excuse', staff_task_can_excuse($ops, staff_task($doneLate)), true);
same('the supervisor can’t', staff_task_excuse($sup, staff_task($doneLate), true, 'Clinic closed'), 'Only the CEO or Ops can excuse a deadline, and not on their own tasks.');
same('a reason is needed', staff_task_excuse($ops, staff_task($doneLate), true, ''), 'Say why the deadline is excused.');
same('excused', staff_task_excuse($ops, staff_task($doneLate), true, 'The clinic was closed'), null);
same('no longer late', staff_task($doneLate)['late'], false);
check('Kemi is told', in_array('Deadline excused: Upload first-aid certificate', notes_for('kemi'), true));
same('payroll drops it', in_array('Upload first-aid certificate', staff_task_late_for_payroll($period)['e-kemi'] ?? [], true), false);
make_user('opsb', 'ops_manager');
$own2 = $mkPast('Ops own task', 'e-opsb', $first);
same('Ops can’t excuse their own', staff_task_can_excuse(actor('opsb'), staff_task($own2)), false);
same('the date of a passed task can only be moved by the CEO/Ops', staff_task_edit($sup, staff_task($lateOpen), ['title' => 'Submit the scheme of work', 'assignee' => 'e-kemi', 'due_on' => $day(5), 'priority' => 'medium']),
    $lateNow ? 'The due date has passed. Ask the CEO or Ops to move it or excuse it.' : null);

// The fine in payroll stage 3.
$rates = staff_payroll_default_rates();
same('fines for missed tasks are on by default, ₦4,000 (as the old app)', [$rates['overdue_task_on'], $rates['overdue_task_naira']], [true, 4000]);
$base = ['pay_after_tax' => 10000000, 'gross' => 15000000, 'late_days' => 0, 'absent_days' => 0, 'working_days' => 22, 'carried' => 0, 'adjustments' => [], 'loans' => []];
$d = staff_payroll_defaults($base + ['late_tasks' => ['A', 'B']], $rates);
same('two missed tasks: ₦8,000', [$d['penalties_kobo'], $d['defaults']['tasks'], $d['defaults']['task_count'], $d['defaults']['task_titles']], [800000, 800000, 2, ['A', 'B']]);
$d = staff_payroll_defaults($base + ['late_tasks' => ['A', 'B']], ['overdue_task_on' => false] + $rates);
same('switched off: nothing', $d['penalties_kobo'], 0);
$old = $rates;
unset($old['overdue_task_on'], $old['overdue_task_naira']);
same('runs calculated before Stage 8 (rates without the rule) are unchanged', staff_payroll_defaults($base + ['late_tasks' => ['A']], $old)['penalties_kobo'], 0);
$d = staff_payroll_defaults(['pay_after_tax' => 1000000] + $base + ['late_tasks' => array_fill(0, 5, 'X')], $rates);
same('it counts toward the monthly limit, the rest carried', [$d['penalties_kobo'], $d['carry_forward_kobo']], [500000, 1500000]);
$run = ['id' => 'run-test', 'period' => $period];
$items = staff_payroll_compute($run, $rates, 3);
same('the payroll run picks up Kemi’s missed tasks', $items['e-kemi']['detail']['defaults']['task_count'] ?? null, $lateNow ? 1 : 0);
check('the settings form saves the rule', staff_payroll_save_rates($ceo, []) !== null); // (full form checked in tests/staff-payroll.php)

// ---- Reminders (daily job) ------------------------------------------------------------------------------
staff_run('DELETE FROM notifications');
$tomorrowTask = staff_task_create($sup, ['title' => 'Book the projector', 'assignee' => 'e-kemi', 'due_on' => $day(1)]);
$overdueTask = staff_task_create($sup, ['title' => 'Return the laptop', 'assignee' => 'e-kemi', 'due_on' => $today]);
staff_run('UPDATE tasks SET due_on = ? WHERE id = ?', [$day(-1), $overdueTask]);
staff_run('DELETE FROM notifications');
$r = staff_task_daily($today);
check('reminded the day before', in_array('Due tomorrow: Book the projector', notes_for('kemi'), true));
check('overdue: Kemi and the setter are told', in_array('Overdue: Return the laptop', notes_for('kemi'), true) && in_array('Overdue: Return the laptop', notes_for('sup'), true));
check('a personal to-do overdue tells only its owner', !in_array('Overdue: My own thing', notes_for('sup'), true));
$again = staff_task_daily($today);
same('only once each', [$again['reminded'], $again['overdue']], [0, 0]);
staff_task_edit($sup, staff_task($tomorrowTask), ['title' => 'Book the projector', 'assignee' => 'e-kemi', 'due_on' => $day(4), 'priority' => 'medium']);
same('moving the date resets the reminder', staff_value('SELECT reminded_at FROM tasks WHERE id = ?', [$tomorrowTask]), null);

// ---- Repeating tasks ------------------------------------------------------------------------------------
same('staff can’t set them', staff_task_series_save($bola, null, ['title' => 'Weekly report', 'assignee' => 'e-bola', 'every' => 'week', 'weekday' => 5])['error'] ?? null, 'Only managers can set repeating tasks.');
same('a person', staff_task_series_save($sup, null, ['title' => 'Weekly report', 'every' => 'week', 'weekday' => 5])['error'] ?? null, 'Choose who it’s for.');
same('how often', staff_task_series_save($sup, null, ['title' => 'Weekly report', 'assignee' => 'e-bola', 'every' => 'hourly'])['error'] ?? null, 'Choose how often.');
same('a weekday', staff_task_series_save($sup, null, ['title' => 'Weekly report', 'assignee' => 'e-bola', 'every' => 'week', 'weekday' => 6])['error'] ?? null, 'Choose the day of the week.');
same('a day of the month', staff_task_series_save($sup, null, ['title' => 'Stock check', 'assignee' => 'e-bola', 'every' => 'month', 'month_day' => '31'])['error'] ?? null, 'Choose a day from 1 to 28, or “Last day”.');
same('termly needs term dates', staff_task_series_save($ops, null, ['title' => 'Book school visits', 'assignee' => 'e-sup', 'every' => 'term', 'term_offset' => '3'])['error'] ?? null, 'No coming school term is set up yet. Add the term dates in Clients → Terms first.');

$s = ['frequency' => 'week', 'weekday' => 5];
same('next Friday from a Monday', staff_task_series_next($s, '2027-01-04'), '2027-01-08');
same('the same day if it’s Friday', staff_task_series_next($s, '2027-01-08'), '2027-01-08');
same('weekdays skip the weekend', staff_task_series_next(['frequency' => 'day'], '2027-01-09'), '2027-01-11');
same('last day of February', staff_task_series_next(['frequency' => 'month', 'month_day' => 0], '2027-02-10'), '2027-02-28');
same('day 15, already passed, goes to next month', staff_task_series_next(['frequency' => 'month', 'month_day' => 15], '2027-01-20'), '2027-02-15');

staff_insert('academic_terms', ['id' => 't1', 'name' => 'Term A', 'start_date' => $day(10), 'end_date' => $day(80), 'created_by' => 'ceo', 'created_at' => staff_now()]);
staff_insert('academic_terms', ['id' => 't2', 'name' => 'Term B', 'start_date' => $day(100), 'end_date' => $day(170), 'created_by' => 'ceo', 'created_at' => staff_now()]);
$visits = staff_task_series_save($ops, null, ['title' => 'Book school visits', 'assignee' => 'e-sup', 'every' => 'term', 'term_offset' => '3', 'lead_days' => '5', 'priority' => 'high']);
check('termly saved', is_string($visits));
same('first due 3 days after the term starts', staff_task_series($visits)['next_due'], $day(13));
same('in words', staff_task_series_rule(staff_task_series($visits)), '3 days after each term starts');
same('nothing made yet (5 days ahead)', (int) staff_value('SELECT COUNT(*) FROM tasks WHERE series_id = ?', [$visits]), 0);
same('made 5 days before it’s due', staff_task_make_due($day(8)), 1);
$made = staff_one('SELECT * FROM tasks WHERE series_id = ?', [$visits]);
same('the made task', [$made['title'], $made['due_on'], $made['assignee_employee_id'], $made['priority'], (int) $made['personal'], $made['created_by']], ['Book school visits', $day(13), 'e-sup', 'high', 0, 'ops']);
same('moves on to the next term', staff_task_series($visits)['next_due'], $day(103));
same('never twice', staff_task_make_due($day(9)), 0);
same('shows as repeating', staff_task_shape(staff_task($made['id']))['from'], 'Repeats · every school term');

$daily = staff_task_series_save($sup, null, ['title' => 'Check the register', 'assignee' => 'e-bola', 'every' => 'day', 'lead_days' => '7']);
same('weekday tasks appear on the day', (int) staff_task_series($daily)['lead_days'], 0);
$friday = date('Y-m-d', strtotime('next friday', strtotime($today)));
staff_run('UPDATE task_series SET next_due = ? WHERE id = ?', [$friday, $daily]);
staff_task_make_due($friday);
same('after Friday comes Monday', staff_task_series($daily)['next_due'], date('Y-m-d', strtotime("$friday +3 days")));
staff_run('UPDATE task_series SET next_due = ? WHERE id = ?', [$day(-20), $daily]);
$before = (int) staff_value('SELECT COUNT(*) FROM tasks WHERE series_id = ?', [$daily]);
staff_task_make_due($today);
same('a quiet spell doesn’t pile up old tasks', (int) staff_value('SELECT COUNT(*) FROM tasks WHERE series_id = ? AND due_on < ?', [$daily, $today]), 0);
check('and it catches up to today or later', staff_task_series($daily)['next_due'] > $today || (int) staff_value('SELECT COUNT(*) FROM tasks WHERE series_id = ? AND due_on = ?', [$daily, $today]) === 1);

same('another supervisor can’t change it', staff_task_series_can_manage(actor('hr'), staff_task_series($daily)), false);
same('Ops can', staff_task_series_can_manage($ops, staff_task_series($daily)), true);
same('pause', staff_task_series_pause($sup, staff_task_series($daily), false), null);
$n = (int) staff_value('SELECT COUNT(*) FROM tasks WHERE series_id = ?', [$daily]);
staff_task_make_due($day(30));
same('paused makes nothing', (int) staff_value('SELECT COUNT(*) FROM tasks WHERE series_id = ?', [$daily]), $n);
same('start again', staff_task_series_pause($sup, staff_task_series($daily), true), null);
check('next due from today', staff_task_series($daily)['next_due'] >= $today);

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
$_SERVER['REQUEST_URI'] = '/tasks';
$open1 = staff_task_create($sup, ['title' => 'Prepare the SS2 practical', 'assignee' => 'e-bola', 'due_on' => $today, 'description' => "Titration.\nBring burettes."]);
$pages = [
    'my tasks (staff)' => ['staff_page_tasks', [$bola]],
    'my tasks, done' => ['staff_page_tasks', [$bola], ['status' => 'done']],
    'my tasks (no employee record)' => ['staff_page_tasks', [$dev]],
    'tasks I set' => ['staff_page_tasks_set', [$sup]],
    'tasks I set, filtered' => ['staff_page_tasks_set', [$sup], ['status' => 'all', 'person' => 'e-bola', 'overdue' => '1', 'q' => 'x']],
    'everyone' => ['staff_page_tasks_all', [$ceo]],
    'new task (manager)' => ['staff_page_task_new', [$sup]],
    'new to-do (staff)' => ['staff_page_task_new', [$bola]],
    'new to-do (no employee)' => ['staff_page_task_new', [$dev]],
    'one task (doing it)' => ['staff_page_task', [$bola, $open1]],
    'one task (setter)' => ['staff_page_task', [$sup, $open1], ['edit' => '1']],
    'one task (CEO, overdue)' => ['staff_page_task', [$ceo, $lateOpen]],
    'one task (done)' => ['staff_page_task', [$bola, $t1]],
    'repeating' => ['staff_page_task_series_list', [$ops]],
    'new repeating' => ['staff_page_task_series_new', [$sup]],
    'one repeating' => ['staff_page_task_series', [$ops, $visits]],
    'home (staff)' => ['staff_page_home', [$bola]],
    'home (no employee)' => ['staff_page_home', [$dev]],
];
foreach ($pages as $name => $spec) {
    $html = $render($spec[0], $spec[1], $spec[2] ?? []);
    check("page renders: $name", str_contains($html, '</html>') && !str_starts_with($html, 'ERROR'), mb_substr($html, 0, 300));
}
$html = $render('staff_page_task', [$kemi, $open1]);
check('Kemi can’t open Bola’s task', !str_contains($html, 'Prepare the SS2 practical'));
$html = $render('staff_page_task', [$bola, $open1]);
check('Bola gets the progress form, not the change form', str_contains($html, 'Update progress') && !str_contains($html, 'Change the task'));
$html = $render('staff_page_task', [$sup, $open1]);
check('the setter gets the change form, not progress', str_contains($html, 'Change the task') && !str_contains($html, 'Update progress'));
$html = $render('staff_page_task', [$ceo, $lateOpen]);
check('the CEO can excuse the deadline', str_contains($html, 'Excuse the deadline'));
$html = $render('staff_page_home', [$bola]);
check('Bola’s home shows her tasks', str_contains($html, 'My tasks') && str_contains($html, 'Prepare the SS2 practical'));
$html = $render('staff_page_tasks', [$bola]);
check('no manager tabs for staff', !str_contains($html, '/tasks/set"') && !str_contains($html, 'Set a task'));
$html = $render('staff_page_tasks', [$ceo]);
check('the CEO sees all four tabs', str_contains($html, '/tasks/set"') && str_contains($html, '/tasks/all"') && str_contains($html, '/tasks/repeating"'));

echo ($failures ? "$failures FAILED, " : '') . "$passes passed" . PHP_EOL;
exit($failures ? 1 : 0);
