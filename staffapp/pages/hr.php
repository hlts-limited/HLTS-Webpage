<?php
/**
 * HR pages: staff list, profiles, adding and editing staff, sign-ins, documents and
 * verifying salary accounts.
 */

declare(strict_types=1);

/** The staff record from the address, or a not-found page. */
function staff_hr_load(array $session, string $id): ?array
{
    $employee = staff_employee($id);
    if (!$employee) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return null;
    }
    return $employee;
}

function staff_page_hr(array $session): void
{
    $search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
    $department = mb_substr(trim((string) ($_GET['department'] ?? '')), 0, 120);
    $status = in_array($_GET['status'] ?? 'active', ['active', 'left', 'all'], true) ? ($_GET['status'] ?? 'active') : 'active';
    staff_app_view($session, 'hr', [
        'title' => 'HR',
        'current' => '/hr',
        'rows' => staff_employee_list($search, $department, $status),
        'search' => $search,
        'department' => $department,
        'status' => $status,
        'departments' => staff_departments(),
        'pendingDocs' => staff_can($session['roles'], 'documents.review') ? (int) staff_value("SELECT COUNT(*) FROM employee_documents WHERE status = 'pending' AND deleted_at IS NULL") : 0,
        'pendingBank' => staff_can($session['roles'], 'bank.approve') ? (int) staff_value("SELECT COUNT(*) FROM bank_change_requests WHERE status = 'pending'") : 0,
        'flash' => staff_take_flash($session),
    ]);
}

function staff_page_hr_new(array $session, array $vars = [], int $status = 200): void
{
    staff_app_view($session, 'hr-form', $vars + [
        'title' => 'Add staff',
        'current' => '/hr',
        'employee' => null,
        'input' => $vars['input'] ?? [],
        'departments' => staff_departments(),
        'canSalary' => staff_can($session['roles'], 'employees.salary.write'),
    ], $status);
}

function staff_post_hr_new(array $session): void
{
    $canSalary = staff_can($session['roles'], 'employees.salary.write');
    [$values, $error] = staff_employee_input($_POST, $canSalary);
    if ($error) {
        staff_page_hr_new($session, ['error' => $error, 'input' => $_POST], 422);
        return;
    }
    $id = staff_create_employee($values, $session);
    staff_flash($session, 'Staff record added with code ' . staff_employee($id)['employee_code'] . '.');
    staff_redirect('/hr/' . $id);
}

function staff_page_hr_profile(array $session, string $id, array $vars = [], int $status = 200): void
{
    $employee = staff_hr_load($session, $id);
    if (!$employee) {
        return;
    }
    $user = $employee['user_id'] ? staff_find_user($employee['user_id']) : null;
    staff_audit('employee.viewed', $session['user_id'], 'employee', $employee['id']);
    staff_app_view($session, 'hr-profile', $vars + [
        'title' => $employee['full_name'],
        'current' => '/hr',
        'employee' => $employee,
        'user' => $user,
        'documents' => staff_employee_documents($employee['id']),
        'pendingBank' => staff_one("SELECT last4, created_at FROM bank_change_requests WHERE employee_id = ? AND status = 'pending'", [$employee['id']]),
        'bankName' => staff_decrypt($employee['bank_name_enc']),
        'flash' => staff_take_flash($session),
    ], $status);
}

function staff_page_hr_edit(array $session, string $id, array $vars = [], int $status = 200): void
{
    $employee = staff_hr_load($session, $id);
    if (!$employee) {
        return;
    }
    staff_app_view($session, 'hr-form', $vars + [
        'title' => 'Edit ' . $employee['full_name'],
        'current' => '/hr',
        'employee' => $employee,
        'input' => $vars['input'] ?? $employee + ['salary' => $employee['salary_kobo'] ? (string) ($employee['salary_kobo'] / 100) : ''],
        'departments' => staff_departments(),
        'canSalary' => staff_can($session['roles'], 'employees.salary.write'),
    ], $status);
}

function staff_post_hr_edit(array $session, string $id): void
{
    $employee = staff_hr_load($session, $id);
    if (!$employee) {
        return;
    }
    $canSalary = staff_can($session['roles'], 'employees.salary.write');
    [$values, $error] = staff_employee_input($_POST, $canSalary, $employee);
    if ($error) {
        staff_page_hr_edit($session, $id, ['error' => $error, 'input' => $_POST], 422);
        return;
    }
    if ($canSalary && (int) $values['salary_kobo'] !== (int) $employee['salary_kobo']) {
        if (!staff_require_recent($session, 15, '/hr/' . $id . '/edit')) {
            return;
        }
        staff_audit('employee.salary_changed', $session['user_id'], 'employee', $id, ['from' => (int) $employee['salary_kobo'], 'to' => $values['salary_kobo']]);
    }
    staff_update_employee($employee, $values, $session);
    staff_flash($session, 'Saved.');
    staff_redirect('/hr/' . $id);
}

function staff_post_hr_exit(array $session, string $id): void
{
    $employee = staff_hr_load($session, $id);
    if (!$employee) {
        return;
    }
    if (($_POST['action'] ?? '') === 'reinstate') {
        staff_set_employee_exit($employee, null, null, $session);
        staff_flash($session, 'Marked as working here again. Their sign-in stays off until HR switches it back on.');
        staff_redirect('/hr/' . $id);
        return;
    }
    $date = staff_parse_date($_POST['exit_date'] ?? null);
    $type = (string) ($_POST['exit_type'] ?? '');
    if (!$date || !isset(STAFF_EXIT_TYPES[$type])) {
        staff_page_hr_profile($session, $id, ['error' => 'Choose the last day and how they left.'], 422);
        return;
    }
    if ($employee['user_id'] === $session['user_id']) {
        staff_page_hr_profile($session, $id, ['error' => 'You can’t record your own exit.'], 422);
        return;
    }
    staff_set_employee_exit($employee, $date, $type, $session);
    staff_flash($session, 'Recorded. Their sign-in has been switched off.');
    staff_redirect('/hr/' . $id);
}

function staff_post_hr_account(array $session, string $id): void
{
    $employee = staff_hr_load($session, $id);
    if (!$employee) {
        return;
    }
    $result = staff_create_account($employee, (string) ($_POST['role'] ?? ''), $session);
    if (isset($result['error'])) {
        staff_page_hr_profile($session, $id, ['error' => $result['error']], 422);
        return;
    }
    staff_page_hr_profile($session, $id, ['temporaryPassword' => $result['password'], 'passwordFor' => 'new']);
}

function staff_post_hr_role(array $session, string $id): void
{
    $employee = staff_hr_load($session, $id);
    $user = $employee && $employee['user_id'] ? staff_find_user($employee['user_id']) : null;
    if (!$user) {
        staff_redirect('/hr/' . $id);
        return;
    }
    if (!staff_require_recent($session, 15, '/hr/' . $id)) {
        return;
    }
    $error = staff_change_role($user, (string) ($_POST['role'] ?? ''), (array) ($_POST['extra_roles'] ?? []), $session);
    if ($error) {
        staff_page_hr_profile($session, $id, ['error' => $error], 422);
        return;
    }
    staff_flash($session, 'Role changed. They’ve been signed out so the new access applies.');
    staff_redirect('/hr/' . $id);
}

function staff_post_hr_reset(array $session, string $id): void
{
    $employee = staff_hr_load($session, $id);
    $user = $employee && $employee['user_id'] ? staff_find_user($employee['user_id']) : null;
    if (!$user) {
        staff_redirect('/hr/' . $id);
        return;
    }
    if (!staff_require_recent($session, 15, '/hr/' . $id)) {
        return;
    }
    $result = staff_reset_password($user, $session);
    if (isset($result['error'])) {
        staff_page_hr_profile($session, $id, ['error' => $result['error']], 422);
        return;
    }
    staff_page_hr_profile($session, $id, ['temporaryPassword' => $result['password'], 'passwordFor' => 'reset']);
}

function staff_post_hr_active(array $session, string $id): void
{
    $employee = staff_hr_load($session, $id);
    $user = $employee && $employee['user_id'] ? staff_find_user($employee['user_id']) : null;
    if (!$user) {
        staff_redirect('/hr/' . $id);
        return;
    }
    $active = ($_POST['active'] ?? '') === '1';
    $error = staff_set_account_active($user, $active, $session);
    if ($error) {
        staff_page_hr_profile($session, $id, ['error' => $error], 422);
        return;
    }
    staff_flash($session, $active ? 'Sign-in switched on.' : 'Sign-in switched off. They’ve been signed out everywhere.');
    staff_redirect('/hr/' . $id);
}

function staff_post_hr_document(array $session, string $id): void
{
    $employee = staff_hr_load($session, $id);
    if (!$employee) {
        return;
    }
    $error = staff_add_document($employee, (string) ($_POST['kind'] ?? ''), (string) ($_POST['title'] ?? ''), staff_parse_date($_POST['expires_on'] ?? null), $_FILES['file'] ?? null, $session);
    if ($error) {
        staff_page_hr_profile($session, $id, ['error' => $error], 422);
        return;
    }
    staff_flash($session, 'Document added.');
    staff_redirect('/hr/' . $id . '#documents');
}

function staff_page_hr_documents(array $session): void
{
    $rows = staff_all("SELECT d.*, e.full_name, e.employee_code, e.user_id AS employee_user_id FROM employee_documents d JOIN employees e ON e.id = d.employee_id
        WHERE d.status = 'pending' AND d.deleted_at IS NULL ORDER BY d.created_at");
    staff_app_view($session, 'hr-documents', ['title' => 'Documents to review', 'current' => '/hr', 'rows' => $rows, 'flash' => staff_take_flash($session)]);
}

function staff_post_document_review(array $session, string $id): void
{
    $doc = staff_one('SELECT * FROM employee_documents WHERE id = ? AND deleted_at IS NULL', [$id]);
    $error = $doc ? staff_review_document($doc, ($_POST['decision'] ?? '') === 'approve', (string) ($_POST['note'] ?? ''), $session) : 'Document not found.';
    staff_flash($session, $error ?? (($_POST['decision'] ?? '') === 'approve' ? 'Accepted.' : 'Sent back with your note.'));
    staff_redirect(staff_safe_return($_POST['back'] ?? '/hr/documents'));
}

function staff_post_document_remove(array $session, string $id): void
{
    $doc = staff_one('SELECT * FROM employee_documents WHERE id = ? AND deleted_at IS NULL', [$id]);
    $employee = $doc ? staff_employee($doc['employee_id']) : null;
    $error = $doc && $employee ? staff_remove_document($doc, $employee, $session) : 'Document not found.';
    staff_flash($session, $error ?? 'Removed.');
    staff_redirect(staff_safe_return($_POST['back'] ?? '/me'));
}

function staff_get_document(array $session, string $id): void
{
    $doc = staff_one('SELECT * FROM employee_documents WHERE id = ? AND deleted_at IS NULL', [$id]);
    $employee = $doc ? staff_employee($doc['employee_id']) : null;
    if (!$doc || !$employee || !staff_can_open_document($session, $doc, $employee)) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    if (in_array($doc['kind'], STAFF_SENSITIVE_DOCS, true) || $employee['user_id'] !== $session['user_id']) {
        staff_audit('document.viewed', $session['user_id'], 'document', $doc['id'], ['kind' => $doc['kind']]);
    }
    $ext = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$doc['content_type']] ?? 'bin';
    staff_send_file($doc['stored_name'], staff_clean_filename($employee['employee_code'] . ' ' . $doc['title'], $ext), (string) $doc['content_type']);
}

function staff_page_hr_bank(array $session): void
{
    if (!staff_require_recent($session, 60, '/hr/bank')) {
        return;
    }
    staff_app_view($session, 'hr-bank', ['title' => 'Salary accounts to verify', 'current' => '/hr', 'rows' => staff_pending_bank_requests(), 'flash' => staff_take_flash($session)]);
}

function staff_post_hr_bank(array $session, string $id): void
{
    if (!staff_require_recent($session, 60, '/hr/bank')) {
        return;
    }
    $approve = ($_POST['decision'] ?? '') === 'approve';
    $error = staff_review_bank_change($id, $approve, (string) ($_POST['note'] ?? ''), $session);
    staff_flash($session, $error ?? ($approve ? 'Verified. Payroll will use the new account.' : 'Declined; the staff member has been told why.'));
    staff_redirect('/hr/bank');
}

function staff_post_hr_photo(array $session, string $id): void
{
    $employee = staff_hr_load($session, $id);
    if ($employee) {
        staff_post_photo($session, $employee, '/hr/' . $employee['id']);
    }
}
