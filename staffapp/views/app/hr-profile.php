<?php
/**
 * @var array $session @var array $employee @var ?array $user @var array $documents
 * @var ?array $pendingBank @var ?string $bankName
 */
$roles = $session['roles'];
$me = $session['user_id'];
$targetRoles = $user ? staff_roles($user['role'], $user['extra_roles']) : [];
$extra = $user ? (json_decode((string) $user['extra_roles'], true) ?: []) : [];
$id = $employee['id'];
ob_start();
?>
<?php if (!empty($temporaryPassword)): ?>
<section class="panel narrow keep">
  <h2><?= ($passwordFor ?? '') === 'reset' ? 'Password reset' : 'Sign-in created' ?></h2>
  <p>Give <?= staff_e($employee['full_name']) ?> these details in person or by phone. Don’t send the password by WhatsApp or email.</p>
  <dl class="facts">
    <div><dt>Staff code</dt><dd><code><?= staff_e($employee['employee_code']) ?></code></dd></div>
    <div><dt>Temporary password</dt><dd><code class="key"><?= staff_e($temporaryPassword) ?></code></dd></div>
    <div><dt>Address</dt><dd>staff.hltsltd.com</dd></div>
  </dl>
  <p class="muted small">It’s shown only once. They’ll choose their own password when they sign in.</p>
</section>
<?php endif; ?>

<section class="panel">
  <div class="head-row">
    <?php $photoAction = '/hr/' . $employee['id'] . '/photo'; $canPhoto = staff_can($roles, 'employees.write'); require __DIR__ . '/part-photo.php'; ?>
    <div class="grow">
      <h2><?= staff_e($employee['full_name']) ?></h2>
      <p class="muted"><?= staff_e($employee['employee_code']) ?><?= $employee['position'] ? ' · ' . staff_e($employee['position']) : '' ?><?= $employee['department'] ? ' · ' . staff_e($employee['department']) : '' ?></p>
      <?php if (!(int) $employee['active']): ?><p><span class="chip">Left <?= staff_e($employee['exit_date'] ? date('j M Y', strtotime($employee['exit_date'])) : '') ?></span> <span class="muted small"><?= staff_e(STAFF_EXIT_TYPES[$employee['exit_type']] ?? '') ?></span></p><?php endif; ?>
    </div>
    <?php if (staff_can($roles, 'employees.write')): ?><a class="button secondary" href="/hr/<?= staff_e($id) ?>/edit">Edit</a><?php endif; ?>
  </div>
  <dl class="facts">
    <div><dt>Email</dt><dd><?= staff_e($employee['email'] ?? '—') ?></dd></div>
    <div><dt>Phone</dt><dd><?= staff_e($employee['phone'] ?? '—') ?></dd></div>
    <div><dt>Started</dt><dd><?= staff_e($employee['hire_date'] ? date('j M Y', strtotime($employee['hire_date'])) : '—') ?></dd></div>
    <?php if (staff_can($roles, 'employees.salary.read')): ?>
    <div><dt>Monthly salary</dt><dd><?= staff_e(staff_naira((int) $employee['salary_kobo'])) ?></dd></div>
    <?php endif; ?>
    <div><dt>Salary account</dt><dd>
      <?php if ($employee['bank_verified_at']): ?><?= staff_e(($bankName ?? 'Bank') . ' ·· ' . $employee['bank_last4']) ?> <span class="muted small">verified</span><?php else: ?><span class="attention">Not verified</span><?php endif; ?>
      <?php if ($pendingBank): ?><br><span class="small muted">New account ·· <?= staff_e($pendingBank['last4']) ?> waiting for Finance</span><?php endif; ?>
    </dd></div>
  </dl>
  <?php if ($employee['notes'] && staff_can($roles, 'employees.write')): ?><p class="muted small pre"><?= staff_e($employee['notes']) ?></p><?php endif; ?>
</section>

<section class="panel narrow">
  <h3>Sign-in</h3>
  <?php if (!$user): ?>
    <?php if (staff_can($roles, 'users.invite') && (int) $employee['active']): ?>
      <p class="muted">No sign-in yet. Create one and give them the temporary password.</p>
      <form method="post" action="/hr/<?= staff_e($id) ?>/account" class="form inline wrap">
        <?= staff_csrf_field($session) ?>
        <label class="visually-hidden" for="role">Role</label>
        <select id="role" name="role" required>
          <?php foreach (STAFF_ROLE_LABELS as $r => $label): if ($r === 'school_contact' || (in_array($r, ['ceo', 'finance_officer', 'welfare_hr'], true) && !in_array('ceo', $roles, true))) { continue; } ?>
            <option value="<?= staff_e($r) ?>"<?= $r === 'staff' ? ' selected' : '' ?>><?= staff_e($label) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="button" type="submit">Create sign-in</button>
      </form>
    <?php else: ?>
      <p class="muted">No sign-in.</p>
    <?php endif; ?>
  <?php else: ?>
    <dl class="facts">
      <div><dt>Role</dt><dd><?= staff_e(implode(', ', array_map(fn ($r) => STAFF_ROLE_LABELS[$r] ?? $r, $targetRoles))) ?></dd></div>
      <div><dt>Status</dt><dd><?= (int) $user['active'] ? 'On' : '<span class="chip">Off</span>' ?></dd></div>
      <div><dt>Last signed in</dt><dd><?= staff_e($user['last_login_at'] ? staff_when($user['last_login_at'], 'j M Y, H:i') : 'Never') ?></dd></div>
      <div><dt>2-step codes</dt><dd><?= (int) $user['two_factor_enabled'] ? 'On' : 'Off' ?></dd></div>
    </dl>
    <?php if ($user['id'] !== $me): ?>
    <div class="action-list">
      <?php if (staff_can($roles, 'users.changeRole')): ?>
      <details>
        <summary class="link">Change role</summary>
        <form method="post" action="/hr/<?= staff_e($id) ?>/role" class="form">
          <?= staff_csrf_field($session) ?>
          <label>Main role
            <select name="role">
              <?php foreach (STAFF_ROLE_LABELS as $r => $label): if ($r === 'school_contact') { continue; } ?><option value="<?= staff_e($r) ?>"<?= $r === $user['role'] ? ' selected' : '' ?>><?= staff_e($label) ?></option><?php endforeach; ?>
            </select>
          </label>
          <fieldset><legend>Extra roles</legend>
            <?php foreach (STAFF_ROLE_LABELS as $r => $label): if ($r === 'school_contact') { continue; } ?>
              <label class="check"><input type="checkbox" name="extra_roles[]" value="<?= staff_e($r) ?>"<?= in_array($r, $extra, true) ? ' checked' : '' ?>> <?= staff_e($label) ?></label>
            <?php endforeach; ?>
          </fieldset>
          <button class="button" type="submit">Save role</button>
          <p class="muted small">They’ll be signed out so the new access applies.</p>
        </form>
      </details>
      <?php endif; ?>
      <?php if (staff_can($roles, 'users.resetPassword') && staff_can_reset_password_of($roles, $targetRoles, false)): ?>
      <form method="post" action="/hr/<?= staff_e($id) ?>/reset" data-confirm="Reset this password? They’ll be signed out and need the new temporary password.">
        <?= staff_csrf_field($session) ?><button class="link" type="submit">Reset password</button>
      </form>
      <?php endif; ?>
      <?php if (staff_can($roles, 'users.deactivate') && staff_can_reset_password_of($roles, $targetRoles, false)): ?>
      <form method="post" action="/hr/<?= staff_e($id) ?>/active"<?= (int) $user['active'] ? ' data-confirm="Switch off this sign-in? They’ll be signed out everywhere."' : '' ?>>
        <?= staff_csrf_field($session) ?><input type="hidden" name="active" value="<?= (int) $user['active'] ? '0' : '1' ?>">
        <button class="link" type="submit"><?= (int) $user['active'] ? 'Switch off sign-in' : 'Switch sign-in back on' ?></button>
      </form>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  <?php endif; ?>
</section>

<?php
$uploadAction = '/hr/' . $id . '/documents';
$canUpload = staff_can($roles, 'employees.write');
$back = '/hr/' . $id;
$forHr = true;
if (staff_can($roles, 'documents.readAll') || $employee['user_id'] === $me) {
    require __DIR__ . '/part-documents.php';
}
?>

<?php if (staff_can($roles, 'employees.write') && $employee['user_id'] !== $me): ?>
<section class="panel narrow">
  <h3><?= (int) $employee['active'] ? 'Leaving' : 'Rejoining' ?></h3>
  <?php if ((int) $employee['active']): ?>
  <details>
    <summary class="link">Record that they’ve left</summary>
    <form method="post" action="/hr/<?= staff_e($id) ?>/exit" class="form" data-confirm="Record this exit? Their sign-in will be switched off.">
      <?= staff_csrf_field($session) ?>
      <label>Last working day <input type="date" name="exit_date" required></label>
      <label>How they left
        <select name="exit_type" required>
          <option value="">Choose…</option>
          <?php foreach (STAFF_EXIT_TYPES as $k => $label): ?><option value="<?= staff_e($k) ?>"><?= staff_e($label) ?></option><?php endforeach; ?>
        </select>
        <span class="muted small">Payroll uses this: resigned with notice is paid for the final month; the others aren’t.</span>
      </label>
      <button class="button" type="submit">Record exit</button>
    </form>
  </details>
  <?php else: ?>
  <form method="post" action="/hr/<?= staff_e($id) ?>/exit">
    <?= staff_csrf_field($session) ?><input type="hidden" name="action" value="reinstate">
    <button class="link" type="submit">Mark as working here again</button>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
