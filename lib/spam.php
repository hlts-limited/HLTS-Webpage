<?php
/**
 * Spam checks for the public forms, on top of the honeypot, CSRF token and rate limit.
 *
 * - Scam text: link-spam markers, huge dollar amounts, known spam link shorteners, link floods.
 * - Too fast: every form carries a signed "started" time; people take more than a few seconds.
 * - Cloudflare Turnstile: an invisible human check, only when both keys are set in config.
 *
 * Spam gets the normal thank-you (so bots learn nothing) but is not saved, emailed or sent to the app.
 */

const FORM_MIN_SECONDS = 3;

/** Link shorteners and hosts used by the contact-form spam waves of Nov–Dec 2026. */
const SPAM_HOSTS = ['1borsa.com', 'shorto.link', 'tau.lu', 'trb.link', 'myip.kr'];

/** Why this submission looks like spam, or null when it looks like a person wrote it. */
function spam_reason(array $data): ?string
{
    $text = '';
    array_walk_recursive($data, function ($v) use (&$text) {
        if (is_string($v)) {
            $text .= ' ' . $v;
        }
    });
    if (str_contains($text, '$>$>')) {
        return 'marker';
    }
    // Captcha-solver adverts ("XEvil 7.0 automatically solve most kind of captchas…").
    if (stripos($text, 'xevil') !== false) {
        return 'xevil';
    }
    // "$50,000,000", "$150,000,000": millions of dollars in a message to an edtech company.
    if (preg_match('/\$\s?\d{1,3}(,\d{3}){2,}/', $text)) {
        return 'money';
    }
    foreach (SPAM_HOSTS as $host) {
        if (stripos($text, $host) !== false) {
            return 'host';
        }
    }
    if (preg_match_all('~https?://~i', $text) > 3) {
        return 'links';
    }
    return null;
}

/** Hidden field: when the form was shown, signed so it can't be faked. */
function form_started_field(?int $at = null): string
{
    $at ??= time();
    return '<input type="hidden" name="started" value="' . $at . '.' . form_started_sig($at) . '">';
}

function form_started_sig(int $at): string
{
    return substr(hash_hmac('sha256', 'form-started|' . $at, (string) config('app_key')), 0, 16);
}

/**
 * True when the form came back faster than a person could fill it, or with a forged time.
 * A missing field is allowed, so pages opened before this check went live still work.
 */
function form_too_fast(array $post, ?int $now = null): bool
{
    $value = $post['started'] ?? null;
    if ($value === null || $value === '') {
        return false;
    }
    if (!is_string($value) || !preg_match('/^(\d{9,11})\.([0-9a-f]{16})$/', $value, $m)) {
        return true;
    }
    if (!hash_equals(form_started_sig((int) $m[1]), $m[2])) {
        return true;
    }
    return (($now ?? time()) - (int) $m[1]) < FORM_MIN_SECONDS;
}

function turnstile_enabled(): bool
{
    return trim((string) config('turnstile.site_key')) !== '' && trim((string) config('turnstile.secret_key')) !== '';
}

/** The Turnstile box (usually invisible); empty when Turnstile is off. */
function turnstile_widget(): string
{
    if (!turnstile_enabled()) {
        return '';
    }
    return '<div class="cf-turnstile" data-sitekey="' . h((string) config('turnstile.site_key')) . '" data-appearance="interaction-only" data-size="flexible"></div>';
}

/** Ask Cloudflare whether the visitor passed. Passes when Turnstile is off or Cloudflare can't be reached. */
function turnstile_passed(array $post): bool
{
    if (!turnstile_enabled()) {
        return true;
    }
    $token = $post['cf-turnstile-response'] ?? '';
    if (!is_string($token) || $token === '' || strlen($token) > 2048) {
        return false;
    }
    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['secret' => (string) config('turnstile.secret_key'), 'response' => $token, 'remoteip' => client_ip()]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $status >= 500) {
        // Don't lose real enquiries when Cloudflare is down; the other checks still apply.
        log_event('TURNSTILE_UNREACHABLE', (string) $status);
        return true;
    }
    $result = json_decode((string) $body, true);
    return !empty($result['success']);
}
