<?php
/** @var array $session */
$user = $session['user'];
$hour = (int) (new DateTimeImmutable('now', new DateTimeZone('Africa/Lagos')))->format('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$first = explode(' ', trim((string) $user['name']))[0] ?: 'there';
$modules = array_values(array_filter(staff_nav_for($session['roles']), fn ($i) => $i['path'] !== '/'));
ob_start();
?>
<section class="hello">
  <h2><?= staff_e($greeting . ', ' . $first) ?></h2>
  <p class="muted">You're on the new staff app. Your daily work still happens in the current app until each part moves here.</p>
  <p><a class="button" href="https://hlts-hr.vercel.app">Open the current staff app</a></p>
</section>
<?php if ($modules): ?>
<section class="panel">
  <h3>Your areas</h3>
  <ul class="tiles">
    <?php foreach ($modules as $item): ?>
    <li><a href="<?= staff_e($item['path']) ?>"><span><?= staff_e($item['label']) ?></span><span class="muted small">Coming soon</span></a></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
