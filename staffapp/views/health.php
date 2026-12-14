<?php
/** @var list<array{name: string, ok: bool, note: string}> $checks */
/** @var bool $ok */
$title = 'Server checks';
ob_start();
?>
<h1>Server checks</h1>
<p class="<?= $ok ? 'muted' : 'attention' ?>"><?= $ok ? 'Everything the staff app needs is in place.' : 'Some checks need attention before building on this server.' ?></p>
<ul class="checks">
<?php foreach ($checks as $check): ?>
<li class="<?= $check['ok'] ? 'pass' : 'fail' ?>">
<span class="dot" aria-hidden="true"></span>
<span><?= staff_e($check['name']) ?><span class="visually-hidden"><?= $check['ok'] ? ': passed' : ': needs attention' ?></span>
<?php if (!$check['ok'] && $check['note'] !== ''): ?><br><small><?= staff_e($check['note']) ?></small><?php endif; ?>
</span>
</li>
<?php endforeach; ?>
</ul>
<?php
$body = ob_get_clean();
require __DIR__ . '/layout.php';
