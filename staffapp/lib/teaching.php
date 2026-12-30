<?php
/**
 * Teaching (Stage 9b), carried over from the old app.
 *
 * Term plans: the CEO and Ops keep master schemes of work (week, topic, sub-topics, practical,
 * project) for each class level, set each school's term dates (week 1 and break weeks), and copy a
 * scheme to each class for the term, adjusting the copy where a school differs. Supervisors enter
 * their schools' classes and timetable (who teaches which class on which weekday) and send it to
 * Ops, who approve or return it. Daily records start at a school the day its first timetable is
 * approved.
 *
 * Daily records (rules agreed with the CEO):
 * - Due for every day a teacher is timetabled at a school and clocked in (not in break weeks).
 * - Asked for at clock-out. It may be put off, but never with 2 earlier days owed and never on the
 *   teacher's last school day of the week: then clock-out waits until the record is filed.
 * - Each class needs, every week, an assignment given and lesson notes marked, plus the practical
 *   and project when the week's plan has one. Anything still outstanding on the last school day
 *   needs a reason.
 */

declare(strict_types=1);

const STAFF_TEACH_ITEMS = ['assignment' => 'Assignment given', 'notes' => 'Lesson notes marked', 'practical' => 'Practical done', 'project' => 'Project given'];
const STAFF_TEACH_MAX_SKIPPED = 2;
/** How far back an owed record is still asked for. Older gaps just count as missed. */
const STAFF_TEACH_LOOKBACK_DAYS = 28;
const STAFF_TT_STATUS = ['none' => 'Not started', 'draft' => 'Draft', 'submitted' => 'Waiting for approval', 'approved' => 'Approved', 'returned' => 'Returned'];

// ---- Dates and terms --------------------------------------------------------------------------------------

function staff_teach_monday(string $date): string
{
    return date('Y-m-d', strtotime($date . ' -' . ((int) date('N', strtotime($date)) - 1) . ' days'));
}

/** Week of term at a school: week 1 is the week it resumes; break weeks are skipped. Null before or in a break. */
function staff_teach_term_week(string $date, string $resumesOn, array $breakWeeks = []): ?int
{
    $start = staff_teach_monday($resumesOn);
    $target = staff_teach_monday($date);
    if ($target < $start) {
        return null;
    }
    $breaks = array_fill_keys(array_map('staff_teach_monday', $breakWeeks), true);
    if (isset($breaks[$target])) {
        return null;
    }
    $week = 0;
    for ($m = $start; $m <= $target; $m = date('Y-m-d', strtotime("$m +7 days"))) {
        if (!isset($breaks[$m])) {
            $week++;
        }
    }
    return $week;
}

function staff_teach_breaks(?string $list): array
{
    return array_values(array_filter(array_map('trim', explode(',', (string) $list)), 'staff_valid_date'));
}

/** The term running on a date. */
function staff_teach_term_on(string $date): ?array
{
    return staff_one('SELECT * FROM academic_terms WHERE start_date <= ? AND end_date >= ? ORDER BY start_date DESC LIMIT 1', [$date, $date]);
}

/** The term asked for, else the one running today, else the next, else the latest. */
function staff_teach_pick_term(?string $id): ?array
{
    $today = staff_fin_today();
    if ($id && ($t = staff_one('SELECT * FROM academic_terms WHERE id = ?', [$id]))) {
        return $t;
    }
    return staff_teach_term_on($today)
        ?? staff_one('SELECT * FROM academic_terms WHERE start_date > ? ORDER BY start_date LIMIT 1', [$today])
        ?? staff_one('SELECT * FROM academic_terms ORDER BY start_date DESC LIMIT 1');
}

function staff_teach_terms(): array
{
    return staff_all('SELECT * FROM academic_terms ORDER BY start_date DESC LIMIT 12');
}

function staff_teach_school_term(string $clientId, string $termId): ?array
{
    return staff_one('SELECT * FROM school_terms WHERE client_id = ? AND term_id = ?', [$clientId, $termId]);
}

// ---- Who may do what --------------------------------------------------------------------------------------

/** Schools this person can open in Term plans: all for CEO/Ops; their own for a supervisor. */
function staff_teach_my_schools(array $session): array
{
    $today = staff_fin_today();
    $all = staff_can($session['roles'], 'curriculum.manage');
    return staff_all('SELECT c.id, c.name, c.supervisor_user_id, (SELECT COUNT(*) FROM school_classes k WHERE k.client_id = c.id AND k.active = 1) AS classes,
        (SELECT COUNT(DISTINCT p.employee_id) FROM postings p WHERE p.client_id = c.id AND p.start_date <= ? AND (p.end_date IS NULL OR p.end_date >= ?)) AS staff,
        COALESCE(r.status, \'none\') AS tt_status, r.records_from
        FROM clients c LEFT JOIN timetable_reviews r ON r.client_id = c.id
        WHERE c.active = 1 AND (' . ($all ? "c.kind = 'school' OR EXISTS (SELECT 1 FROM postings p2 WHERE p2.client_id = c.id)" : 'c.supervisor_user_id = ?') . ')
        ORDER BY c.name', $all ? [$today, $today] : [$today, $today, $session['user_id']]);
}

function staff_teach_can_see_school(array $session, array $client): bool
{
    return staff_can($session['roles'], 'curriculum.manage')
        || (staff_can($session['roles'], 'timetable.write') && $client['supervisor_user_id'] === $session['user_id']);
}

/** Classes and timetable: CEO/Ops anywhere, a supervisor at schools they supervise. */
function staff_teach_can_edit_school(array $session, array $client): bool
{
    return staff_can($session['roles'], 'timetable.write') && staff_teach_can_see_school($session, $client);
}

/** Who sees Term plans in the menu: managers, and anyone who supervises a school. */
function staff_teach_plans_user(array $session): bool
{
    return staff_can($session['roles'], 'curriculum.manage')
        || (staff_can($session['roles'], 'timetable.write') && (bool) staff_value('SELECT 1 FROM clients WHERE supervisor_user_id = ? AND active = 1', [$session['user_id']]));
}

// ---- Schemes of work --------------------------------------------------------------------------------------

/** Sub-topics typed as one text: one per line or separated by semicolons. */
function staff_teach_split_subtopics(string $text): array
{
    $out = [];
    foreach (preg_split('/\r?\n|;/', $text) as $s) {
        $s = trim(preg_replace('/^[\s•\-–*\d.)]+/u', '', $s));
        if ($s !== '') {
            $out[] = mb_substr($s, 0, 200);
        }
    }
    return array_slice($out, 0, 20);
}

/**
 * Rows pasted from a spreadsheet (tab-separated) or a CSV file into scheme items. The first row
 * with a "Topic" column is the header (Week, Topic, Sub-topics, Practical, Project, any order). A
 * row with no week repeats the last one. Returns ['items' => [...], 'errors' => [...]].
 */
function staff_teach_parse_rows(string $text): array
{
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    $lines = preg_split('/\r\n|\n|\r/', trim($text));
    $rows = [];
    foreach ($lines as $line) {
        $rows[] = str_contains($line, "\t") ? explode("\t", $line) : str_getcsv($line, ',', '"', '');
    }
    $find = function (array $head, string $re) {
        foreach ($head as $i => $h) {
            if (preg_match($re, trim((string) $h))) {
                return $i;
            }
        }
        return -1;
    };
    $headerAt = -1;
    foreach ($rows as $i => $r) {
        if ($find($r, '/^topic/i') >= 0) {
            $headerAt = $i;
            break;
        }
    }
    if ($headerAt < 0) {
        return ['items' => [], 'errors' => ['No header row found. The first row needs columns named Week and Topic.']];
    }
    $head = $rows[$headerAt];
    [$cw, $ct, $cs, $cp, $cj] = [$find($head, '/^week/i'), $find($head, '/^topic/i'), $find($head, '/^sub/i'), $find($head, '/^practical/i'), $find($head, '/^project/i')];
    if ($cw < 0) {
        return ['items' => [], 'errors' => ['No “Week” column found.']];
    }
    $cell = fn (array $r, int $c) => $c >= 0 ? trim((string) ($r[$c] ?? '')) : '';
    $items = [];
    $errors = [];
    $last = 0;
    foreach (array_slice($rows, $headerAt + 1) as $i => $r) {
        $line = $headerAt + $i + 2;
        $topic = $cell($r, $ct);
        $weekText = preg_replace('/^week\s*/i', '', $cell($r, $cw));
        if ($topic === '' && $weekText === '') {
            continue;
        }
        $week = $weekText !== '' ? (preg_match('/^\d{1,2}$/', $weekText) ? (int) $weekText : -1) : $last;
        if ($week < 1 || $week > 20) {
            $errors[] = "Row $line: week “" . $cell($r, $cw) . '” is not a number from 1 to 20.';
            continue;
        }
        if ($topic === '') {
            $errors[] = "Row $line: no topic.";
            continue;
        }
        $last = $week;
        $items[] = ['week' => $week, 'topic' => mb_substr($topic, 0, 200), 'subtopics' => staff_teach_split_subtopics($cell($r, $cs)),
            'practical' => mb_substr($cell($r, $cp), 0, 500) ?: null, 'project' => mb_substr($cell($r, $cj), 0, 500) ?: null];
    }
    if (!$items && !$errors) {
        $errors[] = 'There are headers but no topics under them.';
    }
    if (count($items) > 300) {
        $errors[] = 'That’s more than 300 topics.';
    }
    return ['items' => $items, 'errors' => $errors];
}

/** Items back into tab-separated text for editing (with the header row). */
function staff_teach_items_text(array $items): string
{
    $out = "Week\tTopic\tSub-topics\tPractical\tProject";
    foreach ($items as $it) {
        $clean = fn ($v) => str_replace(["\t", "\r", "\n"], ' ', (string) $v);
        $out .= "\n" . $it['week'] . "\t" . $clean($it['topic']) . "\t" . $clean(implode('; ', staff_teach_subs($it['subtopics']))) . "\t" . $clean($it['practical']) . "\t" . $clean($it['project']);
    }
    return $out;
}

/** Sub-topics as stored (lines) → list. */
function staff_teach_subs($stored): array
{
    if (is_array($stored)) {
        return $stored;
    }
    return array_values(array_filter(array_map('trim', explode("\n", (string) $stored)), fn ($s) => $s !== ''));
}

/** Items in week order, keeping the typed order within a week. */
function staff_teach_ordered(array $items): array
{
    $keyed = [];
    foreach (array_values($items) as $i => $it) {
        $keyed[] = [$it['week'], $i, $it];
    }
    usort($keyed, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    return array_column($keyed, 2);
}

function staff_teach_templates(): array
{
    return staff_all('SELECT t.*, (SELECT COUNT(*) FROM scheme_items i WHERE i.template_id = t.id) AS items,
        (SELECT COUNT(DISTINCT i.week) FROM scheme_items i WHERE i.template_id = t.id) AS weeks
        FROM scheme_templates t WHERE t.active = 1 ORDER BY t.level, t.title');
}

function staff_teach_template(string $id): ?array
{
    return staff_one('SELECT * FROM scheme_templates WHERE id = ?', [$id]);
}

function staff_teach_template_items(string $id): array
{
    return staff_all('SELECT * FROM scheme_items WHERE template_id = ? ORDER BY sort', [$id]);
}

/** Create or rename a master scheme. Returns the id or ['error']. */
function staff_teach_template_save(array $session, ?string $id, array $in): string|array
{
    $title = mb_substr(trim((string) ($in['title'] ?? '')), 0, 120);
    $level = mb_substr(trim((string) ($in['level'] ?? '')), 0, 40);
    $subject = mb_substr(trim((string) ($in['subject'] ?? '')), 0, 60) ?: 'ICT';
    if (mb_strlen($title) < 2) {
        return ['error' => 'Give the plan a name, e.g. “JSS1 ICT”.'];
    }
    if ($level === '') {
        return ['error' => 'Which class level is it for, e.g. “JSS1”?'];
    }
    if ($id) {
        staff_run('UPDATE scheme_templates SET title = ?, level = ?, subject = ?, updated_at = ? WHERE id = ?', [$title, $level, $subject, staff_now(), $id]);
    } else {
        $id = staff_uuid();
        staff_insert('scheme_templates', ['id' => $id, 'title' => $title, 'level' => $level, 'subject' => $subject, 'active' => 1,
            'created_by' => $session['user_id'], 'created_at' => staff_now(), 'updated_at' => staff_now()]);
    }
    staff_audit('curriculum.template_saved', $session['user_id'], 'scheme_template', $id, ['title' => $title, 'level' => $level]);
    return $id;
}

function staff_teach_template_archive(array $session, string $id): void
{
    staff_run('UPDATE scheme_templates SET active = 0, updated_at = ? WHERE id = ?', [staff_now(), $id]);
    staff_audit('curriculum.template_archived', $session['user_id'], 'scheme_template', $id);
}

/** Replace the rows of a scheme (table = scheme_items or class_plan_items) from pasted text. */
function staff_teach_save_items(array $session, string $table, string $ownerId, string $text): ?string
{
    $parsed = staff_teach_parse_rows($text);
    if ($parsed['errors']) {
        return 'Nothing was saved. ' . implode(' ', array_slice($parsed['errors'], 0, 3)) . (count($parsed['errors']) > 3 ? ' (and ' . (count($parsed['errors']) - 3) . ' more)' : '');
    }
    $col = $table === 'scheme_items' ? 'template_id' : 'plan_id';
    staff_db()->beginTransaction();
    try {
        staff_run("DELETE FROM $table WHERE $col = ?", [$ownerId]);
        foreach (staff_teach_ordered($parsed['items']) as $i => $it) {
            staff_insert($table, ['id' => staff_uuid(), $col => $ownerId, 'week' => $it['week'], 'sort' => $i, 'topic' => $it['topic'],
                'subtopics' => implode("\n", $it['subtopics']) ?: null, 'practical' => $it['practical'], 'project' => $it['project']]);
        }
        staff_run($table === 'scheme_items' ? 'UPDATE scheme_templates SET updated_at = ? WHERE id = ?' : 'UPDATE class_plans SET updated_at = ? WHERE id = ?', [staff_now(), $ownerId]);
        staff_db()->commit();
    } catch (Throwable $e) {
        staff_db()->rollBack();
        throw $e;
    }
    staff_audit($table === 'scheme_items' ? 'curriculum.template_items' : 'curriculum.plan_items', $session['user_id'], $table === 'scheme_items' ? 'scheme_template' : 'class_plan', $ownerId, ['items' => count($parsed['items'])]);
    return null;
}

// ---- A school: term dates, classes, timetable --------------------------------------------------------------

function staff_teach_school_term_save(array $session, string $clientId, string $termId, string $resumes, string $breaks): ?string
{
    $term = staff_one('SELECT * FROM academic_terms WHERE id = ?', [$termId]);
    if (!$term) {
        return 'That term no longer exists.';
    }
    if (!staff_valid_date($resumes)) {
        return 'Enter the date the school resumes.';
    }
    if ($resumes > $term['end_date']) {
        return 'The resumption date is after the term ends.';
    }
    $list = [];
    foreach (preg_split('/[\s,]+/', trim($breaks)) as $b) {
        if ($b === '') {
            continue;
        }
        if (!staff_valid_date($b)) {
            return 'Break weeks are dates like 2027-02-15, separated by commas.';
        }
        if ($b > $resumes) {
            $list[staff_teach_monday($b)] = true;
        }
    }
    $list = array_keys($list);
    sort($list);
    if (count($list) > 6) {
        return 'At most 6 break weeks.';
    }
    $row = staff_teach_school_term($clientId, $termId);
    if ($row) {
        staff_run('UPDATE school_terms SET resumes_on = ?, break_weeks = ?, updated_by = ?, updated_at = ? WHERE id = ?', [$resumes, implode(',', $list) ?: null, $session['user_id'], staff_now(), $row['id']]);
    } else {
        staff_insert('school_terms', ['id' => staff_uuid(), 'client_id' => $clientId, 'term_id' => $termId, 'resumes_on' => $resumes, 'break_weeks' => implode(',', $list) ?: null,
            'updated_by' => $session['user_id'], 'updated_at' => staff_now()]);
    }
    staff_audit('curriculum.school_term_saved', $session['user_id'], 'client', $clientId, ['term' => $termId, 'resumes' => $resumes, 'breaks' => $list]);
    return null;
}

function staff_teach_classes(string $clientId, bool $activeOnly = true): array
{
    return staff_all('SELECT * FROM school_classes WHERE client_id = ?' . ($activeOnly ? ' AND active = 1' : '') . ' ORDER BY level, name', [$clientId]);
}

/** Any change to classes or lessons puts the timetable back to draft, so Ops sees it again. */
function staff_teach_back_to_draft(string $clientId): void
{
    if (staff_value('SELECT 1 FROM timetable_reviews WHERE client_id = ?', [$clientId])) {
        staff_run("UPDATE timetable_reviews SET status = 'draft', updated_at = ? WHERE client_id = ?", [staff_now(), $clientId]);
    } else {
        staff_insert('timetable_reviews', ['client_id' => $clientId, 'status' => 'draft', 'updated_at' => staff_now()]);
    }
}

function staff_teach_class_save(array $session, string $clientId, ?string $id, array $in): ?string
{
    $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 60);
    $level = mb_substr(trim((string) ($in['level'] ?? '')), 0, 40);
    if ($name === '') {
        return 'Name the class, e.g. “JSS1 Gold”.';
    }
    if ($level === '') {
        return 'Which level is it, e.g. “JSS1”?';
    }
    $clash = staff_value('SELECT id FROM school_classes WHERE client_id = ? AND LOWER(name) = LOWER(?)', [$clientId, $name]);
    if ($clash && $clash !== $id) {
        if (!$id && !staff_value('SELECT active FROM school_classes WHERE id = ?', [$clash])) {
            staff_run('UPDATE school_classes SET active = 1, level = ? WHERE id = ?', [$level, $clash]);
            staff_teach_back_to_draft($clientId);
            return null;
        }
        return 'This school already has a class with that name.';
    }
    if ($id) {
        staff_run('UPDATE school_classes SET name = ?, level = ?, active = 1 WHERE id = ? AND client_id = ?', [$name, $level, $id, $clientId]);
    } else {
        staff_insert('school_classes', ['id' => staff_uuid(), 'client_id' => $clientId, 'name' => $name, 'level' => $level, 'active' => 1, 'created_by' => $session['user_id'], 'created_at' => staff_now()]);
    }
    staff_teach_back_to_draft($clientId);
    staff_audit('curriculum.class_saved', $session['user_id'], 'client', $clientId, ['name' => $name, 'level' => $level]);
    return null;
}

/** Take a class off the list and out of the timetable. Its past plans and records stay. */
function staff_teach_class_archive(array $session, string $clientId, string $id): void
{
    staff_run('UPDATE school_classes SET active = 0 WHERE id = ? AND client_id = ?', [$id, $clientId]);
    staff_run('DELETE FROM timetable_slots WHERE class_id = ?', [$id]);
    staff_teach_back_to_draft($clientId);
    staff_audit('curriculum.class_archived', $session['user_id'], 'client', $clientId, ['class' => $id]);
}

/** Staff posted to the school now or later: the people who can be on its timetable. */
function staff_teach_posted(string $clientId): array
{
    return staff_all('SELECT DISTINCT e.id, e.full_name FROM postings p JOIN employees e ON e.id = p.employee_id
        WHERE p.client_id = ? AND e.active = 1 AND e.deleted_at IS NULL AND (p.end_date IS NULL OR p.end_date >= ?) ORDER BY e.full_name', [$clientId, staff_fin_today()]);
}

function staff_teach_slots(string $clientId): array
{
    return staff_all("SELECT s.*, k.name AS class_name, k.level, e.full_name FROM timetable_slots s JOIN school_classes k ON k.id = s.class_id
        JOIN employees e ON e.id = s.employee_id WHERE s.client_id = ?
        ORDER BY CASE s.weekday WHEN 'mon' THEN 1 WHEN 'tue' THEN 2 WHEN 'wed' THEN 3 WHEN 'thu' THEN 4 ELSE 5 END, s.period, k.name", [$clientId]);
}

function staff_teach_review(string $clientId): array
{
    return staff_one('SELECT * FROM timetable_reviews WHERE client_id = ?', [$clientId]) ?? ['client_id' => $clientId, 'status' => 'none', 'note' => null, 'records_from' => null, 'submitted_by' => null];
}

function staff_teach_slot_add(array $session, string $clientId, array $in): ?string
{
    $class = staff_one('SELECT * FROM school_classes WHERE id = ? AND client_id = ? AND active = 1', [(string) ($in['class_id'] ?? ''), $clientId]);
    if (!$class) {
        return 'Choose the class.';
    }
    $emp = (string) ($in['employee_id'] ?? '');
    if (!in_array($emp, array_column(staff_teach_posted($clientId), 'id'), true)) {
        return 'Only staff posted to this school can be on its timetable. Post them first.';
    }
    $days = array_values(array_intersect(array_keys(STAFF_ATT_WEEKDAYS), (array) ($in['weekdays'] ?? [])));
    if (!$days) {
        return 'Tick the day or days.';
    }
    $period = mb_substr(trim((string) ($in['period'] ?? '')), 0, 40) ?: null;
    $added = 0;
    foreach ($days as $wd) {
        if (staff_value('SELECT 1 FROM timetable_slots WHERE class_id = ? AND employee_id = ? AND weekday = ? AND COALESCE(period, \'\') = ?', [$class['id'], $emp, $wd, $period ?? ''])) {
            continue;
        }
        staff_insert('timetable_slots', ['id' => staff_uuid(), 'client_id' => $clientId, 'class_id' => $class['id'], 'employee_id' => $emp, 'weekday' => $wd,
            'period' => $period, 'created_by' => $session['user_id'], 'created_at' => staff_now()]);
        $added++;
    }
    if (!$added) {
        return 'That lesson is already on the timetable.';
    }
    staff_teach_back_to_draft($clientId);
    staff_audit('curriculum.timetable_saved', $session['user_id'], 'client', $clientId, ['added' => $added]);
    return null;
}

function staff_teach_slot_remove(array $session, string $clientId, string $slotId): void
{
    staff_run('DELETE FROM timetable_slots WHERE id = ? AND client_id = ?', [$slotId, $clientId]);
    staff_teach_back_to_draft($clientId);
    staff_audit('curriculum.timetable_saved', $session['user_id'], 'client', $clientId, ['removed' => $slotId]);
}

function staff_teach_submit(array $session, array $client): ?string
{
    if (!staff_value('SELECT 1 FROM timetable_slots WHERE client_id = ?', [$client['id']])) {
        return 'Add the lessons first.';
    }
    $r = staff_teach_review($client['id']);
    if ($r['status'] === 'submitted') {
        return 'It’s already waiting for Operations.';
    }
    staff_teach_back_to_draft($client['id']);
    staff_run("UPDATE timetable_reviews SET status = 'submitted', submitted_by = ?, submitted_at = ?, note = NULL, updated_at = ? WHERE client_id = ?",
        [$session['user_id'], staff_now(), staff_now(), $client['id']]);
    staff_notify(array_values(array_diff(staff_users_with_roles(['ops_manager']), [$session['user_id']])), 'Timetable to approve: ' . $client['name'],
        $session['user']['name'] . ' sent the timetable for approval.', '/teaching/schools/' . $client['id']);
    staff_audit('curriculum.timetable_submitted', $session['user_id'], 'client', $client['id']);
    return null;
}

/** Ops approves (daily records start the first time) or returns with a note. */
function staff_teach_review_timetable(array $session, array $client, bool $approve, string $note): ?string
{
    $r = staff_teach_review($client['id']);
    if ($r['status'] !== 'submitted') {
        return 'There’s no timetable waiting for approval at this school.';
    }
    $note = mb_substr(trim($note), 0, 1000);
    if (!$approve && $note === '') {
        return 'Say what needs changing.';
    }
    staff_run('UPDATE timetable_reviews SET status = ?, note = ?, reviewed_by = ?, reviewed_at = ?, records_from = ?, updated_at = ? WHERE client_id = ?',
        [$approve ? 'approved' : 'returned', $note ?: null, $session['user_id'], staff_now(), $approve && !$r['records_from'] ? staff_fin_today() : $r['records_from'], staff_now(), $client['id']]);
    if ($r['submitted_by']) {
        staff_notify([$r['submitted_by']], $approve ? 'Timetable approved: ' . $client['name'] : 'Timetable returned: ' . $client['name'],
            $approve ? 'Operations approved the timetable.' : $note, '/teaching/schools/' . $client['id']);
    }
    if ($approve && !$r['records_from']) {
        $teachers = array_column(staff_all('SELECT DISTINCT e.user_id FROM timetable_slots s JOIN employees e ON e.id = s.employee_id WHERE s.client_id = ? AND e.user_id IS NOT NULL', [$client['id']]), 'user_id');
        staff_notify($teachers, 'Daily teaching records start at ' . $client['name'], 'From today, file what you taught before you clock out.', '/teaching');
    }
    staff_audit($approve ? 'curriculum.timetable_approved' : 'curriculum.timetable_returned', $session['user_id'], 'client', $client['id'], ['note' => $note ?: null]);
    return null;
}

// ---- Class plans -------------------------------------------------------------------------------------------

/** Give a class a copy of a master scheme for a term (replaces any plan it had). Returns the plan id or ['error']. */
function staff_teach_plan_assign(array $session, string $classId, string $termId, string $templateId): string|array
{
    $class = staff_one('SELECT * FROM school_classes WHERE id = ?', [$classId]);
    if (!$class) {
        return ['error' => 'That class no longer exists.'];
    }
    if (!staff_value('SELECT 1 FROM academic_terms WHERE id = ?', [$termId])) {
        return ['error' => 'Choose the term.'];
    }
    $items = staff_teach_template_items($templateId);
    if (!$items) {
        return ['error' => 'That master plan has no weeks yet. Fill it in first.'];
    }
    $plan = staff_one('SELECT * FROM class_plans WHERE class_id = ? AND term_id = ?', [$classId, $termId]);
    $planId = $plan['id'] ?? staff_uuid();
    if ($plan) {
        staff_run('UPDATE class_plans SET source_template_id = ?, updated_at = ? WHERE id = ?', [$templateId, staff_now(), $planId]);
        staff_run('DELETE FROM class_plan_items WHERE plan_id = ?', [$planId]);
    } else {
        staff_insert('class_plans', ['id' => $planId, 'class_id' => $classId, 'term_id' => $termId, 'source_template_id' => $templateId,
            'created_by' => $session['user_id'], 'created_at' => staff_now(), 'updated_at' => staff_now()]);
    }
    foreach ($items as $it) {
        staff_insert('class_plan_items', ['id' => staff_uuid(), 'plan_id' => $planId, 'week' => $it['week'], 'sort' => $it['sort'], 'topic' => $it['topic'],
            'subtopics' => $it['subtopics'], 'practical' => $it['practical'], 'project' => $it['project']]);
    }
    staff_audit('curriculum.plan_assigned', $session['user_id'], 'client', $class['client_id'], ['class' => $classId, 'term' => $termId, 'template' => $templateId]);
    return $planId;
}

/** Copy a scheme to every class of its level that has no plan for the term yet. Returns [copied, skipped]. */
function staff_teach_plan_assign_level(array $session, string $templateId, string $termId): array
{
    $t = staff_teach_template($templateId);
    if (!$t) {
        return [0, 0];
    }
    $copied = 0;
    $skipped = 0;
    foreach (staff_all('SELECT id FROM school_classes WHERE LOWER(level) = LOWER(?) AND active = 1', [$t['level']]) as $c) {
        if (staff_value('SELECT 1 FROM class_plans WHERE class_id = ? AND term_id = ?', [$c['id'], $termId])) {
            $skipped++;
            continue;
        }
        if (is_string(staff_teach_plan_assign($session, $c['id'], $termId, $templateId))) {
            $copied++;
        }
    }
    return [$copied, $skipped];
}

function staff_teach_plan(string $id): ?array
{
    return staff_one('SELECT p.*, k.name AS class_name, k.level, k.client_id, c.name AS client_name, c.supervisor_user_id, t.name AS term_name, s.title AS source_title
        FROM class_plans p JOIN school_classes k ON k.id = p.class_id JOIN clients c ON c.id = k.client_id JOIN academic_terms t ON t.id = p.term_id
        LEFT JOIN scheme_templates s ON s.id = p.source_template_id WHERE p.id = ?', [$id]);
}

function staff_teach_plan_items(string $planId): array
{
    return staff_all('SELECT * FROM class_plan_items WHERE plan_id = ? ORDER BY sort', [$planId]);
}

/** class id → plan row (with item count) for a school's classes in a term. */
function staff_teach_school_plans(string $clientId, string $termId): array
{
    $out = [];
    foreach (staff_all('SELECT p.*, s.title AS source_title, (SELECT COUNT(*) FROM class_plan_items i WHERE i.plan_id = p.id) AS items
        FROM class_plans p JOIN school_classes k ON k.id = p.class_id LEFT JOIN scheme_templates s ON s.id = p.source_template_id
        WHERE k.client_id = ? AND p.term_id = ?', [$clientId, $termId]) as $p) {
        $out[$p['class_id']] = $p;
    }
    return $out;
}

/** The working day n working days after a date (weekends and public holidays skipped). */
function staff_teach_due_after(string $date, int $n): string
{
    $days = staff_att_working_days(date('Y-m-d', strtotime("$date +1 day")), date('Y-m-d', strtotime("$date +" . ($n * 3 + 14) . ' days')));
    return $days[$n - 1] ?? date('Y-m-d', strtotime("$date +$n days"));
}

// ---- Daily records: what's owed --------------------------------------------------------------------------

/** Weekly items a class needs: always an assignment and marked notes; a practical and project when planned. */
function staff_teach_weekly_needs(array $planItems): array
{
    $out = ['assignment', 'notes'];
    foreach (['practical', 'project'] as $k) {
        foreach ($planItems as $p) {
            if (!empty($p[$k])) {
                $out[] = $k;
                break;
            }
        }
    }
    return $out;
}

/** Is this the teacher's last timetabled day of its week (across all their schools)? */
function staff_teach_is_last_day(string $date, array $weekdays): bool
{
    $order = array_keys(STAFF_ATT_WEEKDAYS);
    $wd = staff_att_weekday($date);
    if (!in_array($wd, $order, true) || !$weekdays) {
        return false;
    }
    return array_search($wd, $order, true) >= max(array_map(fn ($w) => array_search($w, $order, true), $weekdays));
}

/** A teacher's timetable at schools where daily records have started. */
function staff_teach_slots_for(string $employeeId): array
{
    return staff_all('SELECT s.*, k.name AS class_name, c.name AS client_name, r.records_from FROM timetable_slots s
        JOIN school_classes k ON k.id = s.class_id AND k.active = 1 JOIN clients c ON c.id = s.client_id
        JOIN timetable_reviews r ON r.client_id = s.client_id AND r.records_from IS NOT NULL WHERE s.employee_id = ?', [$employeeId]);
}

/**
 * Days a record is due between two dates, filed or not: timetabled there, records started, clocked
 * in, inside the school's term and not in one of its break weeks. Returns [[client_id, date]].
 */
function staff_teach_due_days(string $employeeId, string $from, string $to, ?array $slots = null): array
{
    $slots ??= staff_teach_slots_for($employeeId);
    if (!$slots || $from > $to) {
        return [];
    }
    $schools = [];
    foreach ($slots as $s) {
        $schools[$s['client_id']]['records_from'] = $s['records_from'];
        $schools[$s['client_id']]['weekdays'][$s['weekday']] = true;
    }
    $clocked = array_fill_keys(array_column(staff_all('SELECT work_date FROM attendance WHERE employee_id = ? AND work_date >= ? AND work_date <= ? AND clock_in IS NOT NULL', [$employeeId, $from, $to]), 'work_date'), true);
    $terms = staff_all('SELECT * FROM academic_terms WHERE end_date >= ? AND start_date <= ? ORDER BY start_date', [$from, $to]);
    $schoolTerms = [];
    $out = [];
    for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime("$d +1 day"))) {
        if (!isset($clocked[$d])) {
            continue;
        }
        $term = null;
        foreach ($terms as $t) {
            if ($t['start_date'] <= $d && $t['end_date'] >= $d) {
                $term = $t;
            }
        }
        foreach ($schools as $id => $sc) {
            if ($d < $sc['records_from'] || !isset($sc['weekdays'][staff_att_weekday($d)])) {
                continue;
            }
            if ($term) {
                $key = $id . '|' . $term['id'];
                $schoolTerms[$key] ??= staff_teach_school_term($id, $term['id']) ?? false;
                $st = $schoolTerms[$key];
                if ($d < $term['start_date'] || ($st && ($d < $st['resumes_on'] || in_array(staff_teach_monday($d), staff_teach_breaks($st['break_weeks']), true)))) {
                    continue;
                }
            }
            $out[] = ['client_id' => $id, 'date' => $d];
        }
    }
    return $out;
}

/**
 * A teacher's timetable at schools where daily records have started, and what they owe (a record
 * sent back to them is owed again). Returns schools, weekdays, owed [[client_id, date]],
 * owed_before, today_owed, last_day, can_skip, term.
 */
function staff_teach_context(string $employeeId, ?string $today = null): array
{
    $today ??= staff_fin_today();
    $slots = staff_teach_slots_for($employeeId);
    $empty = ['slots' => $slots, 'schools' => [], 'weekdays' => [], 'owed' => [], 'owed_before' => 0, 'today_owed' => false, 'last_day' => false, 'can_skip' => true, 'term' => null];
    if (!$slots) {
        return $empty;
    }
    $term = staff_teach_term_on($today);
    $earliest = date('Y-m-d', strtotime($today . ' -' . (STAFF_TEACH_LOOKBACK_DAYS - 1) . ' days'));
    $filed = [];
    foreach (staff_all("SELECT client_id, work_date FROM teaching_records WHERE employee_id = ? AND work_date >= ? AND status <> 'returned'", [$employeeId, $earliest]) as $f) {
        $filed[$f['client_id']][$f['work_date']] = true;
    }
    $schools = [];
    foreach ($slots as $s) {
        $schools[$s['client_id']] ??= ['id' => $s['client_id'], 'name' => $s['client_name'], 'records_from' => $s['records_from'], 'weekdays' => [], 'owed' => []];
        $schools[$s['client_id']]['weekdays'][$s['weekday']] = true;
    }
    foreach ($schools as $id => &$sc) {
        $st = $term ? staff_teach_school_term($id, $term['id']) : null;
        $sc['resumes_on'] = $st['resumes_on'] ?? null;
        $sc['breaks'] = staff_teach_breaks($st['break_weeks'] ?? null);
    }
    unset($sc);
    $owed = [];
    foreach (staff_teach_due_days($employeeId, $earliest, $today, $slots) as $o) {
        if (!isset($filed[$o['client_id']][$o['date']])) {
            $owed[] = $o;
            $schools[$o['client_id']]['owed'][] = $o['date'];
        }
    }
    $weekdays = [];
    foreach ($schools as $sc) {
        $weekdays += $sc['weekdays'];
    }
    $weekdays = array_keys($weekdays);
    $owedBefore = count(array_unique(array_column(array_filter($owed, fn ($o) => $o['date'] < $today), 'date')));
    $lastDay = staff_teach_is_last_day($today, $weekdays);
    return [
        'slots' => $slots, 'schools' => $schools, 'weekdays' => $weekdays, 'owed' => $owed, 'owed_before' => $owedBefore,
        'today_owed' => (bool) array_filter($owed, fn ($o) => $o['date'] === $today), 'last_day' => $lastDay,
        'can_skip' => !$owed || ($owedBefore < STAFF_TEACH_MAX_SKIPPED && !$lastDay), 'term' => $term,
    ];
}

/** What the form shows for one owed day: the timetabled classes, the week's plan, what's still due this week. */
function staff_teach_form(string $employeeId, array $ctx, string $clientId, string $date): ?array
{
    $school = $ctx['schools'][$clientId] ?? null;
    if (!$school) {
        return null;
    }
    $wd = staff_att_weekday($date);
    $todays = array_values(array_filter($ctx['slots'], fn ($s) => $s['client_id'] === $clientId && $s['weekday'] === $wd));
    usort($todays, fn ($a, $b) => [(string) $a['period'], $a['class_name']] <=> [(string) $b['period'], $b['class_name']]);
    $week = $school['resumes_on'] ? staff_teach_term_week($date, $school['resumes_on'], $school['breaks']) : null;
    $classes = staff_teach_classes($clientId);
    $term = staff_teach_term_on($date);
    $plan = [];
    if ($week && $term && $classes) {
        $ids = array_column($classes, 'id');
        foreach (staff_all('SELECT p.class_id, i.* FROM class_plan_items i JOIN class_plans p ON p.id = i.plan_id
            WHERE p.term_id = ? AND i.week = ? AND p.class_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY i.sort', [$term['id'], $week, ...$ids]) as $i) {
            $plan[$i['class_id']][] = $i;
        }
    }
    $before = [];
    foreach (staff_all('SELECT l.class_id, l.done FROM teaching_lessons l JOIN teaching_records r ON r.id = l.record_id
        WHERE r.employee_id = ? AND r.client_id = ? AND r.work_date >= ? AND r.work_date < ? AND l.taught = 1', [$employeeId, $clientId, staff_teach_monday($date), $date]) as $b) {
        foreach (array_filter(explode(',', (string) $b['done'])) as $d) {
            $before[$b['class_id']][$d] = true;
        }
    }
    $needs = [];
    foreach ($classes as $c) {
        $needs[$c['id']] = staff_teach_weekly_needs($plan[$c['id']] ?? []);
    }
    return [
        'client_id' => $clientId, 'client_name' => $school['name'], 'date' => $date, 'week' => $week,
        'last_day' => staff_teach_is_last_day($date, $ctx['weekdays']),
        'lessons' => array_map(fn ($s) => ['class_id' => $s['class_id'], 'class_name' => $s['class_name'], 'period' => $s['period'], 'plan' => $plan[$s['class_id']] ?? []], $todays),
        'classes' => $classes, 'plan' => $plan, 'needs' => $needs, 'done_before' => array_map('array_keys', $before),
    ];
}

/**
 * What's wrong with a record, in plain words (empty when fine). $lessons: normalised lessons;
 * on the last day of the week, weekly items still outstanding need a reason.
 */
function staff_teach_problems(array $lessons, array $form): array
{
    $names = array_column($form['classes'], 'name', 'id');
    $errors = [];
    if (!$lessons) {
        $errors[] = 'There are no classes in this record.';
    }
    foreach ($lessons as $l) {
        $name = $names[$l['class_id']] ?? 'A class';
        if ($l['taught'] && !$l['topics']) {
            $errors[] = "$name: say what you taught.";
        }
        if (!$l['taught'] && $l['reason'] === '') {
            $errors[] = "$name: say why the class wasn’t taught.";
        }
    }
    if ($form['last_day']) {
        $classIds = array_unique(array_column(array_filter($lessons, fn ($l) => $l['scheduled']), 'class_id'));
        foreach ($classIds as $cid) {
            $mine = array_filter($lessons, fn ($l) => $l['class_id'] === $cid);
            $done = array_fill_keys($form['done_before'][$cid] ?? [], true);
            foreach ($mine as $l) {
                $done += array_fill_keys($l['done'], true);
            }
            foreach ($form['needs'][$cid] ?? [] as $item) {
                $why = array_filter($mine, fn ($l) => trim($l['reasons'][$item] ?? '') !== '');
                if (!isset($done[$item]) && !$why) {
                    $errors[] = ($names[$cid] ?? 'A class') . ': ' . mb_strtolower(STAFF_TEACH_ITEMS[$item]) . ' is still outstanding this week. Say why.';
                }
            }
        }
    }
    return $errors;
}

/**
 * File one owed record from the form: lessons[i][class_id|scheduled|period|taught|reason|topics[]|topic_other|done[]|reasons[item]].
 * Returns the record id or ['error'].
 */
function staff_teach_file(array $session, string $clientId, string $date, array $in): string|array
{
    $emp = staff_att_my_employee($session['user_id']);
    if (!$emp) {
        return ['error' => 'Your sign-in isn’t linked to a staff record. Ask HR.'];
    }
    $today = staff_fin_today();
    $ctx = staff_teach_context($emp['id'], $today);
    if (!array_filter($ctx['owed'], fn ($o) => $o['client_id'] === $clientId && $o['date'] === $date)) {
        return ['error' => 'That record was already filed or isn’t due. Refresh and try again.'];
    }
    $form = staff_teach_form($emp['id'], $ctx, $clientId, $date);
    $valid = array_column($form['classes'], 'name', 'id');
    $lessons = [];
    foreach (array_slice((array) ($in['lessons'] ?? []), 0, 30) as $l) {
        if (!is_array($l) || ($l['class_id'] ?? '') === '') {
            continue;
        }
        $cid = (string) $l['class_id'];
        if (!isset($valid[$cid])) {
            return ['error' => 'One of the classes isn’t at this school.'];
        }
        $taught = ($l['taught'] ?? '') === '1';
        $topics = array_values(array_filter(array_map(fn ($t) => mb_substr(trim((string) $t), 0, 200), (array) ($l['topics'] ?? [])), fn ($t) => $t !== ''));
        foreach (preg_split('/\r?\n|;/', (string) ($l['topic_other'] ?? '')) as $t) {
            if (trim($t) !== '') {
                $topics[] = mb_substr(trim($t), 0, 200);
            }
        }
        $reasons = [];
        foreach (STAFF_TEACH_ITEMS as $k => $_) {
            $r = mb_substr(trim((string) ($l['reasons'][$k] ?? '')), 0, 500);
            if ($r !== '') {
                $reasons[$k] = $r;
            }
        }
        $lessons[] = [
            'class_id' => $cid, 'scheduled' => ($l['scheduled'] ?? '1') !== '0', 'period' => mb_substr(trim((string) ($l['period'] ?? '')), 0, 40) ?: null,
            'taught' => $taught, 'reason' => $taught ? '' : mb_substr(trim((string) ($l['reason'] ?? '')), 0, 500),
            'topics' => $taught ? array_slice(array_values(array_unique($topics)), 0, 20) : [],
            'done' => $taught ? array_values(array_intersect(array_keys(STAFF_TEACH_ITEMS), (array) ($l['done'] ?? []))) : [],
            'reasons' => $reasons,
        ];
    }
    $missing = array_filter($form['lessons'], fn ($t) => !array_filter($lessons, fn ($l) => $l['scheduled'] && $l['class_id'] === $t['class_id']));
    $errors = $missing ? ['Include ' . implode(', ', array_column($missing, 'class_name')) . '.'] : [];
    $errors = array_merge($errors, staff_teach_problems($lessons, $form));
    if ($errors) {
        return ['error' => implode(' ', array_slice($errors, 0, 4)) . (count($errors) > 4 ? ' (and ' . (count($errors) - 4) . ' more)' : '')];
    }
    $returned = staff_one("SELECT * FROM teaching_records WHERE employee_id = ? AND client_id = ? AND work_date = ? AND status = 'returned'", [$emp['id'], $clientId, $date]);
    $id = $returned['id'] ?? staff_uuid();
    $note = mb_substr(trim((string) ($in['note'] ?? '')), 0, 1000) ?: null;
    staff_db()->beginTransaction();
    try {
        if ($returned) {
            // Sent back for changes: the same record, filed again and back with the supervisor.
            staff_run('DELETE FROM teaching_lessons WHERE record_id = ?', [$id]);
            staff_run("UPDATE teaching_records SET note = ?, status = 'submitted', sup_due = ?, sup_by = NULL, sup_at = NULL, sup_reminded = 0,
                ops_due = NULL, ops_by = NULL, ops_at = NULL, filed_by = ?, updated_at = ? WHERE id = ?",
                [$note, staff_teach_due_after($today, 2), $session['user_id'], staff_now(), $id]);
        } else {
            staff_insert('teaching_records', ['id' => $id, 'employee_id' => $emp['id'], 'client_id' => $clientId, 'work_date' => $date, 'late' => $date < $today ? 1 : 0,
                'note' => $note, 'status' => 'submitted', 'sup_due' => staff_teach_due_after($today, 2), 'filed_by' => $session['user_id'],
                'created_at' => staff_now(), 'updated_at' => staff_now()]);
        }
        foreach ($lessons as $l) {
            staff_insert('teaching_lessons', ['id' => staff_uuid(), 'record_id' => $id, 'class_id' => $l['class_id'], 'scheduled' => $l['scheduled'] ? 1 : 0,
                'period' => $l['period'], 'taught' => $l['taught'] ? 1 : 0, 'reason' => $l['reason'] ?: null,
                'topics' => json_encode($l['topics'], JSON_UNESCAPED_UNICODE), 'done' => implode(',', $l['done']) ?: null,
                'reasons' => $l['reasons'] ? json_encode($l['reasons'], JSON_UNESCAPED_UNICODE) : null]);
        }
        staff_db()->commit();
    } catch (Throwable $e) {
        staff_db()->rollBack();
        throw $e;
    }
    staff_audit($returned ? 'teaching.record_refiled' : 'teaching.record_filed', $session['user_id'], 'employee', $emp['id'], ['client' => $clientId, 'date' => $date]);
    if ($returned && $returned['sup_by']) {
        staff_notify([$returned['sup_by']], 'Teaching record filed again', $session['user']['name'] . ' made the changes to ' . date('D j M', strtotime($date)) . '.', '/teaching/records/' . $id);
    }
    return $id;
}

// ---- Reading records ---------------------------------------------------------------------------------------

function staff_teach_record(string $id): ?array
{
    $r = staff_one('SELECT r.*, e.full_name, e.user_id AS employee_user_id, c.name AS client_name, c.supervisor_user_id FROM teaching_records r
        JOIN employees e ON e.id = r.employee_id JOIN clients c ON c.id = r.client_id WHERE r.id = ?', [$id]);
    if (!$r) {
        return null;
    }
    $r['lessons'] = array_map(function ($l) {
        $l['topics'] = json_decode((string) $l['topics'], true) ?: [];
        $l['done'] = array_values(array_filter(explode(',', (string) $l['done'])));
        $l['reasons'] = json_decode((string) $l['reasons'], true) ?: [];
        return $l;
    }, staff_all('SELECT l.*, k.name AS class_name FROM teaching_lessons l JOIN school_classes k ON k.id = l.class_id WHERE l.record_id = ? ORDER BY l.scheduled DESC, l.period, k.name', [$id]));
    return $r;
}

/** The teacher, the school's supervisor, and the CEO and Ops. */
function staff_teach_can_see_record(array $session, array $r): bool
{
    return $r['employee_user_id'] === $session['user_id'] || $r['supervisor_user_id'] === $session['user_id'] || staff_can($session['roles'], 'curriculum.manage');
}

/** Records with a short summary: filter by employee, client, from, to. */
function staff_teach_records(array $f): array
{
    $where = ['1 = 1'];
    $args = [];
    foreach (['employee' => 'r.employee_id = ?', 'client' => 'r.client_id = ?', 'from' => 'r.work_date >= ?', 'to' => 'r.work_date <= ?'] as $k => $sql) {
        if (!empty($f[$k])) {
            $where[] = $sql;
            $args[] = $f[$k];
        }
    }
    if (!empty($f['clients'])) {
        $where[] = 'r.client_id IN (' . implode(',', array_fill(0, count($f['clients']), '?')) . ')';
        array_push($args, ...$f['clients']);
    }
    return staff_all('SELECT r.*, e.full_name, c.name AS client_name,
        (SELECT COUNT(*) FROM teaching_lessons l WHERE l.record_id = r.id) AS lessons,
        (SELECT COUNT(*) FROM teaching_lessons l WHERE l.record_id = r.id AND l.taught = 0) AS not_taught
        FROM teaching_records r JOIN employees e ON e.id = r.employee_id JOIN clients c ON c.id = r.client_id
        WHERE ' . implode(' AND ', $where) . ' ORDER BY r.work_date DESC, e.full_name LIMIT ' . (int) ($f['limit'] ?? 100), $args);
}

/** Is this employee on any approved timetable (so the Teaching page shows their records)? */
function staff_teach_on_timetable(string $employeeId): bool
{
    return (bool) staff_value('SELECT 1 FROM timetable_slots WHERE employee_id = ?', [$employeeId]);
}
