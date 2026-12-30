<?php
/**
 * Recruitment pages: overview, job openings, applicants, interviews (panel members mark their own),
 * offers, onboarding and the talent pool, plus the open jobs feed for hltsltd.com/careers.
 */

declare(strict_types=1);

function staff_rec_view(array $session, string $view, string $title, string $tab, array $vars = [], int $status = 200): void
{
    staff_app_view($session, $view, $vars + [
        'title' => $title, 'current' => '/recruitment', 'tab' => $tab, 'flash' => staff_take_flash($session),
    ], $status);
}

function staff_rec_missing(array $session): void
{
    staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
}

function staff_rec_back(array $session, string $to, ?string $error, string $ok): void
{
    staff_flash($session, $error ?? $ok);
    staff_redirect($to);
}

// ---- Overview -------------------------------------------------------------------------------------------

function staff_page_rec(array $session): void
{
    $f = ['chip' => (string) ($_GET['chip'] ?? 'active')];
    $filter = match ($f['chip']) {
        'teaching', 'office' => ['stage' => 'active', 'team' => $f['chip']],
        'needs' => ['stage' => 'active', 'needs' => 1],
        default => ['stage' => 'active'],
    };
    staff_rec_view($session, 'rec', 'Recruitment', 'overview', [
        'o' => staff_rec_overview(),
        'chips' => staff_rec_chip_counts(),
        'f' => $f,
        'applicants' => array_slice(staff_rec_applicants($filter), 0, 12),
        'onboarding' => staff_rec_onboarding_list(),
        'jobs' => staff_rec_jobs(['status' => 'live']),
        'mine' => staff_rec_my_interviews($session['user_id']),
    ]);
}

// ---- Job openings ---------------------------------------------------------------------------------------

function staff_page_rec_jobs(array $session): void
{
    $f = ['status' => (string) ($_GET['status'] ?? 'live'), 'team' => (string) ($_GET['team'] ?? ''), 'q' => trim((string) ($_GET['q'] ?? ''))];
    staff_rec_view($session, 'rec-jobs', 'Job openings', 'jobs', ['jobs' => staff_rec_jobs($f), 'f' => $f]);
}

function staff_rec_job_form(array $session, ?array $job, array $vars = [], int $status = 200): void
{
    staff_rec_view($session, 'rec-job-form', $job ? 'Edit ' . $job['title'] : 'New job opening', 'jobs', $vars + [
        'job' => $job,
        'input' => $vars['input'] ?? ($job ?? ['team' => 'teaching', 'job_type' => 'Full-time', 'openings' => 1, 'on_website' => 1, 'owner_id' => $session['user_id']]),
        'clients' => staff_all('SELECT id, name FROM clients WHERE active = 1 ORDER BY name'),
        'owners' => staff_rec_recruiters(),
    ], $status);
}

function staff_page_rec_job_new(array $session): void
{
    staff_rec_job_form($session, null);
}

function staff_post_rec_job_new(array $session): void
{
    $r = staff_rec_save_job($session, null, $_POST);
    if (is_array($r)) {
        staff_rec_job_form($session, null, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    $open = staff_rec_job($r)['status'] === 'open';
    staff_rec_back($session, '/recruitment/jobs/' . $r, null, $open ? 'Job opened.' . (empty($_POST['on_website']) ? '' : ' It shows on the careers page within the hour.') : 'Saved as a draft. Open it when you’re ready to advertise.');
}

function staff_page_rec_job(array $session, string $id): void
{
    $j = staff_rec_job($id);
    if (!$j) {
        staff_rec_missing($session);
        return;
    }
    if (($_GET['edit'] ?? '') === '1' && staff_can($session['roles'], 'recruitment.write')) {
        staff_rec_job_form($session, $j);
        return;
    }
    staff_rec_view($session, 'rec-job', $j['title'], 'jobs', ['job' => $j, 'applicants' => staff_rec_applicants(['stage' => 'all', 'job' => $id])]);
}

function staff_post_rec_job(array $session, string $id): void
{
    $j = staff_rec_job($id);
    if (!$j) {
        staff_rec_missing($session);
        return;
    }
    $r = staff_rec_save_job($session, $j, $_POST);
    if (is_array($r)) {
        staff_rec_job_form($session, $j, ['error' => $r['error'], 'input' => $_POST + $j], 422);
        return;
    }
    staff_rec_back($session, '/recruitment/jobs/' . $id, null, 'Saved.');
}

function staff_post_rec_job_status(array $session, string $id): void
{
    $status = (string) ($_POST['status'] ?? '');
    $ok = ['open' => 'Opened. It shows on the careers page within the hour.', 'paused' => 'Paused: off the careers page, applicants kept.', 'closed' => 'Closed and off the careers page.'];
    staff_rec_back($session, '/recruitment/jobs/' . $id, staff_rec_set_job_status($session, $id, $status), $ok[$status] ?? 'Saved.');
}

// ---- Applicants -----------------------------------------------------------------------------------------

function staff_rec_filters(): array
{
    return [
        'stage' => (string) ($_GET['stage'] ?? 'active'), 'job' => (string) ($_GET['job'] ?? ''), 'team' => (string) ($_GET['team'] ?? ''),
        'source' => (string) ($_GET['source'] ?? ''), 'needs' => ($_GET['needs'] ?? '') === '1' ? 1 : 0, 'q' => trim((string) ($_GET['q'] ?? '')),
    ];
}

function staff_page_rec_applicants(array $session): void
{
    $f = staff_rec_filters();
    staff_rec_view($session, 'rec-applicants', 'Applicants', 'applicants', [
        'applicants' => staff_rec_applicants($f), 'f' => $f, 'jobs' => staff_rec_jobs(['status' => 'all']), 'pool' => false,
    ]);
}

function staff_page_rec_pool(array $session): void
{
    $f = ['stage' => 'pool', 'q' => trim((string) ($_GET['q'] ?? '')), 'job' => '', 'team' => '', 'source' => '', 'needs' => 0];
    staff_rec_view($session, 'rec-applicants', 'Talent pool', 'pool', [
        'applicants' => staff_rec_applicants($f), 'f' => $f, 'jobs' => staff_rec_jobs(['status' => 'open']), 'pool' => true,
    ]);
}

function staff_rec_applicant_form(array $session, array $vars = [], int $status = 200): void
{
    staff_rec_view($session, 'rec-applicant-form', 'Add an applicant', 'applicants', $vars + [
        'input' => $vars['input'] ?? ['source' => 'referral', 'job_id' => (string) ($_GET['job'] ?? '')],
        'jobs' => staff_rec_jobs(['status' => 'live']),
    ], $status);
}

function staff_page_rec_applicant_new(array $session): void
{
    staff_rec_applicant_form($session);
}

function staff_post_rec_applicant_new(array $session): void
{
    $r = staff_rec_add_applicant($session, $_POST, $_FILES['cv'] ?? null);
    if (is_array($r)) {
        staff_rec_applicant_form($session, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    staff_rec_back($session, '/recruitment/applicants/' . $r, null, 'Applicant added.');
}

function staff_page_rec_applicant(array $session, string $id, array $vars = [], int $status = 200): void
{
    $a = staff_rec_applicant($id);
    if (!$a) {
        staff_rec_missing($session);
        return;
    }
    staff_rec_view($session, 'rec-applicant', $a['name'], staff_rec_in_pool($a) && in_array($a['stage'], STAFF_REC_ACTIVE, true) ? 'pool' : 'applicants', $vars + [
        'a' => $a,
        'jobs' => staff_rec_jobs(['status' => 'live']),
        'owners' => staff_rec_recruiters(),
        'panelChoices' => staff_rec_panel_choices(),
        'onboarding' => $a['stage'] === 'hired' ? staff_rec_onboarding($a) : [],
        'input' => $vars['input'] ?? $a,
    ], $status);
}

function staff_post_rec_applicant(array $session, string $id): void
{
    $a = staff_rec_applicant($id);
    if (!$a) {
        staff_rec_missing($session);
        return;
    }
    $err = staff_rec_save_applicant($session, $a, $_POST);
    if ($err) {
        staff_page_rec_applicant($session, $id, ['error' => $err, 'input' => $_POST + $a, 'open' => 'edit'], 422);
        return;
    }
    staff_rec_back($session, '/recruitment/applicants/' . $id, null, 'Saved.');
}

function staff_post_rec_applicant_action(array $session, string $id, string $action): void
{
    if (!staff_value('SELECT 1 FROM rec_applicants WHERE id = ?', [$id])) {
        staff_rec_missing($session);
        return;
    }
    $back = '/recruitment/applicants/' . $id;
    switch ($action) {
        case 'stage':
            staff_rec_back($session, $back, staff_rec_move($session, $id, (string) ($_POST['stage'] ?? '')), 'Moved.');
            return;
        case 'reject':
            staff_rec_back($session, $back, staff_rec_reject($session, $id, (string) ($_POST['reason'] ?? ''), !empty($_POST['email'])), 'Marked not taken. Their details are deleted in ' . STAFF_REC_RETENTION_DAYS . ' days.');
            return;
        case 'withdraw':
            staff_rec_back($session, $back, staff_rec_withdraw($session, $id, (string) ($_POST['reason'] ?? '')), 'Marked as withdrawn.');
            return;
        case 'reopen':
            staff_rec_back($session, $back, staff_rec_reopen($session, $id), 'Back in progress.');
            return;
        case 'assign':
            staff_rec_back($session, $back, staff_rec_assign($session, $id, (string) ($_POST['job_id'] ?? '')), 'Saved.');
            return;
        case 'owner':
            staff_rec_back($session, $back, staff_rec_set_owner($session, $id, (string) ($_POST['owner_id'] ?? '')), 'Saved.');
            return;
        case 'note':
            staff_rec_back($session, $back . '#log', staff_rec_note($session, $id, (string) ($_POST['kind'] ?? 'note'), (string) ($_POST['body'] ?? '')), 'Added to the log.');
            return;
        case 'book':
            $r = staff_rec_book($session, $id, $_POST);
            if (is_array($r)) {
                staff_page_rec_applicant($session, $id, ['error' => $r['error'], 'bookIn' => $_POST, 'open' => 'book'], 422);
                return;
            }
            staff_rec_back($session, $back, null, 'Booked. The panel has been told.');
            return;
        case 'offer':
            $r = staff_rec_make_offer($session, $id, $_POST);
            if (is_array($r)) {
                staff_page_rec_applicant($session, $id, ['error' => $r['error'], 'offerIn' => $_POST, 'open' => 'offer'], 422);
                return;
            }
            staff_rec_back($session, $back, null, 'Offer recorded.');
            return;
        case 'hire':
            $r = staff_rec_hire($session, $id, $_POST);
            if (is_array($r)) {
                staff_page_rec_applicant($session, $id, ['error' => $r['error'], 'open' => 'hire'], 422);
                return;
            }
            staff_rec_back($session, $back, null, 'Added as staff with code ' . staff_employee($r)['employee_code'] . '. Create their sign-in from their HR profile.');
            return;
        case 'onboarding':
            staff_rec_back($session, $back . '#onboarding', staff_rec_tick($session, $id, (string) ($_POST['item'] ?? ''), ($_POST['done'] ?? '') === '1'), 'Saved.');
            return;
        case 'delete':
            if (($_POST['confirm'] ?? '') !== 'DELETE') {
                staff_rec_back($session, $back, 'Type DELETE to confirm.', '');
                return;
            }
            $err = staff_rec_delete($session, $id);
            staff_rec_back($session, $err ? $back : '/recruitment/applicants', $err, 'Deleted, with their CV.');
            return;
    }
    staff_rec_missing($session);
}

function staff_get_rec_cv(array $session, string $id): void
{
    $a = staff_one('SELECT id, name, cv_name, cv_stored, cv_type FROM rec_applicants WHERE id = ?', [$id]);
    if (!$a || !$a['cv_stored']) {
        staff_rec_missing($session);
        return;
    }
    staff_audit('recruitment.cv_viewed', $session['user_id'], 'rec_applicant', $id);
    staff_send_file($a['cv_stored'], (string) ($a['cv_name'] ?: 'CV.pdf'), (string) ($a['cv_type'] ?: 'application/octet-stream'));
}

// ---- Offers and onboarding ------------------------------------------------------------------------------

function staff_post_rec_offer_answer(array $session, string $offerId): void
{
    $applicant = (string) staff_value('SELECT applicant_id FROM rec_offers WHERE id = ?', [$offerId]);
    $answer = (string) ($_POST['answer'] ?? '');
    $ok = ['accepted' => 'Accepted. Add them as staff below.', 'declined' => 'Declined. They’re marked as withdrawn.', 'withdrawn' => 'Offer withdrawn.'];
    staff_rec_back($session, $applicant ? '/recruitment/applicants/' . $applicant : '/recruitment/offers', staff_rec_offer_answer($session, $offerId, $answer, (string) ($_POST['note'] ?? '')), $ok[$answer] ?? 'Saved.');
}

function staff_page_rec_offers(array $session): void
{
    $recent = staff_all("SELECT o.*, a.name AS applicant_name, a.job_title, j.title AS job_name FROM rec_offers o
        JOIN rec_applicants a ON a.id = o.applicant_id LEFT JOIN rec_jobs j ON j.id = a.job_id
        WHERE o.status NOT IN ('sent') AND o.updated_at >= ? ORDER BY o.updated_at DESC LIMIT 30", [staff_now(-90 * 86400)]);
    $open = staff_rec_open_offers();
    $openIds = array_column($open, 'id');
    staff_rec_view($session, 'rec-offers', 'Offers', 'offers', ['open' => $open, 'recent' => array_values(array_filter($recent, fn ($o) => !in_array($o['id'], $openIds, true)))]);
}

function staff_page_rec_onboarding(array $session): void
{
    $done = staff_all("SELECT a.*, j.title AS job_name FROM rec_applicants a LEFT JOIN rec_jobs j ON j.id = a.job_id
        WHERE a.stage = 'hired' AND a.onboarded_at IS NOT NULL ORDER BY a.onboarded_at DESC LIMIT 20");
    staff_rec_view($session, 'rec-onboarding', 'Onboarding', 'onboarding', ['people' => staff_rec_onboarding_list(), 'done' => $done]);
}

// ---- Interviews -----------------------------------------------------------------------------------------

function staff_page_rec_interviews(array $session): void
{
    [$todayStart] = staff_rec_day_range();
    staff_rec_view($session, 'rec-interviews', 'Interviews', 'interviews', [
        'upcoming' => staff_rec_interviews(['from' => $todayStart, 'status' => 'booked']),
        'past' => array_values(array_filter(staff_rec_interviews(['from' => staff_now(-60 * 86400), 'to' => $todayStart, 'latest' => 1]), fn ($i) => $i['status'] !== 'booked')),
        'overdue' => staff_rec_interviews(['status' => 'booked', 'to' => $todayStart]),
    ]);
}

/** One interview: recruiters, and anyone on its panel. */
function staff_page_rec_interview(array $session, string $id, array $vars = [], int $status = 200): void
{
    $i = staff_rec_interview($id);
    $recruiter = staff_can($session['roles'], 'recruitment.read');
    if (!$i || (!$recruiter && !staff_rec_on_panel($i, $session['user_id']))) {
        staff_rec_missing($session);
        return;
    }
    $a = staff_one('SELECT id, name, email, phone, cv_name, cv_stored, cv_size, summary, details, roles_wanted, location FROM rec_applicants WHERE id = ?', [$i['applicant_id']]);
    $a['details_list'] = json_decode((string) $a['details'], true) ?: [];
    staff_app_view($session, 'rec-interview', $vars + [
        'title' => STAFF_REC_KINDS[$i['kind']] . ': ' . $i['applicant_name'], 'current' => $recruiter ? '/recruitment' : '/', 'tab' => 'interviews',
        'flash' => staff_take_flash($session), 'i' => $i, 'a' => $a, 'recruiter' => $recruiter,
        'mine' => current(array_filter($i['panel'], fn ($p) => $p['user_id'] === $session['user_id'])) ?: null,
        'others' => staff_rec_interviews(['applicant' => $i['applicant_id']]),
    ], $status);
}

function staff_post_rec_interview_score(array $session, string $id): void
{
    $err = staff_rec_score($session, $id, (string) ($_POST['score'] ?? ''), (string) ($_POST['comment'] ?? ''));
    if ($err === 'Only the panel can mark this.' && !staff_value('SELECT 1 FROM rec_interviews WHERE id = ?', [$id])) {
        staff_rec_missing($session);
        return;
    }
    staff_rec_back($session, '/recruitment/interviews/' . $id, $err, 'Your mark is saved. Thank you.');
}

function staff_post_rec_interview_status(array $session, string $id): void
{
    staff_rec_back($session, '/recruitment/interviews/' . $id, staff_rec_interview_status($session, $id, (string) ($_POST['status'] ?? ''), (string) ($_POST['note'] ?? '')), 'Saved.');
}

/** The CV, for recruiters and the interview's panel. Each opening is recorded. */
function staff_get_rec_interview_cv(array $session, string $id): void
{
    $i = staff_rec_interview($id);
    if (!$i || (!staff_can($session['roles'], 'recruitment.read') && !staff_rec_on_panel($i, $session['user_id']))) {
        staff_rec_missing($session);
        return;
    }
    staff_get_rec_cv($session, $i['applicant_id']);
}

// ---- hltsltd.com ----------------------------------------------------------------------------------------

/** GET /api/webhooks/website/jobs: open jobs for the careers page, signed with the shared key. */
function staff_api_website_jobs(): void
{
    if (staff_web_secret() === '') {
        staff_web_json(503, ['ok' => false, 'error' => 'Not configured']);
        return;
    }
    if (!staff_web_verify((string) ($_SERVER['HTTP_X_HLTS_TIMESTAMP'] ?? ''), (string) ($_SERVER['HTTP_X_HLTS_SIGNATURE'] ?? ''), 'jobs', null)) {
        staff_web_json(401, ['ok' => false, 'error' => 'Invalid signature']);
        return;
    }
    staff_web_json(200, staff_rec_jobs_for_website());
}
