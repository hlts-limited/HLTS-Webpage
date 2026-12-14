<?php
ob_start();
?>
<section class="panel">
  <h2>You don't have access to this page</h2>
  <p class="muted">If you need it for your work, ask the CEO.</p>
  <p><a href="/">Back to Home</a></p>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
