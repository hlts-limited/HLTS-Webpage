<?php
/**
 * Every address of the staff app and what handles it. staff/index.php calls staff_dispatch().
 */

declare(strict_types=1);

function staff_dispatch(string $method, string $path): void
{
    // Public: no sign-in needed.
    $public = [
        'GET /health' => 'staff_page_health',
        'GET /sign-in' => 'staff_page_sign_in',
        'POST /sign-in' => 'staff_post_sign_in',
        'GET /sign-in/code' => 'staff_page_sign_in_code',
        'POST /sign-in/code' => 'staff_post_sign_in_code',
        'GET /handoff' => 'staff_page_handoff',
        'POST /handoff/issue' => 'staff_api_handoff_issue',
    ];
    // Signed in, even before a required password change or 2-step set-up.
    $setup = [
        'POST /sign-out' => 'staff_post_sign_out',
        'GET /account/password' => 'staff_page_password',
        'POST /account/password' => 'staff_post_password',
        'GET /account/security' => 'staff_page_security',
        'POST /account/security/two-factor' => 'staff_post_two_factor',
    ];

    $key = $method . ' ' . $path;

    if (!staff_sign_in_open() && $key !== 'GET /health') {
        staff_view('holding', [], $path === '/' ? 200 : 404);
        return;
    }

    if ($method === 'POST' && $key !== 'POST /handoff/issue' && !staff_same_origin()) {
        staff_view('message', ['title' => 'Refused', 'heading' => 'This form came from another site', 'text' => 'For your safety it was ignored. Go back and try again.'], 403);
        return;
    }

    if (isset($public[$key])) {
        $public[$key]();
        return;
    }

    $session = staff_current_session();
    if (!$session) {
        if ($method === 'GET') {
            staff_redirect('/sign-in' . ($path !== '/' ? '?next=' . rawurlencode(staff_request_uri()) : ''));
        } else {
            staff_redirect('/sign-in');
        }
        return;
    }
    if ($method === 'POST' && !staff_csrf_valid($session, $_POST['_csrf'] ?? null)) {
        staff_view('message', ['title' => 'Expired', 'heading' => 'This page had expired', 'text' => 'Go back, reload the page and try again.'], 400);
        return;
    }

    if (isset($setup[$key])) {
        $setup[$key]($session);
        return;
    }

    $pending = staff_pending_requirement($session);
    if ($pending === 'password') {
        staff_redirect('/account/password');
        return;
    }
    if ($pending === 'two_factor') {
        staff_redirect('/account/security?required=1');
        return;
    }

    if ($key === 'GET /') {
        staff_page_home($session);
        return;
    }
    foreach (staff_nav() as $item) {
        if ($method === 'GET' && $item['path'] === $path) {
            if ($item['permission'] !== null && !staff_can($session['roles'], $item['permission'])) {
                staff_app_view($session, 'denied', ['title' => 'No access'], 403);
                return;
            }
            staff_app_view($session, 'coming', ['title' => $item['label'], 'item' => $item]);
            return;
        }
    }
    staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
}

// ---- Helpers -----------------------------------------------------------------------------------

/** Sign-in opens once accounts are copied across. Local preview (php -S) always has it open. */
function staff_sign_in_open(): bool
{
    return PHP_SAPI === 'cli-server' || PHP_SAPI === 'cli' || (bool) config('staff.sign_in_open', false);
}

function staff_redirect(string $to, int $status = 303): void
{
    header('Location: ' . $to, true, $status);
}

function staff_request_uri(): string
{
    return staff_safe_return((string) ($_SERVER['REQUEST_URI'] ?? '/'));
}

/** A page inside the app frame (menu, top bar). */
function staff_app_view(array $session, string $view, array $vars = [], int $status = 200): void
{
    staff_view('app/' . $view, $vars + ['session' => $session], $status);
}

function staff_json_body(): array
{
    $data = json_decode((string) file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

// ---- Public pages ------------------------------------------------------------------------------

function staff_page_health(): void
{
    $checks = staff_health_checks();
    $ok = staff_health_ok($checks);
    if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html')) {
        staff_view('health', ['checks' => $checks, 'ok' => $ok], $ok ? 200 : 503);
    } else {
        staff_json(['ok' => $ok, 'checks' => $checks], $ok ? 200 : 503);
    }
}

function staff_page_sign_in(array $vars = [], int $status = 200): void
{
    if (staff_current_session()) {
        staff_redirect(staff_safe_return($_GET['next'] ?? '/'));
        return;
    }
    staff_view('sign-in', $vars + ['next' => staff_safe_return($_GET['next'] ?? $_POST['next'] ?? '/'), 'login' => ''], $status);
}

function staff_post_sign_in(): void
{
    $login = trim((string) ($_POST['login'] ?? ''));
    $result = staff_sign_in_with_password($login, (string) ($_POST['password'] ?? ''));
    $next = staff_safe_return($_POST['next'] ?? '/');
    if (isset($result['error'])) {
        staff_page_sign_in(['error' => $result['error'], 'login' => $login, 'next' => $next], 422);
        return;
    }
    staff_redirect($result['ok'] === 'needs_code' ? '/sign-in/code?next=' . rawurlencode($next) : $next);
}

function staff_page_sign_in_code(array $vars = [], int $status = 200): void
{
    if (!staff_flow_get('two_factor')) {
        staff_redirect('/sign-in');
        return;
    }
    staff_view('sign-in-code', $vars + ['next' => staff_safe_return($_GET['next'] ?? $_POST['next'] ?? '/')], $status);
}

function staff_post_sign_in_code(): void
{
    $result = staff_sign_in_with_code((string) ($_POST['code'] ?? ''));
    $next = staff_safe_return($_POST['next'] ?? '/');
    if (isset($result['error'])) {
        if (!empty($result['restart'])) {
            staff_page_sign_in(['error' => $result['error'], 'next' => $next], 422);
            return;
        }
        staff_page_sign_in_code(['error' => $result['error'], 'next' => $next], 422);
        return;
    }
    staff_redirect($next);
}

function staff_page_handoff(): void
{
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    $to = staff_handoff_redeem((string) ($_GET['pass'] ?? ''));
    if ($to === null) {
        // Expired or used: they just sign in with their unchanged details.
        staff_redirect('/sign-in');
        return;
    }
    staff_redirect($to);
}

/** Server to server, from the old address only (shared secret). */
function staff_api_handoff_issue(): void
{
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $given = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : null;
    if (!staff_handoff_secret_ok($given)) {
        staff_json(['error' => 'not allowed'], 403);
        return;
    }
    if (!staff_rate_limit('handoff-issue', 600, 60)) {
        staff_json(['error' => 'busy'], 429);
        return;
    }
    $body = staff_json_body();
    $url = staff_handoff_issue((string) ($body['token'] ?? ''), (string) ($body['return_to'] ?? '/'));
    staff_json($url ? ['url' => $url] : ['url' => null]);
}

// ---- Signed in ---------------------------------------------------------------------------------

function staff_post_sign_out(array $session): void
{
    staff_sign_out();
    staff_redirect('/sign-in');
}

function staff_page_home(array $session): void
{
    staff_app_view($session, 'home', ['title' => 'Home']);
}

function staff_page_password(array $session, array $vars = [], int $status = 200): void
{
    staff_app_view($session, 'password', $vars + ['title' => 'Change password'], $status);
}

function staff_post_password(array $session): void
{
    $current = (string) ($_POST['current'] ?? '');
    $new = (string) ($_POST['new'] ?? '');
    if (!staff_rate_limit('password-change|' . $session['user_id'], 5, 900)) {
        staff_page_password($session, ['error' => 'Too many attempts. Wait 15 minutes and try again.'], 429);
        return;
    }
    if (!staff_check_password($session['user'], $current)) {
        staff_page_password($session, ['error' => 'Your current password isn’t right.'], 422);
        return;
    }
    if ($new !== (string) ($_POST['confirm'] ?? '')) {
        staff_page_password($session, ['error' => 'The two new passwords don’t match.'], 422);
        return;
    }
    if (hash_equals($current, $new)) {
        staff_page_password($session, ['error' => 'Choose a password different from your current one.'], 422);
        return;
    }
    $problem = staff_password_problem($new, $session['user']);
    if ($problem) {
        staff_page_password($session, ['error' => $problem], 422);
        return;
    }
    staff_set_password($session['user_id'], $new);
    staff_end_all_sessions($session['user_id'], $session['id']);
    staff_audit('auth.password_changed', $session['user_id'], 'user', $session['user_id']);
    staff_redirect('/account/security?changed=1');
}

function staff_page_security(array $session, array $vars = [], int $status = 200): void
{
    $setupSecret = null;
    if (!(int) $session['user']['two_factor_enabled']) {
        $flow = staff_flow_get('two_factor_setup');
        $setupSecret = $flow ? staff_decrypt($flow['challenge']) : null;
        if ($setupSecret === null) {
            $setupSecret = totp_new_secret();
            staff_flow_start('two_factor_setup', $session['user_id'], staff_encrypt($setupSecret));
        }
    }
    staff_app_view($session, 'security', $vars + [
        'title' => 'Security',
        'setupSecret' => $setupSecret,
        'required' => staff_pending_requirement($session) === 'two_factor',
    ], $status);
}

function staff_post_two_factor(array $session): void
{
    if ((int) $session['user']['two_factor_enabled']) {
        staff_redirect('/account/security');
        return;
    }
    $flow = staff_flow_get('two_factor_setup');
    $secret = $flow && $flow['user_id'] === $session['user_id'] ? staff_decrypt($flow['challenge']) : null;
    if ($secret === null) {
        staff_redirect('/account/security');
        return;
    }
    if (!staff_rate_limit('two-factor-setup|' . $session['user_id'], 10, 900)) {
        staff_page_security($session, ['error' => 'Too many attempts. Wait 15 minutes and try again.'], 429);
        return;
    }
    $codes = staff_enable_two_factor($session['user_id'], $secret, (string) ($_POST['code'] ?? ''));
    if ($codes === null) {
        staff_page_security($session, ['error' => 'That code didn’t match. Check the time on your phone is automatic, and try the newest code.'], 422);
        return;
    }
    staff_flow_end($flow);
    $session = staff_current_session(true);
    staff_page_security($session, ['backupCodes' => $codes]);
}
