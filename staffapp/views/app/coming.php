<?php
/** @var array $item */
ob_start();
?>
<section class="panel">
  <h2><?= staff_e($item['label']) ?> is moving here soon</h2>
  <p class="muted">Until then, use <?= staff_e($item['label']) ?> in the current staff app. Nothing you do there will be lost.</p>
  <p><a class="button" href="https://hlts-hr.vercel.app">Open the current staff app</a></p>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
