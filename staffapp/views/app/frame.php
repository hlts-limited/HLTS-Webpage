<?php
/**
 * The signed-in frame: side menu, top bar, page. Expects $session, $title, $body.
 * $current is the menu path to highlight (defaults to the request path).
 */
$user = $session['user'];
$roles = $session['roles'];
$path = $current ?? staff_request_path();
$csrf = staff_csrf_token($session);
$initials = implode('', array_map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)), array_slice(preg_split('/\s+/', trim((string) $user['name'])) ?: ['?'], 0, 2)));
$icons = [
    'home' => 'M3 10.5 12 3l9 7.5V21h-6v-6H9v6H3z',
    'pay' => 'M3 6h18v12H3zM3 10h18M7 15h3',
    'fin' => 'M4 20V10M10 20V4M16 20v-7M22 20H2',
    'hr' => 'M16 11a4 4 0 1 0-8 0M4 21a8 8 0 0 1 16 0',
    'rec' => 'M10 4a6 6 0 1 0 0 12 6 6 0 0 0 0-12zM21 21l-6.5-6.5',
    'crm' => 'M4 21V5l8-2 8 2v16M9 21v-5h6v5M8 9h2M14 9h2',
    'task' => 'M4 6l2 2 4-4M4 14l2 2 4-4M13 6h8M13 14h8',
    'kpi' => 'M4 19h16M6 16l4-5 3 3 5-7',
    'teach' => 'M3 6l9-3 9 3-9 3zM7 8v6c3 2 7 2 10 0V8',
    'chat' => 'M4 5h16v11H9l-5 4z',
];
$svg = fn (string $key) => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="' . ($icons[$key] ?? '') . '"/></svg>';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="<?= staff_e(staff_csp(true)) ?>">
<meta name="robots" content="noindex, nofollow">
<meta name="csrf" content="<?= staff_e($csrf) ?>">
<title><?= staff_e($title) ?> · HLTS staff</title>
<link rel="stylesheet" href="/assets/staff.css?v=2">
</head>
<body class="app">
<a class="skip" href="#main">Skip to content</a>
<aside class="side" id="side">
  <a class="side-brand" href="/"><span class="mark" aria-hidden="true">H</span> HLTS</a>
  <nav aria-label="Main">
    <?php foreach (staff_nav_for($roles) as $item): ?>
      <?php $active = $item['path'] === '/' ? $path === '/' : ($path === $item['path'] || str_starts_with($path, $item['path'] . '/')); ?>
      <a href="<?= staff_e($item['path']) ?>"<?= $active ? ' aria-current="page"' : '' ?>><?= $svg($item['icon']) ?><span><?= staff_e($item['label']) ?></span></a>
    <?php endforeach; ?>
  </nav>
</aside>
<div class="shell">
  <header class="top">
    <button class="menu-toggle" type="button" aria-controls="side" aria-expanded="false" data-menu>Menu</button>
    <h1 class="top-title"><?= staff_e($title) ?></h1>
    <details class="me">
      <summary aria-label="Your account"><span class="avatar" aria-hidden="true"><?= staff_e($initials) ?></span></summary>
      <div class="me-menu">
        <p><strong><?= staff_e($user['name']) ?></strong><br><span class="muted small"><?= staff_e(STAFF_ROLE_LABELS[$user['role']] ?? $user['role']) ?></span></p>
        <a href="/account/security">Security</a>
        <a href="/account/password">Change password</a>
        <form method="post" action="/sign-out"><input type="hidden" name="_csrf" value="<?= staff_e($csrf) ?>"><button type="submit">Sign out</button></form>
      </div>
    </details>
  </header>
  <main id="main" class="page">
<?= $body ?>
  </main>
</div>
<script src="/assets/staff.js?v=3" defer></script>
</body>
</html>
