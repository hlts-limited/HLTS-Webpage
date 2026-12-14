<?php
/**
 * Profile photos (same rules as the current app): JPG, PNG or WebP up to 1 MB; the person
 * themselves or anyone with employees.write can change or remove one; any signed-in staff
 * member can see them. The browser shrinks photos to a small square before upload (which
 * also drops hidden data such as location); if the server has GD it re-saves them too.
 */
declare(strict_types=1);

const STAFF_PHOTO_MAX_BYTES = 1000000;
const STAFF_PHOTO_TYPES = ['jpg', 'png', 'webp'];

/** Everyone's photo, loaded once per page: [user_id => [employee id, file], …] and by employee id. */
function staff_photo_index(bool $reset = false): array
{
    static $index = null;
    if ($reset || $index === null) {
        $index = ['users' => [], 'employees' => []];
        foreach (staff_all('SELECT id, user_id, photo_name FROM employees WHERE photo_name IS NOT NULL') as $e) {
            $index['employees'][$e['id']] = $e['photo_name'];
            if ($e['user_id']) {
                $index['users'][$e['user_id']] = [$e['id'], $e['photo_name']];
            }
        }
    }
    return $index;
}

function staff_photo_url(string $employeeId, string $photoName): string
{
    // The file name changes with every new photo, so browsers can keep it for a long time.
    return '/photos/' . $employeeId . '?v=' . substr(hash('sha256', $photoName), 0, 10);
}

function staff_photo_url_for_user(?string $userId): ?string
{
    $p = $userId ? (staff_photo_index()['users'][$userId] ?? null) : null;
    return $p ? staff_photo_url($p[0], $p[1]) : null;
}

function staff_photo_url_for_employee(?string $employeeId): ?string
{
    $name = $employeeId ? (staff_photo_index()['employees'][$employeeId] ?? null) : null;
    return $name ? staff_photo_url($employeeId, $name) : null;
}

/** The round picture: the photo if there is one, otherwise initials. Decorative (the name is always next to it). */
function staff_avatar(string $name, ?string $url, string $class = ''): string
{
    $cls = 'avatar' . ($class !== '' ? ' ' . $class : '');
    if ($url) {
        return '<span class="' . $cls . ' has-photo" aria-hidden="true"><img src="' . staff_e($url) . '" alt="" loading="lazy" decoding="async"></span>';
    }
    return '<span class="' . $cls . '" aria-hidden="true">' . staff_e(staff_initials($name)) . '</span>';
}

function staff_avatar_for_user(?string $userId, string $name, string $class = ''): string
{
    return staff_avatar($name, staff_photo_url_for_user($userId), $class);
}

function staff_avatar_for_employee(?string $employeeId, string $name, string $class = ''): string
{
    return staff_avatar($name, staff_photo_url_for_employee($employeeId), $class);
}

function staff_can_change_photo(array $session, array $employee): bool
{
    return $employee['user_id'] === $session['user_id'] || staff_can($session['roles'], 'employees.write');
}

/** Save a new photo. Returns null or the problem. */
function staff_set_photo(array $session, array $employee, ?array $file): ?string
{
    if (!staff_can_change_photo($session, $employee)) {
        return 'You can only change your own photo.';
    }
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || (int) ($file['size'] ?? 0) === 0) {
        return 'Choose a photo first.';
    }
    if (($file['error'] ?? 0) !== UPLOAD_ERR_OK || (int) $file['size'] > STAFF_PHOTO_MAX_BYTES) {
        return 'That photo is too large. Please choose a smaller one.';
    }
    $kind = staff_sniff_file((string) $file['tmp_name'], STAFF_PHOTO_TYPES);
    if (!$kind) {
        return 'Please use a JPG, PNG or WebP photo.';
    }
    $bytes = (string) file_get_contents((string) $file['tmp_name']);
    $bytes = staff_photo_reencode($bytes) ?? $bytes;
    $stored = bin2hex(random_bytes(16)) . '.bin';
    if (file_put_contents(staff_files_dir() . '/' . $stored, $bytes) === false) {
        return 'The photo couldn’t be saved. Try again.';
    }
    $old = $employee['photo_name'] ?? null;
    staff_run('UPDATE employees SET photo_name = ?, updated_at = ? WHERE id = ?', [$stored, staff_now(), $employee['id']]);
    if ($old) {
        staff_delete_file($old);
    }
    staff_photo_index(true);
    staff_audit('employee.photo_changed', $session['user_id'], 'employee', $employee['id'], ['self' => $employee['user_id'] === $session['user_id'], 'bytes' => strlen($bytes)]);
    return null;
}

function staff_remove_photo(array $session, array $employee): ?string
{
    if (!staff_can_change_photo($session, $employee)) {
        return 'You can only change your own photo.';
    }
    if (empty($employee['photo_name'])) {
        return null;
    }
    staff_run('UPDATE employees SET photo_name = NULL, updated_at = ? WHERE id = ?', [staff_now(), $employee['id']]);
    staff_delete_file($employee['photo_name']);
    staff_photo_index(true);
    staff_audit('employee.photo_removed', $session['user_id'], 'employee', $employee['id']);
    return null;
}

/** Re-save as a 320px square JPEG when the server has GD (drops anything hidden in the file). */
function staff_photo_reencode(string $bytes): ?string
{
    if (!function_exists('imagecreatefromstring')) {
        return null;
    }
    $src = @imagecreatefromstring($bytes);
    if (!$src) {
        return null;
    }
    $w = imagesx($src);
    $h = imagesy($src);
    $side = min($w, $h);
    $dst = imagecreatetruecolor(320, 320);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), 320, 320, $side, $side);
    ob_start();
    imagejpeg($dst, null, 85);
    return (string) ob_get_clean();
}

/** GET /photos/{employee id}: any signed-in staff member. */
function staff_page_photo(array $session, string $employeeId): void
{
    $name = staff_photo_index()['employees'][$employeeId] ?? null;
    $path = $name ? staff_files_dir() . '/' . $name : null;
    if (!$path || !is_file($path)) {
        http_response_code(404);
        return;
    }
    $mime = staff_sniff_file($path, STAFF_PHOTO_TYPES)[0] ?? null;
    if (!$mime) {
        http_response_code(404);
        return;
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cache-Control: private, max-age=' . (isset($_GET['v']) ? '31536000, immutable' : '300'));
    readfile($path);
}

/** POST /hr/{id}/photo and /me/photo: upload or remove. */
function staff_post_photo(array $session, array $employee, string $back): void
{
    $error = isset($_POST['remove'])
        ? staff_remove_photo($session, $employee)
        : staff_set_photo($session, $employee, $_FILES['photo'] ?? null);
    staff_flash($session, $error ?? (isset($_POST['remove']) ? 'Photo removed.' : 'Photo updated.'));
    staff_redirect($back);
}
