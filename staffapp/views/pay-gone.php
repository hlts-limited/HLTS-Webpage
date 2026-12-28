<?php
/** A pay link that doesn't work (any more). */
$title = 'Link not available';
ob_start();
?>
<h1>This payment link isn’t available</h1>
<p class="muted"><?= staff_e($text ?? 'It may have expired. Please contact us for a new one.') ?></p>
<?php
$body = ob_get_clean();
require __DIR__ . '/pay-layout.php';
