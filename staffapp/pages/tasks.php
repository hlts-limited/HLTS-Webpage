<?php
/**
 * Tasks pages: my tasks, tasks I set, everyone's (CEO and Ops), one task with its updates, and
 * repeating tasks.
 */

declare(strict_types=1);

function staff_task_view(array $session, string $view, string $title, string $tab, array $vars = [], int $status = 200): void
{
    staff_app_view($session, $view, $vars + [
        'title' => $title, 'current' => '/tasks', 'tab' => $tab, 'flash' => staff_take_flash($session),
        'counts' => staff_task_counts($session),
    ], $status);
}

function staff_task_missing(array $session): void
{
    staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
}

/** A task the person may open, or null (shown as not found, so ids can't be probed). */
function staff_task_for(array $session, string $id): ?array
{
    $t = staff_task($id);
    return $t && staff_task_can_see($session, $t) ? $t : null;
}

function staff_task_back(array $session, string $to, ?string $error, string $ok): void
{
    staff_flash($session, $error ?? $ok);
    staff_redirect($to);
}

// ---- Lists ----------------------------------------------------------------------------------------------

function staff_task_filters(): array
{
    return [
        'status' => in_array($_GET['status'] ?? '', ['open', 'done', 'all'], true) ? $_GET['status'] : 'open',
        'overdue' => !empty($_GET['overdue']) ? 1 : 0,
        'person' => (string) ($_GET['person'] ?? ''),
        'q' => trim((string) ($_GET['q'] ?? '')),
    ];
}

function staff_page_tasks(array $session): void
{
    $f = staff_task_filters();
    staff_task_view($session, 'tasks', 'My tasks', 'mine', ['tasks' => staff_tasks($session, ['view' => 'mine'] + $f), 'f' => $f, 'view' => 'mine']);
}

function staff_page_tasks_set(array $session): void
{
    $f = staff_task_filters();
    staff_task_view($session, 'tasks', 'Tasks I set', 'set', ['tasks' => staff_tasks($session, ['view' => 'set'] + $f), 'f' => $f, 'view' => 'set',
        'people' => staff_task_people()]);
}

function staff_page_tasks_all(array $session): void
{
    $f = staff_task_filters();
    staff_task_view($session, 'tasks', 'Everyone’s tasks', 'all', ['tasks' => staff_tasks($session, ['view' => 'all'] + $f), 'f' => $f, 'view' => 'all',
        'people' => staff_task_people(), 'byPerson' => staff_task_by_person()]);
}

// ---- New task -------------------------------------------------------------------------------------------

function staff_task_form(array $session, array $vars = [], int $status = 200): void
{
    $canAssign = staff_can($session['roles'], 'tasks.assign');
    $for = (string) ($_GET['for'] ?? '');
    staff_task_view($session, 'task-form', 'New task', $canAssign && $for !== 'me' ? 'set' : 'mine', $vars + [
        'task' => null,
        'input' => $vars['input'] ?? ['assignee' => $canAssign && $for !== 'me' ? $for : 'me', 'priority' => 'medium',
            'due_on' => '', 'title' => (string) ($_GET['title'] ?? ''), 'link' => (string) ($_GET['link'] ?? '')],
        'people' => $canAssign ? staff_task_people() : [],
        'canAssign' => $canAssign,
        'hasEmployee' => (bool) staff_task_my_employee($session['user_id']),
    ], $status);
}

function staff_page_task_new(array $session): void
{
    staff_task_form($session);
}

function staff_post_task_new(array $session): void
{
    $r = staff_task_create($session, $_POST);
    if (is_array($r)) {
        staff_task_form($session, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    $t = staff_task($r);
    staff_task_back($session, (int) $t['personal'] ? '/tasks' : '/tasks/set', null,
        (int) $t['personal'] ? 'Added to your list.' : 'Task set. ' . $t['assignee_name'] . ' has been told.');
}

// ---- One task -------------------------------------------------------------------------------------------

function staff_page_task(array $session, string $id, array $vars = [], int $status = 200): void
{
    $t = staff_task_for($session, $id);
    if (!$t) {
        staff_task_missing($session);
        return;
    }
    $mine = $t['assignee_user_id'] === $session['user_id'];
    staff_task_view($session, 'task', $t['title'], $mine ? 'mine' : ($t['created_by'] === $session['user_id'] ? 'set' : 'all'), $vars + [
        't' => $t,
        'updates' => staff_task_updates($t['id']),
        'mine' => $mine,
        'canManage' => staff_task_can_manage($session, $t),
        'canExcuse' => staff_task_can_excuse($session, $t),
        'people' => staff_can($session['roles'], 'tasks.assign') && !(int) $t['personal'] ? staff_task_people() : [],
        'input' => $vars['input'] ?? ['title' => $t['title'], 'description' => $t['description'], 'due_on' => $t['due_on'],
            'priority' => $t['priority'], 'assignee' => $t['assignee_employee_id'], 'link' => $t['link']],
        'open' => $vars['open'] ?? (($_GET['edit'] ?? '') === '1' ? 'edit' : ''),
    ], $status);
}

function staff_post_task_action(array $session, string $id, string $action): void
{
    $t = staff_task_for($session, $id);
    if (!$t) {
        staff_task_missing($session);
        return;
    }
    $to = '/tasks/' . $t['id'];
    switch ($action) {
        case 'progress':
            $err = staff_task_progress($session, $t, (string) ($_POST['status'] ?? ''), $_POST['progress'] ?? '', (string) ($_POST['note'] ?? ''));
            staff_task_back($session, $to, $err, ($_POST['status'] ?? '') === 'done' ? 'Marked done.' : 'Progress saved.');
            return;
        case 'note':
            staff_task_back($session, $to, staff_task_note($session, $t, (string) ($_POST['body'] ?? '')), 'Note added.');
            return;
        case 'edit':
            $err = staff_task_edit($session, $t, $_POST);
            if ($err) {
                staff_page_task($session, $t['id'], ['error' => $err, 'input' => $_POST, 'open' => 'edit'], 422);
                return;
            }
            staff_task_back($session, $to, null, 'Saved.');
            return;
        case 'cancel':
            staff_task_back($session, $to, staff_task_cancel($session, $t, (string) ($_POST['reason'] ?? '')), 'Cancelled.');
            return;
        case 'reopen':
            staff_task_back($session, $to, staff_task_reopen($session, $t), 'Reopened.');
            return;
        case 'excuse':
            $on = ($_POST['excused'] ?? '') === '1';
            staff_task_back($session, $to, staff_task_excuse($session, $t, $on, (string) ($_POST['reason'] ?? '')), $on ? 'Deadline excused. No fine for this task.' : 'Excuse removed.');
            return;
        case 'delete':
            $err = staff_task_delete($session, $t);
            staff_task_back($session, $err ? $to : '/tasks', $err, 'Deleted.');
            return;
    }
    staff_task_missing($session);
}

/** Quick "done" tick from a list or the home page. */
function staff_post_task_done(array $session, string $id): void
{
    $t = staff_task_for($session, $id);
    if (!$t) {
        staff_task_missing($session);
        return;
    }
    $err = staff_task_progress($session, $t, 'done', 100, '');
    $back = (string) ($_POST['back'] ?? '/tasks');
    staff_task_back($session, preg_match('#^/[a-z/]*$#', $back) ? $back : '/tasks', $err, 'Marked done: ' . $t['title']);
}

// ---- Repeating tasks ------------------------------------------------------------------------------------

function staff_page_task_series_list(array $session): void
{
    staff_task_view($session, 'task-series', 'Repeating tasks', 'repeat', ['series' => staff_task_series_list($session)]);
}

function staff_task_series_form(array $session, ?array $s, array $vars = [], int $status = 200): void
{
    staff_task_view($session, 'task-series-form', $s ? 'Edit repeating task' : 'New repeating task', 'repeat', $vars + [
        's' => $s,
        'input' => $vars['input'] ?? ($s ? $s + ['assignee' => $s['assignee_employee_id'], 'every' => $s['frequency']] : ['every' => 'week', 'weekday' => 1, 'month_day' => 0, 'term_offset' => 0, 'lead_days' => 3, 'priority' => 'medium']),
        'people' => staff_task_people(),
        'hasTerms' => (bool) staff_value('SELECT 1 FROM academic_terms WHERE end_date >= ?', [staff_fin_today()]),
    ], $status);
}

function staff_page_task_series_new(array $session): void
{
    staff_task_series_form($session, null);
}

function staff_post_task_series_new(array $session): void
{
    $r = staff_task_series_save($session, null, $_POST);
    if (is_array($r)) {
        staff_task_series_form($session, null, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    $s = staff_task_series($r);
    staff_task_back($session, '/tasks/repeating', null, 'Saved. ' . ($s['next_due'] ? 'Next due ' . staff_task_due_label($s['next_due']) . '.' : ''));
}

function staff_page_task_series(array $session, string $id): void
{
    $s = staff_task_series($id);
    if (!$s || !staff_task_series_can_manage($session, $s)) {
        staff_task_missing($session);
        return;
    }
    staff_task_series_form($session, $s);
}

function staff_post_task_series(array $session, string $id): void
{
    $s = staff_task_series($id);
    if (!$s || !staff_task_series_can_manage($session, $s)) {
        staff_task_missing($session);
        return;
    }
    if (isset($_POST['active'])) {
        $on = $_POST['active'] === '1';
        staff_task_back($session, '/tasks/repeating', staff_task_series_pause($session, $s, $on), $on ? 'Started again.' : 'Paused. No new tasks will be made until you start it again.');
        return;
    }
    $r = staff_task_series_save($session, $s, $_POST);
    if (is_array($r)) {
        staff_task_series_form($session, $s, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    staff_task_back($session, '/tasks/repeating', null, 'Saved.');
}
