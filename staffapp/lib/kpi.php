<?php
/**
 * Staff KPI (Stage 9c): steps 3–6 of the plan agreed with the CEO on 6 Dec 2026.
 *
 * 3. Review: the school's supervisor approves or returns each teaching record within 2 working days;
 *    Ops then approves it or escalates it to the CEO within 3. Ops overdue goes to the CEO by
 *    itself. Supervisors file a weekly summary of each school (built from the records, plus their
 *    concerns) by Monday 10:00. The CEO gets a Monday summary.
 * 4. Spot checks: each month the app picks one school (riskier ones more likely) for an
 *    unannounced Ops visit; a mismatch counts against the teacher and the supervisor.
 * 5. Each school's head teacher answers a monthly yes/no through a link.
 * 6. A monthly score in %, attendance excluded (it has its own fines). Under the threshold is fined
 *    (amount set by the CEO; payroll takes it the month after); over 90% is bonus-eligible. The
 *    first month with records shows scores but fines nobody.
 */

declare(strict_types=1);

const STAFF_REC_STATUS = [
    'submitted' => ['With supervisor', ''], 'checked' => ['With Ops', ''], 'approved' => ['Approved', ''],
    'returned' => ['Returned', ' warn'], 'escalated' => ['With the CEO', ' warn'], 'failed' => ['Problem upheld', ' bad'],
];
const STAFF_KPI_TEACHER_PARTS = ['records' => 'Records filed', 'scheme' => 'Scheme on track', 'items' => 'Assignments, practicals, projects', 'notes' => 'Notes marked', 'checks' => 'Spot checks and school confirmations'];
const STAFF_KPI_SUPERVISOR_PARTS = ['reviews' => 'Records reviewed on time', 'summaries' => 'Weekly summaries on time', 'teachers' => 'Teachers’ scores', 'checks' => 'Spot checks and school confirmations'];
/** KPI for a month is frozen on this day of the next month, once the reviews are in. */
const STAFF_KPI_CLOSE_DAY = 8;

// ---- Settings -----------------------------------------------------------------------------------------

function staff_kpi_settings(): array
{
    $v = json_decode((string) staff_value("SELECT value FROM settings WHERE name = 'kpi'"), true);
    $v = is_array($v) ? $v : [];
    return [
        'teacher' => array_replace(['records' => 25, 'scheme' => 25, 'items' => 25, 'notes' => 15, 'checks' => 10], (array) ($v['teacher'] ?? [])),
        'supervisor' => array_replace(['reviews' => 35, 'summaries' => 20, 'teachers' => 25, 'checks' => 20], (array) ($v['supervisor'] ?? [])),
        'fine_below' => (int) ($v['fine_below'] ?? 75),
        'bonus_above' => (int) ($v['bonus_above'] ?? 90),
        'fine_naira' => (int) ($v['fine_naira'] ?? 0),
    ];
}

function staff_kpi_save_settings(array $session, array $in): ?string
{
    $out = ['teacher' => [], 'supervisor' => []];
    foreach (['teacher' => STAFF_KPI_TEACHER_PARTS, 'supervisor' => STAFF_KPI_SUPERVISOR_PARTS] as $kind => $parts) {
        foreach ($parts as $k => $label) {
            $w = trim((string) ($in[$kind][$k] ?? ''));
            if (!preg_match('/^\d{1,3}$/', $w)) {
                return "Enter a whole number for “{$label}”.";
            }
            $out[$kind][$k] = (int) $w;
        }
        if (array_sum($out[$kind]) !== 100) {
            return 'The ' . $kind . ' weights add up to ' . array_sum($out[$kind]) . '. They must add up to 100.';
        }
    }
    foreach (['fine_below' => 'fined below', 'bonus_above' => 'bonus-eligible above'] as $k => $label) {
        $v = trim((string) ($in[$k] ?? ''));
        if (!preg_match('/^\d{1,3}$/', $v) || (int) $v > 100) {
            return "Enter the “{$label}” score as a number from 0 to 100.";
        }
        $out[$k] = (int) $v;
    }
    if ($out['fine_below'] >= $out['bonus_above']) {
        return 'The fine line must be below the bonus line.';
    }
    $fine = str_replace([',', '₦', ' '], '', (string) ($in['fine_naira'] ?? ''));
    if (!preg_match('/^\d{1,7}$/', $fine)) {
        return 'Enter the fine in naira (0 for none).';
    }
    $out['fine_naira'] = (int) $fine;
    staff_acct_write_setting('kpi', $out);
    staff_audit('kpi.settings', $session['user_id'], 'settings', 'kpi', $out);
    return null;
}

/** First month any teaching record was filed: scores show but nobody is fined for it. */
function staff_kpi_first_period(): ?string
{
    $d = staff_value('SELECT MIN(work_date) FROM teaching_records');
    return $d ? substr((string) $d, 0, 7) : null;
}

function staff_kpi_prev_period(string $period): string
{
    return date('Y-m', strtotime($period . '-01 -1 month'));
}

function staff_kpi_period_label(string $period): string
{
    return date('F Y', strtotime($period . '-01'));
}

// ---- Step 3: reviewing records --------------------------------------------------------------------------

/** What this person may do to a record now: [] or a list of 'approve', 'return', 'escalate', 'uphold'. */
function staff_rec_actions(array $session, array $r): array
{
    $mine = $r['employee_user_id'] === $session['user_id'];
    $manage = staff_can($session['roles'], 'curriculum.manage');
    $ceo = in_array('ceo', $session['roles'], true);
    if ($mine && !$ceo) {
        return [];
    }
    return match ($r['status']) {
        'submitted' => $r['supervisor_user_id'] === $session['user_id'] || $manage ? ['approve', 'return'] : [],
        'checked' => $manage ? ['approve', 'return', 'escalate'] : [],
        'escalated' => $ceo ? ['approve', 'uphold'] : [],
        default => [],
    };
}

/**
 * Review a record. approve: supervisor → Ops (or Ops/CEO → approved); return: back to the teacher
 * (note needed); escalate: Ops → CEO (note needed); uphold: the CEO confirms a problem (note needed).
 */
function staff_rec_review(array $session, string $id, string $action, string $note): ?string
{
    $r = staff_teach_record($id);
    if (!$r) {
        return 'That record no longer exists.';
    }
    if (!in_array($action, staff_rec_actions($session, $r), true)) {
        return $r['employee_user_id'] === $session['user_id'] ? 'You can’t review your own record.' : 'This record isn’t waiting for you.';
    }
    $note = mb_substr(trim($note), 0, 1000);
    if ($action !== 'approve' && $note === '') {
        return ['return' => 'Say what the teacher needs to change.', 'escalate' => 'Say what the CEO should look at.', 'uphold' => 'Say what was wrong.'][$action];
    }
    $now = staff_now();
    $today = staff_fin_today();
    $date = date('D j M', strtotime($r['work_date']));
    $isSup = $r['status'] === 'submitted' && $r['supervisor_user_id'] === $session['user_id'];
    $teacher = $r['employee_user_id'] ? [$r['employee_user_id']] : [];
    if ($r['status'] === 'submitted') {
        // Whoever acts first at this stage counts as the supervisor's review.
        staff_run('UPDATE teaching_records SET sup_by = ?, sup_at = ? WHERE id = ?', [$session['user_id'], $now, $id]);
    } else {
        staff_run('UPDATE teaching_records SET ops_by = COALESCE(ops_by, ?), ops_at = COALESCE(ops_at, ?) WHERE id = ?', [$session['user_id'], $now, $id]);
    }
    if ($action === 'return') {
        staff_run("UPDATE teaching_records SET status = 'returned', returns = returns + 1, review_note = ?, reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ?",
            [$note, $session['user_id'], $now, $now, $id]);
        staff_notify($teacher, 'Teaching record returned: ' . $date, $note, '/teaching');
    } elseif ($action === 'escalate') {
        staff_run("UPDATE teaching_records SET status = 'escalated', escalation_note = ?, updated_at = ? WHERE id = ?", [$note, $now, $id]);
        staff_notify(staff_users_with_roles(['ceo']), 'Teaching record for your decision', $r['full_name'] . ', ' . $r['client_name'] . ', ' . $date . ': ' . $note, '/teaching/records/' . $id);
    } elseif ($action === 'uphold') {
        staff_run("UPDATE teaching_records SET status = 'failed', review_note = ?, reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ?", [$note, $session['user_id'], $now, $now, $id]);
        staff_notify(array_values(array_filter(array_merge($teacher, [$r['supervisor_user_id']]))), 'Teaching record: problem upheld', $date . ': ' . $note, '/teaching/records/' . $id);
    } elseif ($isSup) {
        staff_run("UPDATE teaching_records SET status = 'checked', ops_due = ?, review_note = ?, updated_at = ? WHERE id = ?", [staff_teach_due_after($today, 3), $note ?: null, $now, $id]);
    } else {
        staff_run("UPDATE teaching_records SET status = 'approved', review_note = COALESCE(?, review_note), reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ?",
            [$note ?: null, $session['user_id'], $now, $now, $id]);
        staff_notify(array_values(array_filter(array_merge($teacher, [$r['supervisor_user_id'] !== $session['user_id'] ? $r['supervisor_user_id'] : null]))),
            'Teaching record approved', $r['client_name'] . ', ' . $date . ($note ? ': ' . $note : ''), '/teaching/records/' . $id);
    }
    staff_audit('teaching.record_' . $action, $session['user_id'], 'teaching_record', $id, ['note' => $note ?: null, 'from' => $r['status']]);
    return null;
}

/** Records waiting for this person, oldest first. */
function staff_rec_queue(array $session): array
{
    $roles = $session['roles'];
    $where = [];
    $args = [];
    $where[] = "(r.status = 'submitted' AND c.supervisor_user_id = ?)";
    $args[] = $session['user_id'];
    if (staff_can($roles, 'curriculum.manage')) {
        $where[] = "r.status = 'checked'";
        // Ops can step in once a supervisor is late, or where a school has no supervisor.
        $where[] = "(r.status = 'submitted' AND (c.supervisor_user_id IS NULL OR r.sup_due < ?))";
        $args[] = staff_fin_today();
    }
    if (in_array('ceo', $roles, true)) {
        $where[] = "r.status = 'escalated'";
    }
    return staff_all('SELECT r.*, e.full_name, e.user_id AS employee_user_id, c.name AS client_name, c.supervisor_user_id,
        (SELECT COUNT(*) FROM teaching_lessons l WHERE l.record_id = r.id) AS lessons,
        (SELECT COUNT(*) FROM teaching_lessons l WHERE l.record_id = r.id AND l.taught = 0) AS not_taught
        FROM teaching_records r JOIN employees e ON e.id = r.employee_id JOIN clients c ON c.id = r.client_id
        WHERE (' . implode(' OR ', $where) . ') AND (e.user_id IS NULL OR e.user_id <> ?) ORDER BY r.work_date, e.full_name LIMIT 200', [...$args, $session['user_id']]);
}

function staff_rec_queue_count(array $session): int
{
    return count(staff_rec_queue($session));
}

/** What the teacher typed, back into the form's shape (for a returned record). */
function staff_rec_as_input(array $r): array
{
    $lessons = [];
    foreach ($r['lessons'] as $l) {
        $lessons[] = ['class_id' => $l['class_id'], 'scheduled' => (string) $l['scheduled'], 'period' => (string) $l['period'], 'taught' => (string) $l['taught'],
            'reason' => (string) $l['reason'], 'topics' => $l['topics'], 'topic_other' => '', 'done' => $l['done'], 'reasons' => $l['reasons']];
    }
    return ['note' => (string) $r['note'], 'lessons' => $lessons];
}

// ---- Step 3: weekly school summaries -------------------------------------------------------------------

/** The window for a week's summary: opens Friday 12:00, on time until Monday 10:00 (Lagos). */
function staff_week_deadline(string $weekStart): array
{
    return ['opens' => date('Y-m-d', strtotime("$weekStart +4 days")) . ' 12:00', 'due' => date('Y-m-d', strtotime("$weekStart +7 days")) . ' 10:00'];
}

function staff_lagos_now(): string
{
    return staff_when(staff_now(), 'Y-m-d H:i');
}

/** A week's summary for a school: each teacher's days, lessons and weekly items, from the records. */
function staff_week_summary(string $clientId, string $weekStart): array
{
    $end = date('Y-m-d', strtotime("$weekStart +6 days"));
    $rows = staff_all('SELECT r.id, r.employee_id, r.work_date, r.status, r.late, e.full_name FROM teaching_records r JOIN employees e ON e.id = r.employee_id
        WHERE r.client_id = ? AND r.work_date BETWEEN ? AND ? ORDER BY e.full_name, r.work_date', [$clientId, $weekStart, $end]);
    $people = [];
    foreach ($rows as $r) {
        $p = &$people[$r['employee_id']];
        $p ??= ['employee_id' => $r['employee_id'], 'name' => $r['full_name'], 'filed' => 0, 'late' => 0, 'returned' => 0, 'lessons' => 0, 'not_taught' => 0, 'done' => [], 'due' => 0];
        $p['filed']++;
        $p['late'] += (int) $r['late'];
        $p['returned'] += $r['status'] === 'returned' ? 1 : 0;
        foreach (staff_all('SELECT taught, done, scheduled FROM teaching_lessons WHERE record_id = ?', [$r['id']]) as $l) {
            $p['lessons']++;
            $p['not_taught'] += (int) $l['taught'] ? 0 : 1;
            foreach (array_filter(explode(',', (string) $l['done'])) as $d) {
                $p['done'][$d] = ($p['done'][$d] ?? 0) + 1;
            }
        }
        unset($p);
    }
    foreach (staff_all('SELECT DISTINCT s.employee_id, e.full_name FROM timetable_slots s JOIN employees e ON e.id = s.employee_id WHERE s.client_id = ?', [$clientId]) as $t) {
        $due = count(array_filter(staff_teach_due_days($t['employee_id'], $weekStart, min($end, staff_fin_today())), fn ($o) => $o['client_id'] === $clientId));
        $people[$t['employee_id']] ??= ['employee_id' => $t['employee_id'], 'name' => $t['full_name'], 'filed' => 0, 'late' => 0, 'returned' => 0, 'lessons' => 0, 'not_taught' => 0, 'done' => [], 'due' => 0];
        $people[$t['employee_id']]['due'] = $due;
    }
    return array_values($people);
}

function staff_week_row(string $clientId, string $weekStart): ?array
{
    return staff_one('SELECT w.*, u.name AS filed_name FROM school_weeks w LEFT JOIN users u ON u.id = w.filed_by WHERE w.client_id = ? AND w.week_start = ?', [$clientId, $weekStart]);
}

function staff_week_file(array $session, array $client, string $weekStart, string $concerns): ?string
{
    if (!staff_valid_date($weekStart) || staff_teach_monday($weekStart) !== $weekStart) {
        return 'Choose the week.';
    }
    $w = staff_week_deadline($weekStart);
    $now = staff_lagos_now();
    if ($now < $w['opens']) {
        return 'A week’s summary opens on Friday at 12:00.';
    }
    if (staff_week_row($client['id'], $weekStart)) {
        return 'This week’s summary is already filed.';
    }
    staff_insert('school_weeks', ['id' => staff_uuid(), 'client_id' => $client['id'], 'week_start' => $weekStart, 'concerns' => mb_substr(trim($concerns), 0, 4000) ?: null,
        'late' => $now > $w['due'] ? 1 : 0, 'filed_by' => $session['user_id'], 'filed_at' => staff_now()]);
    if (trim($concerns) !== '') {
        staff_notify(staff_users_with_roles(['ops_manager']), 'Concerns raised: ' . $client['name'], mb_substr(trim($concerns), 0, 200), '/teaching/weeks?school=' . $client['id'] . '&week=' . $weekStart);
    }
    staff_audit('teaching.week_filed', $session['user_id'], 'client', $client['id'], ['week' => $weekStart, 'late' => $now > $w['due']]);
    return null;
}

// ---- Step 4: spot checks -------------------------------------------------------------------------------

/** Schools with daily records running, with a risk weight: returns, late filing, upheld problems, "no" answers. */
function staff_spot_candidates(string $today): array
{
    $since = date('Y-m-d', strtotime("$today -60 days"));
    $out = [];
    foreach (staff_all('SELECT c.id, c.name FROM clients c JOIN timetable_reviews r ON r.client_id = c.id WHERE c.active = 1 AND r.records_from IS NOT NULL ORDER BY c.name') as $c) {
        $s = staff_one("SELECT COUNT(*) AS n, SUM(returns) AS returns, SUM(late) AS late, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed
            FROM teaching_records WHERE client_id = ? AND work_date >= ?", [$c['id'], $since]);
        $no = (int) staff_value("SELECT COUNT(*) FROM school_confirmations WHERE client_id = ? AND answer = 'no' AND created_at >= ?", [$c['id'], $since . ' 00:00:00']);
        $last = staff_value("SELECT MAX(period) FROM spot_checks WHERE client_id = ? AND status = 'done'", [$c['id']]);
        $months = $last ? (int) round((strtotime(substr($today, 0, 7) . '-01') - strtotime($last . '-01')) / (30 * 86400)) : 6;
        $weight = 1 + 2 * (int) $s['returns'] + (int) $s['late'] + 5 * (int) $s['failed'] + 5 * $no + min(6, $months);
        $out[] = ['id' => $c['id'], 'name' => $c['name'], 'weight' => $weight, 'records' => (int) $s['n']];
    }
    return $out;
}

/** Pick this month's school (weighted at random). $exclude: a school to skip (when Ops re-picks). */
function staff_spot_pick(string $period, string $today, ?string $exclude = null): ?array
{
    $c = array_values(array_filter(staff_spot_candidates($today), fn ($x) => $x['id'] !== $exclude));
    if (!$c) {
        return null;
    }
    $roll = random_int(1, array_sum(array_column($c, 'weight')));
    foreach ($c as $x) {
        $roll -= $x['weight'];
        if ($roll <= 0) {
            return $x;
        }
    }
    return end($c);
}

function staff_spot_check(string $period): ?array
{
    return staff_one('SELECT s.*, c.name AS client_name, c.supervisor_user_id FROM spot_checks s JOIN clients c ON c.id = s.client_id WHERE s.period = ?', [$period]);
}

function staff_spot_ensure(string $period, string $today): ?array
{
    if ($row = staff_spot_check($period)) {
        return $row;
    }
    $pick = staff_spot_pick($period, $today);
    if (!$pick) {
        return null;
    }
    staff_insert('spot_checks', ['id' => staff_uuid(), 'period' => $period, 'client_id' => $pick['id'], 'chosen_at' => staff_now(), 'status' => 'open']);
    staff_notify(staff_users_with_roles(['ops_manager']), 'Spot check for ' . staff_kpi_period_label($period), 'Visit ' . $pick['name'] . ' unannounced this month. Don’t tell the school or staff.', '/kpi/spot-checks');
    return staff_spot_check($period);
}

/** Ops can't visit the chosen school: pick another, with a reason. */
function staff_spot_repick(array $session, string $period, string $reason): ?string
{
    $s = staff_spot_check($period);
    if (!$s || $s['status'] !== 'open') {
        return 'There’s no open spot check this month.';
    }
    if (mb_strlen(trim($reason)) < 5) {
        return 'Say why another school is needed.';
    }
    $pick = staff_spot_pick($period, staff_fin_today(), $s['client_id']);
    if (!$pick) {
        return 'There’s no other school with records to choose.';
    }
    staff_run('UPDATE spot_checks SET client_id = ?, chosen_note = ?, chosen_at = ? WHERE id = ?', [$pick['id'], mb_substr('Changed from ' . $s['client_name'] . ': ' . trim($reason), 0, 300), staff_now(), $s['id']]);
    staff_audit('kpi.spot_repicked', $session['user_id'], 'spot_check', $s['id'], ['from' => $s['client_id'], 'to' => $pick['id'], 'reason' => trim($reason)]);
    return null;
}

/** Teachers at a school (on its timetable). */
function staff_spot_teachers(string $clientId): array
{
    return staff_all('SELECT DISTINCT e.id, e.full_name FROM timetable_slots s JOIN employees e ON e.id = s.employee_id WHERE s.client_id = ? ORDER BY e.full_name', [$clientId]);
}

/** Record the visit: ok[employee_id] = 1|0, notes[employee_id]. A mismatch needs a note. */
function staff_spot_record(array $session, string $period, array $in): ?string
{
    $s = staff_spot_check($period);
    if (!$s || $s['status'] !== 'open') {
        return 'There’s no open spot check this month.';
    }
    $date = (string) ($in['visit_date'] ?? '');
    if (!staff_valid_date($date) || substr($date, 0, 7) !== $period || $date > staff_fin_today()) {
        return 'Enter the day you visited (this month, not in the future).';
    }
    $teachers = staff_spot_teachers($s['client_id']);
    if (!$teachers) {
        return 'Nobody is on this school’s timetable.';
    }
    $rows = [];
    foreach ($teachers as $t) {
        $ok = (string) ($in['ok'][$t['id']] ?? '');
        if (!in_array($ok, ['1', '0'], true)) {
            return 'Say for ' . $t['full_name'] . ' whether the records matched what you saw.';
        }
        $note = mb_substr(trim((string) ($in['notes'][$t['id']] ?? '')), 0, 500);
        if ($ok === '0' && $note === '') {
            return 'Say what didn’t match for ' . $t['full_name'] . '.';
        }
        $rows[] = [$t, $ok === '1', $note];
    }
    staff_db()->beginTransaction();
    try {
        foreach ($rows as [$t, $ok, $note]) {
            staff_insert('spot_check_people', ['id' => staff_uuid(), 'check_id' => $s['id'], 'employee_id' => $t['id'], 'ok' => $ok ? 1 : 0, 'note' => $note ?: null]);
        }
        staff_run("UPDATE spot_checks SET status = 'done', visit_date = ?, note = ?, done_by = ?, done_at = ? WHERE id = ?",
            [$date, mb_substr(trim((string) ($in['note'] ?? '')), 0, 4000) ?: null, $session['user_id'], staff_now(), $s['id']]);
        staff_db()->commit();
    } catch (Throwable $e) {
        staff_db()->rollBack();
        throw $e;
    }
    $bad = array_filter($rows, fn ($r) => !$r[1]);
    if ($bad) {
        staff_notify(staff_users_with_roles(['ceo']), 'Spot check found a mismatch: ' . $s['client_name'], implode(', ', array_map(fn ($r) => $r[0]['full_name'], $bad)), '/kpi/spot-checks');
    }
    staff_audit('kpi.spot_done', $session['user_id'], 'spot_check', $s['id'], ['mismatches' => count($bad)]);
    return null;
}

function staff_spot_people(string $checkId): array
{
    return staff_all('SELECT p.*, e.full_name FROM spot_check_people p JOIN employees e ON e.id = p.employee_id WHERE p.check_id = ? ORDER BY e.full_name', [$checkId]);
}

// ---- Step 5: head-teacher confirmations ----------------------------------------------------------------

function staff_conf_url(string $token): string
{
    return staff_fin_base_url() . '/confirm/' . $token;
}

/** This month's link for a school (made the first time it's asked for). */
function staff_conf_for(array $session, string $clientId, string $period): array
{
    $row = staff_one('SELECT * FROM school_confirmations WHERE client_id = ? AND period = ?', [$clientId, $period]);
    if ($row) {
        return $row;
    }
    $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    staff_insert('school_confirmations', ['id' => staff_uuid(), 'client_id' => $clientId, 'period' => $period, 'token' => $token, 'created_by' => $session['user_id'], 'created_at' => staff_now()]);
    staff_audit('kpi.confirmation_link', $session['user_id'], 'client', $clientId, ['period' => $period]);
    return staff_one('SELECT * FROM school_confirmations WHERE client_id = ? AND period = ?', [$clientId, $period]);
}

function staff_conf_by_token(string $token): ?array
{
    if (!preg_match('/^[A-Za-z0-9_-]{20,40}$/', $token)) {
        return null;
    }
    return staff_one('SELECT f.*, c.name AS client_name FROM school_confirmations f JOIN clients c ON c.id = f.client_id WHERE f.token = ?', [$token]);
}

/** Links stay open until the end of the month after. */
function staff_conf_open(array $f): bool
{
    return $f['answered_at'] === null && staff_fin_today() <= date('Y-m-t', strtotime($f['period'] . '-01 +1 month'));
}

function staff_conf_teachers(array $f): array
{
    $from = $f['period'] . '-01';
    return staff_all('SELECT DISTINCT e.full_name FROM teaching_records r JOIN employees e ON e.id = r.employee_id WHERE r.client_id = ? AND r.work_date BETWEEN ? AND ? ORDER BY e.full_name',
        [$f['client_id'], $from, date('Y-m-t', strtotime($from))]) ?: staff_spot_teachers($f['client_id']);
}

function staff_conf_answer(array $f, array $in, string $ip): ?string
{
    if (!staff_conf_open($f)) {
        return 'This link has already been used or has expired.';
    }
    $answer = (string) ($in['answer'] ?? '');
    if (!in_array($answer, ['yes', 'no'], true)) {
        return 'Choose Yes or No.';
    }
    $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 120);
    if (mb_strlen($name) < 2) {
        return 'Enter your name.';
    }
    $comment = mb_substr(trim((string) ($in['comment'] ?? '')), 0, 1000);
    if ($answer === 'no' && mb_strlen($comment) < 5) {
        return 'Please tell us briefly what went wrong.';
    }
    staff_run('UPDATE school_confirmations SET answer = ?, answered_name = ?, comment = ?, answered_at = ?, answered_ip = ? WHERE id = ? AND answered_at IS NULL',
        [$answer, $name, $comment ?: null, staff_now(), $ip, $f['id']]);
    staff_notify(staff_users_with_roles(['ops_manager', 'ceo']), ($answer === 'yes' ? 'School confirmed: ' : 'School said NO: ') . $f['client_name'],
        $name . ($comment ? ': ' . $comment : ''), '/kpi/schools?period=' . $f['period']);
    staff_audit('kpi.confirmation_answered', null, 'client', $f['client_id'], ['period' => $f['period'], 'answer' => $answer]);
    return null;
}

/** Schools with records in a month, with their confirmation (if any). */
function staff_conf_list(string $period): array
{
    $from = $period . '-01';
    return staff_all('SELECT c.id, c.name, f.id AS conf_id, f.token, f.answer, f.answered_name, f.comment, f.answered_at,
        (SELECT name FROM client_contacts k WHERE k.client_id = c.id ORDER BY created_at LIMIT 1) AS contact,
        (SELECT phone FROM client_contacts k WHERE k.client_id = c.id ORDER BY created_at LIMIT 1) AS phone
        FROM clients c LEFT JOIN school_confirmations f ON f.client_id = c.id AND f.period = ?
        WHERE c.active = 1 AND EXISTS (SELECT 1 FROM timetable_reviews r WHERE r.client_id = c.id AND r.records_from IS NOT NULL AND r.records_from <= ?)
        ORDER BY c.name', [$period, date('Y-m-t', strtotime($from))]);
}

// ---- Step 6: scores ------------------------------------------------------------------------------------

/** Plan topics for a class's week, lower-cased, for matching what was ticked. */
function staff_kpi_plan_topics(string $classId, string $date, array &$cache): ?array
{
    $term = staff_teach_term_on($date);
    if (!$term) {
        return null;
    }
    $client = staff_value('SELECT client_id FROM school_classes WHERE id = ?', [$classId]);
    $st = staff_teach_school_term((string) $client, $term['id']);
    $week = $st ? staff_teach_term_week($date, $st['resumes_on'], staff_teach_breaks($st['break_weeks'])) : null;
    if (!$week) {
        return null;
    }
    $key = "$classId|{$term['id']}|$week";
    if (!array_key_exists($key, $cache)) {
        $items = staff_all('SELECT i.* FROM class_plan_items i JOIN class_plans p ON p.id = i.plan_id WHERE p.class_id = ? AND p.term_id = ? AND i.week IN (?, ?)', [$classId, $term['id'], $week, $week - 1]);
        $cache[$key] = $items ? ['topics' => array_map(fn ($i) => mb_strtolower($i['topic']), $items), 'this_week' => array_values(array_filter($items, fn ($i) => (int) $i['week'] === $week))] : null;
    }
    return $cache[$key];
}

/** Weighted score over the parts that have something to count. parts: key => [got, out_of]. */
function staff_kpi_combine(array $parts, array $weights): ?float
{
    $sum = 0.0;
    $w = 0;
    foreach ($parts as $k => [$got, $of]) {
        if ($of > 0 && ($weights[$k] ?? 0) > 0) {
            $sum += $weights[$k] * $got / $of;
            $w += $weights[$k];
        }
    }
    return $w ? round($sum * 100 / $w, 1) : null;
}

/** A teacher's KPI for a month (up to $to). Returns null when nothing was due. */
function staff_kpi_teacher(string $employeeId, string $period, ?string $to = null, ?array $settings = null): ?array
{
    $settings ??= staff_kpi_settings();
    $from = $period . '-01';
    $to = min($to ?? date('Y-m-t', strtotime($from)), date('Y-m-t', strtotime($from)));
    $today = staff_fin_today();
    $due = staff_teach_due_days($employeeId, $from, $to);
    if (!$due) {
        return null;
    }
    $records = [];
    foreach (staff_all('SELECT * FROM teaching_records WHERE employee_id = ? AND work_date BETWEEN ? AND ?', [$employeeId, $from, $to]) as $r) {
        $records[$r['client_id'] . '|' . $r['work_date']] = $r;
    }
    // Records filed: on time 1, late ½, sent back and not fixed or a problem upheld 0. Today's isn't counted yet.
    $got = 0.0;
    $of = 0;
    $missing = 0;
    foreach ($due as $d) {
        $r = $records[$d['client_id'] . '|' . $d['date']] ?? null;
        if (!$r && $d['date'] >= $today) {
            continue;
        }
        $of++;
        if (!$r) {
            $missing++;
        } elseif (!in_array($r['status'], ['returned', 'failed'], true)) {
            $got += (int) $r['late'] ? 0.5 : 1;
        }
    }
    $parts = ['records' => [$got, $of]];
    $facts = ['due' => $of, 'missing' => $missing];

    // Lessons: on track when a topic from this week's or last week's plan was ticked. A class not taught
    // counts against unless reviewers approved the record (they accepted the reason).
    $cache = [];
    $scheme = [0, 0];
    $weeks = [];
    foreach ($records as $r) {
        if ($r['status'] === 'returned') {
            continue;
        }
        $approved = $r['status'] === 'approved';
        $failed = $r['status'] === 'failed';
        foreach (staff_all('SELECT * FROM teaching_lessons WHERE record_id = ?', [$r['id']]) as $l) {
            if (!(int) $l['scheduled']) {
                continue;
            }
            $plan = staff_kpi_plan_topics($l['class_id'], $r['work_date'], $cache);
            $wk = $l['class_id'] . '|' . staff_teach_monday($r['work_date']);
            $weeks[$wk] ??= ['class_id' => $l['class_id'], 'date' => $r['work_date'], 'plan' => $plan, 'done' => [], 'taught' => false, 'excused' => [], 'approved' => true, 'failed' => false];
            $weeks[$wk]['approved'] = $weeks[$wk]['approved'] && $approved;
            $weeks[$wk]['failed'] = $weeks[$wk]['failed'] || $failed;
            if (!(int) $l['taught']) {
                if (!$approved) {
                    $scheme[1]++;
                }
                continue;
            }
            $weeks[$wk]['taught'] = true;
            $weeks[$wk]['done'] += array_fill_keys(array_filter(explode(',', (string) $l['done'])), true);
            $weeks[$wk]['excused'] += json_decode((string) $l['reasons'], true) ?: [];
            $scheme[1]++;
            if ($failed) {
                continue;
            }
            $ticked = array_map(fn ($t) => mb_strtolower(explode(':', $t)[0]), json_decode((string) $l['topics'], true) ?: []);
            if (!$plan || array_intersect($ticked, $plan['topics'])) {
                $scheme[0]++;
            }
        }
    }
    $parts['scheme'] = $scheme;

    // Weekly items per class-week: done, or (in an approved week) a reason the reviewers accepted.
    $items = [0, 0];
    $notes = [0, 0];
    foreach ($weeks as $w) {
        if (!$w['taught'] && $w['approved']) {
            continue;
        }
        foreach (staff_teach_weekly_needs($w['plan']['this_week'] ?? []) as $need) {
            if (!isset($w['done'][$need]) && $w['approved'] && !empty($w['excused'][$need])) {
                continue;
            }
            $hit = isset($w['done'][$need]) && !$w['failed'] ? 1 : 0;
            if ($need === 'notes') {
                $notes[0] += $hit;
                $notes[1]++;
            } else {
                $items[0] += $hit;
                $items[1]++;
            }
        }
    }
    $parts['items'] = $items;
    $parts['notes'] = $notes;

    // Spot checks and the schools' answers.
    $checks = [0, 0];
    foreach (staff_all("SELECT p.ok FROM spot_check_people p JOIN spot_checks s ON s.id = p.check_id WHERE p.employee_id = ? AND s.period = ?", [$employeeId, $period]) as $c) {
        $checks[0] += (int) $c['ok'];
        $checks[1]++;
    }
    $schools = array_unique(array_column($due, 'client_id'));
    if ($schools) {
        foreach (staff_all('SELECT answer FROM school_confirmations WHERE period = ? AND answer IS NOT NULL AND client_id IN (' . implode(',', array_fill(0, count($schools), '?')) . ')', [$period, ...$schools]) as $a) {
            $checks[0] += $a['answer'] === 'yes' ? 1 : 0;
            $checks[1]++;
        }
    }
    $parts['checks'] = $checks;
    $score = staff_kpi_combine($parts, $settings['teacher']);
    return $score === null ? null : ['kind' => 'teacher', 'score' => $score, 'parts' => $parts, 'facts' => $facts];
}

/** A supervisor's KPI for a month (up to $to). Null when none of their schools had records due. */
function staff_kpi_supervisor(string $userId, string $period, ?string $to = null, ?array $settings = null, ?array $teacherScores = null): ?array
{
    $settings ??= staff_kpi_settings();
    $from = $period . '-01';
    $end = date('Y-m-t', strtotime($from));
    $to = min($to ?? $end, $end);
    $today = staff_fin_today();
    $schools = array_column(staff_all('SELECT c.id FROM clients c JOIN timetable_reviews r ON r.client_id = c.id WHERE c.supervisor_user_id = ? AND r.records_from IS NOT NULL AND r.records_from <= ?', [$userId, $to]), 'id');
    if (!$schools) {
        return null;
    }
    $in = implode(',', array_fill(0, count($schools), '?'));
    // Reviews: within 2 working days 1, later ½, still waiting past the deadline 0. Not due yet: not counted.
    $reviews = [0.0, 0];
    foreach (staff_all("SELECT * FROM teaching_records WHERE client_id IN ($in) AND work_date BETWEEN ? AND ?", [...$schools, $from, $to]) as $r) {
        $due = $r['sup_due'] ?: staff_teach_due_after(substr(staff_when($r['created_at'], 'Y-m-d'), 0, 10), 2);
        if ($r['sup_at']) {
            $reviews[1]++;
            $on = staff_when($r['sup_at'], 'Y-m-d') <= $due;
            $reviews[0] += $r['sup_by'] === $userId ? ($on ? 1 : 0.5) : 0;
        } elseif ($r['status'] === 'submitted' && $due < $today) {
            $reviews[1]++;
        }
    }
    // Weekly summaries: each school-week with records. On time 1, late ½, missing past the deadline 0.
    $summaries = [0.0, 0];
    $now = staff_lagos_now();
    $weeksSeen = [];
    foreach (staff_all("SELECT DISTINCT client_id, work_date FROM teaching_records WHERE client_id IN ($in) AND work_date BETWEEN ? AND ?", [...$schools, $from, $to]) as $r) {
        $weeksSeen[$r['client_id'] . '|' . staff_teach_monday($r['work_date'])] = [$r['client_id'], staff_teach_monday($r['work_date'])];
    }
    foreach ($weeksSeen as [$cid, $wk]) {
        $row = staff_week_row($cid, $wk);
        if ($row) {
            $summaries[1]++;
            $summaries[0] += (int) $row['late'] ? 0.5 : 1;
        } elseif ($now > staff_week_deadline($wk)['due']) {
            $summaries[1]++;
        }
    }
    // The average score of teachers at their schools.
    $teachers = [0.0, 0];
    foreach (staff_all("SELECT DISTINCT employee_id FROM timetable_slots WHERE client_id IN ($in)", $schools) as $t) {
        $k = $teacherScores[$t['employee_id']] ?? staff_kpi_teacher($t['employee_id'], $period, $to, $settings);
        if ($k) {
            $teachers[0] += $k['score'] / 100;
            $teachers[1]++;
        }
    }
    // Spot check at one of their schools (any mismatch fails it) and the schools' answers.
    $checks = [0, 0];
    $s = staff_spot_check($period);
    if ($s && $s['status'] === 'done' && in_array($s['client_id'], $schools, true)) {
        $checks[1]++;
        $checks[0] += (int) staff_value('SELECT COUNT(*) FROM spot_check_people WHERE check_id = ? AND ok = 0', [$s['id']]) ? 0 : 1;
    }
    foreach (staff_all("SELECT answer FROM school_confirmations WHERE period = ? AND answer IS NOT NULL AND client_id IN ($in)", [$period, ...$schools]) as $a) {
        $checks[0] += $a['answer'] === 'yes' ? 1 : 0;
        $checks[1]++;
    }
    $parts = ['reviews' => $reviews, 'summaries' => $summaries, 'teachers' => $teachers, 'checks' => $checks];
    $score = staff_kpi_combine($parts, $settings['supervisor']);
    return $score === null ? null : ['kind' => 'supervisor', 'score' => $score, 'parts' => $parts, 'facts' => ['schools' => count($schools)]];
}

/** Who has a KPI: teachers on approved timetables, and supervisors of schools with records running. */
function staff_kpi_people(): array
{
    $out = [];
    foreach (staff_all("SELECT DISTINCT e.id, e.full_name, e.user_id FROM timetable_slots s JOIN employees e ON e.id = s.employee_id
        JOIN timetable_reviews r ON r.client_id = s.client_id AND r.records_from IS NOT NULL WHERE e.active = 1 AND e.deleted_at IS NULL") as $e) {
        $out[$e['id']] = $e + ['kind' => 'teacher'];
    }
    foreach (staff_all("SELECT DISTINCT e.id, e.full_name, e.user_id FROM clients c JOIN timetable_reviews r ON r.client_id = c.id AND r.records_from IS NOT NULL
        JOIN employees e ON e.user_id = c.supervisor_user_id WHERE c.active = 1 AND e.active = 1 AND e.deleted_at IS NULL") as $e) {
        $out[$e['id']] = $e + ['kind' => 'supervisor'];
    }
    uasort($out, fn ($a, $b) => strcmp($a['full_name'], $b['full_name']));
    return $out;
}

/** Fine and bonus flags for a score. */
function staff_kpi_outcome(float $score, string $period, array $settings): array
{
    $first = staff_kpi_first_period();
    $finesOn = $first !== null && $period > $first;
    return [
        'fine_kobo' => $finesOn && $score < $settings['fine_below'] ? $settings['fine_naira'] * 100 : 0,
        'bonus' => $score > $settings['bonus_above'],
        'first_month' => !$finesOn,
    ];
}

/** Scores for a month: frozen ones once it closed, otherwise worked out now. employee_id => row. */
function staff_kpi_month(string $period): array
{
    $closed = staff_all('SELECT k.*, e.full_name, e.user_id FROM kpi_scores k JOIN employees e ON e.id = k.employee_id WHERE k.period = ? ORDER BY e.full_name', [$period]);
    if ($closed || staff_kpi_is_closed($period)) {
        $out = [];
        foreach ($closed as $k) {
            $out[$k['employee_id']] = ['employee_id' => $k['employee_id'], 'full_name' => $k['full_name'], 'user_id' => $k['user_id'], 'kind' => $k['kind'],
                'score' => (float) $k['score_x10'] / 10, 'parts' => json_decode($k['parts'], true) ?: [], 'fine_kobo' => (int) $k['fine_kobo'], 'bonus' => (bool) $k['bonus_eligible'], 'closed' => true];
        }
        return $out;
    }
    $settings = staff_kpi_settings();
    $people = staff_kpi_people();
    $teacherScores = [];
    $out = [];
    foreach ($people as $id => $p) {
        if ($p['kind'] === 'teacher' && ($k = staff_kpi_teacher($id, $period, null, $settings))) {
            $teacherScores[$id] = $k;
        }
    }
    foreach ($people as $id => $p) {
        $k = $p['kind'] === 'teacher' ? ($teacherScores[$id] ?? null) : staff_kpi_supervisor((string) $p['user_id'], $period, null, $settings, $teacherScores);
        if ($k) {
            $o = staff_kpi_outcome($k['score'], $period, $settings);
            $out[$id] = ['employee_id' => $id, 'full_name' => $p['full_name'], 'user_id' => $p['user_id'], 'kind' => $k['kind'], 'score' => $k['score'],
                'parts' => $k['parts'], 'fine_kobo' => $o['fine_kobo'], 'bonus' => $o['bonus'], 'closed' => false];
        }
    }
    return $out;
}

function staff_kpi_is_closed(string $period): bool
{
    $state = json_decode((string) staff_value("SELECT value FROM settings WHERE name = 'kpi_state'"), true) ?: [];
    return in_array($period, (array) ($state['closed'] ?? []), true);
}

/** Freeze a month's scores (and their fines) for payroll. */
function staff_kpi_close(string $period): int
{
    if (staff_kpi_is_closed($period)) {
        return 0;
    }
    $rows = staff_kpi_month($period);
    foreach ($rows as $r) {
        staff_insert('kpi_scores', ['id' => staff_uuid(), 'employee_id' => $r['employee_id'], 'period' => $period, 'kind' => $r['kind'], 'score_x10' => (int) round($r['score'] * 10),
            'parts' => json_encode($r['parts']), 'fine_kobo' => $r['fine_kobo'], 'bonus_eligible' => $r['bonus'] ? 1 : 0, 'closed_at' => staff_now()]);
        if ($r['user_id']) {
            staff_notify([$r['user_id']], 'Your KPI for ' . staff_kpi_period_label($period) . ': ' . rtrim(rtrim(number_format($r['score'], 1), '0'), '.') . '%',
                $r['fine_kobo'] ? 'Below the line: a fine of ₦' . number_format($r['fine_kobo'] / 100) . ' comes off next month’s pay.' : ($r['bonus'] ? 'Above 90%: you’re eligible for a bonus.' : 'See how it was worked out.'), '/kpi?period=' . $period);
        }
    }
    $state = json_decode((string) staff_value("SELECT value FROM settings WHERE name = 'kpi_state'"), true) ?: [];
    $state['closed'][] = $period;
    staff_acct_write_setting('kpi_state', $state);
    staff_audit('kpi.closed', null, 'kpi', $period, ['people' => count($rows)]);
    return count($rows);
}

/** For payroll: last month's closed KPI fines. employee_id => [kobo, score, period]. */
function staff_kpi_fines_for_payroll(string $payrollPeriod): array
{
    $kpiPeriod = staff_kpi_prev_period($payrollPeriod);
    $out = [];
    foreach (staff_all('SELECT employee_id, fine_kobo, score_x10 FROM kpi_scores WHERE period = ? AND fine_kobo > 0', [$kpiPeriod]) as $k) {
        $out[$k['employee_id']] = ['kobo' => (int) $k['fine_kobo'], 'score' => (float) $k['score_x10'] / 10, 'period' => $kpiPeriod];
    }
    return $out;
}

/** This month's KPI so far for the signed-in person, or null. */
function staff_kpi_home(array $session): ?array
{
    $emp = staff_att_my_employee($session['user_id']);
    if (!$emp) {
        return null;
    }
    $people = staff_kpi_people();
    if (!isset($people[$emp['id']])) {
        return null;
    }
    $period = substr(staff_fin_today(), 0, 7);
    $k = $people[$emp['id']]['kind'] === 'teacher' ? staff_kpi_teacher($emp['id'], $period) : staff_kpi_supervisor($session['user_id'], $period);
    return $k ? ['k' => $k, 'settings' => staff_kpi_settings()] : null;
}

// ---- The daily job -------------------------------------------------------------------------------------

function staff_kpi_daily(string $today): array
{
    $r = ['reminded' => 0, 'escalated' => 0, 'spot' => null, 'closed' => 0, 'summary' => false];
    // Records filed before 9c had no deadline.
    foreach (staff_all("SELECT id, created_at FROM teaching_records WHERE sup_due IS NULL AND status = 'submitted'") as $x) {
        staff_run('UPDATE teaching_records SET sup_due = ? WHERE id = ?', [staff_teach_due_after(staff_when($x['created_at'], 'Y-m-d'), 2), $x['id']]);
    }
    // Supervisors past 2 working days: one reminder, Ops told.
    foreach (staff_all("SELECT r.id, r.work_date, e.full_name, c.name AS client_name, c.supervisor_user_id FROM teaching_records r JOIN employees e ON e.id = r.employee_id
        JOIN clients c ON c.id = r.client_id WHERE r.status = 'submitted' AND r.sup_due < ? AND r.sup_reminded = 0", [$today]) as $x) {
        $text = $x['full_name'] . ', ' . date('D j M', strtotime($x['work_date']));
        if ($x['supervisor_user_id']) {
            staff_notify([$x['supervisor_user_id']], 'Teaching record overdue for review: ' . $x['client_name'], $text, '/teaching/review');
        }
        staff_notify(staff_users_with_roles(['ops_manager']), 'Supervisor late reviewing: ' . $x['client_name'], $text . '. You can review it yourself.', '/teaching/review');
        staff_run('UPDATE teaching_records SET sup_reminded = 1 WHERE id = ?', [$x['id']]);
        $r['reminded']++;
    }
    // Ops past 3 working days: goes to the CEO.
    foreach (staff_all("SELECT r.id, r.work_date, e.full_name, c.name AS client_name FROM teaching_records r JOIN employees e ON e.id = r.employee_id
        JOIN clients c ON c.id = r.client_id WHERE r.status = 'checked' AND r.ops_due < ?", [$today]) as $x) {
        staff_run("UPDATE teaching_records SET status = 'escalated', escalation_note = ?, updated_at = ? WHERE id = ?", ['Operations didn’t review it within 3 working days.', staff_now(), $x['id']]);
        staff_notify(staff_users_with_roles(['ceo']), 'Teaching record passed to you (Ops overdue)', $x['full_name'] . ', ' . $x['client_name'] . ', ' . date('D j M', strtotime($x['work_date'])), '/teaching/records/' . $x['id']);
        $r['escalated']++;
    }
    // This month's spot check.
    $period = substr($today, 0, 7);
    $spot = staff_spot_ensure($period, $today);
    $r['spot'] = $spot['client_name'] ?? null;
    // Close last month once reviews have had time.
    if ((int) substr($today, 8, 2) >= STAFF_KPI_CLOSE_DAY && staff_kpi_first_period() && staff_kpi_prev_period($period) >= staff_kpi_first_period()) {
        $r['closed'] = staff_kpi_close(staff_kpi_prev_period($period));
    }
    // Monday: the CEO's summary of last week.
    $state = json_decode((string) staff_value("SELECT value FROM settings WHERE name = 'kpi_state'"), true) ?: [];
    $weekStart = date('Y-m-d', strtotime(staff_teach_monday($today) . ' -7 days'));
    if (date('N', strtotime($today)) === '1' && ($state['summary_week'] ?? '') !== $weekStart) {
        $end = date('Y-m-d', strtotime("$weekStart +6 days"));
        $c = staff_one("SELECT COUNT(*) AS n, SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) AS ok, SUM(CASE WHEN status IN ('returned', 'failed', 'escalated') THEN 1 ELSE 0 END) AS issues,
            SUM(late) AS late FROM teaching_records WHERE work_date BETWEEN ? AND ?", [$weekStart, $end]);
        if ((int) $c['n']) {
            staff_notify(staff_users_with_roles(['ceo']), 'Teaching last week', (int) $c['n'] . ' records: ' . (int) $c['ok'] . ' approved, ' . (int) $c['issues'] . ' with problems, ' . (int) $c['late'] . ' filed late.', '/teaching/records?from=' . $weekStart . '&to=' . $end);
            $r['summary'] = true;
        }
        $state['summary_week'] = $weekStart;
        staff_acct_write_setting('kpi_state', $state);
    }
    return $r;
}
