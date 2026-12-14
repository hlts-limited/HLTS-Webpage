<?php
/** @var array $session @var string $next */
ob_start();
?>
<section class="panel narrow">
  <h2>Confirm it’s you</h2>
  <p class="muted">This step changes pay or access, so enter your password again.</p>
  <form method="post" action="/account/confirm" class="form">
    <?= staff_csrf_field($session) ?>
    <input type="hidden" name="next" value="<?= staff_e($next) ?>">
    <input type="text" name="username" value="<?= staff_e($session['user']['email']) ?>" autocomplete="username" hidden>
    <label>Password
      <input type="password" name="password" autocomplete="current-password" required autofocus>
    </label>
    <button class="button" type="submit">Continue</button>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
