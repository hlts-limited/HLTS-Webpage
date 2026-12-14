<?php
/**
 * Local preview only: creates practice accounts in the throwaway SQLite database
 * (storage/staff-dev.sqlite) and writes their passwords to storage/staff-dev-logins.txt.
 * Refuses to touch MySQL, so it can't add accounts to the real staff database.
 *
 *   php bin/staff-dev-seed.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/staffapp/bootstrap.php';

$path = STORAGE_DIR . '/staff-dev.sqlite';
putenv('HLTS_TEST_STAFF_SQLITE=' . $path);
if (staff_db_config()['driver'] !== 'sqlite') {
    fwrite(STDERR, "Refusing: not the local SQLite database.\n");
    exit(1);
}
staff_db();

$people = [
    ['dev-ceo', 'Practice CEO', 'ceo@example.test', 'hlts-901', 'ceo', null],
    ['dev-staff', 'Practice Teacher', 'teacher@example.test', 'hlts-902', 'staff', '["community_leader"]'],
    ['dev-new', 'Practice New Starter', 'new@example.test', 'hlts-903', 'supervisor', null],
    ['dev-hr', 'Practice Welfare Officer', 'hr@example.test', 'hlts-904', 'welfare_hr', null],
    ['dev-fin', 'Practice Finance Officer', 'finance@example.test', 'hlts-905', 'finance_officer', null],
];
staff_run('DELETE FROM employees');
$lines = ["Practice accounts for the local preview only.\n"];
foreach ($people as [$id, $name, $email, $code, $role, $extra]) {
    $password = 'Practice-' . bin2hex(random_bytes(6));
    staff_run('DELETE FROM users WHERE id = ?', [$id]);
    staff_run('DELETE FROM two_factor WHERE user_id = ?', [$id]);
    staff_insert('users', [
        'id' => $id, 'name' => $name, 'email' => $email, 'username' => $code, 'display_username' => strtoupper($code),
        'password_hash' => staff_hash_password($password), 'role' => $role, 'extra_roles' => $extra,
        'active' => 1, 'must_change_password' => $id === 'dev-new' ? 1 : 0, 'two_factor_enabled' => 0,
        'school_id' => null, 'last_login_at' => null, 'created_at' => staff_now(), 'updated_at' => staff_now(),
    ]);
    staff_insert('employees', [
        'id' => staff_uuid(), 'employee_code' => strtoupper($code), 'user_id' => $id, 'full_name' => $name, 'email' => $email,
        'phone' => null, 'department' => $role === 'staff' ? 'Teaching' : 'Office', 'position' => STAFF_ROLE_LABELS[$role],
        'office_role' => $role, 'salary_kobo' => 12000000, 'hire_date' => '2025-09-01', 'active' => 1,
        'created_at' => staff_now(), 'updated_at' => staff_now(),
    ]);
    $lines[] = sprintf("%-22s %-10s %-12s %s\n", $email, $code, $role, $password);
}
file_put_contents(STORAGE_DIR . '/staff-dev-logins.txt', implode('', $lines));
echo "Done. Logins are in storage/staff-dev-logins.txt\n";
