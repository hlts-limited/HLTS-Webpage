<?php
/**
 * Attendance (Stage 9a), carried over from the old app: staff clock in and out; when the CEO turns
 * the location check on, clock-in must be at one of the person's places (the schools they're posted
 * to that weekday, schools they supervise, or their office), within the place's radius. Refused
 * attempts are kept and the CEO and Ops are told. The CEO and Ops Manager aren't checked and can
 * clock anyone in. Late = after the start time plus the grace minutes (Payroll → Rates). Each night
 * the day is closed: anyone expected who didn't clock in is marked absent (or on leave). Leave is
 * asked for here and decided by the CEO, Welfare/HR or Ops. Public holidays aren't working days.
 */

declare(strict_types=1);

const STAFF_ATT_STATUS = ['present' => 'On time', 'late' => 'Late', 'absent' => 'Absent', 'leave' => 'On leave', 'excused' => 'Excused', 'holiday' => 'Holiday'];
const STAFF_ATT_WEEKDAYS = ['mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri'];
const STAFF_POSTING_ROLES = ['ict_teacher' => 'ICT teacher', 'technician' => 'Technician', 'lab_assistant' => 'Lab assistant', 'supervisor' => 'Supervisor', 'other' => 'Other'];
const STAFF_ATT_EXEMPT_ROLES = ['ceo', 'ops_manager'];
/** Readings vaguer than this can't place someone (phone on Wi-Fi or mast location only). */
const STAFF_ATT_MAX_ACCURACY = 1000;
/** At most this much of the phone's own uncertainty is added to a place's radius. */
const STAFF_ATT_ACCURACY_CAP = 100;
/** How far back the nightly job fills in days nobody closed. */
const STAFF_ATT_CLOSE_BACK_DAYS = 14;
const STAFF_LEAVE_DOC_TYPES = ['pdf', 'jpg', 'png', 'webp'];
const STAFF_LEAVE_DOC_MAX = 4000000;

function staff_att_settings(): array
{
    $v = json_decode((string) staff_value("SELECT value FROM settings WHERE name = 'attendance'"), true);
    return (is_array($v) ? $v : []) + ['location_on' => false];
}

function staff_att_weekday(string $date): string
{
    return strtolower(date('D', strtotime($date)));
}

function staff_att_is_weekend(string $date): bool
{
    return (int) date('N', strtotime($date)) >= 6;
}

/** Every date from $from to $to inclusive. */
function staff_att_dates(string $from, string $to): array
{
    $out = [];
    for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime("$d +1 day"))) {
        $out[] = $d;
    }
    return $out;
}

function staff_att_holiday(string $date): ?array
{
    return staff_one('SELECT * FROM holidays WHERE holiday_date = ?', [$date]);
}

function staff_att_holiday_set(string $from, string $to): array
{
    return array_fill_keys(array_column(staff_all('SELECT holiday_date FROM holidays WHERE holiday_date BETWEEN ? AND ?', [$from, $to]), 'holiday_date'), true);
}

/** Working days (weekdays that aren't public holidays) between two dates. */
function staff_att_working_days(string $from, string $to): array
{
    $hol = staff_att_holiday_set($from, $to);
    return array_values(array_filter(staff_att_dates($from, $to), fn ($d) => !staff_att_is_weekend($d) && !isset($hol[$d])));
}

/** The sign-in role of an employee ('staff' for teachers), or null if they can't sign in. */
function staff_att_role(array $employee): ?string
{
    if (empty($employee['user_id'])) {
        return null;
    }
    $u = staff_one('SELECT role, active FROM users WHERE id = ?', [$employee['user_id']]);
    return $u && (int) $u['active'] ? (string) $u['role'] : null;
}

function staff_att_my_employee(string $userId): ?array
{
    return staff_one('SELECT * FROM employees WHERE user_id = ? AND deleted_at IS NULL AND active = 1', [$userId]);
}

// ---- Lateness -------------------------------------------------------------------------------------------

/** Late = clocked in after the start time plus the grace minutes (Lagos time). */
function staff_att_is_late(string $clockInUtc, ?array $rates = null): bool
{
    $rates ??= staff_payroll_rates();
    [$h, $m] = array_map('intval', explode(':', (string) ($rates['work_start'] ?? '07:45')));
    $limit = $h * 60 + $m + (int) ($rates['late_grace_minutes'] ?? 0);
    $t = (new DateTimeImmutable($clockInUtc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Lagos'));
    return ((int) $t->format('G')) * 60 + (int) $t->format('i') > $limit;
}

function staff_att_late_after(?array $rates = null): string
{
    $rates ??= staff_payroll_rates();
    [$h, $m] = array_map('intval', explode(':', (string) ($rates['work_start'] ?? '07:45')));
    $mins = $h * 60 + $m + (int) ($rates['late_grace_minutes'] ?? 0);
    return sprintf('%02d:%02d', intdiv($mins, 60), $mins % 60);
}

// ---- Postings -------------------------------------------------------------------------------------------

function staff_postings(array $f = []): array
{
    $where = ['1 = 1'];
    $args = [];
    $today = staff_fin_today();
    if (($f['status'] ?? 'current') === 'current') {
        $where[] = 'p.start_date <= ? AND (p.end_date IS NULL OR p.end_date >= ?)';
        array_push($args, $today, $today);
    } elseif (($f['status'] ?? '') === 'ended') {
        $where[] = 'p.end_date < ?';
        $args[] = $today;
    } elseif (($f['status'] ?? '') === 'coming') {
        $where[] = 'p.start_date > ?';
        $args[] = $today;
    }
    foreach (['employee' => 'p.employee_id', 'client' => 'p.client_id'] as $k => $col) {
        if (!empty($f[$k])) {
            $where[] = "$col = ?";
            $args[] = $f[$k];
        }
    }
    return staff_all('SELECT p.*, e.full_name, e.employee_code, c.name AS client_name FROM postings p
        JOIN employees e ON e.id = p.employee_id JOIN clients c ON c.id = p.client_id
        WHERE ' . implode(' AND ', $where) . ' ORDER BY c.name, e.full_name, p.start_date DESC', $args);
}

function staff_posting(string $id): ?array
{
    return staff_one('SELECT p.*, e.full_name, c.name AS client_name FROM postings p JOIN employees e ON e.id = p.employee_id
        JOIN clients c ON c.id = p.client_id WHERE p.id = ?', [$id]);
}

function staff_posting_days_label(string $days): string
{
    $d = array_filter(explode(',', $days));
    if (count($d) === 5) {
        return 'Mon–Fri';
    }
    return implode(', ', array_map(fn ($x) => STAFF_ATT_WEEKDAYS[$x] ?? $x, $d));
}

/** Post someone to a school. Returns the id or ['error']. */
function staff_posting_add(array $session, array $in): string|array
{
    $emp = staff_one('SELECT id, full_name, user_id FROM employees WHERE id = ? AND active = 1 AND deleted_at IS NULL', [(string) ($in['employee_id'] ?? '')]);
    if (!$emp) {
        return ['error' => 'Choose who you’re posting.'];
    }
    $client = staff_one("SELECT id, name FROM clients WHERE id = ? AND active = 1", [(string) ($in['client_id'] ?? '')]);
    if (!$client) {
        return ['error' => 'Choose the school.'];
    }
    $role = (string) ($in['role'] ?? 'ict_teacher');
    if (!isset(STAFF_POSTING_ROLES[$role])) {
        return ['error' => 'Choose their role there.'];
    }
    $days = array_values(array_intersect(array_keys(STAFF_ATT_WEEKDAYS), (array) ($in['days'] ?? [])));
    if (!$days) {
        return ['error' => 'Tick the days they work there.'];
    }
    $start = trim((string) ($in['start_date'] ?? ''));
    if (!staff_task_valid_date($start)) {
        return ['error' => 'Enter the start date.'];
    }
    if (staff_value('SELECT 1 FROM postings WHERE employee_id = ? AND client_id = ? AND (end_date IS NULL OR end_date >= ?)', [$emp['id'], $client['id'], $start])) {
        return ['error' => $emp['full_name'] . ' is already posted to ' . $client['name'] . '. Change the days on that posting instead.'];
    }
    $id = staff_uuid();
    staff_insert('postings', ['id' => $id, 'employee_id' => $emp['id'], 'client_id' => $client['id'], 'role' => $role, 'days' => implode(',', $days),
        'start_date' => $start, 'end_date' => null, 'note' => mb_substr(trim((string) ($in['note'] ?? '')), 0, 300) ?: null,
        'created_by' => $session['user_id'], 'created_at' => staff_now(), 'updated_at' => staff_now()]);
    staff_audit('posting.added', $session['user_id'], 'posting', $id, ['employee' => $emp['id'], 'client' => $client['id'], 'days' => $days]);
    if ($emp['user_id'] && $emp['user_id'] !== $session['user_id']) {
        staff_notify([$emp['user_id']], 'You’re posted to ' . $client['name'], staff_posting_days_label(implode(',', $days)) . ' from ' . date('j M Y', strtotime($start)), '/attendance/postings');
    }
    return $id;
}

/** Change the days of a current posting. */
function staff_posting_set_days(array $session, array $p, array $days): ?string
{
    $days = array_values(array_intersect(array_keys(STAFF_ATT_WEEKDAYS), $days));
    if (!$days) {
        return 'Tick the days they work there.';
    }
    if ($p['end_date'] !== null && $p['end_date'] < staff_fin_today()) {
        return 'That posting has ended.';
    }
    staff_run('UPDATE postings SET days = ?, updated_at = ? WHERE id = ?', [implode(',', $days), staff_now(), $p['id']]);
    staff_audit('posting.days', $session['user_id'], 'posting', $p['id'], ['from' => $p['days'], 'to' => implode(',', $days)]);
    return null;
}

function staff_posting_end(array $session, array $p, string $date, string $reason): ?string
{
    if (!staff_task_valid_date($date) || $date < $p['start_date']) {
        return 'Enter the last day, on or after the start date.';
    }
    if ($p['end_date'] !== null && $p['end_date'] < staff_fin_today()) {
        return 'That posting has already ended.';
    }
    $reason = mb_substr(trim($reason), 0, 300);
    if ($reason === '') {
        return 'Say briefly why it’s ending.';
    }
    staff_run('UPDATE postings SET end_date = ?, end_reason = ?, ended_by = ?, updated_at = ? WHERE id = ?', [$date, $reason, $session['user_id'], staff_now(), $p['id']]);
    staff_audit('posting.ended', $session['user_id'], 'posting', $p['id'], ['date' => $date]);
    return null;
}

// ---- Who is expected when -------------------------------------------------------------------------------

/**
 * employee id → expected work dates between $from and $to (weekdays; holidays and leave are the
 * caller's business). A teacher (sign-in role Staff) posted to schools works only their posting
 * days; everyone else, and teachers not yet posted, every weekday.
 */
function staff_att_expected(array $people, string $from, string $to): array
{
    $weekdays = array_values(array_filter(staff_att_dates($from, $to), fn ($d) => !staff_att_is_weekend($d)));
    $postings = [];
    foreach (staff_all('SELECT employee_id, start_date, end_date, days FROM postings WHERE start_date <= ? AND (end_date IS NULL OR end_date >= ?)', [$to, $from]) as $p) {
        $postings[$p['employee_id']][] = $p;
    }
    $out = [];
    foreach ($people as $p) {
        $mine = $postings[$p['id']] ?? [];
        if (($p['role'] ?? '') !== 'staff' || !$mine) {
            $out[$p['id']] = $weekdays;
            continue;
        }
        $out[$p['id']] = array_values(array_filter($weekdays, function ($d) use ($mine) {
            foreach ($mine as $x) {
                if ($x['start_date'] <= $d && ($x['end_date'] === null || $x['end_date'] >= $d) && in_array(staff_att_weekday($d), explode(',', $x['days']), true)) {
                    return true;
                }
            }
            return false;
        }));
    }
    return $out;
}

/** People the register covers: current staff who can sign in, with their sign-in role. */
function staff_att_people(?string $on = null): array
{
    $on ??= staff_fin_today();
    return staff_all("SELECT e.id, e.full_name, e.employee_code, e.user_id, e.position, u.role FROM employees e
        JOIN users u ON u.id = e.user_id AND u.active = 1
        WHERE e.deleted_at IS NULL AND e.active = 1 AND (e.hire_date IS NULL OR e.hire_date <= ?) AND (e.exit_date IS NULL OR e.exit_date >= ?)
        ORDER BY e.full_name", [$on, $on]);
}

function staff_att_on_leave(string $employeeId, string $date): ?array
{
    return staff_one("SELECT lr.*, lt.name AS type_name FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id
        WHERE lr.employee_id = ? AND lr.status = 'approved' AND lr.start_date <= ? AND lr.end_date >= ?", [$employeeId, $date, $date]);
}

// ---- Location ---------------------------------------------------------------------------------------------

function staff_att_distance(float $lat1, float $lon1, float $lat2, float $lon2): int
{
    $r = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return (int) round(2 * $r * asin(min(1, sqrt($a))));
}

function staff_att_format_distance(int $m): string
{
    return $m < 1000 ? "$m m" : number_format($m / 1000, $m < 10000 ? 1 : 0) . ' km';
}

/** "6.5244, 3.3792" (as Google Maps copies it) → [lat, lng], or null. */
function staff_att_parse_position(string $text): ?array
{
    if (!preg_match('/^\s*(-?\d{1,3}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $text, $m)) {
        return null;
    }
    $lat = (float) $m[1];
    $lng = (float) $m[2];
    return abs($lat) <= 90 && abs($lng) <= 180 ? [$lat, $lng] : null;
}

/**
 * The nearest allowed place and whether the reading counts as being there: within the place's
 * radius plus the phone's stated accuracy (capped). Null with no places.
 */
function staff_att_check_sites(array $sites, array $at): ?array
{
    $best = null;
    foreach ($sites as $s) {
        $dist = staff_att_distance($at['lat'], $at['lng'], (float) $s['lat'], (float) $s['lng']);
        $margin = $dist - (int) $s['radius'];
        if (!$best || $margin < $best['margin']) {
            $best = ['site' => $s, 'distance' => $dist, 'margin' => $margin];
        }
    }
    if (!$best) {
        return null;
    }
    $inside = $best['margin'] <= min($at['accuracy'], STAFF_ATT_ACCURACY_CAP);
    return ['inside' => $inside, 'vague' => !$inside && $at['accuracy'] > STAFF_ATT_MAX_ACCURACY, 'site' => $best['site'], 'distance' => $best['distance']];
}

/**
 * Where this person may clock in on $date: the schools (and their branches) they're posted to that
 * weekday or supervise; their office too unless they're a posted teacher. Returns
 * ['sites' => [...], 'problem' => message for them or null, 'reason' => short note for the CEO].
 */
function staff_att_places(array $employee, string $role, string $date): array
{
    $wd = staff_att_weekday($date);
    $postings = staff_all('SELECT p.days, c.id, c.name, c.latitude, c.longitude, c.radius_meters FROM postings p JOIN clients c ON c.id = p.client_id
        WHERE p.employee_id = ? AND p.start_date <= ? AND (p.end_date IS NULL OR p.end_date >= ?)', [$employee['id'], $date, $date]);
    $supervised = $employee['user_id'] ? staff_all('SELECT id, name, latitude, longitude, radius_meters FROM clients WHERE supervisor_user_id = ? AND active = 1', [$employee['user_id']]) : [];
    $todayPosts = array_values(array_filter($postings, fn ($p) => in_array($wd, explode(',', $p['days']), true)));
    $schools = [];
    foreach (array_merge($todayPosts, $supervised) as $c) {
        $schools[$c['id']] = $c;
    }
    $sites = [];
    if ($schools) {
        $branches = staff_all('SELECT * FROM client_locations WHERE client_id IN (' . implode(',', array_fill(0, count($schools), '?')) . ')', array_keys($schools));
        foreach ($schools as $c) {
            if ($c['latitude'] !== null && $c['longitude'] !== null) {
                $sites[] = ['name' => $c['name'], 'lat' => (float) $c['latitude'], 'lng' => (float) $c['longitude'], 'radius' => (int) $c['radius_meters']];
            }
            foreach ($branches as $b) {
                if ($b['client_id'] === $c['id']) {
                    $sites[] = ['name' => $c['name'] . ' (' . $b['name'] . ')', 'lat' => (float) $b['latitude'], 'lng' => (float) $b['longitude'], 'radius' => (int) $b['radius_meters']];
                }
            }
        }
    }
    $teacher = $role === 'staff';
    $usesOffice = !$teacher || !$postings;
    $office = !empty($employee['office_id']) ? staff_one('SELECT * FROM offices WHERE id = ?', [$employee['office_id']]) : null;
    if ($usesOffice && $office && $office['latitude'] !== null && $office['longitude'] !== null) {
        $sites[] = ['name' => $office['name'], 'lat' => (float) $office['latitude'], 'lng' => (float) $office['longitude'], 'radius' => (int) $office['radius_meters']];
    }
    if ($sites) {
        return ['sites' => $sites, 'problem' => null, 'reason' => null];
    }
    if ($teacher && $postings && !$todayPosts && !$supervised) {
        return ['sites' => [], 'problem' => 'You aren’t posted to a school today, so you can’t clock in. If your posting days are wrong, ask Ops to fix them.', 'reason' => 'Not posted to a school today.'];
    }
    if ($todayPosts) {
        $names = implode(', ', array_unique(array_column($todayPosts, 'name')));
        return ['sites' => [], 'problem' => "$names has no map position set yet, so your clock-in can’t be checked. Ask Ops to set it, or to clock you in.", 'reason' => "$names has no map position set."];
    }
    if ($usesOffice && $office) {
        return ['sites' => [], 'problem' => $office['name'] . ' has no map position set yet, so your clock-in can’t be checked. Ask the CEO to set it, or Ops to clock you in.', 'reason' => $office['name'] . ' has no map position set.'];
    }
    return ['sites' => [], 'problem' => 'You aren’t assigned to a school or an office, so your clock-in can’t be checked. Ask Ops to clock you in.', 'reason' => 'Not assigned to a school or an office.'];
}

/**
 * Signs a reading came from a fake-location app: the exact same spot as another day, an impossibly
 * exact reading, or nearly the same spot and accuracy over and over. Null when nothing stands out.
 */
function staff_att_suspicious(array $at, array $earlier): ?string
{
    foreach ($earlier as $e) {
        if (abs((float) $e['latitude'] - $at['lat']) < 1e-7 && abs((float) $e['longitude'] - $at['lng']) < 1e-7) {
            return 'Exactly the same position as on ' . date('j M', strtotime($e['work_date'])) . ': real phones never land on the identical spot twice. Possibly a fake-location app.';
        }
    }
    if ($at['accuracy'] < 2) {
        return 'Unusually exact reading (±' . number_format($at['accuracy'], 1) . ' m). Fake-location apps often report this.';
    }
    $alike = array_filter($earlier, fn ($e) => (int) $e['accuracy_meters'] === (int) round($at['accuracy'])
        && staff_att_distance((float) $e['latitude'], (float) $e['longitude'], $at['lat'], $at['lng']) <= 2);
    if (count($alike) >= 3) {
        return 'Almost the same spot and accuracy on ' . count($alike) . ' other days. Possibly a fake-location app.';
    }
    return null;
}

/** A refused clock-in: kept, and the CEO and Ops told (at most once per half hour per person). */
function staff_att_blocked(array $employee, ?array $at, ?array $near, string $reason): void
{
    $recent = staff_value('SELECT 1 FROM clock_attempts WHERE employee_id = ? AND at >= ?', [$employee['id'], staff_now(-1800)]);
    staff_insert('clock_attempts', ['id' => staff_uuid(), 'employee_id' => $employee['id'], 'at' => staff_now(),
        'latitude' => $at['lat'] ?? null, 'longitude' => $at['lng'] ?? null, 'accuracy_meters' => $at ? (int) round($at['accuracy']) : null,
        'site_name' => $near['site']['name'] ?? null, 'distance_meters' => $near['distance'] ?? null, 'reason' => $reason]);
    if ($recent) {
        return;
    }
    $where = $at ? sprintf('Their phone was at %.5f, %.5f (±%d m)', $at['lat'], $at['lng'], (int) round($at['accuracy']))
        . ($near ? ', about ' . staff_att_format_distance((int) $near['distance']) . ' from ' . $near['site']['name'] : '') . '.'
        : 'They didn’t share their location.';
    staff_notify(staff_users_with_roles(['ceo', 'ops_manager']), $employee['full_name'] . '’s clock-in was blocked', $reason . ' ' . $where, '/attendance#blocked');
}

/** Read the phone's reading from a form: lat, lng, accuracy. Null if missing or nonsense. */
function staff_att_reading(array $in): ?array
{
    foreach (['lat', 'lng', 'accuracy'] as $k) {
        if (!isset($in[$k]) || !is_numeric($in[$k])) {
            return null;
        }
    }
    $r = ['lat' => (float) $in['lat'], 'lng' => (float) $in['lng'], 'accuracy' => (float) $in['accuracy']];
    return abs($r['lat']) <= 90 && abs($r['lng']) <= 180 && $r['accuracy'] >= 0 && $r['accuracy'] <= 1000000 ? $r : null;
}

// ---- Clocking -------------------------------------------------------------------------------------------

function staff_att_row(string $employeeId, string $date): ?array
{
    return staff_one('SELECT * FROM attendance WHERE employee_id = ? AND work_date = ?', [$employeeId, $date]);
}

/** What the clock card shows: today's row, holiday, leave, and whether location is needed. */
function staff_att_today(array $session): ?array
{
    $emp = staff_att_my_employee($session['user_id']);
    if (!$emp) {
        return null;
    }
    $today = staff_fin_today();
    $role = (string) $session['user']['role'];
    $expected = staff_att_expected([['id' => $emp['id'], 'role' => $role]], $today, $today)[$emp['id']];
    return [
        'employee' => $emp,
        'row' => staff_att_row($emp['id'], $today),
        'holiday' => staff_att_holiday($today),
        'leave' => staff_att_on_leave($emp['id'], $today),
        'weekend' => staff_att_is_weekend($today),
        'expected' => (bool) $expected,
        'needs_location' => staff_att_settings()['location_on'] && !array_intersect(STAFF_ATT_EXEMPT_ROLES, $session['roles']),
        'late_after' => staff_att_late_after(),
        'teaching' => staff_teach_context($emp['id'], $today),
    ];
}

/**
 * Clock yourself in or out. $reading: the phone's location (needed for clock-in when the check is
 * on). Returns ['ok' => message] or ['error' => message].
 */
function staff_att_clock(array $session, string $kind, ?array $reading, ?string $ip = null): array
{
    $emp = staff_att_my_employee($session['user_id']);
    if (!$emp) {
        return ['error' => 'Your sign-in isn’t linked to a staff record. Ask HR.'];
    }
    $today = staff_fin_today();
    $row = staff_att_row($emp['id'], $today);
    if ($kind === 'out') {
        if (!$row || !$row['clock_in']) {
            return ['error' => 'Clock in first.'];
        }
        if ($row['clock_out']) {
            return ['error' => 'You’ve already clocked out today.'];
        }
        // Teachers: past the allowed skips, or on their last school day of the week, the daily
        // record has to be filed before clocking out.
        if (!staff_teach_context($emp['id'], $today)['can_skip']) {
            return ['error' => 'File your teaching record first, then clock out.', 'teaching' => true];
        }
        staff_run('UPDATE attendance SET clock_out = ?, updated_at = ? WHERE id = ?', [staff_now(), staff_now(), $row['id']]);
        staff_audit('attendance.clock_out', $session['user_id'], 'employee', $emp['id']);
        return ['ok' => 'Clocked out. Have a good evening.'];
    }
    if ($row && $row['clock_in']) {
        return ['error' => 'You’ve already clocked in today.'];
    }
    $place = [];
    if (staff_att_settings()['location_on']) {
        $exempt = (bool) array_intersect(STAFF_ATT_EXEMPT_ROLES, $session['roles']);
        if ($reading) {
            $place = ['latitude' => $reading['lat'], 'longitude' => $reading['lng'], 'accuracy_meters' => (int) round($reading['accuracy'])];
        }
        if (!$exempt) {
            if (!$reading) {
                staff_att_blocked($emp, null, null, 'Didn’t share their location.');
                return ['error' => 'Clocking in needs your location. Turn on Location for this site (and in your phone settings), then try again.'];
            }
            $places = staff_att_places($emp, (string) $session['user']['role'], $today);
            if ($places['problem']) {
                staff_att_blocked($emp, $reading, null, (string) $places['reason']);
                return ['error' => $places['problem']];
            }
            $check = staff_att_check_sites($places['sites'], $reading);
            if ($check['vague']) {
                $approx = $reading['accuracy'] >= 1500;
                staff_att_blocked($emp, $reading, $check, $approx ? 'Phone shared only an approximate location (precise location is off).' : 'Location too vague to check.');
                return ['error' => $approx
                    ? 'Your phone is sharing only an approximate location (blurred to about 2 km). Turn on “Use precise location” for your browser, close it completely, then try again.'
                    : 'Your phone couldn’t pin down where you are (only to within ' . staff_att_format_distance((int) round($reading['accuracy'])) . '). Turn on GPS / “Precise location”, step outside or near a window, then try again.'];
            }
            if (!$check['inside']) {
                staff_att_blocked($emp, $reading, $check, 'Outside the allowed area.');
                return ['error' => 'You’re about ' . staff_att_format_distance((int) $check['distance']) . ' from ' . $check['site']['name'] . '. Clock in when you get there.'];
            }
            $earlier = staff_all('SELECT work_date, latitude, longitude, accuracy_meters FROM attendance WHERE employee_id = ? AND work_date >= ? AND work_date < ?
                AND latitude IS NOT NULL AND longitude IS NOT NULL', [$emp['id'], date('Y-m-d', strtotime("$today -60 days")), $today]);
            $place += ['distance_meters' => $check['distance'], 'site_name' => $check['site']['name'], 'geo_flag' => staff_att_suspicious($reading, $earlier)];
        }
    }
    $now = staff_now();
    $status = staff_att_is_late($now) ? 'late' : 'present';
    $values = $place + ['clock_in' => $now, 'status' => $status, 'ip_address' => $ip ? mb_substr($ip, 0, 64) : null, 'recorded_by' => $session['user_id'], 'updated_at' => $now];
    if ($row) {
        $sets = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($values)));
        staff_run("UPDATE attendance SET $sets WHERE id = ?", [...array_values($values), $row['id']]);
    } else {
        staff_insert('attendance', $values + ['id' => staff_uuid(), 'employee_id' => $emp['id'], 'work_date' => $today, 'created_at' => $now]);
    }
    staff_audit('attendance.clock_in', $session['user_id'], 'employee', $emp['id'], ['status' => $status, 'site' => $place['site_name'] ?? null, 'flag' => $place['geo_flag'] ?? null]);
    if (!empty($place['geo_flag'])) {
        staff_notify(staff_users_with_roles(['ceo', 'ops_manager']), $emp['full_name'] . '’s clock-in looks suspicious',
            $place['geo_flag'] . sprintf(' Position %.5f, %.5f', $place['latitude'], $place['longitude']) . (!empty($place['site_name']) ? ' at ' . $place['site_name'] : '') . '.', '/attendance');
    }
    $at = staff_when($now, 'H:i');
    return ['ok' => $status === 'late' ? "Clocked in at $at. That’s after " . staff_att_late_after() . ', so it counts as late.' : "Clocked in at $at. On time."];
}

/** CEO / Ops: clock someone in or out now, for someone who can't. They're told. */
function staff_att_clock_for(array $session, string $employeeId, string $kind): ?string
{
    $emp = staff_one('SELECT * FROM employees WHERE id = ? AND active = 1 AND deleted_at IS NULL', [$employeeId]);
    if (!$emp) {
        return 'That staff record is inactive.';
    }
    $today = staff_fin_today();
    $row = staff_att_row($emp['id'], $today);
    $now = staff_now();
    $at = staff_when($now, 'H:i');
    $by = ($kind === 'in' ? 'Clocked in' : 'Clocked out') . ' by ' . $session['user']['name'];
    if ($kind === 'in') {
        if ($row && $row['clock_in']) {
            return $emp['full_name'] . ' is already clocked in today.';
        }
        $status = staff_att_is_late($now) ? 'late' : 'present';
        if ($row) {
            staff_run('UPDATE attendance SET clock_in = ?, status = ?, note = ?, recorded_by = ?, updated_at = ? WHERE id = ?', [$now, $status, $by, $session['user_id'], $now, $row['id']]);
        } else {
            staff_insert('attendance', ['id' => staff_uuid(), 'employee_id' => $emp['id'], 'work_date' => $today, 'clock_in' => $now, 'status' => $status,
                'note' => $by, 'recorded_by' => $session['user_id'], 'created_at' => $now, 'updated_at' => $now]);
        }
        staff_audit('attendance.clock_in', $session['user_id'], 'employee', $emp['id'], ['status' => $status, 'on_behalf' => true]);
        staff_notify([$emp['user_id']], $session['user']['name'] . " clocked you in at $at", $status === 'late' ? 'Marked late (after ' . staff_att_late_after() . ').' : null, '/attendance');
        return null;
    }
    if (!$row || !$row['clock_in']) {
        return $emp['full_name'] . ' hasn’t clocked in today.';
    }
    if ($row['clock_out']) {
        return $emp['full_name'] . ' has already clocked out today.';
    }
    staff_run('UPDATE attendance SET clock_out = ?, note = ?, updated_at = ? WHERE id = ?', [$now, $row['note'] ? $row['note'] . '; ' . lcfirst($by) : $by, $now, $row['id']]);
    staff_audit('attendance.clock_out', $session['user_id'], 'employee', $emp['id'], ['on_behalf' => true]);
    staff_notify([$emp['user_id']], $session['user']['name'] . " clocked you out at $at", null, '/attendance');
    return null;
}

/** HR / Ops correction of a day, with a reason. The person is told. */
function staff_att_correct(array $session, string $employeeId, string $date, string $status, string $note): ?string
{
    $emp = staff_one('SELECT * FROM employees WHERE id = ? AND deleted_at IS NULL', [$employeeId]);
    if (!$emp) {
        return 'Choose a staff member.';
    }
    if (!staff_task_valid_date($date) || $date > staff_fin_today()) {
        return 'You can’t record attendance for a future date.';
    }
    if (!isset(STAFF_ATT_STATUS[$status])) {
        return 'Choose a status.';
    }
    $note = mb_substr(trim($note), 0, 300);
    if (mb_strlen($note) < 3) {
        return 'Give a reason for the change.';
    }
    $row = staff_att_row($emp['id'], $date);
    if ($row && $row['status'] === $status && $row['note'] === $note) {
        return null;
    }
    if ($row) {
        staff_run('UPDATE attendance SET status = ?, note = ?, recorded_by = ?, updated_at = ? WHERE id = ?', [$status, $note, $session['user_id'], staff_now(), $row['id']]);
    } else {
        staff_insert('attendance', ['id' => staff_uuid(), 'employee_id' => $emp['id'], 'work_date' => $date, 'status' => $status, 'note' => $note,
            'recorded_by' => $session['user_id'], 'created_at' => staff_now(), 'updated_at' => staff_now()]);
    }
    staff_audit('attendance.corrected', $session['user_id'], 'employee', $emp['id'], ['date' => $date, 'from' => $row['status'] ?? null, 'to' => $status, 'note' => $note]);
    if ($emp['user_id'] && $emp['user_id'] !== $session['user_id']) {
        staff_notify([$emp['user_id']], 'Attendance for ' . date('D j M', strtotime($date)) . ': ' . STAFF_ATT_STATUS[$status], $note, '/attendance');
    }
    return null;
}

/**
 * Close a past working day: everyone expected with no record is marked absent, or on leave if
 * they had approved leave. Skips weekends, holidays and the CEO. Returns how many were marked.
 */
function staff_att_close_day(string $date, ?string $actorId = null): int
{
    if ($date >= staff_fin_today() || staff_att_is_weekend($date) || staff_att_holiday($date)) {
        return 0;
    }
    $people = array_values(array_filter(staff_att_people($date), fn ($p) => $p['role'] !== 'ceo'));
    $expected = staff_att_expected($people, $date, $date);
    $have = array_fill_keys(array_column(staff_all('SELECT employee_id FROM attendance WHERE work_date = ?', [$date]), 'employee_id'), true);
    $marked = 0;
    foreach ($people as $p) {
        if (isset($have[$p['id']]) || !$expected[$p['id']]) {
            continue;
        }
        $leave = staff_att_on_leave($p['id'], $date);
        staff_insert('attendance', ['id' => staff_uuid(), 'employee_id' => $p['id'], 'work_date' => $date, 'status' => $leave ? 'leave' : 'absent',
            'note' => $leave ? $leave['type_name'] : 'No clock-in', 'recorded_by' => $actorId, 'created_at' => staff_now(), 'updated_at' => staff_now()]);
        if (!$leave) {
            staff_notify([$p['user_id']], 'Marked absent on ' . date('D j M', strtotime($date)), 'You didn’t clock in. If you were at work or on leave, tell HR or Ops so they can correct it.', '/attendance');
        }
        $marked++;
    }
    if ($actorId) {
        staff_audit('attendance.day_closed', $actorId, 'attendance', $date, ['marked' => $marked]);
    }
    return $marked;
}

/**
 * Nightly: close the last few working days (from the first day anyone used attendance, so turning
 * it on doesn't mark everyone absent for the weeks before).
 */
function staff_att_daily(string $today): array
{
    $first = staff_value('SELECT MIN(work_date) FROM attendance WHERE clock_in IS NOT NULL');
    if (!$first) {
        return ['closed' => 0, 'marked' => 0];
    }
    $from = max((string) $first, date('Y-m-d', strtotime("$today -" . STAFF_ATT_CLOSE_BACK_DAYS . ' days')));
    $closed = 0;
    $marked = 0;
    foreach (staff_att_dates($from, date('Y-m-d', strtotime("$today -1 day"))) as $d) {
        $n = staff_att_close_day($d);
        $marked += $n;
        $closed += $n > 0 ? 1 : 0;
    }
    return ['closed' => $closed, 'marked' => $marked];
}

/** A day's register for managers: everyone with their row (or null) and what's expected. */
function staff_att_register(string $date): array
{
    $people = staff_att_people($date);
    $expected = staff_att_expected($people, $date, $date);
    $rows = [];
    foreach (staff_all('SELECT * FROM attendance WHERE work_date = ?', [$date]) as $r) {
        $rows[$r['employee_id']] = $r;
    }
    $out = [];
    foreach ($people as $p) {
        $out[] = $p + ['row' => $rows[$p['id']] ?? null, 'expected' => (bool) $expected[$p['id']] && $p['role'] !== 'ceo',
            'leave' => isset($rows[$p['id']]) ? null : staff_att_on_leave($p['id'], $date)];
    }
    return $out;
}

/** Counts for the register: in, late, absent, on leave, not yet in. */
function staff_att_register_counts(array $register): array
{
    $c = ['in' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'waiting' => 0, 'expected' => 0];
    foreach ($register as $p) {
        $s = $p['row']['status'] ?? null;
        if ($p['expected']) {
            $c['expected']++;
        }
        if ($p['row'] && $p['row']['clock_in']) {
            $c['in']++;
        }
        if ($s === 'late') {
            $c['late']++;
        } elseif ($s === 'absent') {
            $c['absent']++;
        } elseif ($s === 'leave' || (!$s && $p['leave'])) {
            $c['leave']++;
        } elseif (!$s && $p['expected']) {
            $c['waiting']++;
        }
    }
    return $c;
}

/** A person's days between two dates: date → row (only days with a row). */
function staff_att_history(string $employeeId, string $from, string $to): array
{
    $out = [];
    foreach (staff_all('SELECT * FROM attendance WHERE employee_id = ? AND work_date BETWEEN ? AND ? ORDER BY work_date', [$employeeId, $from, $to]) as $r) {
        $out[$r['work_date']] = $r;
    }
    return $out;
}

function staff_att_blocked_list(int $days = 14): array
{
    return staff_all('SELECT a.*, e.full_name FROM clock_attempts a JOIN employees e ON e.id = a.employee_id WHERE a.at >= ? ORDER BY a.at DESC LIMIT 100',
        [staff_now(-86400 * $days)]);
}

/** CEO: turn the location check on or off. */
function staff_att_set_location_rule(array $session, bool $on): void
{
    staff_acct_write_setting('attendance', ['location_on' => $on] + staff_att_settings());
    staff_audit('attendance.location_rule', $session['user_id'], 'settings', 'attendance', ['on' => $on]);
}

/** Set (or clear) the map position of a school or office. */
function staff_att_set_position(array $session, string $table, string $id, string $position, string $radius): ?string
{
    if (!in_array($table, ['clients', 'offices'], true)) {
        return 'Unknown place.';
    }
    $pos = trim($position) === '' ? null : staff_att_parse_position($position);
    if (trim($position) !== '' && !$pos) {
        return 'Map position should look like 6.524400, 3.379200 (latitude, longitude). In Google Maps, right-click the place and click the numbers to copy them.';
    }
    if (!preg_match('/^\d{2,4}$/', trim($radius)) || (int) $radius < 50 || (int) $radius > 2000) {
        return 'The allowed distance is 50 to 2,000 metres (phone locations wobble, so use at least 50).';
    }
    if (!staff_value("SELECT 1 FROM $table WHERE id = ?", [$id])) {
        return 'That place no longer exists.';
    }
    staff_run("UPDATE $table SET latitude = ?, longitude = ?, radius_meters = ?, updated_at = ? WHERE id = ?", [$pos[0] ?? null, $pos[1] ?? null, (int) $radius, staff_now(), $id]);
    staff_audit('attendance.position_set', $session['user_id'], $table === 'clients' ? 'client' : 'office', $id, ['position' => $position ?: null, 'radius' => (int) $radius]);
    return null;
}

function staff_att_add_branch(array $session, string $clientId, string $name, string $position, string $radius): ?string
{
    $name = mb_substr(trim($name), 0, 120);
    if ($name === '') {
        return 'Name the place, e.g. “Junior school”.';
    }
    $pos = staff_att_parse_position($position);
    if (!$pos) {
        return 'Map position should look like 6.524400, 3.379200 (latitude, longitude).';
    }
    if (!preg_match('/^\d{2,4}$/', trim($radius)) || (int) $radius < 50 || (int) $radius > 2000) {
        return 'The allowed distance is 50 to 2,000 metres.';
    }
    staff_insert('client_locations', ['id' => staff_uuid(), 'client_id' => $clientId, 'name' => $name, 'latitude' => $pos[0], 'longitude' => $pos[1],
        'radius_meters' => (int) $radius, 'created_at' => staff_now()]);
    staff_audit('attendance.branch_added', $session['user_id'], 'client', $clientId, ['name' => $name]);
    return null;
}

/** Map coverage for the CEO's switch: schools with staff posted, and how many can be checked. */
function staff_att_coverage(): array
{
    $rows = staff_all('SELECT DISTINCT c.id, c.name, c.latitude, c.longitude, c.radius_meters, c.supervisor_user_id,
        (SELECT COUNT(*) FROM client_locations l WHERE l.client_id = c.id) AS branches
        FROM clients c JOIN postings p ON p.client_id = c.id WHERE c.active = 1 AND (p.end_date IS NULL OR p.end_date >= ?) ORDER BY c.name', [staff_fin_today()]);
    $located = count(array_filter($rows, fn ($r) => $r['latitude'] !== null || (int) $r['branches'] > 0));
    return ['schools' => $rows, 'located' => $located, 'total' => count($rows)];
}

// ---- Holidays -------------------------------------------------------------------------------------------

/** Nigeria's fixed-date public holidays. Easter and the Islamic holidays move: add them when announced. */
function staff_att_fixed_holidays(int $year): array
{
    $easter = date('Y-m-d', easter_date_safe($year));
    return [
        "$year-01-01" => 'New Year’s Day',
        date('Y-m-d', strtotime("$easter -2 days")) => 'Good Friday',
        date('Y-m-d', strtotime("$easter +1 day")) => 'Easter Monday',
        "$year-05-01" => 'Workers’ Day',
        "$year-06-12" => 'Democracy Day',
        "$year-10-01" => 'Independence Day',
        "$year-12-25" => 'Christmas Day',
        "$year-12-26" => 'Boxing Day',
    ];
}

/** Easter Sunday (Gregorian, anonymous algorithm), without needing the calendar extension. */
function easter_date_safe(int $y): int
{
    $a = $y % 19;
    $b = intdiv($y, 100);
    $c = $y % 100;
    $d = intdiv($b, 4);
    $e = $b % 4;
    $f = intdiv($b + 8, 25);
    $g = intdiv($b - $f + 1, 3);
    $h = (19 * $a + $b - $d - $g + 15) % 30;
    $i = intdiv($c, 4);
    $k = $c % 4;
    $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
    $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $month = intdiv($h + $l - 7 * $m + 114, 31);
    $day = (($h + $l - 7 * $m + 114) % 31) + 1;
    return (int) mktime(12, 0, 0, $month, $day, $y);
}

function staff_att_holidays(?int $year = null): array
{
    $year ??= (int) date('Y');
    return staff_all('SELECT * FROM holidays WHERE holiday_date BETWEEN ? AND ? ORDER BY holiday_date', ["$year-01-01", "$year-12-31"]);
}

function staff_att_add_holiday(array $session, string $date, string $name): ?string
{
    if (!staff_task_valid_date($date)) {
        return 'Enter the date.';
    }
    $name = mb_substr(trim($name), 0, 120);
    if ($name === '') {
        return 'Name the holiday.';
    }
    if (staff_att_holiday($date)) {
        return date('j M Y', strtotime($date)) . ' is already a holiday.';
    }
    staff_insert('holidays', ['id' => staff_uuid(), 'holiday_date' => $date, 'name' => $name, 'created_by' => $session['user_id'], 'created_at' => staff_now()]);
    // Anyone marked absent that day by the nightly job wasn't absent after all.
    staff_run("UPDATE attendance SET status = 'holiday', note = ?, updated_at = ? WHERE work_date = ? AND status = 'absent' AND clock_in IS NULL", [$name, staff_now(), $date]);
    staff_audit('holiday.added', $session['user_id'], 'holiday', $date, ['name' => $name]);
    return null;
}

function staff_att_add_fixed_holidays(array $session, int $year): int
{
    $n = 0;
    foreach (staff_att_fixed_holidays($year) as $date => $name) {
        if (!staff_att_holiday($date) && staff_att_add_holiday($session, $date, $name) === null) {
            $n++;
        }
    }
    return $n;
}

function staff_att_remove_holiday(array $session, string $id): ?string
{
    $h = staff_one('SELECT * FROM holidays WHERE id = ?', [$id]);
    if (!$h) {
        return 'That holiday is already gone.';
    }
    staff_run('DELETE FROM holidays WHERE id = ?', [$id]);
    staff_audit('holiday.removed', $session['user_id'], 'holiday', $h['holiday_date'], ['name' => $h['name']]);
    return null;
}

// ---- Leave ----------------------------------------------------------------------------------------------

function staff_leave_types(bool $activeOnly = true): array
{
    return staff_all('SELECT * FROM leave_types' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY sort, name');
}

/** Days used (approved) and asked for (pending) per leave type in a year. */
function staff_leave_used(string $employeeId, int $year): array
{
    $out = [];
    foreach (staff_all("SELECT leave_type_id, status, SUM(days) AS days FROM leave_requests WHERE employee_id = ? AND status IN ('approved', 'pending')
        AND start_date BETWEEN ? AND ? GROUP BY leave_type_id, status", [$employeeId, "$year-01-01", "$year-12-31"]) as $r) {
        $out[$r['leave_type_id']][$r['status']] = (int) $r['days'];
    }
    return $out;
}

/** Each type with days a year, used, pending and left for this person this year. */
function staff_leave_balances(string $employeeId, ?int $year = null): array
{
    $year ??= (int) date('Y');
    $used = staff_leave_used($employeeId, $year);
    return array_map(function ($t) use ($used) {
        $u = (int) ($used[$t['id']]['approved'] ?? 0);
        $p = (int) ($used[$t['id']]['pending'] ?? 0);
        return $t + ['used' => $u, 'pending' => $p, 'left' => (int) $t['days_a_year'] > 0 ? max(0, (int) $t['days_a_year'] - $u - $p) : null];
    }, staff_leave_types());
}

function staff_leave_request(string $id): ?array
{
    return staff_one('SELECT lr.*, lt.name AS type_name, lt.paid, e.full_name, e.user_id AS employee_user_id, u.name AS decided_by_name
        FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id JOIN employees e ON e.id = lr.employee_id
        LEFT JOIN users u ON u.id = lr.decided_by WHERE lr.id = ?', [$id]);
}

function staff_leave_requests(array $f = []): array
{
    $where = ['1 = 1'];
    $args = [];
    if (!empty($f['employee'])) {
        $where[] = 'lr.employee_id = ?';
        $args[] = $f['employee'];
    }
    if (!empty($f['status'])) {
        $where[] = 'lr.status = ?';
        $args[] = $f['status'];
    }
    if (!empty($f['from'])) {
        $where[] = 'lr.end_date >= ?';
        $args[] = $f['from'];
    }
    return staff_all('SELECT lr.*, lt.name AS type_name, e.full_name, e.user_id AS employee_user_id, u.name AS decided_by_name
        FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id JOIN employees e ON e.id = lr.employee_id
        LEFT JOIN users u ON u.id = lr.decided_by WHERE ' . implode(' AND ', $where) . ' ORDER BY lr.start_date DESC LIMIT 200', $args);
}

/** Ask for leave. Returns the id or ['error']. The people who decide are told. */
function staff_leave_ask(array $session, array $in, ?array $file = null): string|array
{
    $emp = staff_att_my_employee($session['user_id']);
    if (!$emp) {
        return ['error' => 'Your sign-in isn’t linked to a staff record. Ask HR.'];
    }
    $type = staff_one('SELECT * FROM leave_types WHERE id = ? AND active = 1', [(string) ($in['leave_type_id'] ?? '')]);
    if (!$type) {
        return ['error' => 'Choose the kind of leave.'];
    }
    $from = trim((string) ($in['start_date'] ?? ''));
    $to = trim((string) ($in['end_date'] ?? '')) ?: $from;
    if (!staff_task_valid_date($from) || !staff_task_valid_date($to)) {
        return ['error' => 'Enter the first and last days.'];
    }
    if ($to < $from) {
        return ['error' => 'The last day is before the first.'];
    }
    if ($from < date('Y-m-d', strtotime(staff_fin_today() . ' -30 days'))) {
        return ['error' => 'That’s more than 30 days ago. Ask HR to record it.'];
    }
    if (strtotime($to) - strtotime($from) > 200 * 86400) {
        return ['error' => 'That’s too long for one request.'];
    }
    $days = count(staff_att_working_days($from, $to));
    if ($days === 0) {
        return ['error' => 'Those dates are all weekends or public holidays: no leave needed.'];
    }
    if (staff_value("SELECT 1 FROM leave_requests WHERE employee_id = ? AND status IN ('pending', 'approved') AND start_date <= ? AND end_date >= ?", [$emp['id'], $to, $from])) {
        return ['error' => 'You already have leave asked for or approved on some of those days.'];
    }
    if ((int) $type['days_a_year'] > 0) {
        $year = (int) substr($from, 0, 4);
        $used = staff_leave_used($emp['id'], $year)[$type['id']] ?? [];
        $left = (int) $type['days_a_year'] - (int) ($used['approved'] ?? 0) - (int) ($used['pending'] ?? 0);
        if ($days > $left) {
            return ['error' => "That’s $days working days, but you have $left day" . ($left === 1 ? '' : 's') . ' of ' . mb_strtolower($type['name']) . " left for $year."];
        }
    }
    $reason = mb_substr(trim((string) ($in['reason'] ?? '')), 0, 600);
    if ($reason === '') {
        return ['error' => 'Say briefly what it’s for.'];
    }
    $doc = [];
    if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $s = staff_store_upload($file, STAFF_LEAVE_DOC_TYPES, STAFF_LEAVE_DOC_MAX);
        if (isset($s['error'])) {
            return ['error' => 'Document: ' . $s['error']];
        }
        $doc = ['document_stored' => $s['stored_name'], 'document_name' => $s['original_name'], 'document_type' => $s['mime']];
    }
    $id = staff_uuid();
    staff_insert('leave_requests', $doc + ['id' => $id, 'employee_id' => $emp['id'], 'leave_type_id' => $type['id'], 'start_date' => $from, 'end_date' => $to,
        'days' => $days, 'reason' => $reason, 'status' => 'pending', 'created_at' => staff_now(), 'updated_at' => staff_now()]);
    staff_audit('leave.asked', $session['user_id'], 'leave', $id, ['type' => $type['id'], 'days' => $days]);
    $deciders = array_values(array_diff(staff_users_with_roles(['ceo', 'welfare_hr', 'ops_manager']), [$session['user_id']]));
    staff_notify($deciders, 'Leave request: ' . $emp['full_name'], $type['name'] . ', ' . $days . ' day' . ($days === 1 ? '' : 's') . ' from ' . date('j M', strtotime($from)), '/attendance/leave/' . $id);
    return $id;
}

/** Approve or decline. Never your own. Approving marks any absent days in the range as leave. */
function staff_leave_decide(array $session, array $lr, bool $approve, string $note): ?string
{
    if (!staff_can($session['roles'], 'leave.decide')) {
        return 'Only the CEO, Welfare/HR or Ops decide leave.';
    }
    if ($lr['employee_user_id'] === $session['user_id']) {
        return 'Someone else has to decide your own leave.';
    }
    if ($lr['status'] !== 'pending') {
        return 'This request has already been decided.';
    }
    $note = mb_substr(trim($note), 0, 300);
    if (!$approve && $note === '') {
        return 'Say why, so they know.';
    }
    staff_run('UPDATE leave_requests SET status = ?, decided_by = ?, decided_at = ?, decision_note = ?, updated_at = ? WHERE id = ?',
        [$approve ? 'approved' : 'declined', $session['user_id'], staff_now(), $note ?: null, staff_now(), $lr['id']]);
    if ($approve) {
        staff_run("UPDATE attendance SET status = 'leave', note = ?, updated_at = ? WHERE employee_id = ? AND work_date BETWEEN ? AND ? AND status = 'absent' AND clock_in IS NULL",
            [$lr['type_name'], staff_now(), $lr['employee_id'], $lr['start_date'], $lr['end_date']]);
    }
    staff_audit($approve ? 'leave.approved' : 'leave.declined', $session['user_id'], 'leave', $lr['id']);
    staff_notify([$lr['employee_user_id']], ($approve ? 'Leave approved: ' : 'Leave declined: ') . $lr['type_name'],
        date('j M', strtotime($lr['start_date'])) . ($lr['end_date'] !== $lr['start_date'] ? ' – ' . date('j M', strtotime($lr['end_date'])) : '') . ($note !== '' ? ' · ' . $note : ''), '/attendance/leave/' . $lr['id']);
    return null;
}

/** Withdraw your own request: while pending, or approved leave that hasn't started. */
function staff_leave_cancel(array $session, array $lr): ?string
{
    if ($lr['employee_user_id'] !== $session['user_id']) {
        return 'Only the person who asked can withdraw it.';
    }
    if (!($lr['status'] === 'pending' || ($lr['status'] === 'approved' && $lr['start_date'] > staff_fin_today()))) {
        return $lr['status'] === 'approved' ? 'This leave has started. Ask HR to change it.' : 'This request is closed.';
    }
    staff_run("UPDATE leave_requests SET status = 'cancelled', updated_at = ? WHERE id = ?", [staff_now(), $lr['id']]);
    staff_audit('leave.cancelled', $session['user_id'], 'leave', $lr['id']);
    if ($lr['status'] === 'approved' && $lr['decided_by']) {
        staff_notify([$lr['decided_by']], 'Leave withdrawn: ' . $lr['full_name'], $lr['type_name'] . ' from ' . date('j M', strtotime($lr['start_date'])), '/attendance/leave/' . $lr['id']);
    }
    return null;
}

/** Who can open a leave request: the person, and those who decide leave. */
function staff_leave_can_see(array $session, array $lr): bool
{
    return $lr['employee_user_id'] === $session['user_id'] || staff_can($session['roles'], 'leave.decide') || staff_can($session['roles'], 'attendance.readAll');
}

/** Who's on leave (approved) on a date range, for the register and the overview. */
function staff_leave_on(string $from, string $to): array
{
    return staff_all("SELECT lr.*, lt.name AS type_name, e.full_name FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id
        JOIN employees e ON e.id = lr.employee_id WHERE lr.status = 'approved' AND lr.start_date <= ? AND lr.end_date >= ? ORDER BY lr.start_date", [$to, $from]);
}

// ---- Payroll ---------------------------------------------------------------------------------------------

/**
 * Late and absent days per employee in a payroll month, from the register. Days on approved leave
 * or public holidays never count. Returns [employee_id => ['late_days' => n, 'absent_days' => n]].
 */
function staff_att_days_for_payroll(string $period): array
{
    $from = $period . '-01';
    $to = date('Y-m-t', strtotime($from));
    $hol = staff_att_holiday_set($from, $to);
    $leave = [];
    foreach (staff_leave_on($from, $to) as $l) {
        foreach (staff_att_dates(max($l['start_date'], $from), min($l['end_date'], $to)) as $d) {
            $leave[$l['employee_id']][$d] = true;
        }
    }
    $out = [];
    foreach (staff_all("SELECT employee_id, work_date, status FROM attendance WHERE work_date BETWEEN ? AND ? AND status IN ('late', 'absent')", [$from, $to]) as $r) {
        if (isset($hol[$r['work_date']]) || isset($leave[$r['employee_id']][$r['work_date']])) {
            continue;
        }
        $out[$r['employee_id']] ??= ['late_days' => 0, 'absent_days' => 0];
        $out[$r['employee_id']][$r['status'] === 'late' ? 'late_days' : 'absent_days']++;
    }
    return $out;
}
