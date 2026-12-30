<?php
/**
 * Staff KPI pages, record reviews, weekly school summaries, spot checks, head-teacher links, and the
 * head teacher's own page (no sign-in).
 */

declare(strict_types=1);

function staff_kpi_view(array $session, string $view, string $title, string $tab, array $vars = [], int $status = 200): void
{
    staff_app_view($session, $view, $vars + ['title' => $title, 'current' => '/kpi', 'tab' => $tab, 'flash' => staff_take_flash($session)], $status);
}

function staff_kpi_period_param(): string
{
    $p = (string) ($_GET['period'] ?? '');
    return preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $p) && $p <= substr(staff_fin_today(), 0, 7) ? $p : substr(staff_fin_today(), 0, 7);
}

/** The months to choose from: this one and the 11 before. */
function staff_kpi_periods(): array
{
    $out = [];
    for ($i = 0; $i < 12; $i++) {
        $out[] = date('Y-m', strtotime(substr(staff_fin_today(), 0, 7) . "-01 -$i month"));
    }
    return $out;
}

/** One person's KPI for a month, frozen or live. */
function staff_kpi_for(string $employeeId, string $period): ?array
{
    return staff_kpi_month($period)[$employeeId] ?? null;
}

// ---- My KPI -------------------------------------------------------------------------------------------

function staff_page_kpi(array $session): void
{
    $emp = staff_att_my_employee($session['user_id']);
    $period = staff_kpi_period_param();
    $history = $emp ? staff_all('SELECT * FROM kpi_scores WHERE employee_id = ? ORDER BY period DESC LIMIT 12', [$emp['id']]) : [];
    staff_kpi_view($session, 'kpi', 'Staff KPI', 'mine', [
        'emp' => $emp, 'period' => $period, 'periods' => staff_kpi_periods(), 'k' => $emp ? staff_kpi_for($emp['id'], $period) : null,
        'history' => $history, 'settings' => staff_kpi_settings(), 'first' => staff_kpi_first_period(),
    ]);
}

function staff_page_kpi_staff(array $session): void
{
    $period = staff_kpi_period_param();
    staff_kpi_view($session, 'kpi-staff', 'Staff KPI', 'staff', [
        'period' => $period, 'periods' => staff_kpi_periods(), 'rows' => staff_kpi_month($period), 'settings' => staff_kpi_settings(),
        'closed' => staff_kpi_is_closed($period), 'first' => staff_kpi_first_period(),
    ]);
}

function staff_page_kpi_person(array $session, string $id): void
{
    $emp = staff_one('SELECT * FROM employees WHERE id = ?', [$id]);
    if (!$emp) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    $period = staff_kpi_period_param();
    staff_kpi_view($session, 'kpi', $emp['full_name'], 'staff', [
        'emp' => $emp, 'period' => $period, 'periods' => staff_kpi_periods(), 'k' => staff_kpi_for($id, $period), 'other' => true,
        'history' => staff_all('SELECT * FROM kpi_scores WHERE employee_id = ? ORDER BY period DESC LIMIT 12', [$id]), 'settings' => staff_kpi_settings(), 'first' => staff_kpi_first_period(),
    ]);
}

function staff_page_kpi_settings(array $session, array $vars = [], int $status = 200): void
{
    staff_kpi_view($session, 'kpi-settings', 'KPI settings', 'settings', $vars + ['s' => staff_kpi_settings()], $status);
}

function staff_post_kpi_settings(array $session): void
{
    $error = staff_kpi_save_settings($session, $_POST);
    if ($error) {
        staff_page_kpi_settings($session, ['error' => $error, 'input' => $_POST], 422);
        return;
    }
    staff_flash($session, 'KPI settings saved.');
    staff_redirect('/kpi/settings');
}

// ---- Spot checks and school confirmations ----------------------------------------------------------------

function staff_page_kpi_spot(array $session, array $vars = [], int $status = 200): void
{
    $period = substr(staff_fin_today(), 0, 7);
    $s = staff_spot_ensure($period, staff_fin_today());
    staff_kpi_view($session, 'kpi-spot', 'Spot checks', 'spot', $vars + [
        'period' => $period, 's' => $s, 'teachers' => $s ? staff_spot_teachers($s['client_id']) : [],
        'people' => $s && $s['status'] === 'done' ? staff_spot_people($s['id']) : [],
        'past' => staff_all("SELECT s.*, c.name AS client_name, (SELECT COUNT(*) FROM spot_check_people p WHERE p.check_id = s.id AND p.ok = 0) AS mismatches
            FROM spot_checks s JOIN clients c ON c.id = s.client_id WHERE s.period < ? ORDER BY s.period DESC LIMIT 12", [$period]),
    ], $status);
}

function staff_post_kpi_spot(array $session, string $action): void
{
    $period = substr(staff_fin_today(), 0, 7);
    $error = $action === 'repick' ? staff_spot_repick($session, $period, (string) ($_POST['reason'] ?? '')) : staff_spot_record($session, $period, $_POST);
    if ($error) {
        staff_page_kpi_spot($session, ['error' => $error, 'input' => $_POST], 422);
        return;
    }
    staff_flash($session, $action === 'repick' ? 'Another school was chosen.' : 'Spot check recorded.');
    staff_redirect('/kpi/spot-checks');
}

function staff_page_kpi_schools(array $session): void
{
    $period = (string) ($_GET['period'] ?? '');
    $choices = [substr(staff_fin_today(), 0, 7), staff_kpi_prev_period(substr(staff_fin_today(), 0, 7))];
    $period = in_array($period, $choices, true) ? $period : $choices[0];
    staff_kpi_view($session, 'kpi-schools', 'School confirmations', 'schools', ['period' => $period, 'choices' => $choices, 'rows' => staff_conf_list($period)]);
}

function staff_post_kpi_school_link(array $session, string $clientId): void
{
    $period = (string) ($_POST['period'] ?? '');
    $choices = [substr(staff_fin_today(), 0, 7), staff_kpi_prev_period(substr(staff_fin_today(), 0, 7))];
    if (!in_array($period, $choices, true) || !staff_value('SELECT 1 FROM clients WHERE id = ?', [$clientId])) {
        staff_flash($session, 'Choose the school and month.');
    } else {
        staff_conf_for($session, $clientId, $period);
        staff_flash($session, 'Link ready. Copy it and send it to the head teacher.');
    }
    staff_redirect('/kpi/schools?period=' . rawurlencode($period));
}

// ---- The head teacher's page --------------------------------------------------------------------------

function staff_page_school_confirm(string $token, array $vars = [], int $status = 200): void
{
    staff_pay_headers();
    if (!staff_rate_limit('confirm|' . staff_client_ip(), 60, 600)) {
        staff_view('confirm', ['f' => null, 'gone' => 'Too many requests. Wait a few minutes and try again.'], 429);
        return;
    }
    $f = staff_conf_by_token($token);
    if (!$f) {
        staff_view('confirm', ['f' => null, 'gone' => 'This link isn’t valid. Please ask HLTS for a new one.'], 404);
        return;
    }
    staff_view('confirm', $vars + ['f' => $f, 'token' => $token, 'teachers' => staff_conf_teachers($f), 'open' => staff_conf_open($f)], $status);
}

function staff_post_school_confirm(string $token): void
{
    staff_pay_headers();
    $f = staff_conf_by_token($token);
    if (!$f || !staff_rate_limit('confirm-post|' . staff_client_ip(), 10, 600)) {
        staff_view('confirm', ['f' => null, 'gone' => 'This link isn’t valid. Please ask HLTS for a new one.'], 404);
        return;
    }
    $error = staff_conf_answer($f, $_POST, staff_client_ip());
    if ($error) {
        staff_page_school_confirm($token, ['error' => $error, 'input' => $_POST], 422);
        return;
    }
    staff_redirect('/confirm/' . $token);
}

// ---- Reviewing records ---------------------------------------------------------------------------------

function staff_page_teaching_review(array $session): void
{
    staff_teach_view($session, 'teaching-review', 'Records to review', 'review', ['rows' => staff_rec_queue($session)]);
}

function staff_post_teaching_review(array $session, string $id, string $action): void
{
    $error = staff_rec_review($session, $id, $action, (string) ($_POST['note'] ?? ''));
    staff_flash($session, $error ?? ['approve' => 'Approved.', 'return' => 'Sent back to the teacher.', 'escalate' => 'Sent to the CEO.', 'uphold' => 'Problem upheld. The teacher and supervisor were told.'][$action]);
    staff_redirect($error ? '/teaching/records/' . $id : (($_POST['back'] ?? '') === 'queue' ? '/teaching/review' : '/teaching/records/' . $id));
}

// ---- Weekly school summaries --------------------------------------------------------------------------

function staff_page_teaching_weeks(array $session, array $vars = [], int $status = 200): void
{
    $schools = staff_teach_my_schools($session);
    $schools = array_values(array_filter($schools, fn ($s) => $s['records_from']));
    $ids = array_column($schools, 'id');
    $client = in_array($_GET['school'] ?? '', $ids, true) ? $_GET['school'] : ($ids[0] ?? null);
    $thisMonday = staff_teach_monday(staff_fin_today());
    $week = (string) ($_GET['week'] ?? '');
    $week = staff_valid_date($week) && staff_teach_monday($week) === $week && $week <= $thisMonday ? $week
        : (staff_lagos_now() >= staff_week_deadline($thisMonday)['opens'] ? $thisMonday : date('Y-m-d', strtotime("$thisMonday -7 days")));
    $c = $client ? staff_one('SELECT * FROM clients WHERE id = ?', [$client]) : null;
    $recent = [];
    if ($c) {
        for ($i = 0; $i < 6; $i++) {
            $wk = date('Y-m-d', strtotime("$thisMonday -$i week"));
            if ($wk < staff_teach_monday((string) $schools[array_search($client, $ids, true)]['records_from'])) {
                break;
            }
            $recent[] = ['week' => $wk, 'row' => staff_week_row($client, $wk), 'deadline' => staff_week_deadline($wk)];
        }
    }
    staff_teach_view($session, 'teaching-weeks', 'Weekly summaries', 'weeks', $vars + [
        'schools' => $schools, 'client' => $c, 'week' => $week, 'recent' => $recent,
        'summary' => $c ? staff_week_summary($c['id'], $week) : [], 'row' => $c ? staff_week_row($c['id'], $week) : null,
        'deadline' => staff_week_deadline($week), 'now' => staff_lagos_now(),
        'canFile' => $c && $c['supervisor_user_id'] === $session['user_id'],
    ], $status);
}

function staff_post_teaching_week(array $session, string $clientId): void
{
    $c = staff_one('SELECT * FROM clients WHERE id = ?', [$clientId]);
    $week = (string) ($_POST['week'] ?? '');
    if (!$c || $c['supervisor_user_id'] !== $session['user_id']) {
        staff_flash($session, 'Only the school’s supervisor files its weekly summary.');
        staff_redirect('/teaching/weeks');
        return;
    }
    $error = staff_week_file($session, $c, $week, (string) ($_POST['concerns'] ?? ''));
    staff_flash($session, $error ?? 'Weekly summary filed.');
    staff_redirect('/teaching/weeks?school=' . rawurlencode($clientId) . '&week=' . rawurlencode($week));
}
