<?php
/**
 * The staff app's once-a-day jobs: overdue invoice alerts, reminder emails to clients, budget
 * alerts, and locking fully paid payroll months. They also run by themselves the first time
 * anyone uses the app each day; a cron job makes them run even on quiet days.
 *
 *   hPanel > Advanced > Cron Jobs, daily at 07:00:
 *   php /home/USER/public_html/bin/staff-daily.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/staffapp/bootstrap.php';

$r = staff_daily_jobs(true);
echo json_encode($r, JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit(isset($r['error']) ? 1 : 0);
