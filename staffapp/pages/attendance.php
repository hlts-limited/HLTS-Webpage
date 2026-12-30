<?php
/**
 * Attendance pages: my clock-in and days, the daily register (managers), one person's month,
 * leave, postings to schools, map positions for the clock-in check, and public holidays.
 */

declare(strict_types=1);

function staff_att_view(array $session, string $view, string $title, string $tab, array $vars = [], int $status = 200): void
{
    staff_app_view($session, $view, $vars + [
        'title' => $title, 'current' => '/attendance', 'tab' => $tab, 'flash' => staff_take_flash($session),
        'pendingLeave' => staff_can($session['roles'], 'leave.decide') ? (int) staff_value("SELECT COUNT(*) FROM leave_requests WHERE status = 'pending'") : 0,
    ], $status);
}

function staff_att_back(array $session, string $to, ?string $error, string $ok): void
{
    staff_flash($session, $error ?? $ok);
    staff_redirect($to);
}

function staff_att_date_param(string $name, string $default): string
{
    $d = (string) ($_GET[$name] ?? '');
    return staff_task_valid_date($d) ? $d : $default;
}

function staff_att_month_param(): string
{
    $m = (string) ($_GET['month'] ?? '');
    return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) ? $m : substr(staff_fin_today(), 0, 7);
}

// ---- Mine -----------------------------------------------------------------------------------------------

function staff_page_attendance(array $session): void
{
    $today = staff_fin_today();
    $card = staff_att_today($session);
    $from = date('Y-m-d', strtotime("$today -41 days"));
    staff_att_view($session, 'attendance', 'Attendance', 'mine', [
        'card' => $card,
        'history' => $card ? staff_att_history($card['employee']['id'], $from, $today) : [],
        'days' => array_values(array_filter(staff_att_dates($from, $today), fn ($d) => !staff_att_is_weekend($d))),
        'holidays' => staff_att_holiday_set($from, $today),
        'balances' => $card ? staff_leave_balances($card['employee']['id']) : [],
        'myLeave' => $card ? staff_leave_requests(['employee' => $card['employee']['id'], 'from' => date('Y-m-d', strtotime("$today -60 days"))]) : [],
    ]);
}

function staff_post_attendance_clock(array $session): void
{
    $kind = ($_POST['kind'] ?? '') === 'out' ? 'out' : 'in';
    $r = staff_att_clock($session, $kind, staff_att_reading($_POST), staff_client_ip());
    $back = !empty($r['teaching']) ? '/teaching' : (($_POST['back'] ?? '') === '/' ? '/' : '/attendance');
    staff_flash($session, $r['ok'] ?? $r['error']);
    staff_redirect($back);
}

// ---- Register (managers) ----------------------------------------------------------------------------------

function staff_page_attendance_register(array $session): void
{
    $today = staff_fin_today();
    $date = min(staff_att_date_param('date', $today), $today);
    $register = staff_att_register($date);
    staff_att_view($session, 'attendance-register', 'Register', 'register', [
        'date' => $date, 'today' => $today, 'register' => $register, 'counts' => staff_att_register_counts($register),
        'holiday' => staff_att_holiday($date), 'weekend' => staff_att_is_weekend($date),
        'blocked' => staff_can($session['roles'], 'attendance.clockFor') ? staff_att_blocked_list() : [],
        'lateAfter' => staff_att_late_after(),
        'locationOn' => staff_att_settings()['location_on'],
    ]);
}

function staff_post_attendance_correct(array $session): void
{
    $date = (string) ($_POST['work_date'] ?? '');
    $error = staff_att_correct($session, (string) ($_POST['employee_id'] ?? ''), $date, (string) ($_POST['status'] ?? ''), (string) ($_POST['note'] ?? ''));
    $back = ($_POST['back'] ?? '') === 'person' ? '/attendance/people/' . rawurlencode((string) $_POST['employee_id']) . '?month=' . substr($date, 0, 7)
        : '/attendance/register?date=' . rawurlencode($date);
    staff_att_back($session, $back, $error, 'Attendance updated. They’ve been told.');
}

function staff_post_attendance_clock_for(array $session): void
{
    $kind = ($_POST['kind'] ?? '') === 'out' ? 'out' : 'in';
    $error = staff_att_clock_for($session, (string) ($_POST['employee_id'] ?? ''), $kind);
    staff_att_back($session, '/attendance/register', $error, $kind === 'in' ? 'Clocked in. They’ve been told.' : 'Clocked out. They’ve been told.');
}

function staff_post_attendance_close(array $session): void
{
    $date = (string) ($_POST['date'] ?? '');
    $error = null;
    if (!staff_task_valid_date($date) || $date >= staff_fin_today()) {
        $error = 'You can only close a day that has ended.';
    } elseif (staff_att_is_weekend($date) || staff_att_holiday($date)) {
        $error = 'That isn’t a working day.';
    }
    $n = $error ? 0 : staff_att_close_day($date, $session['user_id']);
    staff_att_back($session, '/attendance/register?date=' . rawurlencode($date), $error,
        $n ? "$n marked absent or on leave." : 'Everyone expected that day already has a record.');
}

function staff_page_attendance_person(array $session, string $id): void
{
    $emp = staff_one('SELECT * FROM employees WHERE id = ? AND deleted_at IS NULL', [$id]);
    if (!$emp) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    $month = staff_att_month_param();
    $from = "$month-01";
    $to = min(date('Y-m-t', strtotime($from)), staff_fin_today());
    $role = staff_att_role($emp) ?? 'staff';
    $expected = $to >= $from ? staff_att_expected([['id' => $emp['id'], 'role' => $role]], $from, $to)[$emp['id']] : [];
    staff_att_view($session, 'attendance-person', $emp['full_name'], 'register', [
        'emp' => $emp, 'month' => $month, 'from' => $from, 'to' => $to,
        'days' => $to >= $from ? array_values(array_filter(staff_att_dates($from, $to), fn ($d) => !staff_att_is_weekend($d))) : [],
        'expected' => array_fill_keys($expected, true),
        'history' => staff_att_history($emp['id'], $from, date('Y-m-t', strtotime($from))),
        'holidays' => staff_att_holiday_set($from, date('Y-m-t', strtotime($from))),
        'payroll' => staff_att_days_for_payroll($month)[$emp['id']] ?? ['late_days' => 0, 'absent_days' => 0],
        'postings' => staff_postings(['employee' => $emp['id'], 'status' => 'current']),
        'balances' => staff_leave_balances($emp['id'], (int) substr($month, 0, 4)),
    ]);
}

// ---- Leave ------------------------------------------------------------------------------------------------

function staff_page_leave(array $session): void
{
    $emp = staff_att_my_employee($session['user_id']);
    $decide = staff_can($session['roles'], 'leave.decide');
    $show = in_array($_GET['show'] ?? '', ['pending', 'approved', 'declined', 'cancelled', 'all'], true) ? $_GET['show'] : 'pending';
    staff_att_view($session, 'attendance-leave', 'Leave', 'leave', [
        'emp' => $emp,
        'balances' => $emp ? staff_leave_balances($emp['id']) : [],
        'mine' => $emp ? staff_leave_requests(['employee' => $emp['id']]) : [],
        'decide' => $decide,
        'show' => $show,
        'queue' => $decide ? staff_leave_requests($show === 'all' ? [] : ['status' => $show]) : [],
        'away' => staff_leave_on(staff_fin_today(), date('Y-m-d', strtotime(staff_fin_today() . ' +14 days'))),
    ]);
}

function staff_page_leave_new(array $session, array $vars = [], int $status = 200): void
{
    $emp = staff_att_my_employee($session['user_id']);
    staff_att_view($session, 'attendance-leave-form', 'Ask for leave', 'leave', $vars + [
        'emp' => $emp,
        'types' => staff_leave_types(),
        'balances' => $emp ? staff_leave_balances($emp['id']) : [],
        'input' => $vars['input'] ?? ['leave_type_id' => 'annual', 'start_date' => '', 'end_date' => '', 'reason' => ''],
    ], $status);
}

function staff_post_leave_new(array $session): void
{
    $r = staff_leave_ask($session, $_POST, $_FILES['document'] ?? null);
    if (is_array($r)) {
        staff_page_leave_new($session, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    staff_att_back($session, '/attendance/leave/' . $r, null, 'Sent. You’ll be told when it’s decided.');
}

function staff_leave_for(array $session, string $id): ?array
{
    $lr = staff_leave_request($id);
    return $lr && staff_leave_can_see($session, $lr) ? $lr : null;
}

function staff_page_leave_one(array $session, string $id): void
{
    $lr = staff_leave_for($session, $id);
    if (!$lr) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    $year = (int) substr($lr['start_date'], 0, 4);
    staff_att_view($session, 'attendance-leave-one', 'Leave request', 'leave', [
        'lr' => $lr,
        'balances' => staff_leave_balances($lr['employee_id'], $year),
        'year' => $year,
        'clash' => staff_all("SELECT lr.start_date, lr.end_date, e.full_name, lt.name AS type_name FROM leave_requests lr JOIN employees e ON e.id = lr.employee_id
            JOIN leave_types lt ON lt.id = lr.leave_type_id WHERE lr.status = 'approved' AND lr.id <> ? AND lr.start_date <= ? AND lr.end_date >= ? ORDER BY lr.start_date",
            [$lr['id'], $lr['end_date'], $lr['start_date']]),
        'canDecide' => staff_can($session['roles'], 'leave.decide') && $lr['status'] === 'pending' && $lr['employee_user_id'] !== $session['user_id'],
        'canCancel' => $lr['employee_user_id'] === $session['user_id'] && ($lr['status'] === 'pending' || ($lr['status'] === 'approved' && $lr['start_date'] > staff_fin_today())),
    ]);
}

function staff_post_leave_action(array $session, string $id, string $action): void
{
    $lr = staff_leave_for($session, $id);
    if (!$lr) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    $note = (string) ($_POST['note'] ?? '');
    [$error, $ok] = match ($action) {
        'approve' => [staff_leave_decide($session, $lr, true, $note), 'Approved. They’ve been told.'],
        'decline' => [staff_leave_decide($session, $lr, false, $note), 'Declined. They’ve been told.'],
        default => [staff_leave_cancel($session, $lr), 'Withdrawn.'],
    };
    staff_att_back($session, '/attendance/leave/' . $id, $error, $ok);
}

function staff_page_leave_document(array $session, string $id): void
{
    $lr = staff_leave_for($session, $id);
    if (!$lr || !$lr['document_stored']) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    staff_send_file($lr['document_stored'], (string) $lr['document_name'], (string) $lr['document_type']);
}

// ---- Postings ---------------------------------------------------------------------------------------------

function staff_page_postings(array $session, array $vars = [], int $status = 200): void
{
    $show = in_array($_GET['show'] ?? '', ['current', 'coming', 'ended', 'all'], true) ? $_GET['show'] : 'current';
    $client = (string) ($_GET['school'] ?? '');
    staff_att_view($session, 'attendance-postings', 'Postings', 'postings', $vars + [
        'show' => $show, 'client' => $client,
        'postings' => staff_postings(['status' => $show, 'client' => $client]),
        'schools' => staff_all("SELECT id, name, kind FROM clients WHERE active = 1 ORDER BY CASE WHEN kind = 'school' THEN 0 ELSE 1 END, name"),
        'people' => staff_task_people(),
        'canWrite' => staff_can($session['roles'], 'deployments.write'),
        'input' => $vars['input'] ?? ['days' => array_keys(STAFF_ATT_WEEKDAYS), 'role' => 'ict_teacher', 'start_date' => staff_fin_today()],
        'unposted' => staff_all("SELECT e.id, e.full_name FROM employees e JOIN users u ON u.id = e.user_id AND u.active = 1 AND u.role = 'staff'
            WHERE e.active = 1 AND e.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM postings p WHERE p.employee_id = e.id AND (p.end_date IS NULL OR p.end_date >= ?))
            ORDER BY e.full_name", [staff_fin_today()]),
    ], $status);
}

function staff_post_posting_new(array $session): void
{
    $r = staff_posting_add($session, $_POST);
    if (is_array($r)) {
        staff_page_postings($session, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    staff_att_back($session, '/attendance/postings', null, 'Posted. They’ve been told.');
}

function staff_post_posting_action(array $session, string $id, string $action): void
{
    $p = staff_posting($id);
    if (!$p) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    $error = $action === 'days'
        ? staff_posting_set_days($session, $p, (array) ($_POST['days'] ?? []))
        : staff_posting_end($session, $p, (string) ($_POST['end_date'] ?? ''), (string) ($_POST['reason'] ?? ''));
    staff_att_back($session, '/attendance/postings', $error, $action === 'days' ? 'Days changed.' : 'Posting ended.');
}

// ---- Places (map positions) --------------------------------------------------------------------------------

function staff_page_att_places(array $session): void
{
    $cov = staff_att_coverage();
    $branches = [];
    foreach (staff_all('SELECT * FROM client_locations ORDER BY name') as $b) {
        $branches[$b['client_id']][] = $b;
    }
    staff_att_view($session, 'attendance-places', 'Places', 'places', [
        'coverage' => $cov,
        'branches' => $branches,
        'offices' => staff_all('SELECT * FROM offices ORDER BY name'),
        'locationOn' => staff_att_settings()['location_on'],
        'canSwitch' => staff_can($session['roles'], 'settings.manage'),
        'supervisors' => staff_all("SELECT id, name FROM users WHERE active = 1 AND (role = 'supervisor' OR extra_roles LIKE '%supervisor%') ORDER BY name"),
    ]);
}

function staff_post_att_position(array $session): void
{
    $table = ($_POST['kind'] ?? '') === 'office' ? 'offices' : 'clients';
    if ($table === 'offices' && !staff_can($session['roles'], 'settings.manage')) {
        staff_att_back($session, '/attendance/places', 'Only the CEO sets office positions.', '');
        return;
    }
    $error = staff_att_set_position($session, $table, (string) ($_POST['id'] ?? ''), (string) ($_POST['position'] ?? ''), (string) ($_POST['radius'] ?? ''));
    if ($error === null && $table === 'clients' && array_key_exists('supervisor_user_id', $_POST)) {
        $sup = (string) $_POST['supervisor_user_id'];
        staff_run('UPDATE clients SET supervisor_user_id = ? WHERE id = ?', [$sup !== '' && staff_value('SELECT 1 FROM users WHERE id = ?', [$sup]) ? $sup : null, (string) $_POST['id']]);
    }
    staff_att_back($session, '/attendance/places', $error, 'Saved.');
}

function staff_post_att_branch(array $session): void
{
    $id = (string) ($_POST['client_id'] ?? '');
    $error = staff_value('SELECT 1 FROM clients WHERE id = ?', [$id])
        ? staff_att_add_branch($session, $id, (string) ($_POST['name'] ?? ''), (string) ($_POST['position'] ?? ''), (string) ($_POST['radius'] ?? '150'))
        : 'Choose the school.';
    staff_att_back($session, '/attendance/places', $error, 'Place added.');
}

function staff_post_att_branch_remove(array $session, string $id): void
{
    $b = staff_one('SELECT * FROM client_locations WHERE id = ?', [$id]);
    if ($b) {
        staff_run('DELETE FROM client_locations WHERE id = ?', [$id]);
        staff_audit('attendance.branch_removed', $session['user_id'], 'client', $b['client_id'], ['name' => $b['name']]);
    }
    staff_att_back($session, '/attendance/places', null, 'Place removed.');
}

function staff_post_att_location_rule(array $session): void
{
    $on = !empty($_POST['on']);
    staff_att_set_location_rule($session, $on);
    staff_att_back($session, '/attendance/places', null, $on ? 'Location check is on: staff must be at their school or office to clock in.' : 'Location check is off: staff can clock in from anywhere.');
}

// ---- Holidays ---------------------------------------------------------------------------------------------

function staff_page_att_holidays(array $session): void
{
    $year = (int) ($_GET['year'] ?? date('Y'));
    $year = $year >= 2020 && $year <= 2100 ? $year : (int) date('Y');
    $have = array_column(staff_att_holidays($year), 'holiday_date');
    staff_att_view($session, 'attendance-holidays', 'Public holidays', 'holidays', [
        'year' => $year, 'holidays' => staff_att_holidays($year),
        'missingFixed' => array_diff_key(staff_att_fixed_holidays($year), array_flip($have)),
    ]);
}

function staff_post_att_holiday(array $session): void
{
    $date = (string) ($_POST['holiday_date'] ?? '');
    $error = staff_att_add_holiday($session, $date, (string) ($_POST['name'] ?? ''));
    staff_att_back($session, '/attendance/holidays?year=' . (int) substr($date, 0, 4), $error, 'Holiday added.');
}

function staff_post_att_holiday_fixed(array $session): void
{
    $year = (int) ($_POST['year'] ?? 0);
    $n = $year >= 2020 && $year <= 2100 ? staff_att_add_fixed_holidays($session, $year) : 0;
    staff_att_back($session, '/attendance/holidays?year=' . $year, null, $n ? "$n holidays added." : 'They’re all there already.');
}

function staff_post_att_holiday_remove(array $session, string $id): void
{
    $year = (int) substr((string) staff_value('SELECT holiday_date FROM holidays WHERE id = ?', [$id]), 0, 4);
    staff_att_back($session, '/attendance/holidays' . ($year ? "?year=$year" : ''), staff_att_remove_holiday($session, $id), 'Holiday removed.');
}
