<?php
$title = 'Coming soon';
ob_start();
?>
<h1>The new staff app is being built</h1>
<p>Nothing has moved yet. Keep signing in, clocking in and doing your work in the current app.</p>
<p><a class="button" href="https://hlts-hr.vercel.app">Open the current staff app</a></p>
<p class="muted">When the new app is ready, you'll be moved across automatically and stay signed in. Your email or staff code and password won't change.</p>
<?php
$body = ob_get_clean();
require __DIR__ . '/layout.php';
