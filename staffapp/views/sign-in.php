<?php
/** @var string $next @var string $login @var ?string $error */
$title = 'Sign in';
ob_start();
?>
<h1>Sign in</h1>
<p class="muted">Use the same email or staff code and password as before.</p>
<?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
<form method="post" action="/sign-in" class="form">
  <input type="hidden" name="next" value="<?= staff_e($next) ?>">
  <label>Email or staff code
    <input name="login" value="<?= staff_e($login ?? '') ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus>
  </label>
  <label>Password
    <input type="password" name="password" autocomplete="current-password" required>
  </label>
  <button class="button" type="submit">Sign in</button>
</form>
<p class="muted small">Forgot your password? Ask Welfare / HR to reset it.</p>
<?php
$body = ob_get_clean();
require __DIR__ . '/layout.php';
