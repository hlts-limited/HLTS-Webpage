<?php
ob_start();
?>
<section class="panel">
  <h2>Page not found</h2>
  <p class="muted">The link may be old or mistyped.</p>
  <p><a href="/">Back to Home</a></p>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
