<?php
/**
 * Small shared helpers: ids, money and dates, one-time messages, notifications, email,
 * confirming the password before sensitive steps.
 */

declare(strict_types=1);

/** A random UUID (v4), the id format the current app uses. */
function staff_uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function staff_is_uuid(string $id): bool
{
    return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id);
}

/** ₦1,250,000 from kobo. */
function staff_naira(int $kobo, bool $withKobo = false): string
{
    $sign = $kobo < 0 ? '-' : '';
    $kobo = abs($kobo);
    return $sign . '₦' . number_format($kobo / 100, $withKobo ? 2 : 0);
}

/** "1,250,000" or "1250000.50" typed by a person → kobo, or null if it isn't a sum of money. */
function staff_parse_naira(string $text): ?int
{
    $text = str_replace([',', '₦', ' '], '', trim($text));
    if (!preg_match('/^\d{1,12}(\.\d{1,2})?$/', $text)) {
        return null;
    }
    [$whole, $frac] = array_pad(explode('.', $text), 2, '0');
    return (int) $whole * 100 + (int) str_pad(substr($frac, 0, 2), 2, '0');
}

/** A UTC database time shown in Lagos time. */
function staff_when(?string $utc, string $format = 'j M Y'): string
{
    if (!$utc) {
        return '—';
    }
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Lagos'))->format($format);
}

/** Short time for chats: "14:05" today, "Mon" this week, "3 Dec" otherwise. */
function staff_when_short(?string $utc): string
{
    if (!$utc) {
        return '';
    }
    $lagos = new DateTimeZone('Africa/Lagos');
    $t = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone($lagos);
    $now = new DateTimeImmutable('now', $lagos);
    if ($t->format('Y-m-d') === $now->format('Y-m-d')) {
        return $t->format('H:i');
    }
    if ($t > $now->modify('-6 days')->setTime(0, 0)) {
        return $t->format('D');
    }
    return $t->format('j M');
}

/** A date typed in a form (YYYY-MM-DD), or null. */
function staff_parse_date(?string $text): ?string
{
    $text = trim((string) $text);
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
    return $d && $d->format('Y-m-d') === $text ? $text : null;
}

function staff_initials(string $name): string
{
    $words = array_slice(preg_split('/\s+/', trim($name)) ?: [], 0, 2);
    return implode('', array_map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)), $words)) ?: '?';
}

// ---- One-time messages after a redirect ---------------------------------------------------------

function staff_flash(array $session, string $message): void
{
    staff_run('UPDATE sessions SET flash = ? WHERE id = ?', [mb_substr($message, 0, 300), $session['id']]);
}

/** The waiting message, if any, removed so it shows once. */
function staff_take_flash(array $session): ?string
{
    $message = staff_value('SELECT flash FROM sessions WHERE id = ?', [$session['id']]);
    if ($message !== null && $message !== '') {
        staff_run('UPDATE sessions SET flash = NULL WHERE id = ?', [$session['id']]);
        return (string) $message;
    }
    return null;
}

// ---- Notifications and email ------------------------------------------------------------------

function staff_notify(array $userIds, string $title, ?string $body = null, ?string $href = null): void
{
    foreach (array_unique(array_filter($userIds)) as $userId) {
        staff_insert('notifications', [
            'user_id' => $userId,
            'title' => mb_substr($title, 0, 191),
            'body' => $body !== null ? mb_substr($body, 0, 500) : null,
            'href' => $href,
            'read_at' => null,
            'created_at' => staff_now(),
        ]);
    }
}

/** Everyone active with one of these roles (main or extra). */
function staff_users_with_roles(array $roles): array
{
    $out = [];
    foreach (staff_all('SELECT id, role, extra_roles FROM users WHERE active = 1') as $u) {
        if (array_intersect(staff_roles($u['role'], $u['extra_roles']), $roles)) {
            $out[] = $u['id'];
        }
    }
    return $out;
}

/**
 * A plain-text email through the website's mailer. Never sent from tests or for practice
 * addresses (example.test).
 */
function staff_mail(?string $to, string $subject, string $body): void
{
    if (!$to || PHP_SAPI === 'cli' || str_ends_with(strtolower($to), '.test')) {
        return;
    }
    require_once APP_ROOT . '/lib/mailer.php';
    try {
        send_mail($to, $subject, $body . "\n\n— HLTS staff app\nhttps://staff.hltsltd.com");
    } catch (Throwable $e) {
        error_log('[staff mail] ' . $e->getMessage());
    }
}

// ---- Confirming the password before sensitive steps -----------------------------------------

/** True if the password or a code was checked in the last $minutes. */
function staff_recently_verified(array $session, int $minutes): bool
{
    return $session['verified_at'] >= staff_now(-$minutes * 60);
}

/**
 * For bank details and other sensitive steps: if the password wasn't checked recently, send the
 * person to confirm it and come back. Returns false when it redirected.
 */
function staff_require_recent(array $session, int $minutes, string $returnTo): bool
{
    if (staff_recently_verified($session, $minutes)) {
        return true;
    }
    header('Location: /account/confirm?next=' . rawurlencode(staff_safe_return($returnTo)), true, 303);
    return false;
}

/** The hidden form field that proves a form came from this app. */
function staff_csrf_field(array $session): string
{
    return '<input type="hidden" name="_csrf" value="' . staff_e(staff_csrf_token($session)) . '">';
}

/** "1.2 MB" */
function staff_file_size(int $bytes): string
{
    return $bytes >= 1000000 ? round($bytes / 1000000, 1) . ' MB' : max(1, (int) round($bytes / 1000)) . ' KB';
}

/**
 * A row of sub-tabs. On wide screens they show as a row; on phones they fold into one
 * button showing the current tab, which opens the list. $items: [href, label, active].
 */
function staff_subnav(string $label, array $items, string $class = ''): string
{
    $current = 'Menu';
    $links = '';
    foreach ($items as [$href, $text, $active]) {
        if ($active) {
            $current = $text;
        }
        $links .= '<a href="' . staff_e($href) . '"' . ($active ? ' aria-current="page"' : '') . '>' . staff_e($text) . '</a>';
    }
    $icon = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>';
    return '<details class="subnav-pick ' . staff_e($class) . '"><summary aria-label="' . staff_e($label) . ': ' . staff_e($current) . '">'
        . $icon . '<span>' . staff_e($current) . '</span></summary><nav aria-label="' . staff_e($label) . '">' . $links . '</nav></details>'
        . '<nav class="subnav ' . staff_e($class) . '" aria-label="' . staff_e($label) . '">' . $links . '</nav>';
}

/** A real calendar date written as YYYY-MM-DD. */
function staff_valid_date(string $d): bool
{
    $t = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $t !== false && $t->format('Y-m-d') === $d;
}

/** Active staff who can sign in, by name. */
function staff_active_people(): array
{
    return staff_all("SELECT e.id, e.full_name, e.employee_code, e.position, e.user_id FROM employees e
        JOIN users u ON u.id = e.user_id AND u.active = 1
        WHERE e.deleted_at IS NULL AND e.active = 1 ORDER BY e.full_name");
}
