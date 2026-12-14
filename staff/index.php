<?php
/**
 * staff.hltsltd.com: every request that isn't a real file comes here (staff/.htaccess).
 *
 * Stage 0 only has a holding page and the server checks. Sign-in and the app itself come in
 * Stage 1; until cutover, staff keep using the current app.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/staffapp/bootstrap.php';

staff_send_headers();

switch (staff_request_path()) {
    case '/':
        staff_view('holding');
        break;

    case '/health':
        $checks = staff_health_checks();
        $ok = staff_health_ok($checks);
        if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html')) {
            staff_view('health', ['checks' => $checks, 'ok' => $ok], $ok ? 200 : 503);
        } else {
            staff_json(['ok' => $ok, 'checks' => $checks], $ok ? 200 : 503);
        }
        break;

    default:
        staff_view('not-found', [], 404);
}
