<?php
/**
 * Checks for staff app Stage 7: recruitment — job openings and the careers-page feed, website
 * applications and talent-pool sign-ups becoming applicants, hand-added applicants with CVs, stages,
 * interviews and demo lessons with panel marks, offers (accept, decline, withdraw, expire), hiring
 * into HR with the CV filed, onboarding, deletion 30 days after a "no", and every page rendering.
 *
 *   php tests/staff-recruitment.php
 *
 * Command line only. Uses a throwaway SQLite database (deleted afterwards).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
foreach (glob($root . '/storage/test-staffrec-*.sqlite') ?: [] as $old) {
    @unlink($old);
}
$testDb = $root . '/storage/test-staffrec-' . bin2hex(random_bytes(4)) . '.sqlite';
putenv('HLTS_TEST_STAFF_SQLITE=' . $testDb);
putenv('HLTS_APP_SYNC_SECRET=' . (getenv('HLTS_APP_SYNC_SECRET') ?: 'test-website-key-' . bin2hex(random_bytes(8))));
register_shutdown_function(fn () => @unlink($testDb));

require $root . '/staffapp/bootstrap.php';

$failures = 0;
$passes = 0;
function check(string $what, bool $ok, $detail = null): void
{
    global $failures, $passes;
    if ($ok) {
        $passes++;
        return;
    }
    $failures++;
    echo "FAIL  $what" . ($detail !== null ? '  ->  ' . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '') . PHP_EOL;
}
function same(string $what, $actual, $expected): void
{
    check($what, $actual === $expected, ['got' => $actual, 'expected' => $expected]);
}

same('uses the throwaway database', staff_db_config()['sqlite_path'] ?? null, $testDb);
staff_db();
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    if (!(error_reporting() & $no) || str_contains($msg, 'headers already sent') || str_contains($msg, 'Cannot modify header')) {
        return true;
    }
    throw new ErrorException($msg . ' in ' . basename($file) . ':' . $line, 0, $no);
});

function make_user(string $id, string $role): void
{
    staff_insert('users', [
        'id' => $id, 'name' => ucfirst($id) . ' Adeyemi', 'email' => $id . '@example.test', 'username' => 'u-' . $id, 'display_username' => 'U-' . $id,
        'password_hash' => staff_hash_password('a long test password'), 'role' => $role, 'extra_roles' => null, 'active' => 1,
        'must_change_password' => 0, 'two_factor_enabled' => 0, 'school_id' => null, 'last_login_at' => null,
        'created_at' => staff_now(), 'updated_at' => staff_now(),
    ]);
}
function actor(string $userId): array
{
    $u = staff_find_user($userId);
    return ['user_id' => $userId, 'user' => $u, 'roles' => staff_user_roles($u), 'id' => 'sess-' . $userId, 'verified_at' => staff_now()];
}
function notes_for(string $userId): array
{
    return array_column(staff_all('SELECT title FROM notifications WHERE user_id = ? ORDER BY id', [$userId]), 'title');
}
function fake_upload(string $name, string $bytes): array
{
    $path = tempnam(sys_get_temp_dir(), 'rec');
    file_put_contents($path, $bytes);
    return ['name' => $name, 'tmp_name' => $path, 'size' => strlen($bytes), 'error' => UPLOAD_ERR_OK, 'type' => 'application/octet-stream'];
}
function stage_of(string $id): ?string
{
    $v = staff_value('SELECT stage FROM rec_applicants WHERE id = ?', [$id]);
    return $v === null ? null : (string) $v;
}

make_user('ceo', 'ceo');
make_user('hr', 'welfare_hr');
make_user('fin', 'finance_officer');
make_user('ops', 'ops_manager');
make_user('bola', 'staff');      // a teacher who sits on demo-lesson panels
make_user('kemi', 'staff');
$ceo = actor('ceo');
$hr = actor('hr');
$fin = actor('fin');
$ops = actor('ops');
$bola = actor('bola');
$kemi = actor('kemi');
$today = staff_fin_today();
$day = fn (int $offset) => date('Y-m-d', strtotime("$today $offset days"));
$pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
staff_insert('clients', ['id' => 'cl-green', 'name' => 'Greenfield College', 'kind' => 'school', 'active' => 1, 'created_at' => staff_now(), 'updated_at' => staff_now()]);

// ---- Permissions ----------------------------------------------------------------------------------------
check('Recruitment is on the menu now', STAFF_BUILT_STAGE >= 7 && in_array('/recruitment', array_column(staff_nav_for($hr['roles']), 'path'), true));
check('HR and the CEO run recruitment', staff_can($hr['roles'], 'recruitment.write') && staff_can($ceo['roles'], 'recruitment.write'));
check('others don’t', !staff_can($ops['roles'], 'recruitment.read') && !staff_can($fin['roles'], 'recruitment.read') && !staff_can($bola['roles'], 'recruitment.read'));
$routes = [];
foreach (staff_app_routes() as [$m, $pattern, , $perm]) {
    $routes["$m $pattern"] = $perm;
}
$idp = '([0-9a-f-]{36})';
same('the applicant list needs recruitment.read', $routes['GET #^/recruitment/applicants$#'] ?? 'missing', 'recruitment.read');
same('changes need recruitment.write', $routes["POST #^/recruitment/applicants/$idp/(stage|reject|withdraw|reopen|assign|owner|note|book|offer|hire|onboarding|delete)$#"] ?? 'missing', 'recruitment.write');
same('panel members open their interview (checked inside)', array_key_exists("GET #^/recruitment/interviews/$idp$#", $routes) ? $routes["GET #^/recruitment/interviews/$idp$#"] : 'missing', null);
same('recording how it went is HR’s', $routes["POST #^/recruitment/interviews/$idp/status$#"] ?? 'missing', 'recruitment.write');

// ---- Job openings ---------------------------------------------------------------------------------------
same('a title is needed', staff_rec_save_job($hr, null, ['title' => 'x', 'location' => 'Lekki', 'summary' => 'S'])['error'] ?? null, 'Give the role a title, e.g. Maths teacher (JSS).');
same('a place is needed', staff_rec_save_job($hr, null, ['title' => 'Maths teacher (JSS)', 'summary' => 'S'])['error'] ?? null, 'Say where the job is, e.g. Lekki, Lagos.');
same('a summary is needed', staff_rec_save_job($hr, null, ['title' => 'Maths teacher (JSS)', 'location' => 'Lekki'])['error'] ?? null, 'Write a one- or two-line summary. It shows on the careers page.');
same('a known job type', staff_rec_save_job($hr, null, ['title' => 'Maths teacher (JSS)', 'location' => 'Lekki', 'summary' => 'S', 'job_type' => 'Gig'])['error'] ?? null, 'Choose the type of job.');
same('a real client', staff_rec_save_job($hr, null, ['title' => 'Maths teacher (JSS)', 'location' => 'Lekki', 'summary' => 'S', 'client_id' => 'nope'])['error'] ?? null, 'Choose a client from the list.');
same('a bad date', staff_rec_save_job($hr, null, ['title' => 'Maths teacher (JSS)', 'location' => 'Lekki', 'summary' => 'S', 'closes_on' => 'soon'])['error'] ?? null, 'Enter the closing date as a date.');
$maths = staff_rec_save_job($hr, null, ['title' => 'Maths teacher (JSS)', 'team' => 'teaching', 'job_type' => 'School placement', 'location' => 'Lekki, Lagos',
    'client_id' => 'cl-green', 'starts_on' => $day(10), 'summary' => 'Teach JSS maths at a partner school.', 'body' => "## You will\n- Teach JSS 1–3", 'openings' => 1,
    'on_website' => '1', 'owner_id' => 'hr', 'status' => 'open']);
check('job opened', is_string($maths) && staff_rec_job($maths)['status'] === 'open');
same('slug from the title', staff_rec_job($maths)['slug'], 'maths-teacher-jss');
$maths2 = staff_rec_save_job($hr, null, ['title' => 'Maths teacher (JSS)', 'location' => 'Ikeja', 'summary' => 'Another one', 'status' => 'open', 'on_website' => '1']);
same('a second job with the same title gets its own slug', staff_rec_job($maths2)['slug'], 'maths-teacher-jss-2');
$admin = staff_rec_save_job($ceo, null, ['title' => 'Admin officer', 'team' => 'office', 'job_type' => 'Full-time', 'location' => 'Head office', 'summary' => 'Run the office.', 'on_website' => '1']);
same('saved as a draft by default', staff_rec_job($admin)['status'], 'draft');
$hidden = staff_rec_save_job($hr, null, ['title' => 'Accounts assistant', 'team' => 'office', 'location' => 'Head office', 'summary' => 'Help Finance.', 'status' => 'open']);
$old = staff_rec_save_job($hr, null, ['title' => 'Physics teacher (SSS)', 'location' => 'Ajah', 'summary' => 'Physics.', 'status' => 'open', 'on_website' => '1', 'closes_on' => $day(-1)]);

$feed = staff_rec_jobs_for_website();
$titles = array_column($feed['jobs'], 'title');
check('the website gets open advertised jobs', $feed['ok'] && in_array('Maths teacher (JSS)', $titles, true));
check('not drafts', !in_array('Admin officer', $titles, true));
check('not jobs kept off the website', !in_array('Accounts assistant', $titles, true));
check('not jobs whose closing date has passed', !in_array('Physics teacher (SSS)', $titles, true));
$mathsFeed = current(array_filter($feed['jobs'], fn ($j) => $j['slug'] === 'maths-teacher-jss'));
same('the feed carries what the careers page shows', [$mathsFeed['job_type'], $mathsFeed['location'], $mathsFeed['starts']], ['School placement', 'Lekki, Lagos', date('j M Y', strtotime($day(10)))]);
check('no client names or owners leak to the website', !array_key_exists('client_id', $mathsFeed) && !array_key_exists('owner_id', $mathsFeed));

same('open the draft', staff_rec_set_job_status($hr, $admin, 'open'), null);
check('opened date kept', staff_rec_job($admin)['opened_at'] !== null);
same('can’t go back to draft', staff_rec_set_job_status($hr, $admin, 'draft'), 'Choose open, paused or closed.');
same('pause', staff_rec_set_job_status($hr, $maths2, 'paused'), null);
check('paused jobs leave the website', !in_array('maths-teacher-jss-2', array_column(staff_rec_jobs_for_website()['jobs'], 'slug'), true));
same('live list order: open first', staff_rec_jobs(['status' => 'live'])[0]['status'], 'open');

// The signed feed endpoint.
$secret = staff_web_secret();
$call = function (?string $ts, ?string $sig) {
    $_SERVER['HTTP_X_HLTS_TIMESTAMP'] = $ts;
    $_SERVER['HTTP_X_HLTS_SIGNATURE'] = $sig;
    ob_start();
    staff_api_website_jobs();
    $out = ob_get_clean();
    return [http_response_code(), json_decode($out, true)];
};
$ts = (string) time();
[$code, $json] = $call($ts, hash_hmac('sha256', $ts . '.jobs.', $secret));
same('signed request gets the jobs', [$code, $json['ok'] ?? null, count($json['jobs'] ?? [])], [200, true, count(staff_rec_jobs_for_website()['jobs'])]);
[$code] = $call($ts, hash_hmac('sha256', $ts . '.prices.', $secret));
same('a prices signature can’t read jobs', $code, 401);
[$code] = $call((string) (time() - 900), hash_hmac('sha256', (time() - 900) . '.jobs.', $secret));
same('an old signature fails', $code, 401);

// The website reads the feed (its own checker).
require_once $root . '/lib/app_jobs.php';
$checked = app_jobs_check(['jobs' => [['slug' => 'ok-job', 'title' => 'OK', 'job_type' => 'Full-time', 'closes_on' => '2030-01-01'], ['slug' => 'Bad Slug!', 'title' => 'x'], 'junk']]);
same('the website keeps only well-formed jobs', array_column($checked, 'slug'), ['ok-job']);
same('a non-list is refused', app_jobs_check(['jobs' => ['a' => 1]]), null);
same('an empty list is fine (no openings)', app_jobs_check(['jobs' => []]), []);

// ---- From the website -----------------------------------------------------------------------------------
staff_run('DELETE FROM notifications');
$send = fn (array $body, ?array $file = null) => staff_web_receive(json_encode($body), $file);
$base = ['submittedAt' => date('c'), 'consent' => ['at' => date('c'), 'version' => '2026-09']];
$cvUpload = fake_upload('Chidi CV.pdf', $pdf);
[$st, $body] = $send(['source' => 'career:41', 'form' => 'career', 'name' => 'Chidi Nwosu', 'email' => 'CHIDI@example.test', 'phone' => '0803 123 4567', 'whatsapp' => '0803 123 4567',
    'summary' => 'Applied for: Maths teacher (JSS)', 'data' => ['job' => 'Maths teacher (JSS)'],
    'fields' => [['key' => 'job', 'label' => 'Role', 'value' => 'Maths teacher (JSS)'], ['key' => 'message', 'label' => 'Why are you a good fit?', 'value' => 'Six years teaching JSS maths.']]] + $base, $cvUpload);
same('application accepted', [$st, $body['ok']], [200, true]);
$sub = staff_one("SELECT * FROM website_submissions WHERE source_ref = 'career:41'");
check('it became an applicant', (bool) $sub['applicant_id']);
same('and is dealt with in Website forms', $sub['status'], 'done');
$chidi = (string) $sub['applicant_id'];
$a = staff_rec_applicant($chidi);
same('linked to the open job by title', [$a['job_id'], $a['role'], $a['stage'], $a['source']], [$maths, 'Maths teacher (JSS)', 'applied', 'website']);
same('the job’s owner handles it', $a['owner_id'], 'hr');
same('details and consent kept', [$a['email'], $a['details_list'][1]['value'], $a['consent_at'] !== null], ['chidi@example.test', 'Six years teaching JSS maths.', true]);
same('the CV is shared with the form', [$a['cv_stored'], $a['cv_type']], [$sub['file_stored'], 'application/pdf']);
check('HR and the CEO are told, pointing at Recruitment', in_array('Job application: Chidi Nwosu', notes_for('hr'), true) && in_array('Job application: Chidi Nwosu', notes_for('ceo'), true)
    && staff_value("SELECT href FROM notifications WHERE user_id = 'hr'") === '/recruitment/applicants/' . $chidi);
check('ops isn’t told about job seekers', notes_for('ops') === []);
same('a resend makes no second applicant', [$send(['source' => 'career:41', 'form' => 'career', 'name' => 'Chidi Nwosu', 'data' => [], 'fields' => []] + $base)[1]['duplicate'], (int) staff_value('SELECT COUNT(*) FROM rec_applicants')], [true, 1]);

$send(['source' => 'candidate:42', 'form' => 'candidate', 'name' => 'Ngozi Eze', 'email' => 'ngozi@example.test', 'whatsapp' => '08091112222', 'summary' => 'ICT / computer teacher · Lagos',
    'data' => ['roles' => ['ict-teacher']], 'fields' => [['key' => 'roles', 'label' => 'Which roles?', 'value' => 'ICT / computer teacher, IT support'], ['key' => 'state', 'label' => 'State', 'value' => 'Lagos'], ['key' => 'area', 'label' => 'Area', 'value' => 'Somolu']]] + $base);
$ngozi = (string) staff_value("SELECT applicant_id FROM website_submissions WHERE source_ref = 'candidate:42'");
$n = staff_rec_applicant($ngozi);
same('a talent-pool sign-up goes to the pool', [$n['job_id'], $n['role'], staff_rec_in_pool($n)], [null, 'Talent pool', true]);
same('with roles wanted and where they live', [$n['roles_wanted'], $n['location']], ['ICT / computer teacher, IT support', 'Somolu, Lagos']);
$send(['source' => 'career:43', 'form' => 'career', 'name' => 'Femi Oladipo', 'email' => 'femi@example.test', 'data' => ['job' => 'Chemistry teacher'], 'fields' => []] + $base);
$femi = (string) staff_value("SELECT applicant_id FROM website_submissions WHERE source_ref = 'career:43'");
same('a role we don’t have keeps its name but no job', [staff_rec_applicant($femi)['job_id'], staff_rec_applicant($femi)['role'], staff_rec_in_pool(staff_rec_applicant($femi))], [null, 'Chemistry teacher', false]);
same('pool list', array_column(staff_rec_applicants(['stage' => 'pool']), 'name'), ['Ngozi Eze']);

// ---- Added by hand --------------------------------------------------------------------------------------
same('a name is needed', staff_rec_add_applicant($hr, ['name' => 'A', 'email' => 'a@example.test'], null)['error'] ?? null, 'Enter the applicant’s full name.');
same('a way to reach them', staff_rec_add_applicant($hr, ['name' => 'Aisha Bello'], null)['error'] ?? null, 'Add an email or phone number so we can reach them.');
same('a sane phone', staff_rec_add_applicant($hr, ['name' => 'Aisha Bello', 'phone' => 'call me'], null)['error'] ?? null, 'That phone number doesn’t look right.');
same('only PDF or Word CVs', staff_rec_add_applicant($hr, ['name' => 'Aisha Bello', 'phone' => '08030000000'], fake_upload('cv.exe', 'MZ binary'))['error'] ?? null, 'CV: That kind of file isn’t allowed here. Allowed: PDF, DOCX.');
$ict = staff_rec_save_job($hr, null, ['title' => 'ICT teacher', 'location' => 'Corona School, Lekki', 'summary' => 'ICT.', 'status' => 'open', 'on_website' => '1']);
$aisha = staff_rec_add_applicant($hr, ['name' => 'Aisha Bello', 'email' => 'aisha@example.test', 'phone' => '0803 000 0000', 'source' => 'referral', 'source_note' => 'Kemi A.', 'job_id' => $ict], fake_upload('aisha.pdf', $pdf));
check('referral added with a CV', is_string($aisha) && staff_rec_applicant($aisha)['cv_stored'] !== null);
same('added by HR, so HR handles it', staff_rec_applicant($aisha)['owner_id'], 'hr');
same('no double application', staff_rec_add_applicant($hr, ['name' => 'Aisha B', 'email' => 'aisha@example.test', 'source' => 'referral', 'job_id' => $ict], null)['error'] ?? null, 'They already applied for this: Aisha Bello. Open them from the list.');
$tunde = staff_rec_add_applicant($hr, ['name' => 'Tunde Bakare', 'phone' => '08031112222', 'source' => 'job_board', 'source_note' => 'Jobberman', 'job_id' => $maths], null);
same('edit details', staff_rec_save_applicant($hr, staff_rec_applicant($tunde), ['name' => 'Tunde Bakare', 'phone' => '08031112222', 'email' => 'tunde@example.test', 'source' => 'job_board', 'source_note' => 'LinkedIn']), null);
same('saved', [staff_rec_applicant($tunde)['email'], staff_rec_applicant($tunde)['source_note']], ['tunde@example.test', 'LinkedIn']);

// ---- Stages ---------------------------------------------------------------------------------------------
$next = staff_rec_applicant($chidi)['next_step'];
same('a new applicant needs screening', [$next['text'], $next['needs']], ['Read the CV and screen', true]);
same('screened', staff_rec_move($hr, $chidi, 'screened'), null);
same('furthest remembered', staff_value('SELECT furthest FROM rec_applicants WHERE id = ?', [$chidi]), 'screened');
same('offers have their own step', staff_rec_move($hr, $chidi, 'offer'), 'Use “Make an offer” to send one.');
same('so does hiring', staff_rec_move($hr, $chidi, 'hired'), 'Choose a stage.');
same('next: book an interview', staff_rec_applicant($chidi)['next_step']['text'], 'Call to book an interview');
check('the stage change is in the history', str_contains(staff_rec_applicant($chidi)['notes'][0]['body'], 'Moved from Applied to Screened'));
same('a note', staff_rec_note($hr, $chidi, 'call', 'Called; available Wednesdays.'), null);
same('an empty note is refused', staff_rec_note($hr, $chidi, 'call', ' '), 'Write the note.');

// Talent pool → a job, and back.
same('consider for a job', staff_rec_assign($hr, $ngozi, $ict), null);
same('now for the ICT job', [staff_rec_applicant($ngozi)['job_id'], staff_rec_in_pool(staff_rec_applicant($ngozi))], [$ict, false]);
same('back to the pool', staff_rec_assign($hr, $ngozi, ''), null);
same('in the pool again', staff_rec_in_pool(staff_rec_applicant($ngozi)), true);
same('not a closed job', staff_rec_assign($hr, $ngozi, 'not-a-job'), 'Choose an open job.');

// ---- Interviews and marks -------------------------------------------------------------------------------
staff_run('DELETE FROM notifications');
$tomorrow = $day(1);
same('a date and time are needed', staff_rec_book($hr, $chidi, ['kind' => 'interview', 'date' => '', 'time' => '10:00', 'place' => 'Office', 'panel' => ['hr']])['error'] ?? null, 'Choose the date and time.');
same('a panel is needed', staff_rec_book($hr, $chidi, ['kind' => 'interview', 'date' => $tomorrow, 'time' => '10:00', 'place' => 'Office', 'panel' => []])['error'] ?? null, 'Choose at least one person for the panel.');
same('a place is needed', staff_rec_book($hr, $chidi, ['kind' => 'interview', 'date' => $tomorrow, 'time' => '10:00', 'place' => '', 'panel' => ['hr']])['error'] ?? null, 'Say where: the office, a school, or “Video call” with the link.');
same('not long in the past', staff_rec_book($hr, $chidi, ['kind' => 'interview', 'date' => $day(-5), 'time' => '10:00', 'place' => 'Office', 'panel' => ['hr']])['error'] ?? null, 'That date has passed.');
$iv = staff_rec_book($hr, $chidi, ['kind' => 'demo', 'date' => $tomorrow, 'time' => '10:00', 'minutes' => 40, 'place' => 'Greenfield College', 'topic' => 'Maths, JSS 2', 'panel' => ['hr', 'bola', 'not-a-user'], 'email_applicant' => '1']);
check('demo lesson booked', is_string($iv));
same('the applicant moves to demo lesson', stage_of($chidi), 'demo');
$i = staff_rec_interview($iv);
same('only real people on the panel', array_column($i['panel'], 'user_id'), ['bola', 'hr']);
same('Lagos time stored as UTC', $i['starts_at'], (new DateTimeImmutable("$tomorrow 10:00", new DateTimeZone('Africa/Lagos')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
check('the teacher on the panel is told (not the person who booked)', in_array('You’re on a panel: Demo lesson with Chidi Nwosu', notes_for('bola'), true) && notes_for('hr') === []);
check('the email is noted', str_contains(implode(' | ', array_column(staff_rec_applicant($chidi)['notes'], 'body')), 'Emailed them the time and place.'));
same('next step shows the booking', staff_rec_applicant($chidi)['next_step']['text'], 'Demo lesson tomorrow, 10:00');
same('no marks before it starts', staff_rec_score($bola, $iv, '4', 'Good'), 'You can mark it once it has started.');
same('only the panel marks', staff_rec_score($kemi, $iv, '4', 'Good'), 'Only the panel can mark this.');
check('Bola is on the panel; Kemi isn’t', staff_rec_on_panel($i, 'bola') && !staff_rec_on_panel($i, 'kemi'));
same('Bola sees it coming up on her home page', array_column(staff_rec_my_interviews('bola')['upcoming'], 'id'), [$iv]);

// It took place (move it into the past).
staff_run('UPDATE rec_interviews SET starts_at = ? WHERE id = ?', [staff_now(-3600), $iv]);
same('Bola now has it to mark', array_column(staff_rec_my_interviews('bola')['to_mark'], 'id'), [$iv]);
same('a mark from 1 to 5', staff_rec_score($bola, $iv, '6', 'Too good'), 'Give a mark from 1 to 5.');
same('in halves', staff_rec_score($bola, $iv, '4.3', 'Hmm'), 'Give a mark from 1 to 5.');
same('with a comment', staff_rec_score($bola, $iv, '4.5', ''), 'Add a short comment to explain the mark.');
same('Bola marks it', staff_rec_score($bola, $iv, '4.5', 'Clear explanations, good class control.'), null);
same('which marks it as having happened', staff_rec_interview($iv)['status'], 'done');
same('HR marks it', staff_rec_score($hr, $iv, '4', 'Strong subject knowledge.'), null);
same('Bola can change her own mark', staff_rec_score($bola, $iv, '5', 'Excellent on reflection.'), null);
same('average of the panel', [staff_rec_applicant($chidi)['score'], staff_rec_applicant($chidi)['marks']], [4.5, 2]);
same('nothing left for Bola to mark', staff_rec_my_interviews('bola')['to_mark'], []);
$iv2 = staff_rec_book($hr, $aisha, ['kind' => 'interview', 'date' => $today, 'time' => '00:00', 'place' => 'Video call', 'panel' => ['hr', 'kemi']]);
same('an interview moves them on', stage_of($aisha), 'interview');
same('can’t say it happened before it has (future)', staff_rec_interview_status($hr, staff_rec_book($hr, $tunde, ['kind' => 'phone', 'date' => $tomorrow, 'time' => '09:00', 'place' => 'We call them', 'panel' => ['hr']]), 'done', ''), 'It hasn’t happened yet.');
same('a phone screen moves an applicant to screened', stage_of($tunde), 'screened');
staff_run('DELETE FROM notifications');
same('record it as done', staff_rec_interview_status($hr, $iv2, 'done', 'Went well'), null);
check('panel members who haven’t marked are reminded', in_array('Give your mark: Aisha Bello', notes_for('kemi'), true) && notes_for('hr') === []);

// ---- Daily: reminders on the day -------------------------------------------------------------------------
$ivToday = staff_rec_book($hr, $femi, ['kind' => 'phone', 'date' => $today, 'time' => '23:30', 'place' => 'We call them', 'panel' => ['ceo']]);
staff_run('DELETE FROM notifications');
$d = staff_rec_daily($today);
check('the panel is reminded of today’s interviews', $d['reminded'] >= 1 && in_array('Today: phone screen with Femi Oladipo', notes_for('ceo'), true));
same('only once', staff_rec_daily($today)['reminded'], 0);

// ---- Offers ---------------------------------------------------------------------------------------------
same('a position is needed', staff_rec_make_offer($hr, $chidi, ['position' => ''])['error'] ?? null, 'Say what position you’re offering.');
same('a sane salary', staff_rec_make_offer($hr, $chidi, ['position' => 'Maths teacher', 'salary' => 'lots'])['error'] ?? null, 'Enter the monthly salary as a number, e.g. 120000.');
$o1 = staff_rec_make_offer($hr, $chidi, ['position' => 'Maths teacher', 'department' => 'Teaching', 'salary' => '150,000', 'start_date' => $day(10), 'expires_on' => $day(3), 'email_applicant' => '1']);
same('offer made', [stage_of($chidi), staff_rec_applicant($chidi)['offer']['status'], (int) staff_rec_applicant($chidi)['offer']['salary_kobo']], ['offer', 'sent', 15000000]);
same('can’t move back while an offer is out', staff_rec_move($hr, $chidi, 'interview'), 'Withdraw the offer first.');
$o2 = staff_rec_make_offer($hr, $chidi, ['position' => 'Maths teacher', 'department' => 'Teaching', 'salary' => '160000', 'start_date' => $day(10), 'expires_on' => $day(3)]);
same('a new offer replaces the old one', [staff_value('SELECT status FROM rec_offers WHERE id = ?', [$o1]), count(staff_rec_applicant($chidi)['offers'])], ['withdrawn', 2]);
same('open offers list', array_column(staff_rec_open_offers(), 'id'), [$o2]);
same('can’t hire before they accept', staff_rec_hire($hr, $chidi, [])['error'] ?? null, 'Record that they accepted the offer first.');
same('they accept', staff_rec_offer_answer($hr, $o2, 'accepted'), null);
same('can’t accept twice', staff_rec_offer_answer($hr, $o2, 'accepted'), 'This offer is already accepted.');
same('next: add as staff', staff_rec_applicant($chidi)['next_step']['text'], 'Accepted · add as staff');

// Declined → withdrew; withdrawn → back to interview.
$oa = staff_rec_make_offer($hr, $aisha, ['position' => 'ICT teacher', 'expires_on' => $day(2)]);
same('Aisha declines', staff_rec_offer_answer($hr, $oa, 'declined', 'Salary'), null);
same('so she has withdrawn', [stage_of($aisha), staff_rec_applicant($aisha)['reason']], ['withdrawn', 'Declined the offer: Salary']);
same('reopen her', staff_rec_reopen($hr, $aisha), null);
same('back to the interview stage (no demo lesson)', stage_of($aisha), 'interview');
$ob = staff_rec_make_offer($hr, $aisha, ['position' => 'ICT teacher', 'expires_on' => $day(2)]);
same('withdraw an offer', staff_rec_offer_answer($hr, $ob, 'withdrawn'), null);
same('back to interview', stage_of($aisha), 'interview');

// Offers that run out.
$oc = staff_rec_make_offer($hr, $aisha, ['position' => 'ICT teacher', 'expires_on' => $today]);
staff_run('UPDATE rec_offers SET expires_on = ? WHERE id = ?', [$day(-1), $oc]);
staff_run('DELETE FROM notifications');
same('expired by the daily job', [staff_rec_daily($today)['offers_expired'], staff_value('SELECT status FROM rec_offers WHERE id = ?', [$oc])], [1, 'expired']);
check('whoever handles her is told', in_array('Offer expired: Aisha Bello', notes_for('hr'), true));
same('a late yes is still accepted', staff_rec_offer_answer($hr, $oc, 'accepted'), null);

// ---- Hiring ---------------------------------------------------------------------------------------------
staff_run('DELETE FROM notifications');
same('only HR adds staff', staff_rec_hire(array_merge($hr, ['roles' => ['community_leader']]), $chidi, [])['error'] ?? null, 'Ask HR to add them as staff.');
$emp = staff_rec_hire($hr, $chidi, []);
check('hired into HR', is_string($emp));
$e = staff_employee($emp);
same('with the offer’s details', [$e['full_name'], $e['email'], $e['position'], $e['department'], $e['hire_date']], ['Chidi Nwosu', 'chidi@example.test', 'Maths teacher', 'Teaching', $day(10)]);
same('HR can’t set salary, so it’s left for Finance', (int) $e['salary_kobo'], 0);
check('Finance is asked to set it', in_array('Set the salary for Chidi Nwosu', notes_for('fin'), true));
$doc = staff_one("SELECT * FROM employee_documents WHERE employee_id = ? AND kind = 'cv'", [$emp]);
check('the CV is on file, approved, as its own copy', $doc && $doc['status'] === 'approved' && $doc['stored_name'] !== staff_rec_applicant($chidi)['cv_stored'] && is_file(staff_files_dir() . '/' . $doc['stored_name']));
same('applicant is hired and linked', [stage_of($chidi), staff_rec_applicant($chidi)['employee_id'], staff_value('SELECT furthest FROM rec_applicants WHERE id = ?', [$chidi])], ['hired', $emp, 'hired']);
same('the one-place job closed itself', staff_rec_job($maths)['status'], 'closed');
check('and its owner is told', in_array('Filled: Maths teacher (JSS)', notes_for('hr'), true));
same('can’t hire twice', staff_rec_hire($hr, $chidi, [])['error'] ?? null, 'They’re already hired.');
same('hired people can’t be deleted here', staff_rec_delete($hr, $chidi), 'They’re on the staff list now; their record is kept in HR.');

// The CEO can set the salary when hiring.
$empA = staff_rec_hire($ceo, $aisha, ['email' => 'aisha@example.test']);
same('Aisha hired by the CEO with no offered salary', (int) staff_employee($empA)['salary_kobo'], 0);
$femiOffer = staff_rec_make_offer($hr, $femi, ['position' => 'Chemistry teacher', 'salary' => '90000', 'expires_on' => $day(3)]);
staff_rec_offer_answer($hr, $femiOffer, 'accepted');
staff_run('UPDATE rec_applicants SET email = NULL WHERE id = ?', [$femi]);
same('an email is needed to hire', staff_rec_hire($ceo, $femi, ['email' => ''])['error'] ?? null, 'Add their email address first. They need it to sign in.');
$empF = staff_rec_hire($ceo, $femi, ['email' => 'femi@example.test']);
same('the CEO’s hire carries the offered salary', (int) staff_employee($empF)['salary_kobo'], 9000000);

// ---- Onboarding -----------------------------------------------------------------------------------------
$a = staff_rec_applicant($chidi);
$list = staff_rec_onboarding($a);
same('five steps, none done', [count($list), count(array_filter(array_column($list, 'done')))], [5, 0]);
same('bank and sign-in tick themselves', staff_rec_tick($hr, $chidi, 'bank', true), 'That item ticks itself from their staff record.');
foreach (['offer_signed', 'checks', 'placed'] as $item) {
    same("tick $item", staff_rec_tick($hr, $chidi, $item, true), null);
}
same('three of five', count(array_filter(array_column(staff_rec_onboarding(staff_rec_applicant($chidi)), 'done'))), 3);
same('still on the onboarding list', in_array($chidi, array_column(staff_rec_onboarding_list(), 'id'), true), true);
$acc = staff_create_account(staff_employee($emp), 'staff', $hr);
check('sign-in made in HR', isset($acc['password']));
staff_run('UPDATE employees SET bank_verified_at = ? WHERE id = ?', [staff_now(), $emp]);
staff_run('DELETE FROM notifications');
staff_rec_daily($today);
check('all five done: onboarded', staff_rec_applicant($chidi)['onboarded_at'] !== null);
check('HR and the CEO are told', in_array('Onboarding complete: Chidi Nwosu', notes_for('ceo'), true));
same('off the onboarding list', in_array($chidi, array_column(staff_rec_onboarding_list(), 'id'), true), false);
same('untick: back on it', [staff_rec_tick($hr, $chidi, 'placed', false), staff_rec_applicant($chidi)['onboarded_at']], [null, null]);
staff_rec_tick($hr, $chidi, 'placed', true);
same('only hired people', staff_rec_tick($hr, $tunde, 'checks', true), 'Only hired applicants have onboarding.');

// ---- Not taken, and deletion after 30 days ---------------------------------------------------------------
$ivT = (string) staff_value("SELECT id FROM rec_interviews WHERE applicant_id = ? AND status = 'booked'", [$tunde]);
same('a reason is needed', staff_rec_reject($hr, $tunde, '', true), 'Say briefly why (only staff see this).');
same('not taken', staff_rec_reject($hr, $tunde, 'Lives too far', true), null);
same('booked interviews are cancelled', staff_value('SELECT status FROM rec_interviews WHERE id = ?', [$ivT]), 'cancelled');
check('the regret email is noted', str_contains(implode(' | ', array_column(staff_rec_applicant($tunde)['notes'], 'body')), '“not this time” email'));
check('decided date set', staff_rec_applicant($tunde)['decided_at'] !== null);
check('the regret email promises deletion', str_contains(staff_rec_email_regret(staff_rec_applicant($tunde)), 'deleted in 30 days'));
same('nothing deleted yet', staff_rec_purge($today), 0);
$sub2File = staff_value("SELECT file_stored FROM website_submissions WHERE source_ref = 'career:41'");
// Ngozi (website, with a form) withdrew 31 days ago.
staff_rec_withdraw($hr, $ngozi, 'Took another job');
staff_run('UPDATE rec_applicants SET decided_at = ? WHERE id = ?', [date('Y-m-d H:i:s', strtotime("$today -31 days")), $ngozi]);
$ngoziSub = (string) staff_value('SELECT submission_id FROM rec_applicants WHERE id = ?', [$ngozi]);
same('the daily job deletes after 30 days', staff_rec_daily($today)['deleted'], 1);
same('applicant gone', staff_rec_applicant($ngozi), null);
same('and the website form they sent', staff_value('SELECT COUNT(*) FROM website_submissions WHERE id = ?', [$ngoziSub]), 0);
check('Tunde (decided today) is kept', staff_rec_applicant($tunde) !== null);
check('the hired applicant’s form is untouched', is_file(staff_files_dir() . '/' . $sub2File));

// Delete now, on request.
$spam = staff_rec_add_applicant($hr, ['name' => 'Spam Bot', 'email' => 'bot@example.test', 'source' => 'other'], fake_upload('x.pdf', $pdf));
$spamFile = (string) staff_value('SELECT cv_stored FROM rec_applicants WHERE id = ?', [$spam]);
staff_rec_book($hr, $spam, ['kind' => 'phone', 'date' => $tomorrow, 'time' => '09:00', 'place' => 'Call', 'panel' => ['kemi']]);
same('delete now', staff_rec_delete($hr, $spam), null);
check('gone with its CV, interview and panel', staff_rec_applicant($spam) === null && !is_file(staff_files_dir() . '/' . $spamFile)
    && (int) staff_value('SELECT COUNT(*) FROM rec_interviews WHERE applicant_id = ?', [$spam]) === 0);
check('the panel notice pointing at it is gone too', !in_array('You’re on a panel: Phone screen with Spam Bot', notes_for('kemi'), true));
check('the deletion is audited without personal details', (bool) staff_value("SELECT 1 FROM audit_log WHERE action = 'recruitment.deleted' AND entity_id = ?", [$spam]));

// ---- Overview -------------------------------------------------------------------------------------------
$o = staff_rec_overview();
same('funnel: everyone applied, three hired', [$o['funnel']['applied'] >= 4, $o['funnel']['hired']], [true, 3]);
check('funnel narrows', $o['funnel']['applied'] >= $o['funnel']['screened'] && $o['funnel']['screened'] >= $o['funnel']['offer'] && $o['funnel']['offer'] >= $o['funnel']['hired']);
same('hired this term', $o['hired'], 3);
check('open roles counted by team', $o['open_roles'] === $o['open_teaching'] + $o['open_office'] && $o['open_office'] >= 2);
$chips = staff_rec_chip_counts();
check('chip counts add up', $chips['teaching'] + $chips['office'] <= $chips['active']);

// ---- Every page renders --------------------------------------------------------------------------------
$render = function (callable $fn, array $args, array $get = []) {
    $_GET = $get;
    ob_start();
    try {
        $fn(...$args);
        return ob_get_clean();
    } catch (Throwable $e) {
        ob_end_clean();
        return 'ERROR ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    }
};
// Something still in progress for the pages.
$pending = staff_rec_add_applicant($hr, ['name' => 'Grace Okafor', 'email' => 'grace@example.test', 'source' => 'referral', 'job_id' => $ict], fake_upload('g.pdf', $pdf));
staff_rec_book($hr, $pending, ['kind' => 'interview', 'date' => $tomorrow, 'time' => '14:00', 'place' => 'Video call', 'panel' => ['hr', 'bola']]);
$ivPending = (string) staff_value('SELECT id FROM rec_interviews WHERE applicant_id = ?', [$pending]);
$pages = [
    'overview' => ['staff_page_rec', [$hr]],
    'overview, needs action' => ['staff_page_rec', [$ceo], ['chip' => 'needs']],
    'jobs' => ['staff_page_rec_jobs', [$hr]],
    'jobs, everything' => ['staff_page_rec_jobs', [$hr], ['status' => 'all', 'team' => 'office']],
    'new job' => ['staff_page_rec_job_new', [$hr]],
    'one job' => ['staff_page_rec_job', [$hr, $maths]],
    'edit job' => ['staff_page_rec_job', [$hr, $ict], ['edit' => '1']],
    'applicants' => ['staff_page_rec_applicants', [$hr]],
    'applicants, filtered' => ['staff_page_rec_applicants', [$hr], ['stage' => 'all', 'source' => 'website', 'needs' => '1', 'q' => 'a']],
    'talent pool' => ['staff_page_rec_pool', [$hr]],
    'add applicant' => ['staff_page_rec_applicant_new', [$hr]],
    'applicant in progress' => ['staff_page_rec_applicant', [$hr, $pending]],
    'applicant hired (onboarding)' => ['staff_page_rec_applicant', [$hr, $chidi]],
    'applicant not taken' => ['staff_page_rec_applicant', [$ceo, $tunde]],
    'offers' => ['staff_page_rec_offers', [$hr]],
    'onboarding' => ['staff_page_rec_onboarding', [$hr]],
    'interviews' => ['staff_page_rec_interviews', [$hr]],
    'one interview (HR)' => ['staff_page_rec_interview', [$hr, $iv]],
    'one interview (panel teacher)' => ['staff_page_rec_interview', [$bola, $ivPending]],
    'home with interviews' => ['staff_page_home', [$bola]],
];
foreach ($pages as $name => $spec) {
    $html = $render($spec[0], $spec[1], $spec[2] ?? []);
    check("page renders: $name", str_contains($html, '</html>') && !str_starts_with($html, 'ERROR'), mb_substr($html, 0, 300));
}
$html = $render('staff_page_rec_interview', [$kemi, $ivPending]);
check('someone not on the panel can’t open it', !str_contains($html, 'Grace Okafor'));
$html = $render('staff_page_rec_interview', [$bola, $ivPending]);
check('the panel teacher sees it, but no Recruitment tabs', str_contains($html, 'Grace Okafor') && !str_contains($html, '/recruitment/applicants"'));
$html = $render('staff_page_home', [$bola]);
check('Bola’s home shows the interview', str_contains($html, 'Interviews you’re on') && str_contains($html, 'Grace Okafor'));
$html = $render('staff_page_home', [$kemi]);
check('Kemi’s home doesn’t', !str_contains($html, 'Grace Okafor'));
$html = $render('staff_page_rec_applicant', [$hr, $pending]);
check('HR sees the actions', str_contains($html, 'Book interview') && str_contains($html, 'Make an offer') && str_contains($html, 'Not taken'));
check('HR can see the salary field (salary.read)', str_contains($html, 'Monthly salary'));
$html = $render('staff_page_rec_applicant', [$hr, $chidi]);
check('the hired page shows onboarding and the HR link', str_contains($html, 'Onboarding') && str_contains($html, '/hr/' . $emp));
$html = $render('staff_page_rec', [$hr]);
check('overview shows the stats and funnel', str_contains($html, 'Hiring stages, this term') && str_contains($html, 'Open roles'));

echo ($failures ? "$failures FAILED, " : '') . "$passes passed" . PHP_EOL;
exit($failures ? 1 : 0);
