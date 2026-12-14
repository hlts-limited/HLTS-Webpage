<?php
/** @var string $title @var string $heading @var string $text */
ob_start();
?>
<h1><?= staff_e($heading) ?></h1>
<p class="muted"><?= staff_e($text) ?></p>
<p><a class="button" href="/">Go to the start</a></p>
<?php
$body = ob_get_clean();
require __DIR__ . '/layout.php';
