<?php
/**
 * staff.hltsltd.com: every request that isn't a real file comes here (staff/.htaccess).
 * The addresses and their handlers are in staffapp/routes.php.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/staffapp/bootstrap.php';

staff_send_headers();
header('Cache-Control: no-store');

try {
    staff_dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', staff_request_path());
} catch (Throwable $e) {
    error_log('[staff] ' . $e::class . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        staff_view('message', ['title' => 'Error', 'heading' => 'Something went wrong', 'text' => 'Please try again. If it keeps happening, tell the developer.'], 500);
    }
}
