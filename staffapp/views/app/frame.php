<?php
/**
 * The signed-in frame: side menu, top bar, page. Expects $session, $title, $body.
 * $current is the menu path to highlight (defaults to the request path).
 */
$user = $session['user'];
$roles = $session['roles'];
$path = $current ?? staff_request_path();
$csrf = staff_csrf_token($session);
$initials = staff_initials((string) $user['name']);
if (staff_can($roles, 'messages.use')) {
    staff_mark_delivered($session['user_id']);
}
$unread = staff_can($roles, 'messages.use') ? staff_unread_total($session['user_id']) : 0;
$icons = [
    'home' => 'M3 10.5 12 3l9 7.5V21h-6v-6H9v6H3z',
    'pay' => 'M3 6h18v12H3zM3 10h18M7 15h3',
    'fin' => 'M4 20V10M10 20V4M16 20v-7M22 20H2',
    'book' => 'M4 4h10a4 4 0 0 1 4 4v12H8a4 4 0 0 1-4-4V4zM4 16a4 4 0 0 1 4-4h10M8 8h6',
    'hr' => 'M16 11a4 4 0 1 0-8 0M4 21a8 8 0 0 1 16 0',
    'rec' => 'M10 4a6 6 0 1 0 0 12 6 6 0 0 0 0-12zM21 21l-6.5-6.5',
    'crm' => 'M4 21V5l8-2 8 2v16M9 21v-5h6v5M8 9h2M14 9h2',
    'task' => 'M4 6l2 2 4-4M4 14l2 2 4-4M13 6h8M13 14h8',
    'clock' => 'M12 7v5l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
    'kpi' => 'M4 19h16M6 16l4-5 3 3 5-7',
    'teach' => 'M3 6l9-3 9 3-9 3zM7 8v6c3 2 7 2 10 0V8',
    'chat' => 'M4 5h16v11H9l-5 4z',
    'more' => 'M5 12h.01M12 12h.01M19 12h.01',
];
// Phone bottom bar: Home, Messages, then the person's next sections, with the
// current section always shown; "More" opens the full menu.
$navItems = staff_nav_for($roles);
$isActive = fn (array $item) => $item['path'] === '/' ? $path === '/' : ($path === $item['path'] || str_starts_with($path, $item['path'] . '/'));
$bottom = [];
foreach ($navItems as $item) {
    if (in_array($item['path'], ['/', '/messages'], true)) {
        $bottom[] = $item;
    }
}
foreach ($navItems as $item) {
    if (count($bottom) >= 4) {
        break;
    }
    if (!in_array($item, $bottom, true)) {
        $bottom[] = $item;
    }
}
foreach ($navItems as $item) {
    if ($isActive($item) && !in_array($item, $bottom, true)) {
        $bottom[count($bottom) - 1] = $item; // keep where you are visible
    }
}
$order = array_flip(array_column($navItems, 'path'));
usort($bottom, fn ($a, $b) => $order[$a['path']] <=> $order[$b['path']]);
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
<link rel="stylesheet" href="/assets/staff.css?v=28">
</head>
<body class="app">
<a class="skip" href="#main">Skip to content</a>
<aside class="side" id="side">
  <a class="side-brand" href="/"><span class="mark" aria-hidden="true">H</span> HLTS</a>
  <nav aria-label="Main">
    <?php foreach (staff_nav_for($roles) as $item): ?>
      <?php $active = $item['path'] === '/' ? $path === '/' : ($path === $item['path'] || str_starts_with($path, $item['path'] . '/')); ?>
      <a href="<?= staff_e($item['path']) ?>"<?= $active ? ' aria-current="page"' : '' ?>><?= $svg($item['icon']) ?><span><?= staff_e($item['label']) ?></span><?php if ($item['path'] === '/messages' && $unread > 0): ?><b class="badge" data-unread><?= $unread > 99 ? '99+' : $unread ?><span class="visually-hidden"> unread</span></b><?php endif; ?></a>
    <?php endforeach; ?>
  </nav>
</aside>
<div class="shell">
  <header class="top">
    <h1 class="top-title"><?= staff_e($title) ?></h1>
    <details class="me">
      <summary aria-label="Your account"><?= staff_avatar_for_user($session['user_id'], (string) $user['name']) ?></summary>
      <div class="me-menu">
        <p><strong><?= staff_e($user['name']) ?></strong><br><span class="muted small"><?= staff_e(STAFF_ROLE_LABELS[$user['role']] ?? $user['role']) ?></span></p>
        <a href="/me">My profile</a>
        <a href="/account/security">Security</a>
        <a href="/account/password">Change password</a>
        <form method="post" action="/sign-out"><input type="hidden" name="_csrf" value="<?= staff_e($csrf) ?>"><button type="submit">Sign out</button></form>
      </div>
    </details>
  </header>
  <main id="main" class="page">
<?php if (!empty($flash)): ?><p class="notice" role="status"><?= staff_e($flash) ?></p><?php endif; ?>
<?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
<?= $body ?>
  </main>
</div>
<nav class="bottom-bar" aria-label="Quick menu">
  <?php foreach ($bottom as $item): ?>
    <a href="<?= staff_e($item['path']) ?>"<?= $isActive($item) ? ' aria-current="page"' : '' ?>><?= $svg($item['icon']) ?><span><?= staff_e($item['label']) ?></span><?php if ($item['path'] === '/messages' && $unread > 0): ?><b class="badge" data-unread><?= $unread > 99 ? '99+' : $unread ?><span class="visually-hidden"> unread</span></b><?php endif; ?></a>
  <?php endforeach; ?>
  <button type="button" aria-controls="side" aria-expanded="false" data-menu><?= $svg('more') ?><span>More</span></button>
</nav>
<script src="/assets/staff.js?v=12" defer></script>
</body>
</html>
