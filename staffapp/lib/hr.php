<?php
/**
 * HR: staff records, sign-in accounts, documents and salary accounts. Rules follow the current
 * app (hr-v2 lib/actions/employees.ts, bank.ts, documents.ts).
 */

declare(strict_types=1);

const STAFF_BANKS = [
    '044' => 'Access Bank', '023' => 'Citibank Nigeria', '050' => 'Ecobank Nigeria', '070' => 'Fidelity Bank',
    '011' => 'First Bank of Nigeria', '214' => 'First City Monument Bank (FCMB)', '00103' => 'Globus Bank',
    '058' => 'Guaranty Trust Bank (GTBank)', '030' => 'Heritage Bank', '301' => 'Jaiz Bank', '082' => 'Keystone Bank',
    '303' => 'Lotus Bank', '107' => 'Optimus Bank', '104' => 'Parallex Bank', '076' => 'Polaris Bank',
    '105' => 'PremiumTrust Bank', '101' => 'Providus Bank', '106' => 'Signature Bank', '221' => 'Stanbic IBTC Bank',
    '068' => 'Standard Chartered Bank', '232' => 'Sterling Bank', '100' => 'SunTrust Bank', '302' => 'TAJBank',
    '102' => 'Titan Trust Bank', '032' => 'Union Bank of Nigeria', '033' => 'United Bank for Africa (UBA)',
    '215' => 'Unity Bank', '035' => 'Wema Bank', '057' => 'Zenith Bank', '50211' => 'Kuda Microfinance Bank',
    '50515' => 'Moniepoint Microfinance Bank', '999992' => 'OPay', '999991' => 'PalmPay',
    '566' => 'VFD Microfinance Bank', '565' => 'Carbon', '51318' => 'FairMoney Microfinance Bank',
];

const STAFF_DOC_KINDS = [
    'cv' => 'CV / résumé',
    'valid_id' => 'Valid ID',
    'guarantor_form' => 'Guarantor form (signed)',
    'contact_form' => 'Contact form (signed)',
    'certificate' => 'Certificate',
    'contract' => 'Employment contract',
    'other' => 'Other',
];
/** Every staff member needs these on file. */
const STAFF_REQUIRED_DOCS = ['cv', 'valid_id', 'guarantor_form', 'contact_form'];
/** Every view of these is logged. */
const STAFF_SENSITIVE_DOCS = ['valid_id', 'guarantor_form', 'contact_form'];
const STAFF_DOC_TYPES = ['pdf', 'jpg', 'png', 'webp'];

const STAFF_EXIT_TYPES = [
    'resigned_notice' => 'Resigned with notice',
    'resigned_no_notice' => 'Resigned without notice',
    'dismissed' => 'Dismissed',
];

/**
 * NUBAN check digit for commercial banks (3-digit code). true/false when it applies, null when it
 * can't be checked offline (microfinance banks and fintechs). A failure is a warning only.
 */
function staff_nuban_check(?string $bankCode, string $account): ?bool
{
    if (!preg_match('/^\d{10}$/', $account)) {
        return false;
    }
    if (!$bankCode || !preg_match('/^\d{3}$/', $bankCode) || in_array($bankCode, ['566', '565'], true)) {
        return null;
    }
    $weights = [3, 7, 3, 3, 7, 3, 3, 7, 3, 3, 7, 3];
    $digits = str_split($bankCode . substr($account, 0, 9));
    $sum = 0;
    foreach ($digits as $i => $d) {
        $sum += (int) $d * $weights[$i];
    }
    return (10 - ($sum % 10)) % 10 === (int) $account[9];
}

/** Does the account name plausibly belong to this person? (two names in common) */
function staff_names_match(string $staffName, string $accountName): bool
{
    $tokens = function (string $name): array {
        $name = strtoupper((string) preg_replace('/[^A-Za-z\s-]/', ' ', $name));
        return array_values(array_filter(preg_split('/[\s-]+/', $name) ?: [], fn ($t) => strlen($t) > 1));
    };
    $a = array_flip($tokens($accountName));
    $s = $tokens($staffName);
    $common = count(array_filter($s, fn ($t) => isset($a[$t])));
    return $s !== [] && $common >= min(2, count($s));
}

// ---- Staff records ---------------------------------------------------------------------------------

function staff_employee(string $id): ?array
{
    return staff_one('SELECT * FROM employees WHERE id = ? AND deleted_at IS NULL', [$id]);
}

function staff_employee_for_user(string $userId): ?array
{
    return staff_one('SELECT * FROM employees WHERE user_id = ? AND deleted_at IS NULL', [$userId]);
}

/** The next free staff code: HLTS-001, HLTS-002, … */
function staff_next_employee_code(): string
{
    $max = 0;
    foreach (staff_all("SELECT employee_code FROM employees WHERE employee_code LIKE 'HLTS-%'") as $row) {
        if (preg_match('/^HLTS-(\d+)$/', $row['employee_code'], $m)) {
            $max = max($max, (int) $m[1]);
        }
    }
    return sprintf('HLTS-%03d', $max + 1);
}

/** Staff list for HR, with what's missing for each person. */
function staff_employee_list(string $search = '', string $department = '', string $status = 'active'): array
{
    $where = ['e.deleted_at IS NULL'];
    $params = [];
    if ($status === 'active') {
        $where[] = 'e.active = 1';
    } elseif ($status === 'left') {
        $where[] = 'e.active = 0';
    }
    if ($department !== '') {
        $where[] = 'e.department = ?';
        $params[] = $department;
    }
    if ($search !== '') {
        $where[] = '(LOWER(e.full_name) LIKE ? OR LOWER(e.employee_code) LIKE ? OR LOWER(e.email) LIKE ? OR LOWER(e.position) LIKE ?)';
        $like = '%' . strtolower($search) . '%';
        array_push($params, $like, $like, $like, $like);
    }
    $rows = staff_all('SELECT e.*, u.active AS account_active, u.role AS account_role, u.last_login_at
        FROM employees e LEFT JOIN users u ON u.id = e.user_id
        WHERE ' . implode(' AND ', $where) . ' ORDER BY e.full_name LIMIT 500', $params);
    if (!$rows) {
        return [];
    }
    $docs = [];
    foreach (staff_all("SELECT employee_id, kind FROM employee_documents WHERE deleted_at IS NULL AND status <> 'rejected'") as $d) {
        $docs[$d['employee_id']][$d['kind']] = true;
    }
    $pending = array_column(staff_all("SELECT DISTINCT employee_id FROM bank_change_requests WHERE status = 'pending'"), 'employee_id', 'employee_id');
    foreach ($rows as &$row) {
        $row['missing_docs'] = array_values(array_filter(STAFF_REQUIRED_DOCS, fn ($k) => empty($docs[$row['id']][$k])));
        $row['bank_pending'] = isset($pending[$row['id']]);
    }
    return $rows;
}

function staff_departments(): array
{
    $names = array_column(staff_all('SELECT name FROM departments ORDER BY name'), 'name');
    foreach (staff_all('SELECT DISTINCT department FROM employees WHERE department IS NOT NULL AND deleted_at IS NULL') as $r) {
        if ($r['department'] !== '' && !in_array($r['department'], $names, true)) {
            $names[] = $r['department'];
        }
    }
    sort($names);
    return $names;
}

/**
 * Check a staff form. Returns [clean values, error or null]. Salary is only taken when
 * $canSetSalary.
 */
function staff_employee_input(array $in, bool $canSetSalary, ?array $existing = null): array
{
    $v = [
        'full_name' => trim((string) ($in['full_name'] ?? '')),
        'email' => strtolower(trim((string) ($in['email'] ?? ''))) ?: null,
        'phone' => trim((string) ($in['phone'] ?? '')) ?: null,
        'department' => trim((string) ($in['department'] ?? '')) ?: null,
        'position' => trim((string) ($in['position'] ?? '')) ?: null,
        'hire_date' => staff_parse_date($in['hire_date'] ?? null),
        'notes' => trim((string) ($in['notes'] ?? '')) ?: null,
    ];
    if (mb_strlen($v['full_name']) < 3 || mb_strlen($v['full_name']) > 191) {
        return [$v, 'Enter the person’s full name.'];
    }
    if ($v['email'] !== null && !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) {
        return [$v, 'That email address doesn’t look right.'];
    }
    if ($v['phone'] !== null && !preg_match('/^\+?[0-9 ()-]{7,20}$/', $v['phone'])) {
        return [$v, 'That phone number doesn’t look right.'];
    }
    if (trim((string) ($in['hire_date'] ?? '')) !== '' && $v['hire_date'] === null) {
        return [$v, 'Enter the start date as a date.'];
    }
    foreach (['department' => 120, 'position' => 120, 'notes' => 2000] as $field => $max) {
        if ($v[$field] !== null && mb_strlen($v[$field]) > $max) {
            return [$v, 'Some text is too long.'];
        }
    }
    if ($canSetSalary) {
        $raw = trim((string) ($in['salary'] ?? ''));
        $kobo = $raw === '' ? 0 : staff_parse_naira($raw);
        if ($kobo === null) {
            return [$v, 'Enter the monthly salary as a number, e.g. 85000.'];
        }
        $v['salary_kobo'] = $kobo;
    }
    if ($v['email'] !== null) {
        $clash = staff_one('SELECT id FROM employees WHERE LOWER(email) = ? AND deleted_at IS NULL AND id <> ?', [$v['email'], $existing['id'] ?? '']);
        if ($clash) {
            return [$v, 'Another staff record already uses that email.'];
        }
    }
    return [$v, null];
}

function staff_create_employee(array $values, array $actor): string
{
    $id = staff_uuid();
    staff_insert('employees', $values + [
        'id' => $id,
        'employee_code' => staff_next_employee_code(),
        'user_id' => null,
        'office_role' => 'staff',
        'salary_kobo' => 0,
        'active' => 1,
        'created_at' => staff_now(),
        'updated_at' => staff_now(),
    ]);
    staff_audit('employee.created', $actor['user_id'], 'employee', $id);
    return $id;
}

function staff_update_employee(array $employee, array $values, array $actor): void
{
    $sets = [];
    $params = [];
    $changed = [];
    foreach ($values as $column => $value) {
        if (($employee[$column] ?? null) != $value) {
            $sets[] = "$column = ?";
            $params[] = $value;
            $changed[] = $column;
        }
    }
    if (!$sets) {
        return;
    }
    $sets[] = 'updated_at = ?';
    $params[] = staff_now();
    $params[] = $employee['id'];
    staff_run('UPDATE employees SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
    // Keep the sign-in name and email in step with the record.
    if ($employee['user_id']) {
        if (in_array('full_name', $changed, true)) {
            staff_run('UPDATE users SET name = ?, updated_at = ? WHERE id = ?', [$values['full_name'], staff_now(), $employee['user_id']]);
        }
        if (in_array('email', $changed, true) && $values['email']) {
            staff_run('UPDATE users SET email = ?, updated_at = ? WHERE id = ?', [$values['email'], staff_now(), $employee['user_id']]);
        }
    }
    staff_audit('employee.updated', $actor['user_id'], 'employee', $employee['id'], ['fields' => $changed]);
    if (array_intersect($changed, ['salary_kobo', 'hire_date', 'exit_date', 'active'])) {
        staff_payroll_reset_open('draft'); // open payroll runs are calculated again
    }
}

/** Record that someone left (or undo it). Their sign-in is switched off too. */
function staff_set_employee_exit(array $employee, ?string $exitDate, ?string $exitType, array $actor): void
{
    $leaving = $exitDate !== null;
    staff_run('UPDATE employees SET exit_date = ?, exit_type = ?, active = ?, updated_at = ? WHERE id = ?', [$exitDate, $leaving ? $exitType : null, $leaving ? 0 : 1, staff_now(), $employee['id']]);
    if ($leaving && $employee['user_id']) {
        staff_run('UPDATE users SET active = 0, updated_at = ? WHERE id = ?', [staff_now(), $employee['user_id']]);
        staff_end_all_sessions($employee['user_id']);
    }
    staff_audit($leaving ? 'employee.exited' : 'employee.reinstated', $actor['user_id'], 'employee', $employee['id'], ['exit_type' => $exitType]);
    staff_payroll_reset_open('draft');
}

// ---- Sign-in accounts ------------------------------------------------------------------------------

/** A temporary password: easy to read out, changed at first sign-in. */
function staff_temporary_password(): string
{
    $words = ['amber', 'baobab', 'cedar', 'delta', 'ember', 'falcon', 'garden', 'harbor', 'island', 'jasmine', 'kola', 'lagoon', 'mango', 'niger', 'orchid', 'palm', 'quartz', 'river', 'savanna', 'tiger', 'umbrella', 'violet', 'willow', 'yam', 'zebra'];
    return $words[random_int(0, count($words) - 1)] . '-' . $words[random_int(0, count($words) - 1)] . '-' . random_int(100, 999);
}

/**
 * Create the sign-in for a staff record. Returns ['password' => temporary password] or
 * ['error' => message]. The person must change the password when they first sign in.
 */
function staff_create_account(array $employee, string $role, array $actor): array
{
    if ($employee['user_id']) {
        return ['error' => 'This person already has a sign-in.'];
    }
    if (!$employee['email']) {
        return ['error' => 'Add an email address to the record first.'];
    }
    if (!isset(STAFF_ROLE_LABELS[$role]) || $role === 'school_contact') {
        return ['error' => 'Choose a role.'];
    }
    // Only the CEO hands out the CEO, Finance and Welfare roles.
    if (in_array($role, ['ceo', 'finance_officer', 'welfare_hr'], true) && !in_array('ceo', $actor['roles'], true)) {
        return ['error' => 'Only the CEO can give this role.'];
    }
    if (staff_one('SELECT id FROM users WHERE LOWER(email) = ? OR LOWER(username) = ?', [strtolower($employee['email']), strtolower($employee['employee_code'])])) {
        return ['error' => 'A sign-in already uses this email or staff code.'];
    }
    $password = staff_temporary_password();
    $userId = staff_uuid();
    staff_insert('users', [
        'id' => $userId,
        'name' => $employee['full_name'],
        'email' => strtolower($employee['email']),
        'username' => strtolower($employee['employee_code']),
        'display_username' => $employee['employee_code'],
        'password_hash' => staff_hash_password($password),
        'role' => $role,
        'extra_roles' => null,
        'active' => 1,
        'must_change_password' => 1,
        'two_factor_enabled' => 0,
        'school_id' => null,
        'last_login_at' => null,
        'created_at' => staff_now(),
        'updated_at' => staff_now(),
    ]);
    staff_run('UPDATE employees SET user_id = ?, office_role = ?, updated_at = ? WHERE id = ?', [$userId, $role, staff_now(), $employee['id']]);
    staff_audit('user.created', $actor['user_id'], 'user', $userId, ['role' => $role, 'employee' => $employee['id']]);
    return ['password' => $password];
}

/** Who may change whose role: the CEO only, never their own. */
function staff_change_role(array $user, string $role, array $extraRoles, array $actor): ?string
{
    if (!staff_can($actor['roles'], 'users.changeRole')) {
        return 'Only the CEO can change roles.';
    }
    if ($user['id'] === $actor['user_id']) {
        return 'You can’t change your own role.';
    }
    if (!isset(STAFF_ROLE_LABELS[$role]) || $role === 'school_contact') {
        return 'Choose a role.';
    }
    $extraRoles = array_values(array_unique(array_filter($extraRoles, fn ($r) => isset(STAFF_ROLE_LABELS[$r]) && $r !== $role && $r !== 'school_contact')));
    staff_run('UPDATE users SET role = ?, extra_roles = ?, updated_at = ? WHERE id = ?', [$role, $extraRoles ? json_encode($extraRoles) : null, staff_now(), $user['id']]);
    staff_run('UPDATE employees SET office_role = ?, updated_at = ? WHERE user_id = ?', [$role, staff_now(), $user['id']]);
    // A new role may need 2-step codes: signing out makes them set it up at next sign-in.
    staff_end_all_sessions($user['id']);
    staff_audit('user.role_changed', $actor['user_id'], 'user', $user['id'], ['from' => $user['role'], 'to' => $role, 'extra' => $extraRoles]);
    return null;
}

/** Returns ['password' => temporary] or ['error' => message]. */
function staff_reset_password(array $user, array $actor): array
{
    $target = staff_roles($user['role'], $user['extra_roles']);
    if (!staff_can($actor['roles'], 'users.resetPassword') || !staff_can_reset_password_of($actor['roles'], $target, $user['id'] === $actor['user_id'])) {
        return ['error' => 'You can’t reset this person’s password. Ask the CEO.'];
    }
    $password = staff_temporary_password();
    staff_run('UPDATE users SET password_hash = ?, must_change_password = 1, updated_at = ? WHERE id = ?', [staff_hash_password($password), staff_now(), $user['id']]);
    staff_end_all_sessions($user['id']);
    staff_audit('user.password_reset', $actor['user_id'], 'user', $user['id']);
    staff_mail($user['email'], 'Your HLTS staff password was reset', "Your password for the HLTS staff app was reset by HR. They will give you a temporary password; you'll choose your own when you sign in.\n\nIf you didn't ask for this, tell the CEO.");
    return ['password' => $password];
}

function staff_set_account_active(array $user, bool $active, array $actor): ?string
{
    if ($user['id'] === $actor['user_id']) {
        return 'You can’t switch off your own sign-in.';
    }
    $target = staff_roles($user['role'], $user['extra_roles']);
    if (!staff_can($actor['roles'], 'users.deactivate') || !staff_can_reset_password_of($actor['roles'], $target, false)) {
        return 'You can’t change this person’s sign-in. Ask the CEO.';
    }
    staff_run('UPDATE users SET active = ?, updated_at = ? WHERE id = ?', [$active ? 1 : 0, staff_now(), $user['id']]);
    if (!$active) {
        staff_end_all_sessions($user['id']);
    }
    staff_audit($active ? 'user.reactivated' : 'user.deactivated', $actor['user_id'], 'user', $user['id']);
    return null;
}

// ---- Documents -------------------------------------------------------------------------------------

function staff_employee_documents(string $employeeId): array
{
    return staff_all('SELECT d.*, u.name AS reviewer_name FROM employee_documents d LEFT JOIN users u ON u.id = d.reviewed_by
        WHERE d.employee_id = ? AND d.deleted_at IS NULL ORDER BY d.created_at DESC', [$employeeId]);
}

/** Add a document to a staff record. Returns null or an error message. */
function staff_add_document(array $employee, string $kind, string $title, ?string $expiresOn, ?array $file, array $actor): ?string
{
    if (!isset(STAFF_DOC_KINDS[$kind])) {
        return 'Choose what kind of document this is.';
    }
    $title = trim($title) ?: STAFF_DOC_KINDS[$kind];
    if (mb_strlen($title) > 191) {
        return 'The title is too long.';
    }
    $stored = staff_store_upload($file, STAFF_DOC_TYPES, STAFF_DOC_MAX_BYTES);
    if (isset($stored['error'])) {
        return $stored['error'];
    }
    $id = staff_uuid();
    staff_insert('employee_documents', [
        'id' => $id,
        'employee_id' => $employee['id'],
        'title' => $title,
        'kind' => $kind,
        'stored_name' => $stored['stored_name'],
        'content_type' => $stored['mime'],
        'size_bytes' => $stored['size'],
        'expires_on' => $expiresOn,
        'status' => 'pending',
        'review_note' => null,
        'reviewed_by' => null,
        'reviewed_at' => null,
        'uploaded_by' => $actor['user_id'],
        'created_at' => staff_now(),
        'deleted_at' => null,
    ]);
    staff_audit('document.uploaded', $actor['user_id'], 'document', $id, ['kind' => $kind, 'employee' => $employee['id']]);
    if ($employee['user_id'] !== $actor['user_id']) {
        return null;
    }
    staff_notify(array_diff(staff_users_with_roles(['welfare_hr']), [$actor['user_id']]), 'Document to review', $employee['full_name'] . ' uploaded: ' . $title, '/hr/documents');
    return null;
}

/** May this person open this document? The owner, or HR roles that read all documents. */
function staff_can_open_document(array $session, array $doc, array $employee): bool
{
    return $employee['user_id'] === $session['user_id'] || staff_can($session['roles'], 'documents.readAll');
}

function staff_review_document(array $doc, bool $approve, string $note, array $actor): ?string
{
    if (!staff_can($actor['roles'], 'documents.review')) {
        return 'You can’t review documents.';
    }
    if ($doc['status'] !== 'pending') {
        return 'This document has already been reviewed.';
    }
    $employee = staff_employee($doc['employee_id']);
    if ($employee && $employee['user_id'] === $actor['user_id']) {
        return 'Someone else has to review your own documents.';
    }
    $note = trim($note);
    if (!$approve && $note === '') {
        return 'Say why, so the person can send the right document.';
    }
    staff_run('UPDATE employee_documents SET status = ?, review_note = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ? AND status = ?', [$approve ? 'approved' : 'rejected', $note !== '' ? mb_substr($note, 0, 300) : null, $actor['user_id'], staff_now(), $doc['id'], 'pending']);
    staff_audit($approve ? 'document.approved' : 'document.rejected', $actor['user_id'], 'document', $doc['id']);
    if ($employee && $employee['user_id']) {
        staff_notify([$employee['user_id']], $approve ? 'Document accepted' : 'Document needs replacing', $approve ? $doc['title'] : $doc['title'] . ': ' . $note, '/me');
    }
    return null;
}

/** Remove a document: the uploader while it's still pending, or HR. The file is deleted. */
function staff_remove_document(array $doc, array $employee, array $actor): ?string
{
    $own = $employee['user_id'] === $actor['user_id'] && $doc['status'] === 'pending';
    if (!$own && !staff_can($actor['roles'], 'documents.review')) {
        return 'You can’t remove this document.';
    }
    staff_run('UPDATE employee_documents SET deleted_at = ? WHERE id = ?', [staff_now(), $doc['id']]);
    staff_delete_file($doc['stored_name']);
    staff_audit('document.removed', $actor['user_id'], 'document', $doc['id']);
    return null;
}

// ---- Salary accounts -------------------------------------------------------------------------------

/**
 * A staff member asks for their pay to go to a new account. It waits for Finance; payroll keeps
 * paying the last verified account, so a stolen sign-in can't redirect a salary.
 * Returns ['ok' => true] or ['error' => message, 'check' => bool].
 */
function staff_request_bank_change(array $employee, array $in, array $actor): array
{
    $code = (string) ($in['bank_code'] ?? '');
    $bankName = $code === 'other' ? trim((string) ($in['other_bank'] ?? '')) : (STAFF_BANKS[$code] ?? '');
    $account = preg_replace('/\s+/', '', (string) ($in['account_number'] ?? '')) ?? '';
    $accountName = trim((string) ($in['account_name'] ?? ''));
    if ($bankName === '' || mb_strlen($bankName) > 80) {
        return ['error' => 'Choose your bank.'];
    }
    if (!preg_match('/^\d{10}$/', $account)) {
        return ['error' => 'Account numbers have 10 digits.'];
    }
    if (mb_strlen($accountName) < 3 || mb_strlen($accountName) > 120) {
        return ['error' => 'Enter the name on the account.'];
    }
    $bankCode = $code === 'other' ? null : $code;
    $check = staff_nuban_check($bankCode, $account);
    if ($check === false && empty($in['confirm_check'])) {
        return ['error' => 'That account number doesn’t look right for this bank. Check it, or tick the box to confirm it is correct.', 'check' => true];
    }
    $match = staff_names_match($employee['full_name'], $accountName);
    staff_run("UPDATE bank_change_requests SET status = 'cancelled' WHERE employee_id = ? AND status = 'pending'", [$employee['id']]);
    $id = staff_uuid();
    staff_insert('bank_change_requests', [
        'id' => $id,
        'employee_id' => $employee['id'],
        'bank_code' => $bankCode,
        'bank_name_enc' => staff_encrypt($bankName),
        'account_number_enc' => staff_encrypt($account),
        'account_name_enc' => staff_encrypt($accountName),
        'last4' => substr($account, -4),
        'check_digit_ok' => $check === null ? null : ($check ? 1 : 0),
        'name_matches' => $match ? 1 : 0,
        'status' => 'pending',
        'requested_by' => $actor['user_id'],
        'reviewed_by' => null,
        'reviewed_at' => null,
        'review_note' => null,
        'created_at' => staff_now(),
    ]);
    staff_notify(array_diff(staff_users_with_roles(['finance_officer']), [$actor['user_id']]), 'Salary account to verify', $employee['full_name'] . ' submitted new bank details' . ($match ? '.' : ' (the account name differs from the staff name).'), '/hr/bank');
    staff_mail($actor['user']['email'] ?? null, 'Your salary account change was received', 'We received a change to your salary account (ending ' . substr($account, -4) . "). Finance will verify it before it is used for pay.\n\nIf you didn't make this change, contact HR immediately.");
    staff_audit('bank.change_requested', $actor['user_id'], 'employee', $employee['id'], ['last4' => substr($account, -4), 'check_digit_ok' => $check, 'name_matches' => $match]);
    return ['ok' => true];
}

function staff_cancel_bank_change(array $employee, array $actor): void
{
    if (staff_run("UPDATE bank_change_requests SET status = 'cancelled' WHERE employee_id = ? AND status = 'pending'", [$employee['id']]) > 0) {
        staff_audit('bank.change_cancelled', $actor['user_id'], 'employee', $employee['id']);
    }
}

function staff_pending_bank_requests(): array
{
    $rows = staff_all("SELECT r.*, e.full_name, e.employee_code, e.user_id AS employee_user_id, e.bank_last4 AS current_last4
        FROM bank_change_requests r JOIN employees e ON e.id = r.employee_id
        WHERE r.status = 'pending' ORDER BY r.created_at");
    foreach ($rows as &$r) {
        $r['bank_name'] = staff_decrypt($r['bank_name_enc']);
        $r['account_number'] = staff_decrypt($r['account_number_enc']);
        $r['account_name'] = staff_decrypt($r['account_name_enc']);
    }
    return $rows;
}

/** Finance verifies (never their own). Approving copies the details onto the staff record. */
function staff_review_bank_change(string $requestId, bool $approve, string $note, array $actor): ?string
{
    if (!staff_can($actor['roles'], 'bank.approve')) {
        return 'Only Finance or the CEO can verify bank details.';
    }
    $r = staff_one('SELECT r.*, e.user_id AS employee_user_id, e.full_name FROM bank_change_requests r JOIN employees e ON e.id = r.employee_id WHERE r.id = ?', [$requestId]);
    if (!$r || $r['status'] !== 'pending') {
        return 'This change has already been handled.';
    }
    if ($r['employee_user_id'] === $actor['user_id'] || $r['requested_by'] === $actor['user_id']) {
        return 'Someone else has to verify your own bank details.';
    }
    $note = trim($note);
    if (!$approve && $note === '') {
        return 'Say why, so the staff member can correct it.';
    }
    $claimed = staff_run("UPDATE bank_change_requests SET status = ?, reviewed_by = ?, reviewed_at = ?, review_note = ? WHERE id = ? AND status = 'pending'", [$approve ? 'approved' : 'rejected', $actor['user_id'], staff_now(), $note !== '' ? mb_substr($note, 0, 300) : null, $requestId]);
    if ($claimed !== 1) {
        return 'This change has already been handled.';
    }
    if ($approve) {
        staff_run('UPDATE employees SET bank_name_enc = ?, bank_account_enc = ?, bank_account_name_enc = ?, bank_code = ?, bank_last4 = ?, bank_verified_at = ?, paystack_recipient_code = NULL, paystack_recipient_for = NULL, updated_at = ? WHERE id = ?', [$r['bank_name_enc'], $r['account_number_enc'], $r['account_name_enc'], $r['bank_code'], $r['last4'], staff_now(), staff_now(), $r['employee_id']]);
        staff_payroll_reset_open('draft'); // held or not may have changed
    }
    if ($r['employee_user_id']) {
        staff_notify([$r['employee_user_id']], $approve ? 'Salary account verified' : 'Salary account change declined', $approve ? 'Account ending ' . $r['last4'] . ' will be used for your pay.' : $note, '/me');
        $email = staff_value('SELECT email FROM users WHERE id = ?', [$r['employee_user_id']]);
        staff_mail($email, $approve ? 'Your salary account was verified' : 'Your salary account change was declined', $approve ? 'Your pay will go to the account ending ' . $r['last4'] . '.' : 'Reason: ' . $note);
    }
    staff_audit($approve ? 'bank.change_approved' : 'bank.change_rejected', $actor['user_id'], 'employee', $r['employee_id'], ['last4' => $r['last4'], 'request' => $requestId]);
    return null;
}
