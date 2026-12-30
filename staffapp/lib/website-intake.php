<?php
/**
 * What hltsltd.com sends the staff app: every form (multipart "payload" JSON plus an optional CV
 * "file") and course fees paid on the website. Same format and signing as the old app, so the website
 * only needs its delivery address changed at cutover:
 *   X-HLTS-Timestamp: unix seconds (within 10 minutes)
 *   X-HLTS-Signature: hex HMAC-SHA256 over "timestamp.payload.sha256(file)" with the shared key
 *                     (config app_sync.secret, the key the website signs with).
 *
 * Enquiries become leads in the pipeline; everything is kept as a website submission so nothing is
 * lost; job applications and talent-pool sign-ups become applicants in Recruitment. Resends are
 * recognised and ignored.
 */

declare(strict_types=1);

const STAFF_WEB_FORMS = [
    'candidate' => 'Talent pool (job seeker)', 'career' => 'Job application', 'school' => 'School registration',
    'demo' => 'Demo request', 'quote' => 'Project quote request', 'pricing' => 'School price quote', 'support' => 'IT support request',
    'student' => 'Course registration', 'techmind' => 'TechMind Africa membership', 'newsletter' => 'Newsletter signup', 'contact' => 'Contact message',
];
/** Who acts on each area: [label, roles, permission to open it]. */
const STAFF_WEB_AREAS = [
    'enquiries' => ['Enquiries', ['ceo', 'ops_manager'], 'website.enquiries'],
    'recruitment' => ['Job seekers', ['ceo', 'welfare_hr'], 'website.recruitment'],
    'support' => ['IT support', ['ceo', 'ops_manager'], 'website.enquiries'],
    'community' => ['Courses and community', ['ceo', 'community_leader'], 'website.community'],
    'general' => ['General', ['ceo', 'ops_manager'], 'website.enquiries'],
];
const STAFF_WEB_STATUS = ['new' => 'New', 'done' => 'Dealt with', 'spam' => 'Spam'];
const STAFF_WEB_WINDOW = 600;
const STAFF_WEB_CV_TYPES = ['pdf', 'docx'];
const STAFF_WEB_CV_MAX = 4194304;

function staff_web_secret(): string
{
    return trim((string) (config('staff.website_secret') ?: config('app_sync.secret')));
}

function staff_web_area(string $form, ?string $topic): string
{
    return match ($form) {
        'candidate', 'career' => 'recruitment',
        'school', 'demo', 'quote', 'pricing' => 'enquiries',
        'support' => 'support',
        'student', 'techmind', 'newsletter' => 'community',
        default => in_array($topic, ['school', 'digital'], true) ? 'enquiries' : (in_array($topic, ['course', 'community'], true) ? 'community' : 'general'),
    };
}

function staff_web_verify(string $timestamp, string $signature, string $payload, ?string $filePath, ?int $now = null): bool
{
    $secret = staff_web_secret();
    if ($secret === '' || !preg_match('/^\d{10}$/', $timestamp) || abs(($now ?? time()) - (int) $timestamp) > STAFF_WEB_WINDOW) {
        return false;
    }
    $want = hash_hmac('sha256', $timestamp . '.' . $payload . '.' . ($filePath ? hash_file('sha256', $filePath) : ''), $secret);
    return hash_equals($want, strtolower($signature));
}

/** The website's local time (with offset) as a UTC database time. */
function staff_web_time(?string $iso): ?string
{
    try {
        return $iso ? (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null;
    } catch (Exception) {
        return null;
    }
}

/**
 * Handle one delivery. Returns [HTTP status, JSON body].
 * $file is the uploaded CV ($_FILES['file']) or null.
 */
function staff_web_receive(string $payload, ?array $file): array
{
    $json = json_decode($payload, true);
    if (!is_array($json)) {
        return [400, ['ok' => false, 'error' => 'Bad JSON']];
    }
    if (($json['kind'] ?? '') === 'payment') {
        $r = staff_web_payment($json);
        return isset($r['error']) ? [422, ['ok' => false, 'error' => $r['error']]] : [200, ['ok' => true] + $r];
    }
    $source = (string) ($json['source'] ?? '');
    $form = (string) ($json['form'] ?? '');
    $submitted = staff_web_time(is_string($json['submittedAt'] ?? null) ? $json['submittedAt'] : null);
    if (!preg_match('/^[a-z]+:\d{1,12}$/', $source) || !isset(STAFF_WEB_FORMS[$form]) || $submitted === null || !is_array($json['fields'] ?? null)) {
        return [422, ['ok' => false, 'error' => 'Invalid payload']];
    }
    $seen = staff_value('SELECT id FROM website_submissions WHERE source_ref = ?', [$source]);
    if ($seen) {
        return [200, ['ok' => true, 'id' => $seen, 'duplicate' => true]];
    }
    $str = fn (string $k, int $max) => is_string($json[$k] ?? null) && trim($json[$k]) !== '' ? mb_substr(trim($json[$k]), 0, $max) : null;
    $email = $str('email', 191);
    $email = $email && filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : null;

    // A newsletter address already on the list is switched back on, not added twice.
    if ($form === 'newsletter' && $email) {
        $sub = staff_value("SELECT id FROM website_submissions WHERE form = 'newsletter' AND email = ?", [$email]);
        if ($sub) {
            staff_run("UPDATE website_submissions SET status = 'new', updated_at = ? WHERE id = ?", [staff_now(), $sub]);
            return [200, ['ok' => true, 'id' => $sub, 'duplicate' => true]];
        }
    }

    $fields = [];
    foreach ($json['fields'] as $f) {
        if (is_array($f) && isset($f['label'], $f['value'])) {
            $fields[] = ['key' => mb_substr((string) ($f['key'] ?? ''), 0, 40), 'label' => mb_substr((string) $f['label'], 0, 120), 'value' => mb_substr((string) $f['value'], 0, 6000)];
        }
    }
    $area = staff_web_area($form, $str('topic', 20));
    $id = staff_uuid();
    $notes = null;
    $cv = null;
    if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $stored = staff_store_upload($file, STAFF_WEB_CV_TYPES, STAFF_WEB_CV_MAX);
        if (isset($stored['error'])) {
            $notes = 'The attached CV was not accepted (not a PDF or Word file, or over 4 MB). Ask them to send it again.';
        } else {
            $cv = $stored;
        }
    }
    $consent = is_array($json['consent'] ?? null) ? $json['consent'] : null;
    staff_insert('website_submissions', [
        'id' => $id, 'source_ref' => $source, 'form' => $form, 'area' => $area, 'status' => 'new',
        'name' => $str('name', 160), 'email' => $email, 'phone' => $str('phone', 40), 'whatsapp' => $str('whatsapp', 40),
        'organisation' => $str('organisation', 160), 'summary' => $str('summary', 300),
        'fields' => json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'data' => json_encode(is_array($json['data'] ?? null) ? $json['data'] : new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'consent_at' => staff_web_time(is_string($consent['at'] ?? null) ? $consent['at'] : null),
        'consent_version' => is_string($consent['version'] ?? null) ? mb_substr($consent['version'], 0, 40) : null,
        'submitted_at' => $submitted,
        'file_name' => $cv['original_name'] ?? null, 'file_stored' => $cv['stored_name'] ?? null, 'file_type' => $cv['mime'] ?? null, 'file_size' => $cv['size'] ?? null,
        'notes' => $notes, 'created_at' => staff_now(), 'updated_at' => staff_now(),
    ]);

    $leadId = $area === 'enquiries' ? staff_web_make_lead($id, $source, $form, $json, $fields, $email) : null;
    // Job applications and talent-pool sign-ups go straight into Recruitment.
    $applicantId = $area === 'recruitment' ? staff_rec_from_submission($id) : null;
    $who = $str('name', 160) ?? $str('organisation', 160) ?? $email ?? 'someone';
    [, $roles] = STAFF_WEB_AREAS[$area];
    $href = $leadId ? '/clients/leads/' . $leadId : ($applicantId ? '/recruitment/applicants/' . $applicantId : '/clients/website/' . $id);
    $notify = staff_users_with_roles($roles);
    if ($applicantId && ($owner = staff_value('SELECT owner_id FROM rec_applicants WHERE id = ?', [$applicantId]))) {
        $notify = array_values(array_unique(array_merge($notify, [$owner])));
    }
    staff_notify($notify, STAFF_WEB_FORMS[$form] . ': ' . $who, $str('summary', 300), $href);
    // Personal details stay out of the audit log; the submission holds them.
    staff_audit('website.received', null, 'website_submission', $id, ['form' => $form, 'area' => $area, 'source' => $source, 'cv' => (bool) $cv, 'lead' => $leadId, 'applicant' => $applicantId]);
    return [200, ['ok' => true, 'id' => $id, 'duplicate' => false]];
}

/** An enquiry becomes a new lead; a price-quote request carries its worked-out value. */
function staff_web_make_lead(string $submissionId, string $source, string $form, array $json, array $fields, ?string $email): string
{
    $data = is_array($json['data'] ?? null) ? $json['data'] : [];
    $org = is_string($json['organisation'] ?? null) ? trim($json['organisation']) : '';
    $kind = in_array($form, ['school', 'demo', 'pricing'], true) ? 'school' : ($org !== '' ? 'organisation' : 'individual');
    $value = null;
    $note = null;
    if ($form === 'pricing') {
        $q = staff_price_quote(['basis' => $data['basis'] ?? 'pupils', 'package' => $data['package'] ?? '', 'pupils' => $data['pupils'] ?? '',
            'teachers' => $data['teachers'] ?? 0, 'add_ons' => array_map(fn ($a) => (string) $a, (array) ($data['add_ons'] ?? []))]);
        $value = $q['total'];
        $note = implode('; ', array_merge($q['lines'], $q['add_ons']));
    }
    $id = staff_uuid();
    $s = fn (string $k, int $max) => is_string($json[$k] ?? null) && trim($json[$k]) !== '' ? mb_substr(trim($json[$k]), 0, $max) : null;
    staff_insert('crm_leads', [
        'id' => $id, 'source' => 'website', 'source_ref' => $source, 'form' => $form, 'kind' => $kind,
        'name' => $s('name', 160), 'organisation' => $org !== '' ? mb_substr($org, 0, 160) : null, 'email' => $email,
        'phone' => $s('phone', 40), 'whatsapp' => $s('whatsapp', 40), 'summary' => $s('summary', 300),
        'details' => json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'stage' => 'new', 'value_kobo' => $value, 'quote_note' => $note ? mb_substr($note, 0, 500) : null,
        'stage_changed_at' => staff_now(), 'created_at' => staff_now(), 'updated_at' => staff_now(),
    ]);
    staff_run('UPDATE website_submissions SET lead_id = ? WHERE id = ?', [$id, $submissionId]);
    return $id;
}

/**
 * A course fee paid on the website (Paystack): income in the books, Dr Paystack balance, Cr Training
 * and workshops. One reference is recorded once. Dates before the books start are kept, not posted.
 */
function staff_web_payment(array $p): array
{
    $ref = is_string($p['reference'] ?? null) ? trim($p['reference']) : '';
    $amount = $p['amountKobo'] ?? null;
    $paidAt = staff_web_time(is_string($p['paidAt'] ?? null) ? $p['paidAt'] : null);
    if (!preg_match('/^[A-Za-z0-9._=-]{4,100}$/', $ref) || !is_int($amount) || $amount <= 0 || $amount > 100000000000 || !$paidAt) {
        return ['error' => 'Invalid payment'];
    }
    if (staff_value('SELECT 1 FROM website_payments WHERE reference = ?', [$ref])) {
        return ['duplicate' => true];
    }
    $s = fn (string $k, int $max) => is_string($p[$k] ?? null) && trim($p[$k]) !== '' ? mb_substr(trim($p[$k]), 0, $max) : null;
    $who = $s('name', 160) ?? $s('email', 191) ?? 'A learner';
    $course = $s('course', 160);
    $day = (new DateTimeImmutable($paidAt, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Lagos'))->format('Y-m-d');
    $income = staff_acct_account('4030') ?? staff_acct_account('other_income');
    try {
        staff_insert('website_payments', ['reference' => $ref, 'amount_kobo' => $amount, 'paid_at' => $paidAt, 'name' => $s('name', 160), 'email' => $s('email', 191),
            'course' => $course, 'plan' => $s('plan', 80), 'channel' => $s('channel', 40), 'created_at' => staff_now()]);
    } catch (PDOException $e) {
        if (stripos($e->getMessage(), 'unique') !== false || stripos($e->getMessage(), 'duplicate') !== false) {
            return ['duplicate' => true];
        }
        throw $e;
    }
    $problem = staff_acct_date_problem($day);
    if ($problem === null && $income) {
        $entry = staff_acct_post(['date' => $day, 'memo' => 'Course fee' . ($course ? ': ' . $course : '') . ', paid on hltsltd.com', 'source' => 'website', 'source_ref' => $ref], [
            ['account' => 'paystack', 'debit' => $amount, 'credit' => 0, 'description' => $who],
            ['account' => $income['id'], 'debit' => 0, 'credit' => $amount, 'description' => $course ?? 'Course fee'],
        ], null);
        if (is_int($entry)) {
            staff_run('UPDATE website_payments SET entry_id = ? WHERE reference = ?', [$entry, $ref]);
        } else {
            staff_run('UPDATE website_payments SET note = ? WHERE reference = ?', [mb_substr('Not posted: ' . ($entry['error'] ?? 'unknown'), 0, 200), $ref]);
        }
    } else {
        staff_run('UPDATE website_payments SET note = ? WHERE reference = ?', [mb_substr('Not posted: ' . ($problem ?? 'no income account'), 0, 200), $ref]);
    }
    staff_notify(staff_users_with_roles(['finance_officer', 'ceo']), 'Course fee received: ' . staff_naira($amount), $who . ($course ? ' for ' . $course : '') . '.', '/clients/website?area=community');
    staff_audit('website.course_payment', null, 'website_payment', $ref, ['amount_kobo' => $amount]);
    return ['duplicate' => false];
}

/** Submissions a person may see: filters area (one they're allowed), status (new|done|spam|all), q. */
function staff_web_areas_for(array $roles): array
{
    return array_keys(array_filter(STAFF_WEB_AREAS, fn ($a) => staff_can($roles, $a[2])));
}

function staff_web_list(array $roles, array $f = []): array
{
    $areas = staff_web_areas_for($roles);
    if (($f['area'] ?? '') !== '' && in_array($f['area'], $areas, true)) {
        $areas = [$f['area']];
    }
    if (!$areas) {
        return [];
    }
    $where = ['area IN (' . implode(',', array_fill(0, count($areas), '?')) . ')'];
    $params = $areas;
    $status = $f['status'] ?? 'new';
    if (isset(STAFF_WEB_STATUS[$status])) {
        $where[] = 'status = ?';
        $params[] = $status;
    }
    $q = trim((string) ($f['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(name LIKE ? OR email LIKE ? OR organisation LIKE ? OR phone LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%", "%$q%");
    }
    return staff_all('SELECT * FROM website_submissions WHERE ' . implode(' AND ', $where) . ' ORDER BY submitted_at DESC LIMIT 500', $params);
}

function staff_web_submission(array $roles, string $id): ?array
{
    $s = staff_one('SELECT * FROM website_submissions WHERE id = ?', [$id]);
    if (!$s || !in_array($s['area'], staff_web_areas_for($roles), true)) {
        return null;
    }
    $s['fields_list'] = json_decode((string) $s['fields'], true) ?: [];
    return $s;
}

function staff_web_set_status(array $session, string $id, string $status, string $note): ?string
{
    $s = staff_web_submission($session['roles'], $id);
    if (!$s) {
        return 'That form is no longer here.';
    }
    if (!isset(STAFF_WEB_STATUS[$status])) {
        return 'Choose a status.';
    }
    staff_run('UPDATE website_submissions SET status = ?, notes = ?, handled_by = ?, updated_at = ? WHERE id = ?',
        [$status, staff_crm_clean($note, 500) ?? $s['notes'], $session['user_id'], staff_now(), $id]);
    staff_audit('website.status', $session['user_id'], 'website_submission', $id, ['status' => $status]);
    return null;
}

function staff_web_counts(array $roles): array
{
    $out = [];
    foreach (staff_web_areas_for($roles) as $a) {
        $out[$a] = (int) staff_value("SELECT COUNT(*) FROM website_submissions WHERE area = ? AND status = 'new'", [$a]);
    }
    return $out;
}
