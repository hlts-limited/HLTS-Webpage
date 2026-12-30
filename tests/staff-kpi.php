<?php
/**
 * Checks for staff app Stage 9c: staff KPI — reviewing teaching records (supervisor, Ops, CEO),
 * returned records filed again, weekly school summaries, spot checks, head-teacher confirmations,
 * teacher and supervisor scores, closing a month, the payroll fine, the daily job, and every page.
 *
 *   php tests/staff-kpi.php
 *
 * Command line only. Uses a throwaway SQLite database (deleted afterwards).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
foreach (glob($root . '/storage/test-staffkpi-*.sqlite') ?: [] as $old) {
    @unlink($old);
}
$testDb = $root . '/storage/test-staffkpi-' . bin2hex(random_bytes(4)) . '.sqlite';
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
$M0 = substr($today, 0, 7);
$M1 = staff_kpi_prev_period($M0);
$M2 = staff_kpi_prev_period($M1);
staff_insert('clients', ['id' => 'c-ajah', 'kind' => 'school', 'name' => 'Ajah Academy', 'active' => 1, 'supervisor_user_id' => 'sup', 'created_at' => $now, 'updated_at' => $now]);
staff_insert('clients', ['id' => 'c-lekki', 'kind' => 'school', 'name' => 'Lekki College', 'active' => 1, 'supervisor_user_id' => 'sup2', 'created_at' => $now, 'updated_at' => $now]);
$termStart = staff_teach_monday(date('Y-m-d', strtotime("$M2-01 -14 days")));
staff_insert('academic_terms', ['id' => 'term-1', 'name' => 'This term', 'start_date' => $termStart, 'end_date' => $d(60), 'created_by' => 'ceo', 'created_at' => $now]);
staff_insert('school_terms', ['id' => 'st-1', 'client_id' => 'c-ajah', 'term_id' => 'term-1', 'resumes_on' => $termStart, 'break_weeks' => null, 'updated_by' => 'ops', 'updated_at' => $now]);
foreach (['c-ajah' => 'e-bola', 'c-lekki' => 'e-kemi'] as $c => $e) {
    staff_insert('postings', ['id' => staff_uuid(), 'employee_id' => $e, 'client_id' => $c, 'role' => 'ict_teacher', 'days' => 'mon,tue,wed,thu,fri', 'start_date' => $termStart, 'created_by' => 'ops', 'created_at' => $now, 'updated_at' => $now]);
    staff_insert('school_classes', ['id' => "k-$c", 'client_id' => $c, 'name' => 'JSS1 Gold', 'level' => 'JSS1', 'active' => 1, 'created_by' => 'sup', 'created_at' => $now]);
    foreach (['mon', 'wed'] as $wd) {
        staff_insert('timetable_slots', ['id' => staff_uuid(), 'client_id' => $c, 'class_id' => "k-$c", 'employee_id' => $e, 'weekday' => $wd, 'period' => null, 'created_by' => 'sup', 'created_at' => $now]);
    }
    staff_insert('timetable_reviews', ['client_id' => $c, 'status' => 'approved', 'records_from' => $termStart, 'updated_at' => $now]);
}
staff_insert('class_plans', ['id' => 'plan-1', 'class_id' => 'k-c-ajah', 'term_id' => 'term-1', 'source_template_id' => null, 'created_by' => 'ops', 'created_at' => $now, 'updated_at' => $now]);
for ($w = 1; $w <= 20; $w++) {
    staff_insert('class_plan_items', ['id' => staff_uuid(), 'plan_id' => 'plan-1', 'week' => $w, 'sort' => $w, 'topic' => "Topic $w", 'subtopics' => null, 'practical' => null, 'project' => null]);
}
$clock = function (string $emp, string $day) use ($now) {
    staff_insert('attendance', ['id' => staff_uuid(), 'employee_id' => $emp, 'work_date' => $day, 'clock_in' => $day . ' 06:40:00', 'clock_out' => $day . ' 15:00:00', 'status' => 'present', 'created_at' => $now, 'updated_at' => $now]);
};
/** A record straight into the tables: lessons [[taught, topics[], done[]]]. */
$record = function (string $emp, string $client, string $day, array $fields, array $lessons) use ($now) {
    $id = staff_uuid();
    staff_insert('teaching_records', $fields + ['id' => $id, 'employee_id' => $emp, 'client_id' => $client, 'work_date' => $day, 'late' => 0, 'status' => 'submitted',
        'sup_due' => staff_teach_due_after($day, 2), 'filed_by' => null, 'created_at' => $day . ' 14:00:00', 'updated_at' => $now]);
    foreach ($lessons as [$taught, $topics, $done]) {
        staff_insert('teaching_lessons', ['id' => staff_uuid(), 'record_id' => $id, 'class_id' => "k-$client", 'scheduled' => 1, 'period' => null, 'taught' => $taught ? 1 : 0,
            'reason' => $taught ? null : 'Exams', 'topics' => json_encode($topics), 'done' => implode(',', $done) ?: null, 'reasons' => null]);
    }
    return $id;
};

// ---- Menu and settings ---------------------------------------------------------------------------------
check('Staff KPI is open on the menu', !empty(array_column(staff_nav(), null, 'path')['/kpi']['ready']));
same('stage 9 built', STAFF_BUILT_STAGE, 9);
same('default weights', [array_sum(staff_kpi_settings()['teacher']), array_sum(staff_kpi_settings()['supervisor'])], [100, 100]);
$form = ['teacher' => staff_kpi_settings()['teacher'], 'supervisor' => staff_kpi_settings()['supervisor'], 'fine_below' => '75', 'bonus_above' => '90', 'fine_naira' => '5,000'];
same('weights must add up to 100', staff_kpi_save_settings($ceo, array_replace_recursive($form, ['teacher' => ['records' => 30]])), 'The teacher weights add up to 105. They must add up to 100.');
same('the fine line below the bonus line', staff_kpi_save_settings($ceo, ['fine_below' => '95'] + $form), 'The fine line must be below the bonus line.');
same('a fine in naira', staff_kpi_save_settings($ceo, ['fine_naira' => 'lots'] + $form), 'Enter the fine in naira (0 for none).');
same('saved', staff_kpi_save_settings($ceo, $form), null);
same('fine kept', staff_kpi_settings()['fine_naira'], 5000);
same('two working days after a Friday is Tuesday', staff_teach_due_after('2030-03-08', 2), '2030-03-12');

// ---- Scores: a controlled week in M2 ---------------------------------------------------------------------
$mon = staff_teach_monday(date('Y-m-d', strtotime("$M2-01 +7 days")));
$wed = date('Y-m-d', strtotime("$mon +2 days"));
$week = staff_teach_term_week($mon, $termStart);
$clock('e-bola', $mon);
$clock('e-bola', $wed);
$r1 = $record('e-bola', 'c-ajah', $mon, ['status' => 'approved', 'sup_by' => 'sup', 'sup_at' => $mon . ' 16:00:00'], [[true, ["Topic $week"], ['assignment']]]);
$r2 = $record('e-bola', 'c-ajah', $wed, ['late' => 1, 'sup_due' => $d(-1)], [[true, ['Something off the plan'], ['notes']]]);
same('due days in the week', count(staff_teach_due_days('e-bola', $mon, $wed)), 2);
$k = staff_kpi_teacher('e-bola', $M2, $wed);
same('records: one on time, one late', $k['parts']['records'], [1.5, 2]);
same('scheme: one lesson on the plan, one off it', $k['parts']['scheme'], [1, 2]);
same('assignment and notes both done that week', [$k['parts']['items'], $k['parts']['notes']], [[1, 1], [1, 1]]);
same('no checks: left out', $k['parts']['checks'], [0, 0]);
same('teacher score (scaled to the parts counted)', $k['score'], 79.2);
staff_insert('spot_checks', ['id' => 'spot-m2', 'period' => $M2, 'client_id' => 'c-ajah', 'chosen_at' => $now, 'status' => 'done', 'visit_date' => $wed, 'done_by' => 'ops', 'done_at' => $now]);
staff_insert('spot_check_people', ['id' => staff_uuid(), 'check_id' => 'spot-m2', 'employee_id' => 'e-bola', 'ok' => 0, 'note' => 'No notes marked']);
$k = staff_kpi_teacher('e-bola', $M2, $wed);
same('a spot-check mismatch counts', [$k['parts']['checks'], $k['score']], [[0, 1], 71.3]);
$s = staff_kpi_supervisor('sup', $M2, $wed);
same('supervisor: one reviewed on time, one overdue', $s['parts']['reviews'], [1.0, 2]);
same('supervisor: summary missing', $s['parts']['summaries'], [0.0, 1]);
same('supervisor: teachers’ average', $s['parts']['teachers'], [0.713, 1]);
same('supervisor: the spot check failed', $s['parts']['checks'], [0, 1]);
same('supervisor score', $s['score'], 35.3);
staff_insert('school_weeks', ['id' => staff_uuid(), 'client_id' => 'c-ajah', 'week_start' => $mon, 'concerns' => null, 'late' => 1, 'filed_by' => 'sup', 'filed_at' => $now]);
same('a late summary counts half', staff_kpi_supervisor('sup', $M2, $wed)['parts']['summaries'], [0.5, 1]);
same('a teacher with nothing due has no KPI', staff_kpi_teacher('e-kemi', $M2), null);
same('kemi isn’t scored; bola and sup are', array_map(fn ($p) => $p['kind'], staff_kpi_people()), ['e-bola' => 'teacher', 'e-kemi' => 'teacher', 'e-sup' => 'supervisor', 'e-sup2' => 'supervisor']);

// A not-taught class counts against, unless reviewers approved the record.
staff_run("UPDATE teaching_lessons SET taught = 0, done = NULL WHERE record_id = ?", [$r2]);
same('not taught, not approved: off track', staff_kpi_teacher('e-bola', $M2, $wed)['parts']['scheme'], [1, 2]);
staff_run("UPDATE teaching_records SET status = 'approved' WHERE id = ?", [$r2]);
same('not taught, approved: left out', staff_kpi_teacher('e-bola', $M2, $wed)['parts']['scheme'], [1, 1]);
staff_run("UPDATE teaching_records SET status = 'failed' WHERE id = ?", [$r2]);
same('a problem upheld: the record counts as missing', staff_kpi_teacher('e-bola', $M2, $wed)['parts']['records'], [1.0, 2]);

// ---- Closing months and the payroll fine ------------------------------------------------------------------
same('the first month with records', staff_kpi_first_period(), $M2);
$n = staff_kpi_close($M2);
check('M2 closed', $n >= 2 && staff_kpi_is_closed($M2), $n);
$row = staff_one('SELECT * FROM kpi_scores WHERE employee_id = ? AND period = ?', ['e-bola', $M2]);
same('first month: below the line but no fine', [$row['score_x10'] < 750, (int) $row['fine_kobo']], [true, 0]);
same('closing twice does nothing', staff_kpi_close($M2), 0);
check('bola told the score', (bool) array_filter(notes_for('bola'), fn ($t) => str_starts_with($t, 'Your KPI for ' . staff_kpi_period_label($M2))));
$m1mon = staff_teach_monday(date('Y-m-d', strtotime("$M1-01 +7 days")));
$clock('e-bola', $m1mon);
$record('e-bola', 'c-ajah', $m1mon, ['status' => 'returned', 'late' => 1], [[true, ['x'], []]]);
staff_kpi_close($M1);
$row = staff_one('SELECT * FROM kpi_scores WHERE employee_id = ? AND period = ?', ['e-bola', $M1]);
same('M1: the only record sent back and not fixed: 0%, fined', [(int) $row['score_x10'], (int) $row['fine_kobo']], [0, 500000]);
same('payroll this month takes last month’s fine', staff_kpi_fines_for_payroll($M0)['e-bola'] ?? null, ['kobo' => 500000, 'score' => 0.0, 'period' => $M1]);
$rates = staff_payroll_rates();
$in = ['pay_after_tax' => 10000000, 'gross' => 15000000, 'working_days' => 22, 'late_days' => 0, 'absent_days' => 0, 'carried' => 0, 'adjustments' => [], 'loans' => [],
    'kpi_fine' => ['kobo' => 500000, 'score' => 0.0, 'period' => $M1]];
$p = staff_payroll_defaults($in, $rates);
same('payroll stage 3 takes the KPI fine', [$p['penalties_kobo'], $p['defaults']['kpi']], [500000, 500000]);
unset($rates['kpi_fine_on']);
same('runs from before 9c: no KPI fine', staff_payroll_defaults($in, $rates)['penalties_kobo'], 0);
same('M1 frozen scores read back', staff_kpi_month($M1)['e-bola']['score'], 0.0);

// ---- Reviewing: supervisor, Ops, CEO ---------------------------------------------------------------------
$lastMon = date('Y-m-d', strtotime('monday last week', strtotime($today)));
$clock('e-bola', $lastMon);
$rid = $record('e-bola', 'c-ajah', $lastMon, [], [[true, ['Topic 1'], ['assignment']]]);
$rec = staff_teach_record($rid);
same('the teacher can’t review their own', staff_rec_actions($bola, $rec), []);
same('the other supervisor can’t', staff_rec_actions($sup2, $rec), []);
same('Ajah’s supervisor can approve or return', staff_rec_actions($sup, $rec), ['approve', 'return']);
check('in the supervisor’s queue', in_array($rid, array_column(staff_rec_queue($sup), 'id'), true));
same('returning needs a note', staff_rec_review($sup, $rid, 'return', ''), 'Say what the teacher needs to change.');
same('Bola can’t review it', staff_rec_review($bola, $rid, 'approve', ''), 'You can’t review your own record.');
same('returned', staff_rec_review($sup, $rid, 'return', 'Add the sub-topics you covered.'), null);
check('Bola told', in_array('Teaching record returned: ' . date('D j M', strtotime($lastMon)), notes_for('bola'), true));
$ctx = staff_teach_context('e-bola');
check('a returned record is owed again', in_array($lastMon, array_column($ctx['owed'], 'date'), true));
$prefill = staff_rec_as_input(staff_teach_record($rid));
same('what was filed comes back into the form', $prefill['lessons'][0]['topics'], ['Topic 1']);
$prefill['lessons'][0]['topic_other'] = 'Topic 1: Parts of a computer';
$prefill['lessons'][0]['reasons'] = ['notes' => 'Books away', 'assignment' => '', 'practical' => '', 'project' => ''];
$again = staff_teach_file($bola, 'c-ajah', $lastMon, $prefill);
same('filed again as the same record', $again, $rid);
$rec = staff_teach_record($rid);
same('back with the supervisor, sent back once', [$rec['status'], (int) $rec['returns'], count($rec['lessons'])], ['submitted', 1, 1]);
check('the supervisor told it was filed again', in_array('Teaching record filed again', notes_for('sup'), true));
same('supervisor approves: on to Ops', staff_rec_review($sup, $rid, 'approve', ''), null);
$rec = staff_teach_record($rid);
same('with Ops, due in 3 working days', [$rec['status'], $rec['ops_due'] > $today], ['checked', true]);
same('the supervisor can’t act now', staff_rec_actions($sup, $rec), []);
same('Ops: approve, return or escalate', staff_rec_actions($ops, $rec), ['approve', 'return', 'escalate']);
same('escalating needs a note', staff_rec_review($ops, $rid, 'escalate', ''), 'Say what the CEO should look at.');
same('escalated', staff_rec_review($ops, $rid, 'escalate', 'Topics don’t match week 3 of the plan.'), null);
check('the CEO told', in_array('Teaching record for your decision', notes_for('ceo'), true));
same('Ops can’t act now', staff_rec_actions($ops, staff_teach_record($rid)), []);
check('in the CEO’s queue', in_array($rid, array_column(staff_rec_queue($ceo), 'id'), true));
same('upholding needs a note', staff_rec_review($ceo, $rid, 'uphold', ''), 'Say what was wrong.');
same('upheld', staff_rec_review($ceo, $rid, 'uphold', 'Taught last term’s topic.'), null);
same('marked failed', staff_teach_record($rid)['status'], 'failed');
check('teacher and supervisor told', in_array('Teaching record: problem upheld', notes_for('bola'), true) && in_array('Teaching record: problem upheld', notes_for('sup'), true));
$clock('e-bola', date('Y-m-d', strtotime("$lastMon +2 days")));
$r3 = $record('e-bola', 'c-ajah', date('Y-m-d', strtotime("$lastMon +2 days")), [], [[true, ['Topic 1'], []]]);
same('approve straight through: supervisor then Ops', [staff_rec_review($sup, $r3, 'approve', ''), staff_rec_review($ops, $r3, 'approve', 'Good'), staff_teach_record($r3)['status']], [null, null, 'approved']);

// ---- The daily job: overdue reviews -------------------------------------------------------------------
$late1 = $record('e-bola', 'c-ajah', $d(-20), ['sup_due' => $d(-3)], [[true, ['x'], []]]);
$late2 = $record('e-bola', 'c-ajah', $d(-21), ['status' => 'checked', 'ops_due' => $d(-1)], [[true, ['x'], []]]);
$job = staff_kpi_daily($today);
same('one reminder, one passed to the CEO', [$job['reminded'], $job['escalated']], [1, 1]);
check('Ops told the supervisor is late', in_array('Supervisor late reviewing: Ajah Academy', notes_for('ops'), true));
same('Ops overdue goes to the CEO', [staff_teach_record($late2)['status'], staff_teach_record($late2)['escalation_note']], ['escalated', 'Operations didn’t review it within 3 working days.']);
check('Ops can now review the late one', in_array($late1, array_column(staff_rec_queue($ops), 'id'), true));
same('reminded only once', staff_kpi_daily($today)['reminded'], 0);
check('this month’s spot check chosen', staff_spot_check($M0) !== null);

// ---- Weekly summaries ---------------------------------------------------------------------------------
$ajah = staff_one("SELECT * FROM clients WHERE id = 'c-ajah'");
$old = date('Y-m-d', strtotime(staff_teach_monday($today) . ' -14 days'));
same('not a Monday', staff_week_file($sup, $ajah, $d(0) === staff_teach_monday($today) ? $d(1) : $d(0), ''), 'Choose the week.');
same('an old week: filed, late', staff_week_file($sup, $ajah, $old, 'The lab had no power on Wednesday.'), null);
same('late flag', (int) staff_week_row('c-ajah', $old)['late'], 1);
same('not twice', staff_week_file($sup, $ajah, $old, ''), 'This week’s summary is already filed.');
check('concerns go to Ops', in_array('Concerns raised: Ajah Academy', notes_for('ops'), true));
$next = date('Y-m-d', strtotime(staff_teach_monday($today) . ' +7 days'));
same('a future week isn’t open', staff_week_file($sup, $ajah, $next, ''), 'A week’s summary opens on Friday at 12:00.');
$sum = staff_week_summary('c-ajah', $lastMon);
same('summary built from records', [$sum[0]['name'], $sum[0]['filed']], ['Bola Adeyemi', 2]);

// ---- Spot checks ---------------------------------------------------------------------------------------
$sc = staff_spot_check($M0);
check('a school with records was picked', in_array($sc['client_id'], ['c-ajah', 'c-lekki'], true));
$weights = array_column(staff_spot_candidates($today), 'weight', 'id');
check('Ajah (returns, late, an upheld problem) weighs more', $weights['c-ajah'] > $weights['c-lekki'], $weights);
same('a reason is needed to change school', staff_spot_repick($ops, $M0, ''), 'Say why another school is needed.');
$before = $sc['client_id'];
same('changed', staff_spot_repick($ops, $M0, 'School on mid-term break'), null);
check('to the other school', staff_spot_check($M0)['client_id'] !== $before);
$sc = staff_spot_check($M0);
$teacher = staff_spot_teachers($sc['client_id'])[0];
same('the visit day is needed', staff_spot_record($ops, $M0, ['visit_date' => '']), 'Enter the day you visited (this month, not in the future).');
same('each teacher needs an answer', staff_spot_record($ops, $M0, ['visit_date' => $today]), 'Say for ' . $teacher['full_name'] . ' whether the records matched what you saw.');
same('a mismatch needs a note', staff_spot_record($ops, $M0, ['visit_date' => $today, 'ok' => [$teacher['id'] => '0']]), 'Say what didn’t match for ' . $teacher['full_name'] . '.');
same('recorded', staff_spot_record($ops, $M0, ['visit_date' => $today, 'ok' => [$teacher['id'] => '0'], 'notes' => [$teacher['id'] => 'Practicals not done']]), null);
check('the CEO told of the mismatch', in_array('Spot check found a mismatch: ' . $sc['client_name'], notes_for('ceo'), true));
same('done', staff_spot_record($ops, $M0, ['visit_date' => $today]), 'There’s no open spot check this month.');

// ---- Head-teacher confirmations -----------------------------------------------------------------------
$f = staff_conf_for($ops, 'c-ajah', $M0);
check('a link with a long token', strlen($f['token']) >= 20 && str_contains(staff_conf_url($f['token']), '/confirm/'));
same('asking again gives the same link', staff_conf_for($ops, 'c-ajah', $M0)['token'], $f['token']);
same('found by its token', staff_conf_by_token($f['token'])['client_name'], 'Ajah Academy');
same('a made-up token isn’t', staff_conf_by_token('not-a-real-token-at-all-xx'), null);
$f = staff_conf_by_token($f['token']);
same('yes or no needed', staff_conf_answer($f, ['name' => 'Mrs Okafor'], '203.0.113.9'), 'Choose Yes or No.');
same('a name needed', staff_conf_answer($f, ['answer' => 'yes'], '203.0.113.9'), 'Enter your name.');
same('a no needs a reason', staff_conf_answer($f, ['answer' => 'no', 'name' => 'Mrs Okafor'], '203.0.113.9'), 'Please tell us briefly what went wrong.');
same('answered', staff_conf_answer($f, ['answer' => 'no', 'name' => 'Mrs Okafor', 'comment' => 'Teacher missed two Fridays.'], '203.0.113.9'), null);
check('Ops and the CEO told', in_array('School said NO: Ajah Academy', notes_for('ops'), true) && in_array('School said NO: Ajah Academy', notes_for('ceo'), true));
same('only once', staff_conf_answer(staff_conf_by_token($f['token']), ['answer' => 'yes', 'name' => 'X Y'], '203.0.113.9'), 'This link has already been used or has expired.');
$list = array_column(staff_conf_list($M0), null, 'id');
same('listed with the answer', [$list['c-ajah']['answer'], $list['c-lekki']['conf_id']], ['no', null]);

// ---- Pages ---------------------------------------------------------------------------------------------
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
$_SERVER['REQUEST_URI'] = '/kpi';
$pages = [
    'my KPI (teacher)' => ['staff_page_kpi', [$bola]],
    'my KPI, a closed month' => ['staff_page_kpi', [$bola], ['period' => $M1]],
    'my KPI (supervisor)' => ['staff_page_kpi', [$sup], ['period' => $M2]],
    'my KPI (nothing)' => ['staff_page_kpi', [$kemi]],
    'all staff (Ops)' => ['staff_page_kpi_staff', [$ops], ['period' => $M2]],
    'all staff, this month' => ['staff_page_kpi_staff', [$ops]],
    'one person' => ['staff_page_kpi_person', [$ops, 'e-bola'], ['period' => $M2]],
    'settings' => ['staff_page_kpi_settings', [$ceo]],
    'spot checks' => ['staff_page_kpi_spot', [$ops]],
    'school confirmations' => ['staff_page_kpi_schools', [$ops]],
    'to review (supervisor)' => ['staff_page_teaching_review', [$sup]],
    'to review (CEO)' => ['staff_page_teaching_review', [$ceo]],
    'weekly summaries' => ['staff_page_teaching_weeks', [$sup], ['school' => 'c-ajah', 'week' => $old]],
    'weekly summaries (this week)' => ['staff_page_teaching_weeks', [$sup]],
    'a record with actions (Ops)' => ['staff_page_teaching_record', [$ops, $late1]],
    'a record (escalated, CEO)' => ['staff_page_teaching_record', [$ceo, $late2]],
    'home (teacher)' => ['staff_page_home', [$bola]],
    'home (supervisor)' => ['staff_page_home', [$sup]],
    'teaching (teacher)' => ['staff_page_teaching', [$bola]],
];
foreach ($pages as $name => $spec) {
    $html = $render($spec[0], $spec[1], $spec[2] ?? []);
    check("page renders: $name", str_contains($html, '</html>') && !str_starts_with($html, 'ERROR'), mb_substr($html, 0, 300));
}
$html = $render('staff_page_kpi_staff', [$ops], ['period' => $M1]);
check('all staff shows the fine', str_contains($html, 'Fine ₦5,000'));
$html = $render('staff_page_teaching_record', [$ops, $late1]);
check('Ops sees the review buttons', str_contains($html, 'Send back to the teacher'));
$html = $render('staff_page_teaching_record', [$bola, $late1]);
check('the teacher doesn’t', !str_contains($html, 'Send back to the teacher'));
$html = $render('staff_page_kpi', [$bola]);
check('a teacher has no manager tabs', !str_contains($html, '/kpi/spot-checks'));
check('supervisors can’t open spot checks', !staff_can($sup['roles'], 'curriculum.manage'));
$html = $render('staff_page_school_confirm', [$f['token']]);
check('the head teacher sees the thank-you', str_contains($html, 'Thank you') && str_contains($html, '</html>'), mb_substr($html, 0, 300));
$f2 = staff_conf_for($ops, 'c-lekki', $M0);
$html = $render('staff_page_school_confirm', [$f2['token']]);
check('an open link shows the question and Kemi’s name', str_contains($html, 'Kemi Adeyemi') && str_contains($html, 'name="answer"'), mb_substr($html, 0, 300));
$html = $render('staff_page_school_confirm', ['not-a-real-token-at-all-xx']);
check('a bad link says so', str_contains($html, 'Link not available'));

echo ($failures ? "$failures FAILED, " : '') . "$passes passed" . PHP_EOL;
exit($failures ? 1 : 0);
