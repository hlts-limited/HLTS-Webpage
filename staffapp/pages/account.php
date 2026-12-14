<?php
/**
 * My profile, notifications and confirming the password before sensitive steps.
 */

declare(strict_types=1);

function staff_page_confirm(array $session, array $vars = [], int $status = 200): void
{
    staff_app_view($session, 'confirm', $vars + ['title' => 'Confirm it’s you', 'next' => staff_safe_return($_GET['next'] ?? $_POST['next'] ?? '/')], $status);
}

function staff_post_confirm(array $session): void
{
    if (!staff_rate_limit('confirm|' . $session['user_id'], 5, 300)) {
        staff_page_confirm($session, ['error' => 'Too many attempts. Wait 5 minutes and try again.'], 429);
        return;
    }
    if (!staff_check_password($session['user'], (string) ($_POST['password'] ?? ''))) {
        staff_audit('auth.confirm_failed', $session['user_id'], 'user', $session['user_id']);
        staff_page_confirm($session, ['error' => 'That password isn’t right.'], 422);
        return;
    }
    staff_rate_limit_clear('confirm|' . $session['user_id']);
    staff_run('UPDATE sessions SET verified_at = ? WHERE id = ?', [staff_now(), $session['id']]);
    staff_redirect(staff_safe_return($_POST['next'] ?? '/'));
}

function staff_page_me(array $session, array $vars = [], int $status = 200): void
{
    $employee = staff_employee_for_user($session['user_id']);
    $pending = $employee ? staff_one("SELECT * FROM bank_change_requests WHERE employee_id = ? AND status = 'pending' ORDER BY created_at DESC LIMIT 1", [$employee['id']]) : null;
    $lastDeclined = $employee ? staff_one("SELECT review_note, created_at FROM bank_change_requests WHERE employee_id = ? AND status = 'rejected' ORDER BY reviewed_at DESC LIMIT 1", [$employee['id']]) : null;
    staff_app_view($session, 'me', $vars + [
        'title' => 'My profile',
        'employee' => $employee,
        'documents' => $employee ? staff_employee_documents($employee['id']) : [],
        'pendingBank' => $pending,
        'lastDeclined' => $lastDeclined,
        'bankName' => $employee ? staff_decrypt($employee['bank_name_enc']) : null,
        'flash' => staff_take_flash($session),
    ], $status);
}

function staff_post_my_document(array $session): void
{
    $employee = staff_employee_for_user($session['user_id']);
    if (!$employee) {
        staff_page_me($session, ['error' => 'Your sign-in isn’t linked to a staff record. Ask HR.'], 422);
        return;
    }
    $error = staff_add_document($employee, (string) ($_POST['kind'] ?? ''), (string) ($_POST['title'] ?? ''), staff_parse_date($_POST['expires_on'] ?? null), $_FILES['file'] ?? null, $session);
    if ($error) {
        staff_page_me($session, ['error' => $error], 422);
        return;
    }
    staff_flash($session, 'Uploaded. HR will check it.');
    staff_redirect('/me#documents');
}

function staff_post_my_bank(array $session): void
{
    if (!staff_require_recent($session, 30, '/me#bank')) {
        return;
    }
    $employee = staff_employee_for_user($session['user_id']);
    if (!$employee) {
        staff_page_me($session, ['error' => 'Your sign-in isn’t linked to a staff record. Ask HR.'], 422);
        return;
    }
    $result = staff_request_bank_change($employee, $_POST, $session);
    if (isset($result['error'])) {
        staff_page_me($session, ['bankError' => $result['error'], 'bankCheck' => !empty($result['check']), 'bankInput' => $_POST], 422);
        return;
    }
    staff_flash($session, 'Submitted. Finance will verify it before your next payroll.');
    staff_redirect('/me#bank');
}

function staff_post_my_bank_cancel(array $session): void
{
    $employee = staff_employee_for_user($session['user_id']);
    if ($employee) {
        staff_cancel_bank_change($employee, $session);
        staff_flash($session, 'Change cancelled.');
    }
    staff_redirect('/me#bank');
}

/** Open a notification: mark it read and go where it points. */
function staff_page_notification(array $session, string $id): void
{
    $n = staff_one('SELECT * FROM notifications WHERE id = ? AND user_id = ?', [(int) $id, $session['user_id']]);
    if (!$n) {
        staff_redirect('/');
        return;
    }
    staff_run('UPDATE notifications SET read_at = ? WHERE id = ? AND read_at IS NULL', [staff_now(), $n['id']]);
    staff_redirect(staff_safe_return($n['href'] ?: '/'));
}

function staff_post_notifications_read(array $session): void
{
    staff_run('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL', [staff_now(), $session['user_id']]);
    staff_redirect('/');
}

function staff_post_my_photo(array $session): void
{
    $employee = staff_employee_for_user($session['user_id']);
    if (!$employee) {
        staff_flash($session, 'There’s no staff record for your sign-in yet. Ask Welfare / HR.');
        staff_redirect('/me');
        return;
    }
    staff_post_photo($session, $employee, '/me');
}
