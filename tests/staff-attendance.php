<?php
/**
 * Checks for staff app Stage 9a: attendance — postings, who is expected when, clocking in and out
 * (lateness, the location check, fake-location signs, blocked attempts), clocking someone in,
 * corrections, closing a day, holidays, leave, payroll days from the register, and every page.
 *
 *   php tests/staff-attendance.php
 *
 * Command line only. Uses a throwaway SQLite database (deleted afterwards).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
foreach (glob($root . '/storage/test-staffatt-*.sqlite') ?: [] as $old) {
    @unlink($old);
}
$testDb = $root . '/storage/test-staffatt-' . bin2hex(random_bytes(4)) . '.sqlite';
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
make_user('dev', 'developer', false);
$ceo = actor('ceo');
$ops = actor('ops');
$sup = actor('sup');
$hr = actor('hr');
$fin = actor('fin');
$bola = actor('bola');
$kemi = actor('kemi');
$dev = actor('dev');
$today = staff_fin_today();
$now = staff_now();
foreach (['ceo', 'ops', 'sup', 'hr', 'fin'] as $u) {
    staff_run('UPDATE employees SET department = ?, position = ? WHERE id = ?', ['Office', 'Office', 'e-' . $u]);
}
staff_insert('offices', ['id' => 'off-1', 'name' => 'Head office', 'latitude' => null, 'longitude' => null, 'radius_meters' => 150, 'allowed_ips' => null, 'created_at' => $now, 'updated_at' => $now]);
staff_run("UPDATE employees SET office_id = 'off-1'");
foreach (['c-ajah' => 'Ajah Academy', 'c-lekki' => 'Lekki College'] as $id => $name) {
    staff_insert('clients', ['id' => $id, 'kind' => 'school', 'name' => $name, 'active' => 1, 'created_at' => $now, 'updated_at' => $now]);
}
staff_insert('clients', ['id' => 'c-home', 'kind' => 'individual', 'name' => 'Okafor family', 'active' => 1, 'created_at' => $now, 'updated_at' => $now]);
// Fixed dates so weekday rules don't depend on when the tests run.
$mon = '2030-03-04'; $tue = '2030-03-05'; $wed = '2030-03-06'; $thu = '2030-03-07'; $fri = '2030-03-08'; $sat = '2030-03-09';

// ---- Permissions and menu -------------------------------------------------------------------------------
check('Attendance is on everyone’s menu', in_array('/attendance', array_column(staff_nav_for($bola['roles']), 'path'), true) && in_array('/attendance', array_column(staff_nav_for($fin['roles']), 'path'), true));
$routes = [];
foreach (staff_app_routes() as [$m, $pattern, , $perm]) {
    $routes["$m $pattern"] = $perm;
}
same('my attendance for everyone', $routes['GET #^/attendance$#'] ?? 'missing', 'attendance.self');
same('register for managers', $routes['GET #^/attendance/register$#'] ?? 'missing', 'attendance.readAll');
same('corrections for CEO, Ops and HR', $routes['POST #^/attendance/register/correct$#'] ?? 'missing', 'attendance.edit');
same('clocking someone in: CEO and Ops', $routes['POST #^/attendance/register/clock-for$#'] ?? 'missing', 'attendance.clockFor');
same('postings: Ops writes', $routes['POST #^/attendance/postings/new$#'] ?? 'missing', 'deployments.write');
same('the location switch: CEO', $routes['POST #^/attendance/places/rule$#'] ?? 'missing', 'settings.manage');
check('staff can’t see the register', !staff_can($bola['roles'], 'attendance.readAll') && staff_can($sup['roles'], 'attendance.readAll'));
check('the supervisor can’t correct', !staff_can($sup['roles'], 'attendance.edit') && staff_can($hr['roles'], 'attendance.edit'));

// ---- Lateness -------------------------------------------------------------------------------------------
$rates = staff_payroll_rates();
same('work starts at 07:45 by default', $rates['work_start'], '07:45');
same('late after start + 10 minutes grace', staff_att_late_after($rates), '07:55');
check('07:55 Lagos is on time', !staff_att_is_late('2030-03-04 06:55:00', $rates));
check('07:56 Lagos is late', staff_att_is_late('2030-03-04 06:56:00', $rates));
check('no grace: 07:46 is late', staff_att_is_late('2030-03-04 06:46:00', ['work_start' => '07:45', 'late_grace_minutes' => 0]));

// ---- Postings -------------------------------------------------------------------------------------------
same('who is needed', staff_posting_add($ops, ['client_id' => 'c-ajah', 'days' => ['mon'], 'start_date' => '2030-01-06'])['error'] ?? null, 'Choose who you’re posting.');
same('days are needed', staff_posting_add($ops, ['employee_id' => 'e-bola', 'client_id' => 'c-ajah', 'days' => [], 'start_date' => '2030-01-06'])['error'] ?? null, 'Tick the days they work there.');
same('weekends aren’t posting days', staff_posting_add($ops, ['employee_id' => 'e-bola', 'client_id' => 'c-ajah', 'days' => ['sat'], 'start_date' => '2030-01-06'])['error'] ?? null, 'Tick the days they work there.');
$pAjah = staff_posting_add($ops, ['employee_id' => 'e-bola', 'client_id' => 'c-ajah', 'role' => 'ict_teacher', 'days' => ['mon', 'wed'], 'start_date' => '2030-01-06']);
check('Bola posted to Ajah on Mon and Wed', is_string($pAjah));
check('Bola is told', in_array('You’re posted to Ajah Academy', notes_for('bola'), true));
same('no second posting to the same school', staff_posting_add($ops, ['employee_id' => 'e-bola', 'client_id' => 'c-ajah', 'days' => ['tue'], 'start_date' => '2030-02-01'])['error'] ?? null, 'Bola Adeyemi is already posted to Ajah Academy. Change the days on that posting instead.');
$pLekki = staff_posting_add($ops, ['employee_id' => 'e-bola', 'client_id' => 'c-lekki', 'days' => ['thu'], 'start_date' => '2030-01-06']);
same('days label', staff_posting_days_label('mon,wed'), 'Mon, Wed');
same('full week label', staff_posting_days_label('mon,tue,wed,thu,fri'), 'Mon–Fri');

// ---- Who is expected ------------------------------------------------------------------------------------
$exp = staff_att_expected([['id' => 'e-bola', 'role' => 'staff'], ['id' => 'e-kemi', 'role' => 'staff'], ['id' => 'e-fin', 'role' => 'finance_officer']], $mon, $sat);
same('a posted teacher: posting days only', $exp['e-bola'], [$mon, $wed, $thu]);
same('an unposted teacher: every weekday', $exp['e-kemi'], [$mon, $tue, $wed, $thu, $fri]);
same('office staff: every weekday', $exp['e-fin'], [$mon, $tue, $wed, $thu, $fri]);
same('change days', staff_posting_set_days($ops, staff_posting($pAjah), ['mon', 'tue', 'wed']), null);
same('now Mon–Wed at Ajah plus Thu at Lekki', staff_att_expected([['id' => 'e-bola', 'role' => 'staff']], $mon, $fri)['e-bola'], [$mon, $tue, $wed, $thu]);

// ---- Places ---------------------------------------------------------------------------------------------
$bolaEmp = staff_one("SELECT * FROM employees WHERE id = 'e-bola'");
$finEmp = staff_one("SELECT * FROM employees WHERE id = 'e-fin'");
same('school without a position: can’t be checked', staff_att_places($bolaEmp, 'staff', $mon)['reason'], 'Ajah Academy has no map position set.');
same('not posted on Friday', staff_att_places($bolaEmp, 'staff', $fri)['reason'], 'Not posted to a school today.');
same('office without a position', staff_att_places($finEmp, 'finance_officer', $mon)['reason'], 'Head office has no map position set.');
same('positions must look right', staff_att_set_position($ops, 'clients', 'c-ajah', 'Ajah somewhere', '150'), 'Map position should look like 6.524400, 3.379200 (latitude, longitude). In Google Maps, right-click the place and click the numbers to copy them.');
same('at least 50 m', staff_att_set_position($ops, 'clients', 'c-ajah', '6.4698, 3.5852', '20'), 'The allowed distance is 50 to 2,000 metres (phone locations wobble, so use at least 50).');
same('Ajah positioned', staff_att_set_position($ops, 'clients', 'c-ajah', '6.469800, 3.585200', '150'), null);
same('a second Ajah site', staff_att_add_branch($ops, 'c-ajah', 'Junior school', '6.4740, 3.5900', '100'), null);
same('Head office positioned', staff_att_set_position($ceo, 'offices', 'off-1', '6.4300, 3.4200', '150'), null);
$pl = staff_att_places($bolaEmp, 'staff', $mon);
same('Bola on Monday: both Ajah sites, not the office', array_column($pl['sites'], 'name'), ['Ajah Academy', 'Ajah Academy (Junior school)']);
same('Lekki on Thursday has no position', staff_att_places($bolaEmp, 'staff', $thu)['reason'], 'Lekki College has no map position set.');
same('office staff: the office', array_column(staff_att_places($finEmp, 'finance_officer', $mon)['sites'], 'name'), ['Head office']);
staff_run("UPDATE clients SET supervisor_user_id = 'sup' WHERE id = 'c-lekki'");
staff_att_set_position($ops, 'clients', 'c-lekki', '6.4400, 3.4700', '150');
$supEmp = staff_one("SELECT * FROM employees WHERE id = 'e-sup'");
same('a supervisor: their schools and the office', array_column(staff_att_places($supEmp, 'supervisor', $mon)['sites'], 'name'), ['Lekki College', 'Head office']);
same('coverage counts schools with staff posted', [staff_att_coverage()['located'], staff_att_coverage()['total']], [2, 2]);

// ---- Distance and the check ------------------------------------------------------------------------------
same('distance', staff_att_distance(6.4698, 3.5852, 6.4698, 3.5852), 0);
check('about 1.1 km per 0.01°', abs(staff_att_distance(6.46, 3.58, 6.47, 3.58) - 1112) < 5);
$sites = [['name' => 'Ajah Academy', 'lat' => 6.4698, 'lng' => 3.5852, 'radius' => 150]];
check('inside the fence', staff_att_check_sites($sites, ['lat' => 6.4705, 'lng' => 3.5852, 'accuracy' => 20])['inside']);
$far = staff_att_check_sites($sites, ['lat' => 6.4800, 'lng' => 3.5852, 'accuracy' => 20]);
check('1.1 km away is outside, not vague', !$far['inside'] && !$far['vague']);
check('the phone’s accuracy stretches the fence', !staff_att_check_sites($sites, ['lat' => 6.4720, 'lng' => 3.5852, 'accuracy' => 50])['inside'] && staff_att_check_sites($sites, ['lat' => 6.4720, 'lng' => 3.5852, 'accuracy' => 500])['inside']);
check('but by at most 100 m', !staff_att_check_sites($sites, ['lat' => 6.4730, 'lng' => 3.5852, 'accuracy' => 500])['inside']);
check('a 2 km reading far away is vague', staff_att_check_sites($sites, ['lat' => 6.5, 'lng' => 3.5852, 'accuracy' => 2000])['vague']);
same('parse a Google Maps position', staff_att_parse_position('6.524400, 3.379200'), [6.5244, 3.3792]);
same('reject nonsense', staff_att_parse_position('200, 3'), null);
same('reading from a form', staff_att_reading(['lat' => '6.5', 'lng' => '3.3', 'accuracy' => '12']), ['lat' => 6.5, 'lng' => 3.3, 'accuracy' => 12.0]);
same('missing reading', staff_att_reading(['lat' => '6.5']), null);
$earlier = [['work_date' => '2030-03-01', 'latitude' => 6.4698, 'longitude' => 3.5852, 'accuracy_meters' => 12]];
check('exact same spot as another day is flagged', str_contains((string) staff_att_suspicious(['lat' => 6.4698, 'lng' => 3.5852, 'accuracy' => 12], $earlier), 'Exactly the same position'));
check('an impossibly exact reading is flagged', str_contains((string) staff_att_suspicious(['lat' => 6.47, 'lng' => 3.58, 'accuracy' => 1], []), 'Unusually exact'));
same('a normal reading isn’t', staff_att_suspicious(['lat' => 6.4701, 'lng' => 3.5853, 'accuracy' => 14], $earlier), null);

// ---- Clocking in and out (location check off) -------------------------------------------------------------
same('no staff record', staff_att_clock($dev, 'in', null)['error'] ?? null, 'Your sign-in isn’t linked to a staff record. Ask HR.');
same('clock out before in', staff_att_clock($kemi, 'out', null)['error'] ?? null, 'Clock in first.');
$r = staff_att_clock($kemi, 'in', null, '203.0.113.9');
check('Kemi clocks in', isset($r['ok']), $r);
$row = staff_att_row('e-kemi', $today);
same('late or on time follows the clock', $row['status'], staff_att_is_late($row['clock_in']) ? 'late' : 'present');
same('the internet address is kept', $row['ip_address'], '203.0.113.9');
same('no location saved when the check is off', $row['latitude'], null);
same('not twice', staff_att_clock($kemi, 'in', null)['error'] ?? null, 'You’ve already clocked in today.');
check('clock out', isset(staff_att_clock($kemi, 'out', null)['ok']));
same('out once', staff_att_clock($kemi, 'out', null)['error'] ?? null, 'You’ve already clocked out today.');

// ---- The location check ---------------------------------------------------------------------------------
staff_att_set_location_rule($ceo, true);
check('switched on', staff_att_settings()['location_on'] === true);
$r = staff_att_clock($fin, 'in', null);
same('location needed', $r['error'] ?? null, 'Clocking in needs your location. Turn on Location for this site (and in your phone settings), then try again.');
same('the attempt is kept', staff_value("SELECT reason FROM clock_attempts WHERE employee_id = 'e-fin'"), 'Didn’t share their location.');
check('the CEO and Ops are told', in_array('Fin Adeyemi’s clock-in was blocked', notes_for('ceo'), true) && in_array('Fin Adeyemi’s clock-in was blocked', notes_for('ops'), true));
$r = staff_att_clock($fin, 'in', ['lat' => 6.4400, 'lng' => 3.4200, 'accuracy' => 20]);
check('1.1 km from the office is refused', str_contains((string) ($r['error'] ?? ''), 'from Head office. Clock in when you get there.'), $r);
same('two attempts kept', (int) staff_value("SELECT COUNT(*) FROM clock_attempts WHERE employee_id = 'e-fin'"), 2);
same('but only one alert in half an hour', count(array_filter(notes_for('ceo'), fn ($t) => $t === 'Fin Adeyemi’s clock-in was blocked')), 1);
$r = staff_att_clock($fin, 'in', ['lat' => 6.5, 'lng' => 3.42, 'accuracy' => 2000]);
check('an approximate reading is explained', str_contains((string) ($r['error'] ?? ''), 'approximate location'), $r);
$r = staff_att_clock($fin, 'in', ['lat' => 6.4304, 'lng' => 3.4201, 'accuracy' => 15]);
check('at the office: in', isset($r['ok']), $r);
$row = staff_att_row('e-fin', $today);
same('site and distance saved', [$row['site_name'], (int) $row['distance_meters'] < 60, (float) $row['latitude']], ['Head office', true, 6.4304]);
same('no flag for a normal reading', $row['geo_flag'], null);
// A fake-location app: the same spot as yesterday.
staff_insert('attendance', ['id' => staff_uuid(), 'employee_id' => 'e-hr', 'work_date' => date('Y-m-d', strtotime("$today -1 day")), 'clock_in' => staff_now(-86400), 'status' => 'present',
    'latitude' => 6.4301, 'longitude' => 3.4202, 'accuracy_meters' => 10, 'created_at' => $now, 'updated_at' => $now]);
$r = staff_att_clock($hr, 'in', ['lat' => 6.4301, 'lng' => 3.4202, 'accuracy' => 10]);
check('the same spot is let in but flagged', isset($r['ok']) && str_contains((string) staff_att_row('e-hr', $today)['geo_flag'], 'Exactly the same position'), $r);
check('and the CEO is told', in_array('Hr Adeyemi’s clock-in looks suspicious', notes_for('ceo'), true));
$r = staff_att_clock($ops, 'in', null);
check('Ops isn’t checked', isset($r['ok']), $r);
same('CEO and Ops need no location on the card', [staff_att_today($ceo)['needs_location'], staff_att_today($fin)['needs_location']], [false, true]);
staff_att_set_location_rule($ceo, false);

// ---- Clocking someone in --------------------------------------------------------------------------------
same('Bola isn’t in', staff_att_row('e-bola', $today), null);
same('clock Bola in', staff_att_clock_for($ops, 'e-bola', 'in'), null);
$row = staff_att_row('e-bola', $today);
same('marked who did it', $row['note'], 'Clocked in by Ops Adeyemi');
check('Bola is told', (bool) array_filter(notes_for('bola'), fn ($t) => str_starts_with($t, 'Ops Adeyemi clocked you in at')));
same('not twice', staff_att_clock_for($ops, 'e-bola', 'in'), 'Bola Adeyemi is already clocked in today.');
same('clock Bola out', staff_att_clock_for($ops, 'e-bola', 'out'), null);
same('both noted', staff_att_row('e-bola', $today)['note'], 'Clocked in by Ops Adeyemi; clocked out by Ops Adeyemi');
same('out needs in', staff_att_clock_for($ops, 'e-sup', 'out'), 'Sup Adeyemi hasn’t clocked in today.');

// ---- Corrections ----------------------------------------------------------------------------------------
same('a reason is needed', staff_att_correct($hr, 'e-kemi', $today, 'excused', ''), 'Give a reason for the change.');
same('not the future', staff_att_correct($hr, 'e-kemi', date('Y-m-d', strtotime("$today +1 day")), 'excused', 'Doctor'), 'You can’t record attendance for a future date.');
same('a known status', staff_att_correct($hr, 'e-kemi', $today, 'sleeping', 'Doctor'), 'Choose a status.');
same('HR corrects Kemi', staff_att_correct($hr, 'e-kemi', $today, 'present', 'Was on a school visit first'), null);
same('the status changes and the clock times stay', [staff_att_row('e-kemi', $today)['status'], staff_att_row('e-kemi', $today)['clock_in'] !== null], ['present', true]);
check('Kemi is told', (bool) array_filter(notes_for('kemi'), fn ($t) => str_starts_with($t, 'Attendance for ')));
same('a day with no record can be set', staff_att_correct($hr, 'e-kemi', $mon > $today ? '2026-03-02' : $mon, 'absent', 'No show'), null);

// ---- Closing a day --------------------------------------------------------------------------------------
staff_run('DELETE FROM attendance');
staff_run('DELETE FROM clock_attempts');
$lastMon = date('Y-m-d', strtotime('monday last week', strtotime($today)));
$lastTue = date('Y-m-d', strtotime("$lastMon +1 day"));
$lastFri = date('Y-m-d', strtotime("$lastMon +4 days"));
$lastSat = date('Y-m-d', strtotime("$lastMon +5 days"));
// Bola's postings start in 2030; Kemi has none, so both are expected every weekday last week.
staff_insert('attendance', ['id' => staff_uuid(), 'employee_id' => 'e-fin', 'work_date' => $lastMon, 'clock_in' => $lastMon . ' 06:30:00', 'status' => 'present', 'created_at' => $now, 'updated_at' => $now]);
staff_insert('leave_requests', ['id' => 'lr-x', 'employee_id' => 'e-kemi', 'leave_type_id' => 'annual', 'start_date' => $lastMon, 'end_date' => $lastMon, 'days' => 1, 'reason' => 'x', 'status' => 'approved', 'created_at' => $now, 'updated_at' => $now]);
same('weekends aren’t closed', staff_att_close_day($lastSat, 'hr'), 0);
same('today can’t be closed', staff_att_close_day($today, 'hr'), 0);
$n = staff_att_close_day($lastMon, 'hr');
same('everyone else expected gets a row (not Fin, who clocked in, nor the CEO)', $n, 5);
same('Kemi was on leave', staff_att_row('e-kemi', $lastMon)['status'], 'leave');
same('Bola absent', staff_att_row('e-bola', $lastMon)['status'], 'absent');
same('the CEO is never marked', staff_att_row('e-ceo', $lastMon), null);
check('Bola is told', (bool) array_filter(notes_for('bola'), fn ($t) => str_starts_with($t, 'Marked absent on')));
same('closing again marks nobody', staff_att_close_day($lastMon, 'hr'), 0);
same('a holiday isn’t closed', staff_att_add_holiday($hr, $lastTue, 'Test holiday'), null);
same('so Tuesday marks nobody', staff_att_close_day($lastTue, 'hr'), 0);
// The nightly job starts from the first real clock-in, and fills the days since.
$r = staff_att_daily($today);
check('the nightly job closes the rest of the days', $r['marked'] > 0 && staff_att_row('e-bola', $lastFri)['status'] === 'absent', $r);
same('nothing before attendance began', (int) staff_value('SELECT COUNT(*) FROM attendance WHERE work_date < ?', [$lastMon]), 0);

// ---- Holidays -------------------------------------------------------------------------------------------
same('the date is needed', staff_att_add_holiday($hr, '', 'X'), 'Enter the date.');
same('no double holiday', staff_att_add_holiday($hr, $lastTue, 'Again'), date('j M Y', strtotime($lastTue)) . ' is already a holiday.');
$fixed = staff_att_fixed_holidays(2027);
same('Easter 2027 holidays', [array_search('Good Friday', $fixed, true), array_search('Easter Monday', $fixed, true)], ['2027-03-26', '2027-03-29']);
same('Easter 2030', array_search('Good Friday', staff_att_fixed_holidays(2030), true), '2030-04-19');
same('add the fixed ones', staff_att_add_fixed_holidays($hr, 2030), 8);
same('not twice', staff_att_add_fixed_holidays($hr, 2030), 0);
same('making a day a holiday clears absences', [staff_att_add_holiday($hr, $lastFri, 'Surprise holiday'), staff_att_row('e-bola', $lastFri)['status']], [null, 'holiday']);
same('working days skip weekends and holidays', staff_att_working_days('2030-12-22', '2030-12-31'), ['2030-12-23', '2030-12-24', '2030-12-27', '2030-12-30', '2030-12-31']);
$hid = staff_value("SELECT id FROM holidays WHERE name = 'Surprise holiday'");
same('remove a holiday', staff_att_remove_holiday($hr, $hid), null);

// ---- Leave ----------------------------------------------------------------------------------------------
same('a kind is needed', staff_leave_ask($bola, ['start_date' => $mon, 'reason' => 'x'])['error'] ?? null, 'Choose the kind of leave.');
same('dates are needed', staff_leave_ask($bola, ['leave_type_id' => 'annual', 'reason' => 'x'])['error'] ?? null, 'Enter the first and last days.');
same('backwards dates', staff_leave_ask($bola, ['leave_type_id' => 'annual', 'start_date' => $wed, 'end_date' => $mon, 'reason' => 'x'])['error'] ?? null, 'The last day is before the first.');
same('a weekend needs no leave', staff_leave_ask($bola, ['leave_type_id' => 'annual', 'start_date' => $sat, 'end_date' => '2030-03-10', 'reason' => 'x'])['error'] ?? null, 'Those dates are all weekends or public holidays: no leave needed.');
same('a reason is needed', staff_leave_ask($bola, ['leave_type_id' => 'annual', 'start_date' => $mon, 'end_date' => $wed])['error'] ?? null, 'Say briefly what it’s for.');
same('not more than is left', staff_leave_ask($bola, ['leave_type_id' => 'compassionate', 'start_date' => $mon, 'end_date' => '2030-03-15', 'reason' => 'Funeral'])['error'] ?? null, 'That’s 10 working days, but you have 5 days of compassionate leave left for 2030.');
same('not long ago', staff_leave_ask($bola, ['leave_type_id' => 'annual', 'start_date' => '2020-01-06', 'reason' => 'x'])['error'] ?? null, 'That’s more than 30 days ago. Ask HR to record it.');
$lr = staff_leave_ask($bola, ['leave_type_id' => 'annual', 'start_date' => $mon, 'end_date' => '2030-03-11', 'reason' => 'Family trip']);
check('Bola asks for leave', is_string($lr), $lr);
same('6 working days (Mon to the next Mon)', (int) staff_value('SELECT days FROM leave_requests WHERE id = ?', [$lr]), 6);
check('the deciders are told, not Bola', in_array('Leave request: Bola Adeyemi', notes_for('hr'), true) && in_array('Leave request: Bola Adeyemi', notes_for('ceo'), true) && !in_array('Leave request: Bola Adeyemi', notes_for('bola'), true));
same('no overlapping request', staff_leave_ask($bola, ['leave_type_id' => 'sick', 'start_date' => $wed, 'reason' => 'Flu'])['error'] ?? null, 'You already have leave asked for or approved on some of those days.');
$bal = array_column(staff_leave_balances('e-bola', 2030), null, 'id');
same('waiting counts against the balance', [$bal['annual']['pending'], $bal['annual']['left']], [6, 14]);
same('unlimited unpaid leave', $bal['unpaid']['left'], null);
$req = staff_leave_request($lr);
check('Bola can see it; Kemi can’t; HR can', staff_leave_can_see($bola, $req) && !staff_leave_can_see($kemi, $req) && staff_leave_can_see($hr, $req));
same('Bola can’t decide her own', staff_leave_decide($bola, $req, true, ''), 'Only the CEO, Welfare/HR or Ops decide leave.');
$hrReq = staff_leave_ask($hr, ['leave_type_id' => 'annual', 'start_date' => '2030-05-06', 'reason' => 'Rest']);
same('HR can’t approve their own', staff_leave_decide($hr, staff_leave_request($hrReq), true, ''), 'Someone else has to decide your own leave.');
same('declining needs a reason', staff_leave_decide($hr, $req, false, ''), 'Say why, so they know.');
same('HR approves', staff_leave_decide($hr, $req, true, 'Enjoy'), null);
check('Bola is told', in_array('Leave approved: Annual leave', notes_for('bola'), true));
same('decided once', staff_leave_decide($ceo, staff_leave_request($lr), false, 'No'), 'This request has already been decided.');
$bal = array_column(staff_leave_balances('e-bola', 2030), null, 'id');
same('now taken', [$bal['annual']['used'], $bal['annual']['pending'], $bal['annual']['left']], [6, 0, 14]);
same('on leave that day', staff_att_on_leave('e-bola', $wed)['type_name'], 'Annual leave');
same('Kemi can’t withdraw Bola’s', staff_leave_cancel($kemi, staff_leave_request($lr)), 'Only the person who asked can withdraw it.');
same('Bola withdraws (it hasn’t started)', staff_leave_cancel($bola, staff_leave_request($lr)), null);
check('the approver is told', in_array('Leave withdrawn: Bola Adeyemi', notes_for('hr'), true));
// Approving leave turns absences in the range into leave.
staff_insert('attendance', ['id' => staff_uuid(), 'employee_id' => 'e-kemi', 'work_date' => $lastTue, 'status' => 'absent', 'created_at' => $now, 'updated_at' => $now]);
staff_run("UPDATE leave_requests SET status = 'cancelled' WHERE id = 'lr-x'");
$sick = staff_leave_ask($kemi, ['leave_type_id' => 'sick', 'start_date' => $lastMon, 'end_date' => $lastFri, 'reason' => 'Malaria']);
check('Kemi asks for sick leave after the fact', is_string($sick), $sick);
same('approved by Ops', staff_leave_decide($ops, staff_leave_request($sick), true, ''), null);
same('Monday’s absence became leave', staff_att_row('e-kemi', $lastMon)['status'], 'leave');
// A document with the request.
$tmp = tempnam(sys_get_temp_dir(), 'att');
file_put_contents($tmp, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
$withDoc = staff_leave_ask($kemi, ['leave_type_id' => 'sick', 'start_date' => '2030-06-03', 'reason' => 'Surgery'], ['name' => 'note.pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)]);
check('a sick note can be attached', is_string($withDoc) && staff_value('SELECT document_name FROM leave_requests WHERE id = ?', [$withDoc]) === 'note.pdf', $withDoc);
@unlink($tmp);

// ---- Payroll from the register -------------------------------------------------------------------------
$period = '2030-04';
check('a month nobody clocked in uses typed days', !staff_payroll_days_from_register($period));
staff_insert('payroll_days', ['period' => $period, 'employee_id' => 'e-bola', 'late_days' => 3, 'absent_days' => 1, 'updated_by' => 'hr', 'updated_at' => $now]);
same('typed days used', staff_payroll_days($period)['e-bola']['late_days'], 3);
$add = function (string $emp, string $date, string $status, bool $clocked = true) use ($now) {
    staff_insert('attendance', ['id' => staff_uuid(), 'employee_id' => $emp, 'work_date' => $date, 'clock_in' => $clocked ? $date . ' 07:30:00' : null, 'status' => $status, 'created_at' => $now, 'updated_at' => $now]);
};
$add('e-bola', '2030-04-01', 'late');
$add('e-bola', '2030-04-02', 'late');
$add('e-bola', '2030-04-03', 'absent', false);
$add('e-bola', '2030-04-22', 'absent', false);   // Easter Monday 2030
$add('e-kemi', '2030-04-08', 'late');
$add('e-kemi', '2030-04-09', 'absent', false);
staff_insert('leave_requests', ['id' => 'lr-k', 'employee_id' => 'e-kemi', 'leave_type_id' => 'annual', 'start_date' => '2030-04-09', 'end_date' => '2030-04-09', 'days' => 1, 'reason' => 'x', 'status' => 'approved', 'created_at' => $now, 'updated_at' => $now]);
check('once anyone clocks in, the register is used', staff_payroll_days_from_register($period));
$d = staff_payroll_days($period);
same('Bola: 2 late, 1 absent (the holiday doesn’t count)', [$d['e-bola']['late_days'], $d['e-bola']['absent_days']], [2, 1]);
same('Kemi: 1 late, approved leave doesn’t count', [$d['e-kemi']['late_days'], $d['e-kemi']['absent_days']], [1, 0]);
same('typing days is refused for that month', staff_payroll_save_days($hr, $period, ['e-bola' => '0'], ['e-bola' => '0']), 'This month’s days come from the attendance register. Correct them there.');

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
$_SERVER['REQUEST_URI'] = '/attendance';
staff_att_clock($kemi, 'in', null);
$pages = [
    'my attendance (teacher)' => ['staff_page_attendance', [$kemi]],
    'my attendance (not clocked in)' => ['staff_page_attendance', [$bola]],
    'my attendance (no staff record)' => ['staff_page_attendance', [$dev]],
    'register today (Ops)' => ['staff_page_attendance_register', [$ops]],
    'register last Monday (HR)' => ['staff_page_attendance_register', [$hr], ['date' => $lastMon]],
    'register (supervisor)' => ['staff_page_attendance_register', [$sup], ['date' => $lastSat]],
    'one person' => ['staff_page_attendance_person', [$hr, 'e-bola'], ['month' => '2030-04']],
    'one person this month' => ['staff_page_attendance_person', [$ops, 'e-kemi']],
    'leave (staff)' => ['staff_page_leave', [$bola]],
    'leave (HR)' => ['staff_page_leave', [$hr], ['show' => 'all']],
    'ask for leave' => ['staff_page_leave_new', [$kemi]],
    'one request (HR deciding)' => ['staff_page_leave_one', [$ceo, $hrReq]],
    'one request (mine)' => ['staff_page_leave_one', [$kemi, $withDoc]],
    'postings' => ['staff_page_postings', [$ops]],
    'postings (supervisor, ended)' => ['staff_page_postings', [$sup], ['show' => 'all']],
    'places (CEO)' => ['staff_page_att_places', [$ceo]],
    'places (Ops)' => ['staff_page_att_places', [$ops]],
    'holidays' => ['staff_page_att_holidays', [$hr], ['year' => '2030']],
    'home with the clock card' => ['staff_page_home', [$bola]],
];
foreach ($pages as $name => $spec) {
    $html = $render($spec[0], $spec[1], $spec[2] ?? []);
    check("page renders: $name", str_contains($html, '</html>') && !str_starts_with($html, 'ERROR'), mb_substr($html, 0, 300));
}
$html = $render('staff_page_leave_one', [$bola, $hrReq]);
check('Bola can’t open HR’s leave', !str_contains($html, 'Rest'));
$html = $render('staff_page_leave_one', [$ceo, $hrReq]);
check('the CEO gets Approve and Decline', str_contains($html, '/approve') && str_contains($html, '/decline'));
$html = $render('staff_page_attendance', [$bola]);
check('staff see only their own tabs', !str_contains($html, '/attendance/register"') && str_contains($html, '/attendance/leave"'));
$html = $render('staff_page_attendance_register', [$ops]);
check('Ops can clock people in from the register', str_contains($html, '/attendance/register/clock-for'));
$html = $render('staff_page_attendance_register', [$sup]);
check('the supervisor can’t change or clock anyone', !str_contains($html, '/attendance/register/clock-for') && !str_contains($html, '/attendance/register/correct'));
$html = $render('staff_page_home', [$kemi]);
check('Kemi’s home shows the clock card', str_contains($html, 'Clock out') || str_contains($html, 'Done for today') || staff_att_is_weekend($today));
$runPeriod = substr($lastMon, 0, 7);
$started = staff_payroll_start($hr, $runPeriod);
check('a payroll run for last week’s month', !isset($started['error']), $started);
$html = $render('staff_page_payroll_run', [$hr, $runPeriod]);
check('payroll shows the days from the register, not the typing form', str_contains($html, 'From the <a href="/attendance/register">attendance register</a>') && !str_contains($html, '/days"'), mb_substr($html, 0, 300));

echo ($failures ? "$failures FAILED, " : '') . "$passes passed" . PHP_EOL;
exit($failures ? 1 : 0);
