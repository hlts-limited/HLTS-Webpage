<?php
/**
 * Recruitment: job openings (shown on hltsltd.com/careers), applicants, interviews and demo lessons
 * marked by a panel, offers, hiring into HR, onboarding, and the talent pool.
 *
 * Stages: applied → screened → interview → demo lesson → offer → hired, or not taken / withdrew.
 * Website job applications and talent-pool sign-ups arrive as applicants (lib/website-intake.php).
 * Not taken and withdrawn applicants, with their CVs, are deleted 30 days after the decision, as the
 * website's privacy notice promises.
 */

declare(strict_types=1);

const STAFF_REC_STAGES = [
    'applied' => 'Applied', 'screened' => 'Screened', 'interview' => 'Interview', 'demo' => 'Demo lesson',
    'offer' => 'Offer', 'hired' => 'Hired', 'not_taken' => 'Not taken', 'withdrawn' => 'Withdrew',
];
/** Stages still being worked on, in order. */
const STAFF_REC_ACTIVE = ['applied', 'screened', 'interview', 'demo', 'offer'];
/** The funnel, in order. */
const STAFF_REC_FUNNEL = ['applied', 'screened', 'interview', 'demo', 'offer', 'hired'];
const STAFF_REC_SOURCES = [
    'website' => 'Website', 'referral' => 'Referral', 'job_board' => 'Job board', 'walk_in' => 'Walk-in or dropped CV', 'other' => 'Other',
];
const STAFF_REC_TEAMS = ['teaching' => 'Teaching', 'office' => 'Office'];
/** The same types as the website's job list. */
const STAFF_REC_JOB_TYPES = ['Full-time', 'Part-time', 'Contract', 'Internship', 'School placement'];
const STAFF_REC_JOB_STATUS = ['draft' => 'Draft', 'open' => 'Open', 'paused' => 'Paused', 'closed' => 'Closed'];
const STAFF_REC_KINDS = ['phone' => 'Phone screen', 'interview' => 'Interview', 'demo' => 'Demo lesson'];
const STAFF_REC_INTERVIEW_STATUS = ['booked' => 'Booked', 'done' => 'Done', 'missed' => 'Did not come', 'cancelled' => 'Cancelled'];
const STAFF_REC_OFFER_STATUS = ['sent' => 'Sent', 'accepted' => 'Accepted', 'declined' => 'Declined', 'expired' => 'Expired', 'withdrawn' => 'Withdrawn'];
const STAFF_REC_NOTE_KINDS = ['note' => 'Note', 'call' => 'Phone call', 'email' => 'Email', 'whatsapp' => 'WhatsApp'];
/** Onboarding, in order. "auto" items are read from the staff record. */
const STAFF_REC_ONBOARDING = [
    'offer_signed' => ['Offer letter signed', false],
    'checks' => ['ID, certificates and references checked', false],
    'bank' => ['Bank details verified (needed for payroll)', true],
    'account' => ['Staff account created, signs in on staff.hltsltd.com', true],
    'placed' => ['Placed and first week’s timetable sent', false],
];
/** Days after "not taken" or "withdrew" that the applicant and their CV are deleted. */
const STAFF_REC_RETENTION_DAYS = 30;
/** Days an offer stays open unless another date is given. */
const STAFF_REC_OFFER_DAYS = 5;
const STAFF_REC_CV_TYPES = ['pdf', 'docx'];
const STAFF_REC_CV_MAX = 4194304;

function staff_rec_clean(?string $text, int $max): ?string
{
    $text = trim((string) $text);
    return $text === '' ? null : mb_substr($text, 0, $max);
}

/** People who run recruitment: [user id => name]. */
function staff_rec_recruiters(): array
{
    $ids = staff_users_with_roles(staff_permissions()['recruitment.write']);
    if (!$ids) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($ids), '?'));
    return array_column(staff_all("SELECT id, name FROM users WHERE id IN ($marks) AND active = 1 ORDER BY name", $ids), 'name', 'id');
}

/** Anyone with a sign-in can sit on a panel (a teacher watching a demo lesson): [user id => name]. */
function staff_rec_panel_choices(): array
{
    return array_column(staff_all("SELECT id, name FROM users WHERE active = 1 AND role <> 'school_contact' ORDER BY name"), 'name', 'id');
}

/** A Lagos date and time typed in a form ("2027-01-14" + "10:00") as UTC for the database, or null. */
function staff_rec_utc(string $date, string $time): ?string
{
    if (!staff_parse_date($date) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
        return null;
    }
    return (new DateTimeImmutable("$date $time", new DateTimeZone('Africa/Lagos')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/** "today, 14:00", "Wed 16 Dec, 10:00" in Lagos time. */
function staff_rec_when(string $utc): string
{
    $t = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Lagos'));
    $today = staff_fin_today();
    $d = $t->format('Y-m-d');
    $day = $d === $today ? 'today' : ($d === date('Y-m-d', strtotime($today . ' +1 day')) ? 'tomorrow' : $t->format('D j M'));
    return $day . ', ' . $t->format('H:i');
}

/** The start and end of today in Lagos, as UTC. */
function staff_rec_day_range(?string $day = null): array
{
    $lagos = new DateTimeZone('Africa/Lagos');
    $start = new DateTimeImmutable(($day ?? staff_fin_today()) . ' 00:00', $lagos);
    $utc = new DateTimeZone('UTC');
    return [$start->setTimezone($utc)->format('Y-m-d H:i:s'), $start->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')];
}

// ---- Job openings ---------------------------------------------------------------------------------------

function staff_rec_job(string $id): ?array
{
    $j = staff_one('SELECT j.*, c.name AS client_name, u.name AS owner_name FROM rec_jobs j
        LEFT JOIN clients c ON c.id = j.client_id LEFT JOIN users u ON u.id = j.owner_id WHERE j.id = ?', [$id]);
    if (!$j) {
        return null;
    }
    $j['counts'] = staff_rec_job_counts($id);
    return $j;
}

/** How many applicants a job has: total, per stage, active. */
function staff_rec_job_counts(string $jobId): array
{
    $by = array_column(staff_all('SELECT stage, COUNT(*) AS n FROM rec_applicants WHERE job_id = ? GROUP BY stage', [$jobId]), 'n', 'stage');
    $by = array_map('intval', $by);
    return ['total' => array_sum($by), 'by' => $by, 'active' => array_sum(array_intersect_key($by, array_flip(STAFF_REC_ACTIVE))), 'hired' => $by['hired'] ?? 0];
}

/** Filters: status (live = open+paused+draft, or one status, or all), team, q. */
function staff_rec_jobs(array $f = []): array
{
    $where = ['1 = 1'];
    $params = [];
    $status = (string) ($f['status'] ?? 'live');
    if ($status === 'live') {
        $where[] = "j.status IN ('draft', 'open', 'paused')";
    } elseif (isset(STAFF_REC_JOB_STATUS[$status])) {
        $where[] = 'j.status = ?';
        $params[] = $status;
    }
    if (isset(STAFF_REC_TEAMS[$f['team'] ?? ''])) {
        $where[] = 'j.team = ?';
        $params[] = $f['team'];
    }
    $q = trim((string) ($f['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(j.title LIKE ? OR j.location LIKE ? OR c.name LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%");
    }
    $rows = staff_all("SELECT j.*, c.name AS client_name FROM rec_jobs j LEFT JOIN clients c ON c.id = j.client_id
        WHERE " . implode(' AND ', $where) . " ORDER BY CASE j.status WHEN 'open' THEN 0 WHEN 'draft' THEN 1 WHEN 'paused' THEN 2 ELSE 3 END, j.created_at DESC LIMIT 300", $params);
    foreach ($rows as &$r) {
        $r['counts'] = staff_rec_job_counts($r['id']);
        $r['next'] = staff_rec_job_next($r);
    }
    return $rows;
}

/** A short line on where the job stands: "12 applicants · 2 to interview". */
function staff_rec_job_next(array $j): string
{
    $c = $j['counts'];
    $parts = [$c['total'] . ' applicant' . ($c['total'] === 1 ? '' : 's')];
    $by = $c['by'];
    if ($j['status'] === 'closed') {
        $parts[] = $c['hired'] . ' hired';
    } elseif (!empty($by['offer'])) {
        $parts[] = $by['offer'] . ' offer' . ($by['offer'] === 1 ? '' : 's') . ' out';
    } elseif (!empty($by['demo'])) {
        $parts[] = $by['demo'] . ' at demo lesson';
    } elseif (!empty($by['interview'])) {
        $parts[] = $by['interview'] . ' to interview';
    } elseif (!empty($by['screened'])) {
        $parts[] = $by['screened'] . ' screened';
    } elseif (!empty($by['applied'])) {
        $parts[] = 'Screening';
    } elseif ($j['status'] === 'draft') {
        $parts[] = 'Not advertised yet';
    } elseif ($j['status'] === 'open' && $c['total'] === 0) {
        $parts[] = 'Just opened';
    }
    return implode(' · ', $parts);
}

function staff_rec_slug(string $title, ?string $exceptId = null): string
{
    $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-') ?: 'job';
    $base = substr($base, 0, 150);
    $slug = $base;
    for ($n = 2; staff_value('SELECT 1 FROM rec_jobs WHERE slug = ? AND id <> ?', [$slug, $exceptId ?? '']); $n++) {
        $slug = $base . '-' . $n;
    }
    return $slug;
}

/** Add or change a job opening. Returns the id or ['error' => message]. */
function staff_rec_save_job(array $session, ?array $existing, array $in)
{
    $v = [
        'title' => staff_rec_clean($in['title'] ?? '', 160),
        'team' => (string) ($in['team'] ?? 'teaching'),
        'job_type' => (string) ($in['job_type'] ?? 'Full-time'),
        'location' => staff_rec_clean($in['location'] ?? '', 160),
        'client_id' => staff_rec_clean($in['client_id'] ?? '', 64),
        'starts_on' => staff_parse_date($in['starts_on'] ?? null),
        'start_note' => staff_rec_clean($in['start_note'] ?? '', 80),
        'closes_on' => staff_parse_date($in['closes_on'] ?? null),
        'openings' => (int) ($in['openings'] ?? 1),
        'summary' => staff_rec_clean($in['summary'] ?? '', 300),
        'body' => staff_rec_clean($in['body'] ?? '', 8000),
        'on_website' => empty($in['on_website']) ? 0 : 1,
        'owner_id' => staff_rec_clean($in['owner_id'] ?? '', 64),
    ];
    if (!$v['title'] || mb_strlen($v['title']) < 3) {
        return ['error' => 'Give the role a title, e.g. Maths teacher (JSS).'];
    }
    if (!isset(STAFF_REC_TEAMS[$v['team']])) {
        return ['error' => 'Choose teaching or office.'];
    }
    if (!in_array($v['job_type'], STAFF_REC_JOB_TYPES, true)) {
        return ['error' => 'Choose the type of job.'];
    }
    if (!$v['location']) {
        return ['error' => 'Say where the job is, e.g. Lekki, Lagos.'];
    }
    if (!$v['summary']) {
        return ['error' => 'Write a one- or two-line summary. It shows on the careers page.'];
    }
    if ($v['openings'] < 1 || $v['openings'] > 50) {
        return ['error' => 'Places to fill must be between 1 and 50.'];
    }
    foreach (['starts_on' => 'start date', 'closes_on' => 'closing date'] as $k => $label) {
        if (trim((string) ($in[$k] ?? '')) !== '' && $v[$k] === null) {
            return ['error' => "Enter the $label as a date."];
        }
    }
    if ($v['client_id'] && !staff_value('SELECT 1 FROM clients WHERE id = ?', [$v['client_id']])) {
        return ['error' => 'Choose a client from the list.'];
    }
    if ($v['owner_id'] && !isset(staff_rec_recruiters()[$v['owner_id']])) {
        return ['error' => 'Choose who is handling this role.'];
    }
    $now = staff_now();
    if ($existing) {
        staff_run('UPDATE rec_jobs SET title = ?, team = ?, job_type = ?, location = ?, client_id = ?, starts_on = ?, start_note = ?, closes_on = ?,
            openings = ?, summary = ?, body = ?, on_website = ?, owner_id = ?, updated_at = ? WHERE id = ?', [
            $v['title'], $v['team'], $v['job_type'], $v['location'], $v['client_id'], $v['starts_on'], $v['start_note'], $v['closes_on'],
            $v['openings'], $v['summary'], $v['body'], $v['on_website'], $v['owner_id'], $now, $existing['id'],
        ]);
        // Applicants keep the title they applied under, updated to the new one.
        staff_run('UPDATE rec_applicants SET job_title = ? WHERE job_id = ?', [$v['title'], $existing['id']]);
        staff_audit('recruitment.job_saved', $session['user_id'], 'rec_job', $existing['id']);
        return $existing['id'];
    }
    $open = ($in['status'] ?? '') === 'open';
    $id = staff_uuid();
    staff_insert('rec_jobs', $v + [
        'id' => $id, 'slug' => staff_rec_slug($v['title']), 'status' => $open ? 'open' : 'draft',
        'created_by' => $session['user_id'], 'opened_at' => $open ? $now : null, 'created_at' => $now, 'updated_at' => $now,
    ]);
    staff_audit('recruitment.job_added', $session['user_id'], 'rec_job', $id, ['status' => $open ? 'open' : 'draft']);
    return $id;
}

function staff_rec_set_job_status(array $session, string $id, string $status): ?string
{
    $j = staff_rec_job($id);
    if (!$j) {
        return 'That job opening is no longer here.';
    }
    if (!isset(STAFF_REC_JOB_STATUS[$status]) || $status === 'draft') {
        return 'Choose open, paused or closed.';
    }
    if ($status === $j['status']) {
        return null;
    }
    staff_run('UPDATE rec_jobs SET status = ?, opened_at = COALESCE(opened_at, ?), closed_at = ?, updated_at = ? WHERE id = ?',
        [$status, $status === 'open' ? staff_now() : null, $status === 'closed' ? staff_now() : null, staff_now(), $id]);
    staff_audit('recruitment.job_status', $session['user_id'], 'rec_job', $id, ['status' => $status]);
    return null;
}

/** Open jobs for the careers page on hltsltd.com. */
function staff_rec_jobs_for_website(): array
{
    $rows = staff_all("SELECT slug, title, team, job_type, location, summary, body, closes_on, starts_on, start_note FROM rec_jobs
        WHERE status = 'open' AND on_website = 1 AND (closes_on IS NULL OR closes_on >= ?) ORDER BY opened_at DESC, created_at DESC", [staff_fin_today()]);
    return ['ok' => true, 'jobs' => array_map(fn ($r) => [
        'slug' => $r['slug'], 'title' => $r['title'], 'team' => $r['team'], 'job_type' => $r['job_type'], 'location' => $r['location'],
        'summary' => $r['summary'], 'body' => (string) $r['body'], 'closes_on' => $r['closes_on'],
        'starts' => $r['start_note'] ?: ($r['starts_on'] ? date('j M Y', strtotime($r['starts_on'])) : null),
    ], $rows)];
}

// ---- Applicants -----------------------------------------------------------------------------------------

/** The average panel mark (out of 5) per applicant id. */
function staff_rec_scores(array $applicantIds): array
{
    if (!$applicantIds) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($applicantIds), '?'));
    $rows = staff_all("SELECT i.applicant_id, AVG(p.score) AS score, COUNT(p.score) AS n FROM rec_panel p JOIN rec_interviews i ON i.id = p.interview_id
        WHERE p.score IS NOT NULL AND i.status <> 'cancelled' AND i.applicant_id IN ($marks) GROUP BY i.applicant_id", $applicantIds);
    $out = [];
    foreach ($rows as $r) {
        $out[$r['applicant_id']] = ['score' => round((float) $r['score'], 1), 'marks' => (int) $r['n']];
    }
    return $out;
}

function staff_rec_applicant(string $id): ?array
{
    $a = staff_one('SELECT a.*, j.title AS job_name, j.team, j.status AS job_status, u.name AS owner_name, e.employee_code, e.full_name AS employee_name
        FROM rec_applicants a LEFT JOIN rec_jobs j ON j.id = a.job_id LEFT JOIN users u ON u.id = a.owner_id
        LEFT JOIN employees e ON e.id = a.employee_id WHERE a.id = ?', [$id]);
    if (!$a) {
        return null;
    }
    $a['role'] = staff_rec_role($a);
    $a['details_list'] = json_decode((string) $a['details'], true) ?: [];
    $s = staff_rec_scores([$id]);
    $a['score'] = $s[$id]['score'] ?? null;
    $a['marks'] = $s[$id]['marks'] ?? 0;
    $a['interviews'] = staff_rec_interviews(['applicant' => $id]);
    // Newest first; an offer still open beats one withdrawn in the same second.
    $a['offers'] = staff_all("SELECT o.*, u.name AS by_name FROM rec_offers o LEFT JOIN users u ON u.id = o.created_by WHERE o.applicant_id = ?
        ORDER BY o.created_at DESC, CASE WHEN o.status IN ('sent', 'accepted', 'expired') THEN 0 ELSE 1 END", [$id]);
    $a['offer'] = $a['offers'][0] ?? null;
    $a['notes'] = staff_all('SELECT n.*, u.name AS by_name FROM rec_notes n LEFT JOIN users u ON u.id = n.created_by WHERE n.applicant_id = ? ORDER BY n.created_at DESC, n.id DESC', [$id]);
    $a['next_step'] = staff_rec_next_step($a, $a['interviews'], $a['offer']);
    return $a;
}

/** "Maths teacher (JSS)" or "Talent pool". */
function staff_rec_role(array $a): string
{
    return (string) (($a['job_name'] ?? '') ?: ($a['job_title'] ?? '') ?: 'Talent pool');
}

/** In the talent pool: not tied to a job. */
function staff_rec_in_pool(array $a): bool
{
    return $a['job_id'] === null && ($a['job_title'] === null || $a['job_title'] === '');
}

/**
 * What happens next, and whether someone needs to act: ['text', 'needs' => bool, 'when' => sort key].
 * $interviews and $offer are the applicant's own.
 */
function staff_rec_next_step(array $a, array $interviews, ?array $offer): array
{
    $today = staff_fin_today();
    if ($a['stage'] === 'hired') {
        return ['text' => $a['onboarded_at'] ? 'On the staff list' : 'Onboarding', 'needs' => !$a['onboarded_at'], 'when' => ''];
    }
    if ($a['stage'] === 'not_taken' || $a['stage'] === 'withdrawn') {
        $gone = $a['decided_at'] ? date('j M', strtotime($a['decided_at'] . ' +' . STAFF_REC_RETENTION_DAYS . ' days')) : '';
        return ['text' => 'Details deleted ' . $gone, 'needs' => false, 'when' => ''];
    }
    if ($a['stage'] === 'offer' && $offer) {
        if ($offer['status'] === 'accepted') {
            return ['text' => 'Accepted · add as staff', 'needs' => true, 'when' => $today];
        }
        if ($offer['status'] === 'sent') {
            $late = $offer['expires_on'] < $today;
            return ['text' => ($late ? 'Offer expired ' : 'Offer expires ') . date('D j M', strtotime($offer['expires_on'])), 'needs' => $offer['expires_on'] <= date('Y-m-d', strtotime($today . ' +1 day')), 'when' => $offer['expires_on']];
        }
        return ['text' => 'Offer ' . strtolower(STAFF_REC_OFFER_STATUS[$offer['status']] ?? $offer['status']), 'needs' => true, 'when' => $today];
    }
    $booked = array_values(array_filter($interviews, fn ($i) => $i['status'] === 'booked'));
    usort($booked, fn ($x, $y) => strcmp($x['starts_at'], $y['starts_at']));
    if ($booked) {
        $i = $booked[0];
        $past = $i['starts_at'] < staff_now();
        return ['text' => ($past ? 'Record how the ' : '') . ($past ? strtolower(STAFF_REC_KINDS[$i['kind']]) . ' went' : STAFF_REC_KINDS[$i['kind']] . ' ' . staff_rec_when($i['starts_at'])), 'needs' => $past, 'when' => $i['starts_at']];
    }
    return match ($a['stage']) {
        'applied' => ['text' => 'Read the CV and screen', 'needs' => true, 'when' => $a['created_at']],
        'screened' => ['text' => 'Call to book an interview', 'needs' => true, 'when' => $a['stage_changed_at']],
        'interview' => ['text' => 'Book the next step or decide', 'needs' => true, 'when' => $a['stage_changed_at']],
        'demo' => ['text' => 'Book the demo lesson or decide', 'needs' => true, 'when' => $a['stage_changed_at']],
        default => ['text' => 'Make an offer or decide', 'needs' => true, 'when' => $a['stage_changed_at']],
    };
}

/**
 * The applicant list. Filters: stage (active | pool | hired | closed | all | one stage), job, team,
 * source, needs (1 = only those needing action), q.
 */
function staff_rec_applicants(array $f = []): array
{
    $where = ['1 = 1'];
    $params = [];
    $stage = (string) ($f['stage'] ?? 'active');
    $active = "'" . implode("','", STAFF_REC_ACTIVE) . "'";
    if ($stage === 'active') {
        $where[] = "a.stage IN ($active)";
    } elseif ($stage === 'pool') {
        $where[] = "a.stage IN ($active) AND a.job_id IS NULL AND (a.job_title IS NULL OR a.job_title = '')";
    } elseif ($stage === 'closed') {
        $where[] = "a.stage IN ('not_taken', 'withdrawn')";
    } elseif (isset(STAFF_REC_STAGES[$stage])) {
        $where[] = 'a.stage = ?';
        $params[] = $stage;
    }
    if (($f['job'] ?? '') !== '') {
        $where[] = 'a.job_id = ?';
        $params[] = $f['job'];
    }
    if (isset(STAFF_REC_TEAMS[$f['team'] ?? ''])) {
        $where[] = 'j.team = ?';
        $params[] = $f['team'];
    }
    if (isset(STAFF_REC_SOURCES[$f['source'] ?? ''])) {
        $where[] = 'a.source = ?';
        $params[] = $f['source'];
    }
    $q = trim((string) ($f['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(a.name LIKE ? OR a.email LIKE ? OR a.phone LIKE ? OR a.roles_wanted LIKE ? OR a.location LIKE ? OR a.job_title LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%", "%$q%");
    }
    $rows = staff_all('SELECT a.*, j.title AS job_name, j.team FROM rec_applicants a LEFT JOIN rec_jobs j ON j.id = a.job_id
        WHERE ' . implode(' AND ', $where) . ' ORDER BY a.created_at DESC LIMIT 500', $params);
    if (!$rows) {
        return [];
    }
    $ids = array_column($rows, 'id');
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $scores = staff_rec_scores($ids);
    $interviews = [];
    foreach (staff_all("SELECT * FROM rec_interviews WHERE applicant_id IN ($marks) AND status = 'booked'", $ids) as $i) {
        $interviews[$i['applicant_id']][] = $i;
    }
    $offers = [];
    foreach (staff_all("SELECT * FROM rec_offers WHERE applicant_id IN ($marks) ORDER BY created_at, CASE WHEN status IN ('sent', 'accepted', 'expired') THEN 1 ELSE 0 END", $ids) as $o) {
        $offers[$o['applicant_id']] = $o; // the latest wins
    }
    $out = [];
    foreach ($rows as $r) {
        $r['role'] = staff_rec_role($r);
        $r['score'] = $scores[$r['id']]['score'] ?? null;
        $r['next_step'] = staff_rec_next_step($r, $interviews[$r['id']] ?? [], $offers[$r['id']] ?? null);
        if (!empty($f['needs']) && !$r['next_step']['needs']) {
            continue;
        }
        $out[] = $r;
    }
    return $out;
}

/** Counts for the filter chips: active, teaching, office, needs action. */
function staff_rec_chip_counts(): array
{
    $all = staff_rec_applicants(['stage' => 'active']);
    return [
        'active' => count($all),
        'teaching' => count(array_filter($all, fn ($a) => $a['team'] === 'teaching')),
        'office' => count(array_filter($all, fn ($a) => $a['team'] === 'office')),
        'pool' => count(array_filter($all, 'staff_rec_in_pool')),
        'needs' => count(array_filter($all, fn ($a) => $a['next_step']['needs'])),
    ];
}

/** A job id for a website application: an open (or any) job with exactly this title. */
function staff_rec_job_by_title(?string $title): ?string
{
    $title = trim((string) $title);
    if ($title === '') {
        return null;
    }
    $id = staff_value("SELECT id FROM rec_jobs WHERE LOWER(title) = ? ORDER BY CASE status WHEN 'open' THEN 0 WHEN 'paused' THEN 1 ELSE 2 END, created_at DESC LIMIT 1", [mb_strtolower($title)]);
    return $id ? (string) $id : null;
}

/** Move an applicant's stage and remember the furthest reached. */
function staff_rec_set_stage(string $id, string $stage, ?string $actorId, ?string $reason = null): void
{
    $a = staff_one('SELECT stage, furthest FROM rec_applicants WHERE id = ?', [$id]);
    if (!$a || $a['stage'] === $stage) {
        return;
    }
    $furthest = $a['furthest'];
    $order = array_flip(STAFF_REC_FUNNEL);
    if (isset($order[$stage]) && $order[$stage] > ($order[$furthest] ?? 0)) {
        $furthest = $stage;
    }
    $closing = in_array($stage, ['not_taken', 'withdrawn'], true);
    staff_run('UPDATE rec_applicants SET stage = ?, furthest = ?, stage_changed_at = ?, decided_at = ?, reason = ?, updated_at = ? WHERE id = ?',
        [$stage, $furthest, staff_now(), $closing ? staff_now() : null, $closing ? $reason : null, staff_now(), $id]);
    staff_rec_add_note($id, 'stage', 'Moved from ' . (STAFF_REC_STAGES[$a['stage']] ?? $a['stage']) . ' to ' . STAFF_REC_STAGES[$stage] . ($reason ? ': ' . $reason : ''), $actorId);
}

function staff_rec_add_note(string $applicantId, string $kind, string $body, ?string $actorId): void
{
    staff_insert('rec_notes', ['id' => staff_uuid(), 'applicant_id' => $applicantId, 'kind' => $kind, 'body' => mb_substr($body, 0, 1000), 'created_by' => $actorId, 'created_at' => staff_now()]);
}

/** Check applicant details typed by staff. Returns [values, error]. */
function staff_rec_applicant_input(array $in): array
{
    $v = [
        'name' => staff_rec_clean($in['name'] ?? '', 160),
        'email' => strtolower((string) staff_rec_clean($in['email'] ?? '', 191)) ?: null,
        'phone' => staff_rec_clean($in['phone'] ?? '', 40),
        'whatsapp' => staff_rec_clean($in['whatsapp'] ?? '', 40),
        'location' => staff_rec_clean($in['location'] ?? '', 160),
        'roles_wanted' => staff_rec_clean($in['roles_wanted'] ?? '', 300),
        'summary' => staff_rec_clean($in['summary'] ?? '', 300),
        'source' => (string) ($in['source'] ?? 'referral'),
        'source_note' => staff_rec_clean($in['source_note'] ?? '', 120),
    ];
    if (!$v['name'] || mb_strlen($v['name']) < 3) {
        return [$v, 'Enter the applicant’s full name.'];
    }
    if ($v['email'] && !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) {
        return [$v, 'That email address doesn’t look right.'];
    }
    foreach (['phone', 'whatsapp'] as $k) {
        if ($v[$k] && !preg_match('/^\+?[0-9 ()-]{7,20}$/', $v[$k])) {
            return [$v, 'That phone number doesn’t look right.'];
        }
    }
    if (!$v['email'] && !$v['phone'] && !$v['whatsapp']) {
        return [$v, 'Add an email or phone number so we can reach them.'];
    }
    if (!isset(STAFF_REC_SOURCES[$v['source']])) {
        return [$v, 'Choose where they came from.'];
    }
    return [$v, null];
}

/** Add an applicant by hand (a referral, a job board, a CV dropped at the office). Returns id or ['error']. */
function staff_rec_add_applicant(array $session, array $in, ?array $file)
{
    [$v, $error] = staff_rec_applicant_input($in);
    if ($error) {
        return ['error' => $error];
    }
    $jobId = staff_rec_clean($in['job_id'] ?? '', 64);
    if ($jobId && !staff_value('SELECT 1 FROM rec_jobs WHERE id = ?', [$jobId])) {
        return ['error' => 'Choose a job from the list, or the talent pool.'];
    }
    $cv = null;
    if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $cv = staff_store_upload($file, STAFF_REC_CV_TYPES, STAFF_REC_CV_MAX);
        if (isset($cv['error'])) {
            return ['error' => 'CV: ' . $cv['error']];
        }
    }
    if ($v['email'] && ($dupe = staff_one("SELECT id, name FROM rec_applicants WHERE email = ? AND stage IN ('" . implode("','", STAFF_REC_ACTIVE) . "') AND COALESCE(job_id, '') = ?", [$v['email'], $jobId ?? '']))) {
        if ($cv) {
            staff_delete_file($cv['stored_name']);
        }
        return ['error' => 'They already applied for this: ' . $dupe['name'] . '. Open them from the list.'];
    }
    $id = staff_uuid();
    $now = staff_now();
    staff_insert('rec_applicants', $v + [
        'id' => $id, 'job_id' => $jobId, 'job_title' => $jobId ? staff_value('SELECT title FROM rec_jobs WHERE id = ?', [$jobId]) : null,
        'details' => null, 'cv_name' => $cv['original_name'] ?? null, 'cv_stored' => $cv['stored_name'] ?? null, 'cv_type' => $cv['mime'] ?? null, 'cv_size' => $cv['size'] ?? null,
        'stage' => 'applied', 'stage_changed_at' => $now, 'furthest' => 'applied', 'owner_id' => isset(staff_rec_recruiters()[$session['user_id']]) ? $session['user_id'] : null,
        'created_by' => $session['user_id'], 'created_at' => $now, 'updated_at' => $now,
    ]);
    staff_audit('recruitment.applicant_added', $session['user_id'], 'rec_applicant', $id, ['source' => $v['source'], 'cv' => (bool) $cv]);
    return $id;
}

/** Change contact details. */
function staff_rec_save_applicant(array $session, array $a, array $in): ?string
{
    [$v, $error] = staff_rec_applicant_input($in + ['source' => $a['source']]);
    if ($error) {
        return $error;
    }
    staff_run('UPDATE rec_applicants SET name = ?, email = ?, phone = ?, whatsapp = ?, location = ?, roles_wanted = ?, summary = ?, source = ?, source_note = ?, updated_at = ? WHERE id = ?', [
        $v['name'], $v['email'], $v['phone'], $v['whatsapp'], $v['location'], $v['roles_wanted'], $v['summary'], $v['source'], $v['source_note'], staff_now(), $a['id'],
    ]);
    staff_audit('recruitment.applicant_saved', $session['user_id'], 'rec_applicant', $a['id']);
    return null;
}

/**
 * A website job application or talent-pool sign-up becomes an applicant. The CV file is shared with
 * the submission (deleted together). Returns the applicant id.
 */
function staff_rec_from_submission(string $submissionId): ?string
{
    $s = staff_one('SELECT * FROM website_submissions WHERE id = ?', [$submissionId]);
    if (!$s || $s['area'] !== 'recruitment') {
        return null;
    }
    if ($s['applicant_id']) {
        return $s['applicant_id'];
    }
    $fields = json_decode((string) $s['fields'], true) ?: [];
    $data = json_decode((string) $s['data'], true) ?: [];
    $field = function (string $key) use ($fields): ?string {
        foreach ($fields as $f) {
            if (($f['key'] ?? '') === $key && trim((string) $f['value']) !== '') {
                return trim((string) $f['value']);
            }
        }
        return null;
    };
    $jobTitle = null;
    if ($s['form'] === 'career') {
        $jobTitle = is_string($data['job'] ?? null) ? trim($data['job']) : $field('job');
        if ($jobTitle === 'General application (talent pool)') {
            $jobTitle = null;
        }
    }
    $jobId = staff_rec_job_by_title($jobTitle);
    $location = implode(', ', array_filter([$field('area'), $field('state')]));
    $id = staff_uuid();
    $now = staff_now();
    staff_insert('rec_applicants', [
        'id' => $id, 'job_id' => $jobId, 'job_title' => $jobTitle ? mb_substr($jobTitle, 0, 160) : null, 'submission_id' => $s['id'],
        'source' => 'website', 'source_note' => null,
        'name' => $s['name'] ?: ($s['email'] ?: 'Applicant'), 'email' => $s['email'], 'phone' => $s['phone'], 'whatsapp' => $s['whatsapp'],
        'location' => $location !== '' ? mb_substr($location, 0, 160) : null, 'roles_wanted' => $field('roles') ? mb_substr((string) $field('roles'), 0, 300) : null,
        'summary' => $s['summary'], 'details' => $s['fields'],
        'cv_name' => $s['file_name'], 'cv_stored' => $s['file_stored'], 'cv_type' => $s['file_type'], 'cv_size' => $s['file_size'],
        'stage' => 'applied', 'stage_changed_at' => $now, 'furthest' => 'applied', 'owner_id' => $jobId ? staff_value('SELECT owner_id FROM rec_jobs WHERE id = ?', [$jobId]) : null,
        'consent_at' => $s['consent_at'], 'created_by' => null, 'created_at' => $s['submitted_at'] ?: $now, 'updated_at' => $now,
    ]);
    if ($s['notes']) {
        staff_rec_add_note($id, 'note', $s['notes'], null);
    }
    staff_run("UPDATE website_submissions SET applicant_id = ?, status = 'done', updated_at = ? WHERE id = ?", [$id, $now, $s['id']]);
    return $id;
}

/** Move along the early stages by hand. Offers and hiring have their own steps. */
function staff_rec_move(array $session, string $id, string $stage): ?string
{
    $a = staff_rec_applicant($id);
    if (!$a) {
        return 'That applicant is no longer here.';
    }
    if (!in_array($a['stage'], STAFF_REC_ACTIVE, true)) {
        return 'Reopen them first.';
    }
    if (!in_array($stage, ['applied', 'screened', 'interview', 'demo'], true)) {
        return $stage === 'offer' ? 'Use “Make an offer” to send one.' : 'Choose a stage.';
    }
    if ($a['stage'] === 'offer' && $a['offer'] && in_array($a['offer']['status'], ['sent', 'accepted'], true)) {
        return 'Withdraw the offer first.';
    }
    staff_rec_set_stage($id, $stage, $session['user_id']);
    staff_audit('recruitment.stage', $session['user_id'], 'rec_applicant', $id, ['stage' => $stage]);
    return null;
}

/** Not taken: booked interviews are cancelled, an open offer withdrawn; optionally a polite email. */
function staff_rec_reject(array $session, string $id, string $reason, bool $email): ?string
{
    $a = staff_rec_applicant($id);
    if (!$a) {
        return 'That applicant is no longer here.';
    }
    if (!in_array($a['stage'], STAFF_REC_ACTIVE, true)) {
        return 'They are not in progress.';
    }
    $reason = staff_rec_clean($reason, 300);
    if (!$reason) {
        return 'Say briefly why (only staff see this).';
    }
    staff_run("UPDATE rec_interviews SET status = 'cancelled', updated_at = ? WHERE applicant_id = ? AND status = 'booked'", [staff_now(), $id]);
    staff_run("UPDATE rec_offers SET status = 'withdrawn', decided_at = ?, updated_at = ? WHERE applicant_id = ? AND status IN ('sent', 'accepted')", [staff_now(), staff_now(), $id]);
    staff_rec_set_stage($id, 'not_taken', $session['user_id'], $reason);
    if ($email && $a['email']) {
        staff_mail($a['email'], 'Your application to HLTS', staff_rec_email_regret($a));
        staff_rec_add_note($id, 'email', 'Sent the “not this time” email.', $session['user_id']);
    }
    staff_audit('recruitment.not_taken', $session['user_id'], 'rec_applicant', $id, ['emailed' => $email && $a['email']]);
    return null;
}

function staff_rec_withdraw(array $session, string $id, string $reason): ?string
{
    $a = staff_rec_applicant($id);
    if (!$a || !in_array($a['stage'], STAFF_REC_ACTIVE, true)) {
        return 'They are not in progress.';
    }
    staff_run("UPDATE rec_interviews SET status = 'cancelled', updated_at = ? WHERE applicant_id = ? AND status = 'booked'", [staff_now(), $id]);
    staff_run("UPDATE rec_offers SET status = 'withdrawn', decided_at = ?, updated_at = ? WHERE applicant_id = ? AND status IN ('sent', 'accepted')", [staff_now(), staff_now(), $id]);
    staff_rec_set_stage($id, 'withdrawn', $session['user_id'], staff_rec_clean($reason, 300) ?? 'Withdrew');
    staff_audit('recruitment.withdrawn', $session['user_id'], 'rec_applicant', $id);
    return null;
}

/** Back into the process (before their details are deleted). */
function staff_rec_reopen(array $session, string $id): ?string
{
    $a = staff_rec_applicant($id);
    if (!$a || !in_array($a['stage'], ['not_taken', 'withdrawn'], true)) {
        return 'Only applicants who were not taken or withdrew can be reopened.';
    }
    $back = $a['furthest'];
    if (in_array($back, ['offer', 'hired'], true)) {
        $back = staff_value("SELECT 1 FROM rec_interviews WHERE applicant_id = ? AND kind = 'demo' AND status <> 'cancelled'", [$id]) ? 'demo' : 'interview';
    }
    staff_run('UPDATE rec_applicants SET reason = NULL, decided_at = NULL WHERE id = ?', [$id]);
    staff_rec_set_stage($id, $back, $session['user_id']);
    staff_audit('recruitment.reopened', $session['user_id'], 'rec_applicant', $id);
    return null;
}

/** Consider someone for a different job, or put them in the talent pool ('' job). */
function staff_rec_assign(array $session, string $id, string $jobId): ?string
{
    $a = staff_rec_applicant($id);
    if (!$a || !in_array($a['stage'], STAFF_REC_ACTIVE, true)) {
        return 'They are not in progress.';
    }
    if ($a['stage'] === 'offer') {
        return 'They have an offer for this role. Withdraw it first.';
    }
    if ($jobId === '') {
        staff_run('UPDATE rec_applicants SET job_id = NULL, job_title = NULL, updated_at = ? WHERE id = ?', [staff_now(), $id]);
        staff_rec_add_note($id, 'stage', 'Moved to the talent pool (was: ' . $a['role'] . ').', $session['user_id']);
    } else {
        $j = staff_rec_job($jobId);
        if (!$j || $j['status'] === 'closed') {
            return 'Choose an open job.';
        }
        staff_run('UPDATE rec_applicants SET job_id = ?, job_title = ?, owner_id = COALESCE(owner_id, ?), updated_at = ? WHERE id = ?', [$jobId, $j['title'], $j['owner_id'], staff_now(), $id]);
        staff_rec_add_note($id, 'stage', 'Now considered for ' . $j['title'] . ($a['role'] !== 'Talent pool' ? ' (was: ' . $a['role'] . ')' : ' (from the talent pool)') . '.', $session['user_id']);
    }
    staff_audit('recruitment.assigned', $session['user_id'], 'rec_applicant', $id, ['job' => $jobId ?: null]);
    return null;
}

function staff_rec_set_owner(array $session, string $id, string $ownerId): ?string
{
    if ($ownerId !== '' && !isset(staff_rec_recruiters()[$ownerId])) {
        return 'Choose someone from the list.';
    }
    staff_run('UPDATE rec_applicants SET owner_id = ?, updated_at = ? WHERE id = ?', [$ownerId ?: null, staff_now(), $id]);
    return null;
}

function staff_rec_note(array $session, string $id, string $kind, string $body): ?string
{
    if (!isset(STAFF_REC_NOTE_KINDS[$kind])) {
        return 'Choose what kind of note.';
    }
    $body = staff_rec_clean($body, 1000);
    if (!$body) {
        return 'Write the note.';
    }
    staff_rec_add_note($id, $kind, $body, $session['user_id']);
    return null;
}

// ---- Interviews and demo lessons ----------------------------------------------------------------------

/** Filters: applicant, from/to (UTC), status, panel (user id). Each with its panel and marks. */
function staff_rec_interviews(array $f = []): array
{
    $where = ['1 = 1'];
    $params = [];
    foreach (['applicant' => 'i.applicant_id = ?', 'from' => 'i.starts_at >= ?', 'to' => 'i.starts_at < ?', 'status' => 'i.status = ?'] as $k => $sql) {
        if (($f[$k] ?? '') !== '') {
            $where[] = $sql;
            $params[] = $f[$k];
        }
    }
    if (($f['panel'] ?? '') !== '') {
        $where[] = 'EXISTS (SELECT 1 FROM rec_panel p WHERE p.interview_id = i.id AND p.user_id = ?)';
        $params[] = $f['panel'];
    }
    $order = !empty($f['latest']) ? 'i.starts_at DESC' : 'i.starts_at';
    $rows = staff_all('SELECT i.*, a.name AS applicant_name, a.stage AS applicant_stage, a.job_id, a.job_title, j.title AS job_name
        FROM rec_interviews i JOIN rec_applicants a ON a.id = i.applicant_id LEFT JOIN rec_jobs j ON j.id = a.job_id
        WHERE ' . implode(' AND ', $where) . " ORDER BY $order LIMIT 300", $params);
    if (!$rows) {
        return [];
    }
    $ids = array_column($rows, 'id');
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $panel = [];
    foreach (staff_all("SELECT p.*, u.name FROM rec_panel p JOIN users u ON u.id = p.user_id WHERE p.interview_id IN ($marks) ORDER BY u.name", $ids) as $p) {
        $panel[$p['interview_id']][] = $p;
    }
    foreach ($rows as &$r) {
        $r['role'] = staff_rec_role($r);
        $r['panel'] = $panel[$r['id']] ?? [];
        $scored = array_filter($r['panel'], fn ($p) => $p['score'] !== null);
        $r['score'] = $scored ? round(array_sum(array_map(fn ($p) => (float) $p['score'], $scored)) / count($scored), 1) : null;
        $r['scored'] = count($scored);
    }
    return $rows;
}

function staff_rec_interview(string $id): ?array
{
    $rows = staff_rec_interviews(['applicant' => (string) staff_value('SELECT applicant_id FROM rec_interviews WHERE id = ?', [$id])]);
    foreach ($rows as $r) {
        if ($r['id'] === $id) {
            return $r;
        }
    }
    return null;
}

/** True when this person is on the interview's panel. */
function staff_rec_on_panel(array $interview, string $userId): bool
{
    return in_array($userId, array_column($interview['panel'], 'user_id'), true);
}

/**
 * Book a phone screen, interview or demo lesson with a panel. Moves the applicant on (interview or
 * demo), tells the panel, and can email the applicant. Returns the interview id or ['error'].
 */
function staff_rec_book(array $session, string $applicantId, array $in)
{
    $a = staff_rec_applicant($applicantId);
    if (!$a || !in_array($a['stage'], STAFF_REC_ACTIVE, true)) {
        return ['error' => 'They are not in progress.'];
    }
    $kind = (string) ($in['kind'] ?? '');
    if (!isset(STAFF_REC_KINDS[$kind])) {
        return ['error' => 'Choose phone screen, interview or demo lesson.'];
    }
    $starts = staff_rec_utc((string) ($in['date'] ?? ''), (string) ($in['time'] ?? ''));
    if (!$starts) {
        return ['error' => 'Choose the date and time.'];
    }
    if ($starts < staff_now(-86400)) {
        return ['error' => 'That date has passed.'];
    }
    $minutes = (int) ($in['minutes'] ?? 45);
    if ($minutes < 10 || $minutes > 240) {
        return ['error' => 'Length must be between 10 and 240 minutes.'];
    }
    $place = staff_rec_clean($in['place'] ?? '', 200);
    if (!$place) {
        return ['error' => $kind === 'phone' ? 'Say who calls whom, e.g. “We call them”.' : 'Say where: the office, a school, or “Video call” with the link.'];
    }
    $choices = staff_rec_panel_choices();
    $panel = array_values(array_unique(array_filter(array_map('strval', (array) ($in['panel'] ?? [])), fn ($u) => isset($choices[$u]))));
    if (!$panel) {
        return ['error' => 'Choose at least one person for the panel.'];
    }
    if (count($panel) > 6) {
        return ['error' => 'Keep the panel to six people or fewer.'];
    }
    $id = staff_uuid();
    $now = staff_now();
    staff_insert('rec_interviews', [
        'id' => $id, 'applicant_id' => $applicantId, 'kind' => $kind, 'starts_at' => $starts, 'minutes' => $minutes, 'place' => $place,
        'topic' => staff_rec_clean($in['topic'] ?? '', 200), 'status' => 'booked', 'note' => null, 'created_by' => $session['user_id'],
        'created_at' => $now, 'updated_at' => $now,
    ]);
    foreach ($panel as $u) {
        staff_insert('rec_panel', ['id' => staff_uuid(), 'interview_id' => $id, 'user_id' => $u, 'score' => null, 'comment' => null, 'scored_at' => null, 'created_at' => $now]);
    }
    $order = array_flip(STAFF_REC_ACTIVE);
    $to = $kind === 'demo' ? 'demo' : ($kind === 'interview' ? 'interview' : 'screened');
    if ($a['stage'] !== 'offer' && $order[$to] > $order[$a['stage']]) {
        staff_rec_set_stage($applicantId, $to, $session['user_id']);
    }
    $what = STAFF_REC_KINDS[$kind] . ' with ' . $a['name'];
    staff_rec_add_note($applicantId, 'note', STAFF_REC_KINDS[$kind] . ' booked for ' . staff_when($starts, 'D j M Y, H:i') . ' (' . $place . ').', $session['user_id']);
    staff_notify(array_values(array_diff($panel, [$session['user_id']])), 'You’re on a panel: ' . $what, staff_rec_when($starts) . ' · ' . $place . ' · for ' . $a['role'], '/recruitment/interviews/' . $id);
    if (!empty($in['email_applicant']) && $a['email']) {
        staff_mail($a['email'], STAFF_REC_KINDS[$kind] . ' with HLTS: ' . staff_when($starts, 'D j M, H:i'), staff_rec_email_invite($a, $kind, $starts, $minutes, $place, staff_rec_clean($in['topic'] ?? '', 200)));
        staff_rec_add_note($applicantId, 'email', 'Emailed them the time and place.', $session['user_id']);
    }
    staff_audit('recruitment.booked', $session['user_id'], 'rec_interview', $id, ['kind' => $kind, 'panel' => count($panel)]);
    return $id;
}

/** Record how it went: done, did not come, or cancelled. */
function staff_rec_interview_status(array $session, string $id, string $status, string $note): ?string
{
    $i = staff_rec_interview($id);
    if (!$i) {
        return 'That interview is no longer here.';
    }
    if (!isset(STAFF_REC_INTERVIEW_STATUS[$status]) || $status === 'booked') {
        return 'Choose done, did not come or cancelled.';
    }
    if ($status === 'done' && $i['starts_at'] > staff_now()) {
        return 'It hasn’t happened yet.';
    }
    staff_run('UPDATE rec_interviews SET status = ?, note = ?, updated_at = ? WHERE id = ?', [$status, staff_rec_clean($note, 500) ?? $i['note'], staff_now(), $id]);
    staff_rec_add_note($i['applicant_id'], 'note', STAFF_REC_KINDS[$i['kind']] . ' on ' . staff_when($i['starts_at'], 'j M') . ': ' . strtolower(STAFF_REC_INTERVIEW_STATUS[$status]) . '.' . (staff_rec_clean($note, 500) ? ' ' . trim($note) : ''), $session['user_id']);
    if ($status === 'done') {
        $waiting = array_values(array_filter($i['panel'], fn ($p) => $p['score'] === null && $p['user_id'] !== $session['user_id']));
        staff_notify(array_column($waiting, 'user_id'), 'Give your mark: ' . $i['applicant_name'], STAFF_REC_KINDS[$i['kind']] . ' for ' . $i['role'], '/recruitment/interviews/' . $id);
    }
    staff_audit('recruitment.interview_status', $session['user_id'], 'rec_interview', $id, ['status' => $status]);
    return null;
}

/** A panel member's own mark, 1 to 5 in halves, with a comment. Only they can give or change it. */
function staff_rec_score(array $session, string $interviewId, string $score, string $comment): ?string
{
    $i = staff_rec_interview($interviewId);
    if (!$i || !staff_rec_on_panel($i, $session['user_id'])) {
        return 'Only the panel can mark this.';
    }
    if ($i['status'] === 'cancelled' || $i['status'] === 'missed') {
        return 'It didn’t take place.';
    }
    if ($i['starts_at'] > staff_now()) {
        return 'You can mark it once it has started.';
    }
    $n = is_numeric($score) ? (float) $score : 0.0;
    if ($n < 1 || $n > 5 || fmod($n * 2, 1.0) !== 0.0) {
        return 'Give a mark from 1 to 5.';
    }
    $comment = staff_rec_clean($comment, 1000);
    if (!$comment) {
        return 'Add a short comment to explain the mark.';
    }
    staff_run('UPDATE rec_panel SET score = ?, comment = ?, scored_at = ? WHERE interview_id = ? AND user_id = ?', [$n, $comment, staff_now(), $interviewId, $session['user_id']]);
    if ($i['status'] === 'booked') {
        staff_run("UPDATE rec_interviews SET status = 'done', updated_at = ? WHERE id = ?", [staff_now(), $interviewId]);
    }
    staff_audit('recruitment.scored', $session['user_id'], 'rec_interview', $interviewId);
    return null;
}

/** For a panel member: what's coming up and what still needs their mark. */
function staff_rec_my_interviews(string $userId): array
{
    $rows = staff_rec_interviews(['panel' => $userId, 'from' => staff_now(-60 * 86400)]);
    $out = ['upcoming' => [], 'to_mark' => []];
    $now = staff_now();
    foreach ($rows as $r) {
        $mine = current(array_filter($r['panel'], fn ($p) => $p['user_id'] === $userId));
        if ($r['status'] === 'booked' && $r['starts_at'] > $now) {
            $out['upcoming'][] = $r;
        } elseif (in_array($r['status'], ['booked', 'done'], true) && $mine && $mine['score'] === null && $r['starts_at'] <= $now) {
            $out['to_mark'][] = $r;
        }
    }
    return $out;
}

// ---- Offers ---------------------------------------------------------------------------------------------

/** Make an offer: any earlier open offer is withdrawn. Returns the offer id or ['error']. */
function staff_rec_make_offer(array $session, string $applicantId, array $in)
{
    $a = staff_rec_applicant($applicantId);
    if (!$a || !in_array($a['stage'], STAFF_REC_ACTIVE, true)) {
        return ['error' => 'They are not in progress.'];
    }
    $position = staff_rec_clean($in['position'] ?? '', 120);
    if (!$position) {
        return ['error' => 'Say what position you’re offering.'];
    }
    $salary = null;
    if (trim((string) ($in['salary'] ?? '')) !== '') {
        $salary = staff_parse_naira((string) $in['salary']);
        if ($salary === null || $salary <= 0) {
            return ['error' => 'Enter the monthly salary as a number, e.g. 120000.'];
        }
    }
    $start = staff_parse_date($in['start_date'] ?? null);
    if (trim((string) ($in['start_date'] ?? '')) !== '' && !$start) {
        return ['error' => 'Enter the start date as a date.'];
    }
    $expires = staff_parse_date($in['expires_on'] ?? null) ?? date('Y-m-d', strtotime(staff_fin_today() . ' +' . STAFF_REC_OFFER_DAYS . ' days'));
    if ($expires < staff_fin_today()) {
        return ['error' => 'The answer-by date has passed.'];
    }
    staff_run("UPDATE rec_offers SET status = 'withdrawn', decided_at = ?, updated_at = ? WHERE applicant_id = ? AND status IN ('sent', 'accepted')", [staff_now(), staff_now(), $applicantId]);
    $id = staff_uuid();
    staff_insert('rec_offers', [
        'id' => $id, 'applicant_id' => $applicantId, 'position' => $position, 'department' => staff_rec_clean($in['department'] ?? '', 120),
        'salary_kobo' => $salary, 'start_date' => $start, 'expires_on' => $expires, 'terms' => staff_rec_clean($in['terms'] ?? '', 1000),
        'status' => 'sent', 'created_by' => $session['user_id'], 'created_at' => staff_now(), 'updated_at' => staff_now(),
    ]);
    staff_rec_set_stage($applicantId, 'offer', $session['user_id']);
    staff_rec_add_note($applicantId, 'note', 'Offer made: ' . $position . ($start ? ', starting ' . date('j M Y', strtotime($start)) : '') . '. Answer by ' . date('j M Y', strtotime($expires)) . '.', $session['user_id']);
    if (!empty($in['email_applicant']) && $a['email']) {
        staff_mail($a['email'], 'Job offer from HLTS: ' . $position, staff_rec_email_offer($a, $position, $salary, $start, $expires, staff_rec_clean($in['terms'] ?? '', 1000)));
        staff_rec_add_note($applicantId, 'email', 'Emailed them the offer.', $session['user_id']);
    }
    staff_audit('recruitment.offer', $session['user_id'], 'rec_offer', $id, ['applicant' => $applicantId]);
    return $id;
}

/** Their answer: accepted, declined; or we withdraw it. */
function staff_rec_offer_answer(array $session, string $offerId, string $answer, string $note = ''): ?string
{
    $o = staff_one('SELECT * FROM rec_offers WHERE id = ?', [$offerId]);
    if (!$o) {
        return 'That offer is no longer here.';
    }
    if (!in_array($answer, ['accepted', 'declined', 'withdrawn'], true)) {
        return 'Choose accepted, declined or withdrawn.';
    }
    $allowed = $answer === 'withdrawn' ? ['sent', 'accepted'] : ['sent', 'expired'];
    if (!in_array($o['status'], $allowed, true)) {
        return 'This offer is already ' . strtolower(STAFF_REC_OFFER_STATUS[$o['status']]) . '.';
    }
    $a = staff_rec_applicant($o['applicant_id']);
    if ($a['stage'] === 'hired') {
        return 'They’re already hired.';
    }
    staff_run('UPDATE rec_offers SET status = ?, decided_at = ?, updated_at = ? WHERE id = ?', [$answer, staff_now(), staff_now(), $offerId]);
    $note = staff_rec_clean($note, 300);
    if ($answer === 'declined') {
        staff_rec_set_stage($o['applicant_id'], 'withdrawn', $session['user_id'], 'Declined the offer' . ($note ? ': ' . $note : ''));
    } elseif ($answer === 'withdrawn') {
        staff_rec_add_note($o['applicant_id'], 'note', 'Offer withdrawn.' . ($note ? ' ' . $note : ''), $session['user_id']);
        $hadDemo = staff_value("SELECT 1 FROM rec_interviews WHERE applicant_id = ? AND kind = 'demo' AND status <> 'cancelled'", [$o['applicant_id']]);
        staff_rec_set_stage($o['applicant_id'], $hadDemo ? 'demo' : 'interview', $session['user_id']);
    } else {
        staff_rec_add_note($o['applicant_id'], 'note', 'Offer accepted.' . ($note ? ' ' . $note : ''), $session['user_id']);
    }
    staff_audit('recruitment.offer_' . $answer, $session['user_id'], 'rec_offer', $offerId);
    return null;
}

/** Offers that are out or accepted, soonest to expire first. */
function staff_rec_open_offers(): array
{
    return staff_all("SELECT o.*, a.name AS applicant_name, a.job_title, j.title AS job_name FROM rec_offers o
        JOIN rec_applicants a ON a.id = o.applicant_id LEFT JOIN rec_jobs j ON j.id = a.job_id
        WHERE o.status IN ('sent', 'accepted') AND a.stage = 'offer' ORDER BY o.status = 'accepted' DESC, o.expires_on");
}

// ---- Hiring and onboarding ------------------------------------------------------------------------------

/**
 * Accepted offer → a staff record in HR with their details, start date and (for those allowed) salary;
 * the CV is filed under their documents. The job closes itself when every place is filled.
 * Returns the employee id or ['error'].
 */
function staff_rec_hire(array $session, string $applicantId, array $in)
{
    $a = staff_rec_applicant($applicantId);
    if (!$a) {
        return ['error' => 'That applicant is no longer here.'];
    }
    if ($a['stage'] === 'hired') {
        return ['error' => 'They’re already hired.'];
    }
    $offer = $a['offer'];
    if ($a['stage'] !== 'offer' || !$offer || $offer['status'] !== 'accepted') {
        return ['error' => 'Record that they accepted the offer first.'];
    }
    if (!staff_can($session['roles'], 'employees.write')) {
        return ['error' => 'Ask HR to add them as staff.'];
    }
    $canSalary = staff_can($session['roles'], 'employees.salary.write');
    $form = [
        'full_name' => $in['full_name'] ?? $a['name'], 'email' => $in['email'] ?? $a['email'], 'phone' => $in['phone'] ?? ($a['phone'] ?: $a['whatsapp']),
        'department' => $in['department'] ?? $offer['department'], 'position' => $in['position'] ?? $offer['position'],
        'hire_date' => $in['hire_date'] ?? $offer['start_date'], 'notes' => 'Hired through Recruitment' . ($a['role'] !== 'Talent pool' ? ' for ' . $a['role'] : '') . '.',
        'salary' => $offer['salary_kobo'] ? (string) ($offer['salary_kobo'] / 100) : '',
    ];
    if (!trim((string) $form['email'])) {
        return ['error' => 'Add their email address first. They need it to sign in.'];
    }
    [$values, $error] = staff_employee_input($form, $canSalary);
    if ($error) {
        return ['error' => $error];
    }
    $employeeId = staff_create_employee($values, $session);
    // Their CV goes on file, already reviewed.
    if ($a['cv_stored'] && is_file(staff_files_dir() . '/' . $a['cv_stored'])) {
        $copy = bin2hex(random_bytes(16)) . '.bin';
        if (@copy(staff_files_dir() . '/' . $a['cv_stored'], staff_files_dir() . '/' . $copy)) {
            staff_insert('employee_documents', [
                'id' => staff_uuid(), 'employee_id' => $employeeId, 'title' => 'CV / résumé', 'kind' => 'cv', 'stored_name' => $copy,
                'content_type' => $a['cv_type'], 'size_bytes' => $a['cv_size'], 'expires_on' => null, 'status' => 'approved', 'review_note' => null,
                'reviewed_by' => $session['user_id'], 'reviewed_at' => staff_now(), 'uploaded_by' => $session['user_id'], 'created_at' => staff_now(), 'deleted_at' => null,
            ]);
        }
    }
    staff_run('UPDATE rec_applicants SET employee_id = ?, hired_at = ?, updated_at = ? WHERE id = ?', [$employeeId, staff_now(), staff_now(), $applicantId]);
    staff_rec_set_stage($applicantId, 'hired', $session['user_id']);
    // The signed offer letter counts once they've accepted in writing; HR ticks it.
    $e = staff_employee($employeeId);
    staff_rec_add_note($applicantId, 'note', 'Added as staff: ' . $e['employee_code'] . '.', $session['user_id']);
    if (!$canSalary && $offer['salary_kobo']) {
        staff_notify(staff_users_with_roles(['finance_officer']), 'Set the salary for ' . $e['full_name'], 'New staff from Recruitment. The offer was ' . staff_naira((int) $offer['salary_kobo']) . ' a month.', '/hr/' . $employeeId);
    }
    if ($a['job_id']) {
        $job = staff_rec_job($a['job_id']);
        if ($job && $job['status'] !== 'closed' && $job['counts']['hired'] >= (int) $job['openings']) {
            staff_run("UPDATE rec_jobs SET status = 'closed', closed_at = ?, updated_at = ? WHERE id = ?", [staff_now(), staff_now(), $job['id']]);
            staff_notify(array_values(array_filter([$job['owner_id']])), 'Filled: ' . $job['title'], 'Every place is filled, so the opening is closed and off the website.', '/recruitment/jobs/' . $job['id']);
        }
    }
    staff_audit('recruitment.hired', $session['user_id'], 'rec_applicant', $applicantId, ['employee' => $employeeId]);
    return $employeeId;
}

/** The checklist for a hired applicant: [key => ['label', 'done' => bool, 'auto' => bool, 'at']]. */
function staff_rec_onboarding(array $a): array
{
    $ticked = array_column(staff_all('SELECT item, done_at FROM rec_onboarding WHERE applicant_id = ?', [$a['id']]), 'done_at', 'item');
    $e = $a['employee_id'] ? staff_employee($a['employee_id']) : null;
    $out = [];
    foreach (STAFF_REC_ONBOARDING as $key => [$label, $auto]) {
        $done = match ($key) {
            'bank' => $e && $e['bank_verified_at'] ? $e['bank_verified_at'] : null,
            'account' => $e && $e['user_id'] ? ($ticked[$key] ?? $e['updated_at']) : null,
            default => $ticked[$key] ?? null,
        };
        $out[$key] = ['label' => $label, 'done' => (bool) $done, 'auto' => $auto, 'at' => $done];
    }
    return $out;
}

/** Tick or untick a hand-ticked onboarding item. When all are done, they're onboarded. */
function staff_rec_tick(array $session, string $applicantId, string $item, bool $done): ?string
{
    $a = staff_rec_applicant($applicantId);
    if (!$a || $a['stage'] !== 'hired') {
        return 'Only hired applicants have onboarding.';
    }
    if (!isset(STAFF_REC_ONBOARDING[$item]) || STAFF_REC_ONBOARDING[$item][1]) {
        return 'That item ticks itself from their staff record.';
    }
    if ($done) {
        if (!staff_value('SELECT 1 FROM rec_onboarding WHERE applicant_id = ? AND item = ?', [$applicantId, $item])) {
            staff_insert('rec_onboarding', ['id' => staff_uuid(), 'applicant_id' => $applicantId, 'item' => $item, 'done_by' => $session['user_id'], 'done_at' => staff_now()]);
        }
    } else {
        staff_run('DELETE FROM rec_onboarding WHERE applicant_id = ? AND item = ?', [$applicantId, $item]);
    }
    staff_rec_check_onboarded($applicantId);
    staff_audit('recruitment.onboarding', $session['user_id'], 'rec_applicant', $applicantId, ['item' => $item, 'done' => $done]);
    return null;
}

/** Mark onboarded when every item is done (or not, if one is unticked). Returns true when complete. */
function staff_rec_check_onboarded(string $applicantId): bool
{
    $a = staff_one('SELECT * FROM rec_applicants WHERE id = ?', [$applicantId]);
    if (!$a || $a['stage'] !== 'hired') {
        return false;
    }
    $all = !in_array(false, array_column(staff_rec_onboarding($a), 'done'), true);
    if ($all && !$a['onboarded_at']) {
        staff_run('UPDATE rec_applicants SET onboarded_at = ?, updated_at = ? WHERE id = ?', [staff_now(), staff_now(), $applicantId]);
        staff_rec_add_note($applicantId, 'note', 'Onboarding complete.', null);
        staff_notify(staff_users_with_roles(['ceo', 'welfare_hr']), 'Onboarding complete: ' . $a['name'], 'They are fully set up as staff.', '/hr/' . $a['employee_id']);
    } elseif (!$all && $a['onboarded_at']) {
        staff_run('UPDATE rec_applicants SET onboarded_at = NULL, updated_at = ? WHERE id = ?', [staff_now(), $applicantId]);
    }
    return $all;
}

/** Hired people still being onboarded, with their checklists. */
function staff_rec_onboarding_list(): array
{
    $rows = staff_all("SELECT a.*, j.title AS job_name FROM rec_applicants a LEFT JOIN rec_jobs j ON j.id = a.job_id
        WHERE a.stage = 'hired' AND a.onboarded_at IS NULL ORDER BY a.hired_at");
    foreach ($rows as &$r) {
        if (staff_rec_check_onboarded($r['id'])) {
            $r['onboarded_at'] = staff_now();
        }
        $r['role'] = staff_rec_role($r);
        $r['checklist'] = staff_rec_onboarding($r);
        $r['done'] = count(array_filter(array_column($r['checklist'], 'done')));
    }
    return array_values(array_filter($rows, fn ($r) => !$r['onboarded_at']));
}

// ---- Overview -------------------------------------------------------------------------------------------

/** Since when "this term" counts: the current term's start, else 1 January. */
function staff_rec_since(): string
{
    $today = staff_fin_today();
    $term = staff_one('SELECT * FROM academic_terms WHERE start_date <= ? ORDER BY start_date DESC LIMIT 1', [$today]);
    return $term['start_date'] ?? substr($today, 0, 4) . '-01-01';
}

function staff_rec_overview(): array
{
    $today = staff_fin_today();
    $since = staff_rec_since();
    $sinceUtc = staff_rec_day_range($since)[0];
    [$dayStart, $dayEnd] = staff_rec_day_range();
    $weekStart = date('Y-m-d', strtotime('monday this week', strtotime($today)));
    [$weekFrom] = staff_rec_day_range($weekStart);
    [$weekTo] = staff_rec_day_range(date('Y-m-d', strtotime($weekStart . ' +7 days')));
    $jobs = staff_all("SELECT team, COUNT(*) AS n FROM rec_jobs WHERE status = 'open' GROUP BY team");
    $byTeam = array_map('intval', array_column($jobs, 'n', 'team'));
    $active = "'" . implode("','", STAFF_REC_ACTIVE) . "'";
    $demo = staff_all("SELECT i.id FROM rec_interviews i JOIN rec_applicants a ON a.id = i.applicant_id WHERE i.kind = 'demo' AND i.status IN ('booked', 'done') AND a.stage IN ($active)");
    $demoIds = array_column($demo, 'id');
    $reviewers = $demoIds ? (int) staff_value('SELECT COUNT(DISTINCT user_id) FROM rec_panel WHERE score IS NOT NULL AND interview_id IN (' . implode(',', array_fill(0, count($demoIds), '?')) . ')', $demoIds) : 0;
    $offers = staff_rec_open_offers();
    $friday = date('Y-m-d', strtotime($weekStart . ' +4 days'));
    $hired = staff_all('SELECT created_at, hired_at FROM rec_applicants WHERE hired_at >= ?', [$sinceUtc]);
    $days = array_map(fn ($h) => max(0, (int) round((strtotime($h['hired_at']) - strtotime($h['created_at'])) / 86400)), $hired);
    $funnel = [];
    $order = array_flip(STAFF_REC_FUNNEL);
    $reached = staff_all('SELECT furthest, COUNT(*) AS n FROM rec_applicants WHERE created_at >= ? GROUP BY furthest', [$sinceUtc]);
    foreach (STAFF_REC_FUNNEL as $s) {
        $funnel[$s] = 0;
    }
    foreach ($reached as $r) {
        foreach (STAFF_REC_FUNNEL as $s) {
            if ($order[$s] <= ($order[$r['furthest']] ?? 0)) {
                $funnel[$s] += (int) $r['n'];
            }
        }
    }
    return [
        'since' => $since,
        'open_roles' => array_sum($byTeam), 'open_teaching' => $byTeam['teaching'] ?? 0, 'open_office' => $byTeam['office'] ?? 0,
        'new' => (int) staff_value("SELECT COUNT(*) FROM rec_applicants WHERE stage = 'applied'"),
        'new_week' => (int) staff_value('SELECT COUNT(*) FROM rec_applicants WHERE created_at >= ?', [$weekFrom]),
        'interviews_week' => (int) staff_value("SELECT COUNT(*) FROM rec_interviews WHERE status <> 'cancelled' AND starts_at >= ? AND starts_at < ?", [$weekFrom, $weekTo]),
        'interviews_today' => (int) staff_value("SELECT COUNT(*) FROM rec_interviews WHERE status <> 'cancelled' AND starts_at >= ? AND starts_at < ?", [$dayStart, $dayEnd]),
        'demos' => count($demoIds), 'demo_reviewers' => $reviewers,
        'offers' => count($offers), 'offers_expiring' => count(array_filter($offers, fn ($o) => $o['status'] === 'sent' && $o['expires_on'] <= max($friday, $today))),
        'hired' => count($hired), 'avg_days' => $days ? (int) round(array_sum($days) / count($days)) : null,
        'funnel' => $funnel,
        'today' => staff_rec_interviews(['from' => $dayStart, 'to' => $dayEnd]),
    ];
}

// ---- Daily: reminders, expiries and deletion ------------------------------------------------------------

/**
 * Once a day: the panel is reminded of today's interviews, offers past their date expire (the owner is
 * told), and applicants not taken or withdrawn more than 30 days ago are deleted with their CVs.
 */
function staff_rec_daily(?string $today = null): array
{
    $today = $today ?? staff_fin_today();
    [$from, $to] = staff_rec_day_range($today);
    $reminded = 0;
    foreach (staff_rec_interviews(['from' => $from, 'to' => $to, 'status' => 'booked']) as $i) {
        if (!staff_run('UPDATE rec_interviews SET reminded_at = ? WHERE id = ? AND reminded_at IS NULL', [staff_now(), $i['id']])) {
            continue;
        }
        staff_notify(array_column($i['panel'], 'user_id'), 'Today: ' . strtolower(STAFF_REC_KINDS[$i['kind']]) . ' with ' . $i['applicant_name'], staff_when($i['starts_at'], 'H:i') . ' · ' . $i['place'], '/recruitment/interviews/' . $i['id']);
        $reminded++;
    }
    $expired = 0;
    foreach (staff_all("SELECT o.*, a.name, a.owner_id FROM rec_offers o JOIN rec_applicants a ON a.id = o.applicant_id WHERE o.status = 'sent' AND o.expires_on < ?", [$today]) as $o) {
        if (!staff_run("UPDATE rec_offers SET status = 'expired', expiry_noted_at = ?, updated_at = ? WHERE id = ? AND status = 'sent'", [staff_now(), staff_now(), $o['id']])) {
            continue;
        }
        $to = $o['owner_id'] ? [$o['owner_id']] : staff_users_with_roles(['welfare_hr']);
        staff_notify(array_values(array_unique(array_merge($to, array_filter([$o['created_by']])))), 'Offer expired: ' . $o['name'], 'No answer by ' . date('j M', strtotime($o['expires_on'])) . '. Call them, make a new offer, or close it.', '/recruitment/applicants/' . $o['applicant_id']);
        $expired++;
    }
    $deleted = staff_rec_purge($today);
    // Hired people whose bank or sign-in was finished in HR: onboarding may now be complete.
    foreach (staff_all("SELECT id FROM rec_applicants WHERE stage = 'hired' AND onboarded_at IS NULL") as $h) {
        staff_rec_check_onboarded($h['id']);
    }
    return ['reminded' => $reminded, 'offers_expired' => $expired, 'deleted' => $deleted];
}

/** Delete applicants not taken or withdrawn before the retention period, with everything about them. */
function staff_rec_purge(?string $today = null): int
{
    $cutoff = date('Y-m-d H:i:s', strtotime(($today ?? staff_fin_today()) . ' 00:00:00 -' . STAFF_REC_RETENTION_DAYS . ' days'));
    $due = staff_all("SELECT id FROM rec_applicants WHERE stage IN ('not_taken', 'withdrawn') AND decided_at IS NOT NULL AND decided_at < ?", [$cutoff]);
    foreach ($due as $r) {
        staff_rec_erase($r['id']);
    }
    if ($due) {
        staff_audit('recruitment.purged', null, 'rec_applicant', null, ['count' => count($due)]);
    }
    return count($due);
}

/** Remove an applicant, their CV, interviews, marks, offers, notes and the website form they sent. */
function staff_rec_erase(string $id): void
{
    $a = staff_one('SELECT * FROM rec_applicants WHERE id = ?', [$id]);
    if (!$a) {
        return;
    }
    $files = array_filter([$a['cv_stored']]);
    if ($a['submission_id']) {
        $s = staff_one('SELECT file_stored FROM website_submissions WHERE id = ?', [$a['submission_id']]);
        if ($s && $s['file_stored']) {
            $files[] = $s['file_stored'];
        }
        staff_run('DELETE FROM website_submissions WHERE id = ?', [$a['submission_id']]);
    }
    foreach (array_unique($files) as $f) {
        staff_delete_file($f);
    }
    $interviews = array_column(staff_all('SELECT id FROM rec_interviews WHERE applicant_id = ?', [$id]), 'id');
    foreach ($interviews as $iid) {
        staff_run('DELETE FROM rec_panel WHERE interview_id = ?', [$iid]);
        staff_run('DELETE FROM notifications WHERE href = ?', ['/recruitment/interviews/' . $iid]);
    }
    foreach (['rec_interviews', 'rec_offers', 'rec_notes', 'rec_onboarding'] as $t) {
        staff_run("DELETE FROM $t WHERE applicant_id = ?", [$id]);
    }
    staff_run('DELETE FROM notifications WHERE href = ?', ['/recruitment/applicants/' . $id]);
    staff_run('DELETE FROM rec_applicants WHERE id = ?', [$id]);
}

/** Delete now, at the person's request or for spam. Hired people are kept (they're staff). */
function staff_rec_delete(array $session, string $id): ?string
{
    $a = staff_one('SELECT stage FROM rec_applicants WHERE id = ?', [$id]);
    if (!$a) {
        return 'That applicant is no longer here.';
    }
    if ($a['stage'] === 'hired') {
        return 'They’re on the staff list now; their record is kept in HR.';
    }
    staff_rec_erase($id);
    staff_audit('recruitment.deleted', $session['user_id'], 'rec_applicant', $id);
    return null;
}

// ---- Emails ---------------------------------------------------------------------------------------------

function staff_rec_first_name(array $a): string
{
    return explode(' ', trim((string) $a['name']))[0] ?: 'there';
}

function staff_rec_email_invite(array $a, string $kind, string $startsUtc, int $minutes, string $place, ?string $topic): string
{
    $what = strtolower(STAFF_REC_KINDS[$kind]);
    $lines = [
        'Dear ' . staff_rec_first_name($a) . ',',
        '',
        'Thank you for applying to HLTS' . ($a['role'] !== 'Talent pool' ? ' for the ' . $a['role'] . ' role' : '') . '. We would like to invite you to a ' . $what . '.',
        '',
        'When: ' . staff_when($startsUtc, 'l j F Y, g:ia') . ' (about ' . $minutes . ' minutes)',
        'Where: ' . $place,
    ];
    if ($topic) {
        $lines[] = ($kind === 'demo' ? 'Lesson: ' : 'Topic: ') . $topic;
    }
    if ($kind === 'demo') {
        $lines[] = '';
        $lines[] = 'Please prepare a short lesson for the class above. Bring a valid ID and copies of your certificates.';
    }
    $lines[] = '';
    $lines[] = 'Please reply to confirm, or let us know if you need another time.';
    $lines[] = '';
    $lines[] = 'HLTS Limited, Human Resources';
    return implode("\n", $lines);
}

function staff_rec_email_regret(array $a): string
{
    return implode("\n", [
        'Dear ' . staff_rec_first_name($a) . ',',
        '',
        'Thank you for your interest in working with HLTS' . ($a['role'] !== 'Talent pool' ? ' and for applying for the ' . $a['role'] . ' role' : '') . '.',
        'After careful thought, we will not be taking your application further at this time.',
        '',
        'As our privacy notice says, your details and CV will be deleted in ' . STAFF_REC_RETENTION_DAYS . ' days. You are welcome to apply again for future openings at hltsltd.com/careers.',
        '',
        'We wish you every success.',
        '',
        'HLTS Limited, Human Resources',
    ]);
}

function staff_rec_email_offer(array $a, string $position, ?int $salary, ?string $start, string $expires, ?string $terms): string
{
    $lines = [
        'Dear ' . staff_rec_first_name($a) . ',',
        '',
        'We are pleased to offer you the position of ' . $position . ' at HLTS Limited.',
        '',
    ];
    if ($salary) {
        $lines[] = 'Monthly salary: ' . staff_naira($salary) . ' (gross, before tax and pension)';
    }
    if ($start) {
        $lines[] = 'Start date: ' . date('l j F Y', strtotime($start));
    }
    if ($terms) {
        $lines[] = '';
        $lines[] = $terms;
    }
    $lines[] = '';
    $lines[] = 'Your offer letter follows for signing. Please reply by ' . date('l j F Y', strtotime($expires)) . ' to accept or decline.';
    $lines[] = '';
    $lines[] = 'HLTS Limited, Human Resources';
    return implode("\n", $lines);
}
