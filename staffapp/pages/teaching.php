<?php
/**
 * Teaching pages: my daily records (and filing what's owed), records for supervisors and managers,
 * each school's term dates, classes, timetable and class plans, and the master schemes of work.
 */

declare(strict_types=1);

function staff_teach_view(array $session, string $view, string $title, string $tab, array $vars = [], int $status = 200): void
{
    staff_app_view($session, $view, $vars + [
        'title' => $title, 'current' => '/teaching', 'tab' => $tab, 'flash' => staff_take_flash($session),
        'plansUser' => staff_teach_plans_user($session),
        'reviewCount' => staff_can($session['roles'], 'timetable.write') ? staff_rec_queue_count($session) : 0,
    ], $status);
}

function staff_teach_back(array $session, string $to, ?string $error, string $ok): void
{
    staff_flash($session, $error ?? $ok);
    staff_redirect($to);
}

function staff_teach_missing(array $session): void
{
    staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
}

// ---- Mine -----------------------------------------------------------------------------------------------

function staff_page_teaching(array $session, array $vars = [], int $status = 200): void
{
    $emp = staff_att_my_employee($session['user_id']);
    $ctx = $emp ? staff_teach_context($emp['id']) : null;
    $forms = [];
    if ($ctx) {
        foreach ($ctx['owed'] as $o) {
            $f = staff_teach_form($emp['id'], $ctx, $o['client_id'], $o['date']);
            // A record sent back: show why, with what was filed before.
            $back = staff_value("SELECT id FROM teaching_records WHERE employee_id = ? AND client_id = ? AND work_date = ? AND status = 'returned'", [$emp['id'], $o['client_id'], $o['date']]);
            if ($back) {
                $rec = staff_teach_record((string) $back);
                $f['returned'] = ['note' => $rec['review_note'], 'input' => staff_rec_as_input($rec)];
            }
            $forms[] = $f;
        }
    }
    staff_teach_view($session, 'teaching', 'Teaching', 'mine', $vars + [
        'emp' => $emp, 'ctx' => $ctx, 'forms' => $forms,
        'onTimetable' => $emp && staff_teach_on_timetable($emp['id']),
        'records' => $emp ? staff_teach_records(['employee' => $emp['id'], 'limit' => 20]) : [],
    ], $status);
}

function staff_post_teaching_file(array $session): void
{
    $clientId = (string) ($_POST['client_id'] ?? '');
    $date = (string) ($_POST['date'] ?? '');
    $r = staff_teach_file($session, $clientId, $date, $_POST);
    if (is_array($r)) {
        staff_page_teaching($session, ['formError' => $r['error'], 'errorFor' => "$clientId|$date", 'input' => $_POST], 422);
        return;
    }
    staff_teach_back($session, '/teaching', null, 'Record filed for ' . date('D j M', strtotime($date)) . '.');
}

function staff_page_teaching_record(array $session, string $id): void
{
    $r = staff_teach_record($id);
    if (!$r || !staff_teach_can_see_record($session, $r)) {
        staff_teach_missing($session);
        return;
    }
    staff_teach_view($session, 'teaching-record', 'Teaching record', $r['employee_user_id'] === $session['user_id'] ? 'mine' : 'records', [
        'r' => $r, 'actions' => staff_rec_actions($session, $r),
        'names' => array_column(staff_all('SELECT id, name FROM users WHERE id IN (?, ?, ?)', [(string) $r['sup_by'], (string) $r['ops_by'], (string) $r['reviewed_by']]), 'name', 'id'),
    ]);
}

function staff_page_teaching_records(array $session): void
{
    $schools = staff_teach_my_schools($session);
    $ids = array_column($schools, 'id');
    $client = in_array($_GET['school'] ?? '', $ids, true) ? $_GET['school'] : '';
    $from = staff_att_date_param('from', date('Y-m-d', strtotime(staff_fin_today() . ' -13 days')));
    $to = staff_att_date_param('to', staff_fin_today());
    staff_teach_view($session, 'teaching-records', 'Teaching records', 'records', [
        'schools' => $schools, 'client' => $client, 'from' => $from, 'to' => $to,
        'records' => $ids ? staff_teach_records(['client' => $client, 'clients' => $client ? [] : $ids, 'from' => $from, 'to' => $to, 'limit' => 200]) : [],
    ]);
}

// ---- Schools ----------------------------------------------------------------------------------------------

function staff_page_teaching_schools(array $session): void
{
    $term = staff_teach_pick_term($_GET['term'] ?? null);
    $schools = staff_teach_my_schools($session);
    foreach ($schools as &$s) {
        $s['term_set'] = $term ? (bool) staff_teach_school_term($s['id'], $term['id']) : false;
        $s['plans'] = $term ? (int) staff_value('SELECT COUNT(*) FROM class_plans p JOIN school_classes k ON k.id = p.class_id WHERE k.client_id = ? AND k.active = 1 AND p.term_id = ?', [$s['id'], $term['id']]) : 0;
    }
    unset($s);
    staff_teach_view($session, 'teaching-schools', 'Term plans', 'schools', ['term' => $term, 'terms' => staff_teach_terms(), 'schools' => $schools]);
}

function staff_teach_school_for(array $session, string $id): ?array
{
    $c = staff_one('SELECT * FROM clients WHERE id = ?', [$id]);
    return $c && staff_teach_can_see_school($session, $c) ? $c : null;
}

function staff_page_teaching_school(array $session, string $id): void
{
    $c = staff_teach_school_for($session, $id);
    if (!$c) {
        staff_teach_missing($session);
        return;
    }
    $term = staff_teach_pick_term($_GET['term'] ?? null);
    staff_teach_view($session, 'teaching-school', $c['name'], 'schools', [
        'client' => $c, 'term' => $term, 'terms' => staff_teach_terms(),
        'schoolTerm' => $term ? staff_teach_school_term($c['id'], $term['id']) : null,
        'classes' => staff_teach_classes($c['id']),
        'slots' => staff_teach_slots($c['id']),
        'review' => staff_teach_review($c['id']),
        'posted' => staff_teach_posted($c['id']),
        'plans' => $term ? staff_teach_school_plans($c['id'], $term['id']) : [],
        'templates' => staff_teach_templates(),
        'canEdit' => staff_teach_can_edit_school($session, $c),
        'canManage' => staff_can($session['roles'], 'curriculum.manage'),
        'canApprove' => staff_can($session['roles'], 'timetable.approve'),
    ]);
}

function staff_post_teaching_school(array $session, string $id, string $action, ?string $itemId = null): void
{
    $c = staff_teach_school_for($session, $id);
    if (!$c) {
        staff_teach_missing($session);
        return;
    }
    $term = (string) ($_POST['term_id'] ?? '');
    $back = '/teaching/schools/' . $id . ($term !== '' ? '?term=' . rawurlencode($term) : '');
    $edit = staff_teach_can_edit_school($session, $c);
    $manage = staff_can($session['roles'], 'curriculum.manage');
    $deny = 'You can only change schools you supervise.';
    [$error, $ok] = match ($action) {
        'term' => [$manage ? staff_teach_school_term_save($session, $id, $term, (string) ($_POST['resumes_on'] ?? ''), (string) ($_POST['break_weeks'] ?? '')) : $deny, 'Term dates saved.'],
        'class' => [$edit ? staff_teach_class_save($session, $id, null, $_POST) : $deny, 'Class added.'],
        'class-remove' => [$edit ? (staff_teach_class_archive($session, $id, (string) $itemId) ?? null) : $deny, 'Class taken off the list.'],
        'slot' => [$edit ? staff_teach_slot_add($session, $id, $_POST) : $deny, 'Lesson added. Send the timetable to Operations when it’s complete.'],
        'slot-remove' => [$edit ? (staff_teach_slot_remove($session, $id, (string) $itemId) ?? null) : $deny, 'Lesson removed.'],
        'submit' => [$edit ? staff_teach_submit($session, $c) : $deny, 'Sent to Operations for approval.'],
        'review' => [staff_can($session['roles'], 'timetable.approve') ? staff_teach_review_timetable($session, $c, ($_POST['decision'] ?? '') === 'approve', (string) ($_POST['note'] ?? '')) : 'Only the CEO and Ops approve timetables.',
            ($_POST['decision'] ?? '') === 'approve' ? 'Timetable approved.' : 'Returned to the supervisor.'],
        'plan' => [$manage ? (function () use ($session, $term) {
            $r = staff_teach_plan_assign($session, (string) ($_POST['class_id'] ?? ''), $term, (string) ($_POST['template_id'] ?? ''));
            return is_array($r) ? $r['error'] : null;
        })() : $deny, 'Plan copied to the class. Adjust it if this school differs.'],
        default => ['Unknown action.', ''],
    };
    staff_teach_back($session, $back, $error, $ok);
}

// ---- Master schemes ---------------------------------------------------------------------------------------

function staff_page_teaching_plans(array $session, array $vars = [], int $status = 200): void
{
    staff_teach_view($session, 'teaching-plans', 'Schemes of work', 'plans', $vars + ['templates' => staff_teach_templates(), 'input' => $vars['input'] ?? ['subject' => 'ICT']], $status);
}

function staff_post_teaching_plan_new(array $session): void
{
    $r = staff_teach_template_save($session, null, $_POST);
    if (is_array($r)) {
        staff_page_teaching_plans($session, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    staff_teach_back($session, '/teaching/plans/' . $r, null, 'Created. Now paste in the weeks.');
}

function staff_page_teaching_plan(array $session, string $id, array $vars = [], int $status = 200): void
{
    $t = staff_teach_template($id);
    if (!$t) {
        staff_teach_missing($session);
        return;
    }
    $items = staff_teach_template_items($id);
    staff_teach_view($session, 'teaching-plan', $t['title'], 'plans', $vars + [
        't' => $t, 'items' => $items, 'text' => $vars['text'] ?? ($items ? staff_teach_items_text($items) : "Week\tTopic\tSub-topics\tPractical\tProject"),
        'terms' => staff_teach_terms(), 'term' => staff_teach_pick_term(null),
        'levelClasses' => (int) staff_value('SELECT COUNT(*) FROM school_classes WHERE LOWER(level) = LOWER(?) AND active = 1', [$t['level']]),
    ], $status);
}

function staff_post_teaching_plan(array $session, string $id, string $action = 'save'): void
{
    $t = staff_teach_template($id);
    if (!$t) {
        staff_teach_missing($session);
        return;
    }
    if ($action === 'archive') {
        staff_teach_template_archive($session, $id);
        staff_teach_back($session, '/teaching/plans', null, 'Plan archived. Classes keep their copies.');
        return;
    }
    if ($action === 'copy') {
        $term = (string) ($_POST['term_id'] ?? '');
        if (!staff_value('SELECT 1 FROM academic_terms WHERE id = ?', [$term])) {
            staff_teach_back($session, '/teaching/plans/' . $id, 'Choose the term.', '');
            return;
        }
        [$n, $skipped] = staff_teach_plan_assign_level($session, $id, $term);
        staff_audit('curriculum.plan_assigned_level', $session['user_id'], 'scheme_template', $id, ['term' => $term, 'classes' => $n, 'skipped' => $skipped]);
        staff_teach_back($session, '/teaching/plans/' . $id, null, "Copied to $n class" . ($n === 1 ? '' : 'es') . ($skipped ? ". $skipped already had a plan for that term and were left as they are." : '.'));
        return;
    }
    $r = staff_teach_template_save($session, $id, $_POST);
    $text = (string) ($_POST['items'] ?? '');
    if ($_FILES['file']['tmp_name'] ?? '') {
        $text = (string) file_get_contents($_FILES['file']['tmp_name']);
    }
    $error = is_array($r) ? $r['error'] : staff_teach_save_items($session, 'scheme_items', $id, $text);
    if ($error) {
        staff_page_teaching_plan($session, $id, ['error' => $error, 'text' => $text], 422);
        return;
    }
    staff_teach_back($session, '/teaching/plans/' . $id, null, 'Saved. Classes that already have a copy keep theirs.');
}

// ---- A class's plan ---------------------------------------------------------------------------------------

function staff_page_teaching_class_plan(array $session, string $id, array $vars = [], int $status = 200): void
{
    $p = staff_teach_plan($id);
    if (!$p || !staff_teach_can_see_school($session, ['supervisor_user_id' => $p['supervisor_user_id']])) {
        staff_teach_missing($session);
        return;
    }
    $items = staff_teach_plan_items($id);
    staff_teach_view($session, 'teaching-class-plan', $p['class_name'] . ' · ' . $p['term_name'], 'schools', $vars + [
        'p' => $p, 'items' => $items, 'text' => $vars['text'] ?? staff_teach_items_text($items),
        'canManage' => staff_can($session['roles'], 'curriculum.manage'),
    ], $status);
}

function staff_post_teaching_class_plan(array $session, string $id): void
{
    $p = staff_teach_plan($id);
    if (!$p) {
        staff_teach_missing($session);
        return;
    }
    $text = (string) ($_POST['items'] ?? '');
    $error = staff_teach_save_items($session, 'class_plan_items', $id, $text);
    if ($error) {
        staff_page_teaching_class_plan($session, $id, ['error' => $error, 'text' => $text], 422);
        return;
    }
    staff_teach_back($session, '/teaching/class-plans/' . $id, null, 'Class plan saved.');
}
