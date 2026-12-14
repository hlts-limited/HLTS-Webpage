<?php
/**
 * Tokens, encryption, rate limits, form protection and the audit log.
 */

declare(strict_types=1);

/** A random token for cookies and links (43 URL-safe characters, 256 bits). */
function staff_token(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

/** How a token is stored: its SHA-256, so a copy of the database can't be used to sign in. */
function staff_token_hash(string $token): string
{
    return hash('sha256', $token);
}

/**
 * Encryption key for secrets at rest (2-step code secrets). Derived from the site's app_key, so
 * no extra secret has to be set up. Changing app_key makes stored 2-step secrets unreadable.
 */
function staff_encryption_key(): string
{
    $appKey = (string) config('app_key');
    if ($appKey === '' || $appKey === 'change-me-in-config-local') {
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') {
            throw new RuntimeException('app_key is not set in config.local.php.');
        }
        $appKey = 'local-development-only';
    }
    return hash_hkdf('sha256', $appKey, 32, 'hlts-staff-app/secrets/v1');
}

function staff_encrypt(string $plain): string
{
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', staff_encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return 's1:' . base64_encode($iv . $tag . $cipher);
}

function staff_decrypt(?string $stored): ?string
{
    if (!$stored || !str_starts_with($stored, 's1:')) {
        return null;
    }
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) < 29) {
        return null;
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', staff_encryption_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? null : $plain;
}

function staff_client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 64);
}

/**
 * Count a hit in a fixed window. Returns true while under the limit. Buckets are hashed so no
 * email address or IP is stored in clear.
 */
function staff_rate_limit(string $key, int $max, int $windowSeconds): bool
{
    $bucket = hash('sha256', $key);
    $now = time();
    $row = staff_one('SELECT hits, window_start FROM rate_limits WHERE bucket = ?', [$bucket]);
    if (!$row || (int) $row['window_start'] <= $now - $windowSeconds) {
        staff_run('DELETE FROM rate_limits WHERE bucket = ?', [$bucket]);
        staff_insert('rate_limits', ['bucket' => $bucket, 'hits' => 1, 'window_start' => $now]);
        return true;
    }
    staff_run('UPDATE rate_limits SET hits = hits + 1 WHERE bucket = ?', [$bucket]);
    return (int) $row['hits'] + 1 <= $max;
}

function staff_rate_limit_clear(string $key): void
{
    staff_run('DELETE FROM rate_limits WHERE bucket = ?', [hash('sha256', $key)]);
}

/**
 * Forms only accept posts from this app's own pages: the browser's Origin (or Referer) must
 * match. Signed-in forms also carry a token tied to the session (staff_csrf_token).
 */
function staff_same_origin(): bool
{
    $source = $_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '';
    if ($source === '') {
        return false;
    }
    $host = parse_url($source, PHP_URL_HOST);
    $port = parse_url($source, PHP_URL_PORT);
    $expected = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $actual = strtolower((string) $host) . ($port ? ':' . $port : '');
    return $actual !== '' && hash_equals($expected, $actual);
}

function staff_csrf_token(?array $session): string
{
    $id = $session['id'] ?? 'guest';
    return hash_hmac('sha256', 'csrf|' . $id, staff_encryption_key());
}

function staff_csrf_valid(?array $session, ?string $token): bool
{
    return is_string($token) && hash_equals(staff_csrf_token($session), $token);
}

function staff_audit(string $action, ?string $actorId = null, ?string $entity = null, ?string $entityId = null, array $detail = []): void
{
    try {
        staff_insert('audit_log', [
            'at' => staff_now(),
            'actor_id' => $actorId,
            'action' => $action,
            'entity' => $entity,
            'entity_id' => $entityId,
            'ip' => PHP_SAPI === 'cli' ? null : staff_client_ip(),
            'detail' => $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        ]);
    } catch (Throwable $e) {
        error_log('[staff audit] ' . $e->getMessage());
    }
}
