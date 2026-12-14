<?php
/**
 * @var array $session @var ?string $setupSecret @var bool $required
 * @var ?string $error @var ?array $backupCodes
 */
$user = $session['user'];
$csrf = staff_csrf_token($session);
ob_start();
?>
<?php if (!empty($_GET['changed'])): ?><p class="notice" role="status">Your password was changed.</p><?php endif; ?>
<?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>

<?php if (!empty($backupCodes)): ?>
<section class="panel narrow">
  <h2>2-step codes are on</h2>
  <p>Save these backup codes somewhere safe (not on the same phone). Each one works once if you lose your phone. They won't be shown again.</p>
  <ul class="codes"><?php foreach ($backupCodes as $code): ?><li><code><?= staff_e($code) ?></code></li><?php endforeach; ?></ul>
  <p><a class="button" href="/">I've saved them</a></p>
</section>
<?php else: ?>

<section class="panel narrow">
  <h2>2-step codes</h2>
  <?php if ((int) $user['two_factor_enabled']): ?>
    <p class="muted">On. When you sign in with your password, you'll also enter a code from your authenticator app.</p>
  <?php else: ?>
    <?php if ($required): ?><p class="attention">Your role needs 2-step codes. Set them up to continue.</p><?php endif; ?>
    <ol class="steps">
      <li>Install an authenticator app on your phone, such as Google Authenticator or Microsoft Authenticator.</li>
      <li>On that phone, <a href="<?= staff_e('otpauth://totp/' . rawurlencode('HLTS staff:' . $user['email']) . '?secret=' . $setupSecret . '&issuer=' . rawurlencode('HLTS staff')) ?>">tap here to add HLTS</a>. On a computer, choose “Enter a setup key” in the app and type this key:
        <p><code class="key"><?= staff_e(trim(chunk_split((string) $setupSecret, 4, ' '))) ?></code></p></li>
      <li>Type the 6-digit code the app shows:</li>
    </ol>
    <form method="post" action="/account/security/two-factor" class="form inline">
      <input type="hidden" name="_csrf" value="<?= staff_e($csrf) ?>">
      <label class="visually-hidden" for="setup-code">Code</label>
      <input id="setup-code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required>
      <button class="button" type="submit">Turn on</button>
    </form>
  <?php endif; ?>
</section>

<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
