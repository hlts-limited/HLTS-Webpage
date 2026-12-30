<?php
/**
 * Tasks (Stage 8). Managers (CEO, Ops, supervisors, Welfare/HR) set tasks for staff; anyone keeps
 * their own to-do list. A task has a due date, priority, progress and a thread of updates. Repeating
 * tasks are made a few days before each due date (weekdays, weekly, monthly or each school term).
 * Reminders go the day before and once a task is overdue. An overdue task set by someone else, not
 * excused by the CEO or Ops, can carry a payroll fine (Payroll → Rates), as in the old app.
 */

declare(strict_types=1);

const STAFF_TASK_STATUS = ['todo' => 'To do', 'in_progress' => 'In progress', 'blocked' => 'Stuck', 'done' => 'Done', 'cancelled' => 'Cancelled'];
const STAFF_TASK_OPEN = ['todo', 'in_progress', 'blocked'];
const STAFF_TASK_PRIORITY = ['high' => 'High', 'medium' => 'Normal', 'low' => 'Low'];
const STAFF_TASK_EVERY = ['day' => 'Every weekday', 'week' => 'Every week', 'month' => 'Every month', 'term' => 'Every school term'];
const STAFF_TASK_WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday'];

function staff_task_clean(?string $s, int $max): string
{
    return mb_substr(trim(preg_replace('/[ \t]+/', ' ', (string) $s)), 0, $max);
}

/** The employee record for a signed-in user, if any. */
function staff_task_my_employee(string $userId): ?array
{
    return staff_one('SELECT * FROM employees WHERE user_id = ? AND deleted_at IS NULL AND active = 1', [$userId]);
}

/** People a task can go to: current staff who can sign in. */
function staff_task_people(): array
{
    return staff_all("SELECT e.id, e.full_name, e.employee_code, e.position, e.user_id FROM employees e
        JOIN users u ON u.id = e.user_id AND u.active = 1
        WHERE e.deleted_at IS NULL AND e.active = 1 ORDER BY e.full_name");
}

function staff_task_person(string $employeeId): ?array
{
    return staff_one("SELECT e.id, e.full_name, e.user_id FROM employees e JOIN users u ON u.id = e.user_id AND u.active = 1
        WHERE e.id = ? AND e.deleted_at IS NULL AND e.active = 1", [$employeeId]);
}

function staff_task_valid_date(string $d): bool
{
    $t = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $t !== false && $t->format('Y-m-d') === $d;
}

// ---- Reading ---------------------------------------------------------------------------------------------

const STAFF_TASK_SELECT = "SELECT t.*, e.full_name AS assignee_name, e.user_id AS assignee_user_id, e.employee_code,
    u.name AS creator_name, s.frequency AS series_every
    FROM tasks t JOIN employees e ON e.id = t.assignee_employee_id
    LEFT JOIN users u ON u.id = t.created_by
    LEFT JOIN task_series s ON s.id = t.series_id";

function staff_task(string $id): ?array
{
    $t = staff_one(STAFF_TASK_SELECT . ' WHERE t.id = ?', [$id]);
    return $t ? staff_task_shape($t) : null;
}

/** Adds overdue, due label and where it came from. */
function staff_task_shape(array $t, ?string $today = null): array
{
    $today ??= staff_fin_today();
    $open = in_array($t['status'], STAFF_TASK_OPEN, true);
    $t['open'] = $open;
    $t['overdue'] = $open && $t['due_on'] && $t['due_on'] < $today;
    $t['late'] = staff_task_is_late($t, $today);
    $t['due_label'] = staff_task_due_label($t['due_on'], $today);
    $t['due_soon'] = $open && $t['due_on'] && $t['due_on'] <= $today;
    $t['from'] = (int) $t['personal'] ? 'Your own'
        : ($t['series_id'] ? 'Repeats · ' . mb_strtolower(STAFF_TASK_EVERY[$t['series_every'] ?? ''] ?? 'on a schedule')
        : 'From ' . ($t['creator_name'] ?: 'the office'));
    return $t;
}

function staff_task_due_label(?string $due, ?string $today = null): string
{
    if (!$due) {
        return 'No date';
    }
    $today ??= staff_fin_today();
    if ($due === $today) {
        return 'Today';
    }
    if ($due === date('Y-m-d', strtotime("$today +1 day"))) {
        return 'Tomorrow';
    }
    if ($due === date('Y-m-d', strtotime("$today -1 day"))) {
        return 'Yesterday';
    }
    return date(substr($due, 0, 4) === substr($today, 0, 4) ? 'j M' : 'j M Y', strtotime($due));
}

/**
 * Was it (or is it now) past its due date without being done? Finished after the due day, or still
 * open after it. Cancelled, excused and personal tasks never count.
 */
function staff_task_is_late(array $t, ?string $today = null): bool
{
    if (!$t['due_on'] || (int) $t['excused'] || (int) $t['personal'] || $t['status'] === 'cancelled') {
        return false;
    }
    if ($t['status'] === 'done') {
        return $t['completed_at'] !== null && staff_when($t['completed_at'], 'Y-m-d') > $t['due_on'];
    }
    return ($today ?? staff_fin_today()) > $t['due_on'];
}

/** Can this person open the task? */
function staff_task_can_see(array $session, array $t): bool
{
    if ($t['assignee_user_id'] === $session['user_id'] || ($t['created_by'] && $t['created_by'] === $session['user_id'])) {
        return true;
    }
    return !(int) $t['personal'] && staff_can($session['roles'], 'tasks.readAll');
}

/** Can they change its title, date, person or cancel it? The setter, or the CEO/Ops for others' tasks. */
function staff_task_can_manage(array $session, array $t): bool
{
    if ((int) $t['personal']) {
        return $t['assignee_user_id'] === $session['user_id'];
    }
    return ($t['created_by'] === $session['user_id'] && staff_can($session['roles'], 'tasks.assign'))
        || staff_can($session['roles'], 'tasks.readAll');
}

/** Can they excuse a missed deadline (no fine)? The CEO and Ops, never for their own task. */
function staff_task_can_excuse(array $session, array $t): bool
{
    return !(int) $t['personal'] && staff_can($session['roles'], 'tasks.readAll') && $t['assignee_user_id'] !== $session['user_id'];
}

/**
 * A list of tasks. $f: view mine|set|all, status open|done|all, overdue, person (employee id), q.
 * 'mine' = given to me; 'set' = I gave to others; 'all' = everyone (CEO/Ops), never others' to-dos.
 */
function staff_tasks(array $session, array $f = []): array
{
    $where = [];
    $args = [];
    $view = $f['view'] ?? 'mine';
    if ($view === 'set') {
        $where[] = 't.created_by = ? AND t.personal = 0';
        $args[] = $session['user_id'];
    } elseif ($view === 'all' && staff_can($session['roles'], 'tasks.readAll')) {
        $where[] = '(t.personal = 0 OR e.user_id = ?)';
        $args[] = $session['user_id'];
    } else {
        $where[] = 'e.user_id = ?';
        $args[] = $session['user_id'];
    }
    $status = $f['status'] ?? 'open';
    if ($status === 'open') {
        $where[] = "t.status IN ('todo', 'in_progress', 'blocked')";
    } elseif ($status === 'done') {
        $where[] = "t.status IN ('done', 'cancelled')";
    }
    if (!empty($f['overdue'])) {
        $where[] = "t.status IN ('todo', 'in_progress', 'blocked') AND t.due_on < ?";
        $args[] = staff_fin_today();
    }
    if (!empty($f['person'])) {
        $where[] = 't.assignee_employee_id = ?';
        $args[] = $f['person'];
    }
    if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
        $where[] = '(LOWER(t.title) LIKE ? OR LOWER(e.full_name) LIKE ?)';
        $like = '%' . mb_strtolower($q) . '%';
        array_push($args, $like, $like);
    }
    $order = $status === 'done' ? 'COALESCE(t.completed_at, t.updated_at) DESC'
        : "CASE WHEN t.due_on IS NULL THEN 1 ELSE 0 END, t.due_on, CASE t.priority WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END, t.created_at";
    $today = staff_fin_today();
    return array_map(fn ($t) => staff_task_shape($t, $today),
        staff_all(STAFF_TASK_SELECT . ' WHERE ' . implode(' AND ', $where) . " ORDER BY $order LIMIT 300", $args));
}

/** Counts for the tab chips and the home card. */
function staff_task_counts(array $session): array
{
    $today = staff_fin_today();
    $mine = staff_one("SELECT COUNT(*) AS open, SUM(CASE WHEN t.due_on < ? THEN 1 ELSE 0 END) AS overdue,
        SUM(CASE WHEN t.due_on = ? THEN 1 ELSE 0 END) AS today
        FROM tasks t JOIN employees e ON e.id = t.assignee_employee_id
        WHERE e.user_id = ? AND t.status IN ('todo', 'in_progress', 'blocked')", [$today, $today, $session['user_id']]);
    $set = staff_one("SELECT COUNT(*) AS open, SUM(CASE WHEN due_on < ? THEN 1 ELSE 0 END) AS overdue,
        SUM(CASE WHEN status = 'blocked' THEN 1 ELSE 0 END) AS stuck
        FROM tasks WHERE created_by = ? AND personal = 0 AND status IN ('todo', 'in_progress', 'blocked')", [$today, $session['user_id']]);
    return [
        'mine' => (int) $mine['open'], 'mine_overdue' => (int) $mine['overdue'], 'mine_today' => (int) $mine['today'],
        'set' => (int) $set['open'], 'set_overdue' => (int) $set['overdue'], 'set_stuck' => (int) $set['stuck'],
    ];
}

/** For the CEO/Ops overview: open and overdue tasks per person. */
function staff_task_by_person(): array
{
    return staff_all("SELECT e.id, e.full_name, COUNT(*) AS open, SUM(CASE WHEN t.due_on < ? THEN 1 ELSE 0 END) AS overdue,
        SUM(CASE WHEN t.status = 'blocked' THEN 1 ELSE 0 END) AS stuck
        FROM tasks t JOIN employees e ON e.id = t.assignee_employee_id
        WHERE t.personal = 0 AND t.status IN ('todo', 'in_progress', 'blocked')
        GROUP BY e.id, e.full_name ORDER BY overdue DESC, open DESC, e.full_name", [staff_fin_today()]);
}

function staff_task_updates(string $taskId): array
{
    return staff_all('SELECT tu.*, u.name AS user_name FROM task_updates tu LEFT JOIN users u ON u.id = tu.user_id
        WHERE tu.task_id = ? ORDER BY tu.seq', [$taskId]);
}

function staff_task_log(string $taskId, ?string $userId, string $kind, string $body): void
{
    $seq = (int) staff_value('SELECT COALESCE(MAX(seq), 0) FROM task_updates WHERE task_id = ?', [$taskId]) + 1;
    staff_insert('task_updates', ['id' => staff_uuid(), 'task_id' => $taskId, 'seq' => $seq, 'user_id' => $userId, 'kind' => $kind,
        'body' => mb_substr($body, 0, 2000), 'created_at' => staff_now()]);
}

// ---- Writing ---------------------------------------------------------------------------------------------

/**
 * Check the task form. Managers choose a person; others (and "Just for me") get a personal to-do.
 * Returns [fields] or ['error' => message].
 */
function staff_task_input(array $session, array $in, ?array $task = null): array
{
    $title = staff_task_clean($in['title'] ?? '', 200);
    if (mb_strlen($title) < 3) {
        return ['error' => 'Say what needs doing, e.g. “Send the Ajah replacement list”.'];
    }
    $due = trim((string) ($in['due_on'] ?? ''));
    if ($due !== '' && !staff_task_valid_date($due)) {
        return ['error' => 'Enter the due date as a date.'];
    }
    $priority = (string) ($in['priority'] ?? 'medium');
    if (!isset(STAFF_TASK_PRIORITY[$priority])) {
        return ['error' => 'Choose a priority.'];
    }
    $link = trim((string) ($in['link'] ?? ''));
    if ($link !== '' && !preg_match('#^/[A-Za-z0-9/_\-?=&.%]{0,250}$#', $link)) {
        $link = '';
    }
    $mine = staff_task_my_employee($session['user_id']);
    $assignee = (string) ($in['assignee'] ?? '');
    $canAssign = staff_can($session['roles'], 'tasks.assign');
    if ($task && (int) $task['personal']) {
        $assignee = $task['assignee_employee_id'];
    } elseif ($task && !$canAssign && !staff_can($session['roles'], 'tasks.readAll')) {
        $assignee = $task['assignee_employee_id'];
    }
    if (!$task && (!$canAssign || $assignee === '' || $assignee === 'me')) {
        if (!$mine) {
            return ['error' => 'You aren’t on the staff list, so you can’t keep tasks for yourself here.'];
        }
        return ['title' => $title, 'description' => staff_task_clean($in['description'] ?? '', 4000) ?: null, 'due_on' => $due ?: null,
            'priority' => $priority, 'link' => $link ?: null, 'assignee_employee_id' => $mine['id'], 'personal' => 1];
    }
    $person = staff_task_person($assignee);
    if (!$person) {
        return ['error' => 'Choose who it’s for.'];
    }
    if (!$task && $due === '') {
        return ['error' => 'Give a due date so they know when it’s needed.'];
    }
    if (!$task && $due !== '' && $due < staff_fin_today()) {
        return ['error' => 'That date has passed.'];
    }
    return ['title' => $title, 'description' => staff_task_clean($in['description'] ?? '', 4000) ?: null, 'due_on' => $due ?: null,
        'priority' => $priority, 'link' => $link ?: null, 'assignee_employee_id' => $person['id'],
        'personal' => $task ? (int) $task['personal'] : 0];
}

/** New task. Returns its id or ['error']. Tells the person (unless it's their own). */
function staff_task_create(array $session, array $in): string|array
{
    $v = staff_task_input($session, $in);
    if (isset($v['error'])) {
        return $v;
    }
    $id = staff_uuid();
    staff_insert('tasks', $v + ['id' => $id, 'created_by' => $session['user_id'], 'status' => 'todo', 'progress' => 0,
        'excused' => 0, 'created_at' => staff_now(), 'updated_at' => staff_now()]);
    staff_task_log($id, $session['user_id'], 'change', (int) $v['personal'] ? 'Added to your list.' : 'Set the task.');
    if (!(int) $v['personal']) {
        $person = staff_task_person($v['assignee_employee_id']);
        if ($person['user_id'] !== $session['user_id']) {
            staff_notify([$person['user_id']], 'New task: ' . $v['title'],
                'From ' . $session['user']['name'] . ($v['due_on'] ? ' · due ' . staff_task_due_label($v['due_on']) : ''), '/tasks/' . $id);
        }
    }
    staff_audit('task.created', $session['user_id'], 'task', $id, ['assignee' => $v['assignee_employee_id'], 'due' => $v['due_on']]);
    return $id;
}

/** Edit title, details, date, priority or person. Returns an error or null. */
function staff_task_edit(array $session, array $task, array $in): ?string
{
    if (!staff_task_can_manage($session, $task)) {
        return 'Only the person who set this task (or the CEO or Ops) can change it.';
    }
    if (!$task['open']) {
        return 'Reopen it first.';
    }
    $v = staff_task_input($session, $in, $task);
    if (isset($v['error'])) {
        return $v['error'];
    }
    // Moving a date that has already passed would wipe out a fine: only the CEO/Ops can do that.
    if (!(int) $task['personal'] && $task['due_on'] && $task['due_on'] < staff_fin_today() && $v['due_on'] !== $task['due_on']
        && !staff_can($session['roles'], 'tasks.readAll')) {
        return 'The due date has passed. Ask the CEO or Ops to move it or excuse it.';
    }
    if (!(int) $task['personal'] && !$v['due_on']) {
        return 'Give a due date so they know when it’s needed.';
    }
    $changes = [];
    if ($v['due_on'] !== $task['due_on']) {
        $changes[] = 'due date ' . staff_task_due_label($task['due_on']) . ' → ' . staff_task_due_label($v['due_on']);
    }
    if ($v['assignee_employee_id'] !== $task['assignee_employee_id']) {
        $changes[] = 'given to ' . staff_task_person($v['assignee_employee_id'])['full_name'];
    }
    if ($v['title'] !== $task['title']) {
        $changes[] = 'title';
    }
    if ($v['priority'] !== $task['priority']) {
        $changes[] = 'priority ' . mb_strtolower(STAFF_TASK_PRIORITY[$v['priority']]);
    }
    if ((string) $v['description'] !== (string) $task['description']) {
        $changes[] = 'details';
    }
    if (!$changes) {
        return null;
    }
    $reset = $v['due_on'] !== $task['due_on'] ? ['reminded_at' => null, 'overdue_noted_at' => null] : [];
    staff_run('UPDATE tasks SET title = ?, description = ?, due_on = ?, priority = ?, link = ?, assignee_employee_id = ?, '
        . ($reset ? 'reminded_at = NULL, overdue_noted_at = NULL, ' : '') . 'updated_at = ? WHERE id = ?',
        [$v['title'], $v['description'], $v['due_on'], $v['priority'], $v['link'], $v['assignee_employee_id'], staff_now(), $task['id']]);
    staff_task_log($task['id'], $session['user_id'], 'change', 'Changed ' . implode(', ', $changes) . '.');
    if (!(int) $task['personal']) {
        $person = staff_task_person($v['assignee_employee_id']);
        if ($person && $person['user_id'] !== $session['user_id']) {
            staff_notify([$person['user_id']], ($v['assignee_employee_id'] !== $task['assignee_employee_id'] ? 'New task: ' : 'Task changed: ') . $v['title'],
                ucfirst(implode(', ', $changes)), '/tasks/' . $task['id']);
        }
    }
    staff_audit('task.changed', $session['user_id'], 'task', $task['id'], ['changes' => $changes]);
    return null;
}

/**
 * The person doing it records progress: status and/or % and an optional note. "Stuck" needs a note
 * and tells the setter; "Done" tells the setter.
 */
function staff_task_progress(array $session, array $task, string $status, $progress, string $note): ?string
{
    if ($task['assignee_user_id'] !== $session['user_id']) {
        return 'Only the person doing this task can update its progress. Add a note instead.';
    }
    if (!$task['open']) {
        return 'This task is closed. Reopen it first.';
    }
    if (!in_array($status, ['todo', 'in_progress', 'blocked', 'done'], true)) {
        return 'Choose where it’s at.';
    }
    $note = staff_task_clean($note, 2000);
    if ($status === 'blocked' && $note === '') {
        return 'Say what’s holding it up, so it can be sorted.';
    }
    $pct = $status === 'done' ? 100 : ($progress === '' || $progress === null ? (int) $task['progress'] : (int) $progress);
    if ($pct < 0 || $pct > 100 || ($status !== 'done' && $pct === 100)) {
        return $pct === 100 ? 'At 100%, mark it done.' : 'Progress is from 0 to 100%.';
    }
    if ($status === 'todo' && $pct > 0) {
        $status = 'in_progress';
    }
    if ($status === $task['status'] && $pct === (int) $task['progress'] && $note === '') {
        return null;
    }
    staff_run('UPDATE tasks SET status = ?, progress = ?, completed_at = ?, updated_at = ? WHERE id = ?',
        [$status, $pct, $status === 'done' ? staff_now() : null, staff_now(), $task['id']]);
    $what = $status !== $task['status'] ? STAFF_TASK_STATUS[$status] . ($status === 'in_progress' ? " ($pct%)" : '')
        : "Progress $pct%";
    staff_task_log($task['id'], $session['user_id'], 'status', $what . ($note !== '' ? ': ' . $note : '.'));
    $setter = $task['created_by'];
    if (!(int) $task['personal'] && $setter && $setter !== $session['user_id'] && in_array($status, ['done', 'blocked'], true) && $status !== $task['status']) {
        staff_notify([$setter], ($status === 'done' ? 'Done: ' : 'Stuck: ') . $task['title'],
            $task['assignee_name'] . ($note !== '' ? ': ' . mb_substr($note, 0, 140) : ''), '/tasks/' . $task['id']);
    }
    return null;
}

/** A note or question from anyone who can see the task. Tells the other side. */
function staff_task_note(array $session, array $task, string $body): ?string
{
    $body = staff_task_clean($body, 2000);
    if ($body === '') {
        return 'Write the note.';
    }
    staff_task_log($task['id'], $session['user_id'], 'note', $body);
    staff_run('UPDATE tasks SET updated_at = ? WHERE id = ?', [staff_now(), $task['id']]);
    if (!(int) $task['personal']) {
        $to = array_diff(array_filter([$task['assignee_user_id'], $task['created_by']]), [$session['user_id']]);
        staff_notify(array_values($to), 'Note on: ' . $task['title'], $session['user']['name'] . ': ' . mb_substr($body, 0, 140), '/tasks/' . $task['id']);
    }
    return null;
}

function staff_task_cancel(array $session, array $task, string $reason): ?string
{
    if (!staff_task_can_manage($session, $task)) {
        return 'Only the person who set this task (or the CEO or Ops) can cancel it.';
    }
    if (!$task['open']) {
        return 'It’s already closed.';
    }
    $reason = staff_task_clean($reason, 300);
    if (!(int) $task['personal'] && $reason === '') {
        return 'Say briefly why it’s no longer needed.';
    }
    staff_run("UPDATE tasks SET status = 'cancelled', updated_at = ? WHERE id = ?", [staff_now(), $task['id']]);
    staff_task_log($task['id'], $session['user_id'], 'status', 'Cancelled' . ($reason !== '' ? ': ' . $reason : '.'));
    if (!(int) $task['personal'] && $task['assignee_user_id'] !== $session['user_id']) {
        staff_notify([$task['assignee_user_id']], 'Cancelled: ' . $task['title'], $reason, '/tasks/' . $task['id']);
    }
    staff_audit('task.cancelled', $session['user_id'], 'task', $task['id']);
    return null;
}

/** Open a done or cancelled task again. The person doing it (if wrongly marked done) or the setter. */
function staff_task_reopen(array $session, array $task): ?string
{
    if ($task['open']) {
        return 'It’s already open.';
    }
    if (!staff_task_can_manage($session, $task) && $task['assignee_user_id'] !== $session['user_id']) {
        return 'Only the person who set it, or who did it, can reopen it.';
    }
    if ($task['status'] === 'cancelled' && !staff_task_can_manage($session, $task)) {
        return 'Only the person who set it can bring back a cancelled task.';
    }
    $progress = $task['status'] === 'done' ? 90 : (int) $task['progress'];
    staff_run("UPDATE tasks SET status = ?, progress = ?, completed_at = NULL, updated_at = ? WHERE id = ?",
        [$progress > 0 ? 'in_progress' : 'todo', $progress, staff_now(), $task['id']]);
    staff_task_log($task['id'], $session['user_id'], 'status', 'Reopened.');
    if (!(int) $task['personal'] && $task['assignee_user_id'] !== $session['user_id']) {
        staff_notify([$task['assignee_user_id']], 'Reopened: ' . $task['title'], 'By ' . $session['user']['name'], '/tasks/' . $task['id']);
    }
    return null;
}

/** Excuse a missed (or about to be missed) deadline: no fine. CEO and Ops, with a reason. Or undo it. */
function staff_task_excuse(array $session, array $task, bool $excuse, string $reason): ?string
{
    if (!staff_task_can_excuse($session, $task)) {
        return 'Only the CEO or Ops can excuse a deadline, and not on their own tasks.';
    }
    $reason = staff_task_clean($reason, 300);
    if ($excuse && $reason === '') {
        return 'Say why the deadline is excused.';
    }
    if ($excuse === (bool) (int) $task['excused']) {
        return null;
    }
    staff_run('UPDATE tasks SET excused = ?, excused_by = ?, excuse_reason = ?, updated_at = ? WHERE id = ?',
        [$excuse ? 1 : 0, $excuse ? $session['user_id'] : null, $excuse ? $reason : null, staff_now(), $task['id']]);
    staff_task_log($task['id'], $session['user_id'], 'change', $excuse ? 'Deadline excused (no fine): ' . $reason : 'Excuse removed.');
    if ($task['assignee_user_id'] !== $session['user_id']) {
        staff_notify([$task['assignee_user_id']], ($excuse ? 'Deadline excused: ' : 'Excuse removed: ') . $task['title'], $excuse ? $reason : null, '/tasks/' . $task['id']);
    }
    staff_audit($excuse ? 'task.excused' : 'task.unexcused', $session['user_id'], 'task', $task['id'], ['reason' => $reason]);
    return null;
}

/** A personal to-do can be deleted outright by its owner. Tasks set by others are cancelled instead. */
function staff_task_delete(array $session, array $task): ?string
{
    if (!(int) $task['personal'] || $task['assignee_user_id'] !== $session['user_id']) {
        return 'Only your own to-dos can be deleted. Cancel a task instead.';
    }
    staff_run('DELETE FROM task_updates WHERE task_id = ?', [$task['id']]);
    staff_run('DELETE FROM tasks WHERE id = ?', [$task['id']]);
    return null;
}

// ---- Repeating tasks -------------------------------------------------------------------------------------

function staff_task_series_list(array $session): array
{
    $all = staff_can($session['roles'], 'tasks.readAll');
    return staff_all('SELECT s.*, e.full_name AS assignee_name, u.name AS creator_name FROM task_series s
        JOIN employees e ON e.id = s.assignee_employee_id LEFT JOIN users u ON u.id = s.created_by'
        . ($all ? '' : ' WHERE s.created_by = ?') . ' ORDER BY s.active DESC, s.next_due, s.title', $all ? [] : [$session['user_id']]);
}

function staff_task_series(string $id): ?array
{
    return staff_one('SELECT s.*, e.full_name AS assignee_name FROM task_series s JOIN employees e ON e.id = s.assignee_employee_id WHERE s.id = ?', [$id]);
}

function staff_task_series_can_manage(array $session, array $s): bool
{
    return staff_can($session['roles'], 'tasks.readAll') || ($s['created_by'] === $session['user_id'] && staff_can($session['roles'], 'tasks.assign'));
}

/** In words: "Every Monday", "On the last day of each month", "5 days after each term starts". */
function staff_task_series_rule(array $s): string
{
    return match ($s['frequency']) {
        'day' => 'Every weekday',
        'week' => 'Every ' . (STAFF_TASK_WEEKDAYS[(int) $s['weekday']] ?? 'week'),
        'month' => (int) $s['month_day'] === 0 ? 'Last day of each month' : 'Day ' . (int) $s['month_day'] . ' of each month',
        'term' => (int) $s['term_offset'] === 0 ? 'First day of each term' : (int) $s['term_offset'] . ' days after each term starts',
        default => '',
    };
}

/** The first due date on or after $from for a rule, or null (a termly rule with no term set up yet). */
function staff_task_series_next(array $s, string $from): ?string
{
    $d = new DateTimeImmutable($from);
    switch ($s['frequency']) {
        case 'day':
            while ((int) $d->format('N') > 5) {
                $d = $d->modify('+1 day');
            }
            return $d->format('Y-m-d');
        case 'week':
            $want = (int) $s['weekday'];
            $gap = ($want - (int) $d->format('N') + 7) % 7;
            return $d->modify("+$gap day")->format('Y-m-d');
        case 'month':
            for ($i = 0; $i < 3; $i++) {
                $m = $d->modify('first day of this month')->modify("+$i month");
                $day = (int) $s['month_day'] === 0 ? (int) $m->format('t') : min((int) $s['month_day'], (int) $m->format('t'));
                $c = $m->setDate((int) $m->format('Y'), (int) $m->format('n'), $day)->format('Y-m-d');
                if ($c >= $from) {
                    return $c;
                }
            }
            return null;
        case 'term':
            $offset = (int) $s['term_offset'];
            foreach (staff_all('SELECT start_date FROM academic_terms ORDER BY start_date') as $t) {
                $c = date('Y-m-d', strtotime($t['start_date'] . " +$offset days"));
                if ($c >= $from) {
                    return $c;
                }
            }
            return null;
    }
    return null;
}

/** Check and save the repeating-task form. Returns the id or ['error']. */
function staff_task_series_save(array $session, ?array $s, array $in): string|array
{
    if (!staff_can($session['roles'], 'tasks.assign')) {
        return ['error' => 'Only managers can set repeating tasks.'];
    }
    if ($s && !staff_task_series_can_manage($session, $s)) {
        return ['error' => 'Only the person who set this up (or the CEO or Ops) can change it.'];
    }
    $title = staff_task_clean($in['title'] ?? '', 200);
    if (mb_strlen($title) < 3) {
        return ['error' => 'Say what needs doing each time.'];
    }
    $person = staff_task_person((string) ($in['assignee'] ?? ''));
    if (!$person) {
        return ['error' => 'Choose who it’s for.'];
    }
    $every = (string) ($in['every'] ?? '');
    if (!isset(STAFF_TASK_EVERY[$every])) {
        return ['error' => 'Choose how often.'];
    }
    $priority = (string) ($in['priority'] ?? 'medium');
    if (!isset(STAFF_TASK_PRIORITY[$priority])) {
        return ['error' => 'Choose a priority.'];
    }
    $row = ['title' => $title, 'description' => staff_task_clean($in['description'] ?? '', 4000) ?: null, 'assignee_employee_id' => $person['id'],
        'priority' => $priority, 'frequency' => $every, 'weekday' => null, 'month_day' => null, 'term_offset' => null];
    if ($every === 'week') {
        $wd = (int) ($in['weekday'] ?? 0);
        if (!isset(STAFF_TASK_WEEKDAYS[$wd])) {
            return ['error' => 'Choose the day of the week.'];
        }
        $row['weekday'] = $wd;
    } elseif ($every === 'month') {
        $md = trim((string) ($in['month_day'] ?? ''));
        if (!preg_match('/^\d{1,2}$/', $md) || (int) $md > 28) {
            return ['error' => 'Choose a day from 1 to 28, or “Last day”.'];
        }
        $row['month_day'] = (int) $md;
    } elseif ($every === 'term') {
        $off = trim((string) ($in['term_offset'] ?? '0'));
        if (!preg_match('/^\d{1,2}$/', $off)) {
            return ['error' => 'Days after the term starts: a number from 0 to 99.'];
        }
        $row['term_offset'] = (int) $off;
    }
    $lead = trim((string) ($in['lead_days'] ?? '3'));
    if (!preg_match('/^\d{1,2}$/', $lead) || (int) $lead > 30) {
        return ['error' => 'Show it how many days ahead? A number from 0 to 30.'];
    }
    $row['lead_days'] = $every === 'day' ? 0 : (int) $lead;
    $row['next_due'] = staff_task_series_next($row, staff_fin_today());
    if ($every === 'term' && !$row['next_due']) {
        return ['error' => 'No coming school term is set up yet. Add the term dates in Clients → Terms first.'];
    }
    $id = $s['id'] ?? staff_uuid();
    if ($s) {
        staff_run('UPDATE task_series SET title = ?, description = ?, assignee_employee_id = ?, priority = ?, frequency = ?, weekday = ?, month_day = ?,
            term_offset = ?, lead_days = ?, next_due = ?, updated_at = ? WHERE id = ?',
            [$row['title'], $row['description'], $row['assignee_employee_id'], $row['priority'], $row['frequency'], $row['weekday'], $row['month_day'],
                $row['term_offset'], $row['lead_days'], $row['next_due'], staff_now(), $id]);
    } else {
        staff_insert('task_series', $row + ['id' => $id, 'active' => 1, 'created_by' => $session['user_id'], 'created_at' => staff_now(), 'updated_at' => staff_now()]);
    }
    staff_audit($s ? 'task_series.changed' : 'task_series.created', $session['user_id'], 'task_series', $id, ['frequency' => $every]);
    staff_task_make_due(staff_fin_today(), $id);
    return $id;
}

function staff_task_series_pause(array $session, array $s, bool $active): ?string
{
    if (!staff_task_series_can_manage($session, $s)) {
        return 'Only the person who set this up (or the CEO or Ops) can change it.';
    }
    $next = $active ? staff_task_series_next($s, staff_fin_today()) : $s['next_due'];
    staff_run('UPDATE task_series SET active = ?, next_due = ?, updated_at = ? WHERE id = ?', [$active ? 1 : 0, $next, staff_now(), $s['id']]);
    staff_audit($active ? 'task_series.resumed' : 'task_series.paused', $session['user_id'], 'task_series', $s['id']);
    if ($active) {
        staff_task_make_due(staff_fin_today(), $s['id']);
    }
    return null;
}

/**
 * Make the tasks whose time has come: for each active rule, while today is within lead_days of its
 * next due date, make that task (once per due date) and move the rule on. Returns how many were made.
 */
function staff_task_make_due(string $today, ?string $onlyId = null): int
{
    $made = 0;
    $rows = staff_all('SELECT s.* FROM task_series s JOIN employees e ON e.id = s.assignee_employee_id
        WHERE s.active = 1 AND s.next_due IS NOT NULL AND e.active = 1 AND e.deleted_at IS NULL' . ($onlyId ? ' AND s.id = ?' : ''), $onlyId ? [$onlyId] : []);
    foreach ($rows as $s) {
        // A missed run (the app was quiet) skips dates already gone rather than piling them up.
        if ($s['next_due'] && $s['next_due'] < $today) {
            $s['next_due'] = staff_task_series_next($s, $today);
            staff_run('UPDATE task_series SET next_due = ?, updated_at = ? WHERE id = ?', [$s['next_due'], staff_now(), $s['id']]);
        }
        $guard = 0;
        while ($s['next_due'] && $guard++ < 40 && date('Y-m-d', strtotime($s['next_due'] . ' -' . (int) $s['lead_days'] . ' days')) <= $today) {
            $due = $s['next_due'];
            if (!staff_value('SELECT 1 FROM tasks WHERE series_id = ? AND due_on = ?', [$s['id'], $due])) {
                $id = staff_uuid();
                staff_insert('tasks', ['id' => $id, 'title' => $s['title'], 'description' => $s['description'], 'assignee_employee_id' => $s['assignee_employee_id'],
                    'created_by' => $s['created_by'], 'personal' => 0, 'series_id' => $s['id'], 'due_on' => $due, 'priority' => $s['priority'],
                    'status' => 'todo', 'progress' => 0, 'excused' => 0, 'created_at' => staff_now(), 'updated_at' => staff_now()]);
                staff_task_log($id, null, 'change', 'Made by the repeating task “' . staff_task_series_rule($s) . '”.');
                $made++;
            }
            $s['next_due'] = staff_task_series_next($s, date('Y-m-d', strtotime("$due +1 day")));
            staff_run('UPDATE task_series SET next_due = ?, updated_at = ? WHERE id = ?', [$s['next_due'], staff_now(), $s['id']]);
        }
    }
    return $made;
}

// ---- Daily job -------------------------------------------------------------------------------------------

/**
 * Once a day: make repeating tasks, remind people of tasks due tomorrow (once), and tell the person
 * and whoever set it when a task becomes overdue (once).
 */
function staff_task_daily(string $today): array
{
    $made = staff_task_make_due($today);
    $tomorrow = date('Y-m-d', strtotime("$today +1 day"));
    $reminded = 0;
    foreach (staff_all("SELECT t.id, t.title, e.user_id FROM tasks t JOIN employees e ON e.id = t.assignee_employee_id
        WHERE t.status IN ('todo', 'in_progress', 'blocked') AND t.due_on = ? AND t.reminded_at IS NULL", [$tomorrow]) as $t) {
        staff_notify([$t['user_id']], 'Due tomorrow: ' . $t['title'], null, '/tasks/' . $t['id']);
        staff_run('UPDATE tasks SET reminded_at = ? WHERE id = ?', [staff_now(), $t['id']]);
        $reminded++;
    }
    $overdue = 0;
    foreach (staff_all("SELECT t.id, t.title, t.personal, t.created_by, e.user_id, e.full_name FROM tasks t JOIN employees e ON e.id = t.assignee_employee_id
        WHERE t.status IN ('todo', 'in_progress', 'blocked') AND t.due_on < ? AND t.overdue_noted_at IS NULL", [$today]) as $t) {
        staff_notify([$t['user_id']], 'Overdue: ' . $t['title'], (int) $t['personal'] ? null : 'Finish it, or add a note to say what’s holding it up.', '/tasks/' . $t['id']);
        if (!(int) $t['personal'] && $t['created_by'] && $t['created_by'] !== $t['user_id']) {
            staff_notify([$t['created_by']], 'Overdue: ' . $t['title'], $t['full_name'], '/tasks/' . $t['id']);
        }
        staff_run('UPDATE tasks SET overdue_noted_at = ? WHERE id = ?', [staff_now(), $t['id']]);
        $overdue++;
    }
    return ['made' => $made, 'reminded' => $reminded, 'overdue' => $overdue];
}

// ---- Payroll ---------------------------------------------------------------------------------------------

/**
 * Tasks due in a payroll month that were missed, per employee: [employee_id => [titles]]. Set by
 * someone else (not personal), not cancelled or excused, and done late or still open after the due day.
 */
function staff_task_late_for_payroll(string $period, ?string $today = null): array
{
    $today ??= staff_fin_today();
    $out = [];
    $rows = staff_all("SELECT * FROM tasks WHERE personal = 0 AND excused = 0 AND status <> 'cancelled' AND due_on >= ? AND due_on <= ?
        ORDER BY due_on, title", [$period . '-01', date('Y-m-t', strtotime($period . '-01'))]);
    foreach ($rows as $t) {
        if (staff_task_is_late($t, $today)) {
            $out[$t['assignee_employee_id']][] = $t['title'];
        }
    }
    return $out;
}
