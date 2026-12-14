<?php
$title = 'Not found';
ob_start();
?>
<h1>Page not found</h1>
<p>The new staff app isn't open yet.</p>
<p><a class="button" href="https://hlts-hr.vercel.app">Open the current staff app</a></p>
<?php
$body = ob_get_clean();
require __DIR__ . '/layout.php';
