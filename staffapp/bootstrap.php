<?php
/**
 * Every staff app entry point starts here (staff/index.php, bin/staff-migrate.php, tests).
 *
 * The staff app (staff.hltsltd.com) lives in the same codebase as the website and reads the
 * same config/config.local.php, but it has its own database, its own sign-in and its own
 * headers. It deliberately does not load lib/app.php: the website's session cookie and admin
 * logins must never mix with staff sign-ins.
 *
 *   staff/      public folder, the document root of staff.hltsltd.com
 *   staffapp/   private code, never served (blocked in the root .htaccess)
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}
if (!defined('STORAGE_DIR')) {
    define('STORAGE_DIR', APP_ROOT . '/storage');
}
define('STAFF_ROOT', __DIR__);

require_once APP_ROOT . '/lib/config.php';
require_once __DIR__ . '/lib/http.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/health.php';
require_once __DIR__ . '/lib/security.php';
require_once __DIR__ . '/lib/permissions.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/files.php';
require_once __DIR__ . '/lib/photos.php';
require_once __DIR__ . '/lib/spreadsheet.php';
require_once __DIR__ . '/lib/accounting.php';
require_once __DIR__ . '/lib/acct-reports.php';
require_once __DIR__ . '/lib/acct-bank.php';
require_once __DIR__ . '/lib/payroll.php';
require_once __DIR__ . '/lib/payroll-pay.php';
require_once __DIR__ . '/lib/pdf.php';
require_once __DIR__ . '/lib/finance.php';
require_once __DIR__ . '/lib/finance-pay.php';
require_once __DIR__ . '/lib/expenses.php';
require_once __DIR__ . '/lib/budget.php';
require_once __DIR__ . '/lib/crm.php';
require_once __DIR__ . '/lib/crm-prices.php';
require_once __DIR__ . '/lib/website-intake.php';
require_once __DIR__ . '/lib/recruitment.php';
require_once __DIR__ . '/lib/tasks.php';
require_once __DIR__ . '/lib/attendance.php';
require_once __DIR__ . '/lib/teaching.php';
require_once __DIR__ . '/lib/hr.php';
require_once __DIR__ . '/lib/messages.php';
require_once __DIR__ . '/routes.php';
require_once __DIR__ . '/pages/account.php';
require_once __DIR__ . '/pages/hr.php';
require_once __DIR__ . '/pages/messages.php';
require_once __DIR__ . '/pages/accounts.php';
require_once __DIR__ . '/pages/payroll.php';
require_once __DIR__ . '/pages/finance.php';
require_once __DIR__ . '/pages/crm.php';
require_once __DIR__ . '/pages/recruitment.php';
require_once __DIR__ . '/pages/tasks.php';
require_once __DIR__ . '/pages/attendance.php';
require_once __DIR__ . '/pages/teaching.php';

date_default_timezone_set((string) config('timezone', 'Africa/Lagos'));

error_reporting(E_ALL);
ini_set('display_errors', config('debug') && PHP_SAPI === 'cli' ? '1' : '0');
if (PHP_SAPI !== 'cli') {
    if (!is_dir(STORAGE_DIR . '/logs')) {
        @mkdir(STORAGE_DIR . '/logs', 0775, true);
    }
    ini_set('log_errors', '1');
    ini_set('error_log', STORAGE_DIR . '/logs/staff-php-errors.log');
}
