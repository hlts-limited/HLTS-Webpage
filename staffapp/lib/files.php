<?php
/**
 * Uploaded files: checked by their content (not their name), stored outside the web folder
 * under random names, and only ever sent back as downloads.
 */

declare(strict_types=1);

const STAFF_DOC_MAX_BYTES = 4000000;      // staff documents (as the current app)
const STAFF_CHAT_FILE_MAX_BYTES = 2000000; // documents in Messages

/** Where uploaded files live. storage/ is outside staff/, so nothing here can be opened by URL. */
function staff_files_dir(): string
{
    $dir = STORAGE_DIR . '/staff-files';
    if (!is_dir($dir)) {
        mkdir($dir, 0770, true);
        file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    return $dir;
}

/** What a file really is, from its first bytes. Returns [mime, extension] or null. */
function staff_sniff_file(string $path, array $allowed): ?array
{
    $head = (string) file_get_contents($path, false, null, 0, 16);
    $size = (int) filesize($path);
    if ($size === 0) {
        return null;
    }
    $found = null;
    if (str_starts_with($head, '%PDF-')) {
        $found = ['application/pdf', 'pdf'];
    } elseif (str_starts_with($head, "\xFF\xD8\xFF")) {
        $found = ['image/jpeg', 'jpg'];
    } elseif (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
        $found = ['image/png', 'png'];
    } elseif (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
        $found = ['image/webp', 'webp'];
    } elseif (str_starts_with($head, "PK\x03\x04")) {
        $found = staff_sniff_office($path);
    } elseif (!str_contains((string) file_get_contents($path, false, null, 0, 65536), "\0")) {
        // Plain text: must be UTF-8 (or plain ASCII) with no NUL bytes.
        $text = (string) file_get_contents($path);
        if (mb_check_encoding($text, 'UTF-8') && !str_contains($text, "\0")) {
            $found = ['text/plain', 'txt'];
        }
    }
    if ($found === null) {
        return null;
    }
    // A CSV is text; accept it when text is allowed as csv.
    return in_array($found[1], $allowed, true) ? $found : null;
}

/** Word, Excel and PowerPoint files are zip files with a known layout inside. */
function staff_sniff_office(string $path): ?array
{
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }
        $names = [];
        for ($i = 0; $i < min($zip->numFiles, 2000); $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
    } else {
        // Without the zip extension, read the file names from the zip's central directory.
        $names = [];
        $data = (string) file_get_contents($path);
        $offset = 0;
        while (($pos = strpos($data, "PK\x01\x02", $offset)) !== false && count($names) < 2000) {
            $len = unpack('v', substr($data, $pos + 28, 2))[1] ?? 0;
            $names[] = substr($data, $pos + 46, $len);
            $offset = $pos + 4;
        }
    }
    if (!in_array('[Content_Types].xml', $names, true)) {
        return null;
    }
    $has = fn (string $prefix) => (bool) array_filter($names, fn ($n) => str_starts_with($n, $prefix));
    // Files with macros are refused outright.
    if (array_filter($names, fn ($n) => str_ends_with(strtolower($n), 'vbaproject.bin'))) {
        return null;
    }
    if ($has('word/')) {
        return ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx'];
    }
    if ($has('xl/')) {
        return ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx'];
    }
    if ($has('ppt/')) {
        return ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'pptx'];
    }
    return null;
}

/**
 * Check and keep one uploaded file from $_FILES. Returns ['stored_name', 'mime', 'ext', 'size',
 * 'sha256', 'original_name'] or ['error' => message].
 */
function staff_store_upload(?array $file, array $allowed, int $maxBytes): array
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['error' => 'Choose a file.'];
    }
    if (($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE || ($file['size'] ?? 0) > $maxBytes) {
        return ['error' => 'That file is too big. The limit is ' . round($maxBytes / 1000000, 1) . ' MB.'];
    }
    if (($file['error'] ?? 0) !== UPLOAD_ERR_OK || !is_uploaded_file_or_test((string) $file['tmp_name'])) {
        return ['error' => 'The upload didn’t finish. Try again.'];
    }
    $original = (string) ($file['name'] ?? 'file');
    $sniffed = staff_sniff_file((string) $file['tmp_name'], $allowed);
    if ($sniffed === null) {
        return ['error' => 'That kind of file isn’t allowed here. Allowed: ' . strtoupper(implode(', ', $allowed)) . '.'];
    }
    [$mime, $ext] = $sniffed;
    // A .csv is checked as text; keep the name it came with.
    $originalExt = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    if ($ext === 'txt' && $originalExt === 'csv' && in_array('csv', $allowed, true)) {
        [$mime, $ext] = ['text/csv', 'csv'];
    }
    $stored = bin2hex(random_bytes(16)) . '.bin';
    $target = staff_files_dir() . '/' . $stored;
    $moved = PHP_SAPI === 'cli' ? copy((string) $file['tmp_name'], $target) : move_uploaded_file((string) $file['tmp_name'], $target);
    if (!$moved) {
        return ['error' => 'The file couldn’t be saved. Try again.'];
    }
    return [
        'stored_name' => $stored,
        'mime' => $mime,
        'ext' => $ext,
        'size' => (int) filesize($target),
        'sha256' => hash_file('sha256', $target),
        'original_name' => staff_clean_filename($original, $ext),
    ];
}

function is_uploaded_file_or_test(string $path): bool
{
    return PHP_SAPI === 'cli' ? is_file($path) : is_uploaded_file($path);
}

/** A safe download name with the right extension. */
function staff_clean_filename(string $name, string $ext): string
{
    $base = pathinfo($name, PATHINFO_FILENAME);
    $base = preg_replace('/[^\p{L}\p{N} ._()-]+/u', '', $base) ?? '';
    $base = trim(mb_substr($base, 0, 120)) ?: 'file';
    return $base . '.' . $ext;
}

/** Send a stored file as a download, never shown in the browser. */
function staff_send_file(string $storedName, string $downloadName, string $mime): void
{
    if (!preg_match('/^[0-9a-f]{32}\.bin$/', $storedName)) {
        http_response_code(404);
        return;
    }
    $path = staff_files_dir() . '/' . $storedName;
    if (!is_file($path)) {
        http_response_code(404);
        return;
    }
    $ascii = preg_replace('/[^A-Za-z0-9 ._()-]/', '_', $downloadName);
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cache-Control: private, no-store');
    readfile($path);
}

function staff_delete_file(string $storedName): void
{
    if (preg_match('/^[0-9a-f]{32}\.bin$/', $storedName)) {
        @unlink(staff_files_dir() . '/' . $storedName);
    }
}
