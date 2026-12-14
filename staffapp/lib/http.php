<?php
/**
 * Requests, responses and headers for the staff app.
 */

declare(strict_types=1);

/** The request path without query string or trailing slash: "/", "/health", ... */
function staff_request_path(?string $uri = null): string
{
    $uri ??= $_SERVER['REQUEST_URI'] ?? '/';
    $path = rawurldecode((string) (parse_url($uri, PHP_URL_PATH) ?: '/'));
    $path = '/' . trim($path, '/');
    return $path;
}

function staff_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    return ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

/**
 * Strict policy: only the app's own files, no inline scripts. Hostinger's LiteSpeed replaces
 * the CSP header, so pages repeat it in a <meta> tag (without frame-ancestors, which only
 * works as a header; X-Frame-Options covers framing there).
 */
function staff_csp(bool $forMeta = false): string
{
    $directives = [
        "default-src 'self'",
        "script-src 'self'",
        "style-src 'self'",
        "img-src 'self' data:",
        "font-src 'self'",
        "connect-src 'self'",
        "object-src 'none'",
        "base-uri 'self'",
        "form-action 'self'",
    ];
    if (!$forMeta) {
        $directives[] = "frame-ancestors 'none'";
    }
    return implode('; ', $directives);
}

function staff_send_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('Content-Security-Policy: ' . staff_csp());
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    // Clock-in needs location later; camera and microphone are never used.
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(self)');
    // Staff pages are private: never in search results.
    header('X-Robots-Tag: noindex, nofollow');
    if (staff_is_https()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

function staff_json(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function staff_e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Render staffapp/views/{name}.php with $vars in scope. */
function staff_view(string $name, array $vars = [], int $status = 200): void
{
    // Only names made in code reach here; still, allow just "name" or "app/name".
    if (!preg_match('~^(app/)?[a-z0-9-]+$~', $name)) {
        throw new InvalidArgumentException('Bad view name.');
    }
    $file = STAFF_ROOT . '/views/' . $name . '.php';
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    extract($vars, EXTR_SKIP);
    require $file;
}
