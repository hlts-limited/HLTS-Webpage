<?php
/** @var string $next @var ?string $error */
$title = '2-step code';
ob_start();
?>
<h1>Enter your code</h1>
<p class="muted">Open your authenticator app and type the 6-digit code for HLTS. If you don't have your phone, use one of your backup codes.</p>
<?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
<form method="post" action="/sign-in/code" class="form">
  <input type="hidden" name="next" value="<?= staff_e($next) ?>">
  <label>Code
    <input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="12" required autofocus>
  </label>
  <button class="button" type="submit">Continue</button>
</form>
<p class="small"><a href="/sign-in">Start again</a></p>
<?php
$body = ob_get_clean();
require __DIR__ . '/layout.php';
