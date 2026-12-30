<?php
/**
 * Job openings come from the staff app once it can be reached, so HR posts a role in ONE place
 * (Recruitment) and the careers page follows within the hour.
 *
 * Fetched with a signed request (the shared app_sync secret, like the price list), kept in
 * storage/cache/app-jobs.json and refreshed by the cron job (bin/app-sync.php) and when an admin
 * opens "Staff app sync". Public pages only fetch for themselves when the copy is over an hour old.
 * Until the first good fetch (the old staff app has no job list), the jobs written in this
 * website's admin are shown instead.
 */

const APP_JOBS_REFRESH_SECONDS = 900;      // cron / admin refresh
const APP_JOBS_STALE_SECONDS = 3600;       // a public page fetches only when the copy is older than this
const APP_JOBS_RETRY_SECONDS = 600;

function app_jobs_file(): string
{
    return STORAGE_DIR . '/cache/app-jobs.json';
}

function app_jobs_cache(): ?array
{
    $file = app_jobs_file();
    $cached = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    return is_array($cached) ? $cached : null;
}

/**
 * The staff app's open jobs (still open today), or null to use the website's own list.
 * $maxAge: fetch again when the saved copy is older than this many seconds.
 */
function app_jobs(int $maxAge = APP_JOBS_STALE_SECONDS): ?array
{
    static $memo = [];
    if (!array_key_exists($maxAge, $memo)) {
        $cached = app_jobs_cache();
        $jobs = is_array($cached['jobs'] ?? null) ? $cached['jobs'] : null;
        $fresh = $cached && ($cached['at'] ?? 0) > time() - $maxAge;
        $triedRecently = $cached && ($cached['tried'] ?? 0) > time() - APP_JOBS_RETRY_SECONDS;
        if (!$fresh && !$triedRecently && app_sync_enabled()) {
            $fetched = app_jobs_fetch();
            $save = ['at' => $fetched !== null ? time() : ($cached['at'] ?? 0), 'tried' => time(), 'jobs' => $fetched ?? $jobs];
            $file = app_jobs_file();
            if (!is_dir(dirname($file))) {
                @mkdir(dirname($file), 0755, true);
            }
            @file_put_contents($file, json_encode($save), LOCK_EX);
            $jobs = $save['jobs'];
        }
        $memo[$maxAge] = $jobs;
    }
    if ($memo[$maxAge] === null || !app_sync_enabled()) {
        return null;
    }
    $today = date('Y-m-d');
    return array_values(array_filter($memo[$maxAge], fn ($j) => empty($j['closes_on']) || $j['closes_on'] >= $today));
}

/** Ask the app for its open jobs. Returns the checked list (maybe empty), or null if it couldn't be read. */
function app_jobs_fetch(): ?array
{
    $base = app_base_url();
    if ($base === '') {
        return null;
    }
    $timestamp = (string) time();
    $signature = hash_hmac('sha256', $timestamp . '.jobs.', trim((string) config('app_sync.secret')));
    $ch = curl_init($base . '/api/webhooks/website/jobs');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'X-HLTS-Timestamp: ' . $timestamp, 'X-HLTS-Signature: ' . $signature],
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $json = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || !is_array($json) || empty($json['ok'])) {
        return null; // the old app has no job list: quietly use the website's own
    }
    $jobs = app_jobs_check($json);
    if ($jobs === null) {
        log_event('APP_JOBS_INVALID');
    }
    return $jobs;
}

/** Keep only well-formed jobs; refuse the whole list if it isn't a list. */
function app_jobs_check(array $json): ?array
{
    if (!is_array($json['jobs'] ?? null) || !array_is_list($json['jobs'])) {
        return null;
    }
    $out = [];
    $text = fn ($v, int $max) => is_string($v) ? mb_substr(trim($v), 0, $max) : '';
    foreach ($json['jobs'] as $j) {
        if (!is_array($j)) {
            continue;
        }
        $slug = $text($j['slug'] ?? null, 180);
        $title = $text($j['title'] ?? null, 160);
        if (!preg_match('/^[a-z0-9-]+$/', $slug) || $title === '') {
            continue;
        }
        $closes = $text($j['closes_on'] ?? null, 10);
        $out[] = [
            'slug' => $slug, 'title' => $title, 'job_type' => $text($j['job_type'] ?? null, 40) ?: 'Full-time',
            'location' => $text($j['location'] ?? null, 160), 'summary' => $text($j['summary'] ?? null, 300),
            'body' => $text($j['body'] ?? null, 8000), 'closes_on' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $closes) ? $closes : null,
            'starts' => $text($j['starts'] ?? null, 80) ?: null,
        ];
    }
    return $out;
}

function app_jobs_status(): string
{
    $cached = app_jobs_cache();
    if (!app_sync_enabled() || !$cached || !is_array($cached['jobs'] ?? null)) {
        return 'Showing the jobs written in this website’s admin (the staff app’s job list hasn’t been reached).';
    }
    return 'Jobs come from Recruitment in the staff app (' . count($cached['jobs']) . ' open). Last updated ' . date('j M, g:ia', (int) $cached['at']) . '.';
}
