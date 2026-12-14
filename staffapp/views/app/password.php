<?php
/** @var array $session @var ?string $error */
$forced = (int) $session['user']['must_change_password'] === 1;
$csrf = staff_csrf_token($session);
ob_start();
?>
<section class="panel narrow">
  <h2><?= $forced ? 'Choose a new password' : 'Change password' ?></h2>
  <?php if ($forced): ?><p class="muted">Your password was set by HR. Choose your own before you continue.</p><?php endif; ?>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/account/password" class="form">
    <input type="hidden" name="_csrf" value="<?= staff_e($csrf) ?>">
    <input type="text" name="username" value="<?= staff_e($session['user']['email']) ?>" autocomplete="username" hidden>
    <label>Current password
      <input type="password" name="current" autocomplete="current-password" required>
    </label>
    <label>New password
      <input type="password" name="new" autocomplete="new-password" minlength="<?= STAFF_PASSWORD_MIN ?>" maxlength="<?= STAFF_PASSWORD_MAX ?>" required>
      <span class="muted small">At least <?= STAFF_PASSWORD_MIN ?> characters. A short sentence is easy to remember.</span>
    </label>
    <label>New password again
      <input type="password" name="confirm" autocomplete="new-password" required>
    </label>
    <button class="button" type="submit">Save password</button>
  </form>
  <p class="muted small">You'll stay signed in here. Other phones and computers will be signed out.</p>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
