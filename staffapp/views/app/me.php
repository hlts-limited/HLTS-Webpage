<?php
/**
 * @var array $session @var ?array $employee @var array $documents @var ?array $pendingBank
 * @var ?array $lastDeclined @var ?string $bankName
 */
$bankInput = $bankInput ?? [];
ob_start();
?>
<?php if (!$employee): ?>
<section class="panel narrow">
  <h2>No staff record yet</h2>
  <p class="muted">Your sign-in isn’t linked to a staff record. Ask HR to link it.</p>
</section>
<?php else: ?>
<section class="panel">
  <div class="head-row">
    <?php $photoAction = '/me/photo'; $canPhoto = true; require __DIR__ . '/part-photo.php'; ?>
    <div>
      <h2><?= staff_e($employee['full_name']) ?></h2>
      <p class="muted"><?= staff_e($employee['employee_code']) ?><?= $employee['position'] ? ' · ' . staff_e($employee['position']) : '' ?><?= $employee['department'] ? ' · ' . staff_e($employee['department']) : '' ?></p>
    </div>
  </div>
  <dl class="facts">
    <div><dt>Email</dt><dd><?= staff_e($employee['email'] ?? '—') ?></dd></div>
    <div><dt>Phone</dt><dd><?= staff_e($employee['phone'] ?? '—') ?></dd></div>
    <div><dt>Started</dt><dd><?= staff_e($employee['hire_date'] ? date('j M Y', strtotime($employee['hire_date'])) : '—') ?></dd></div>
  </dl>
  <p class="muted small">Something wrong here? Tell HR and they’ll correct it.</p>
  <p><a class="button secondary small-btn" href="/me/payslips">My payslips</a> <a class="button secondary small-btn" href="/expenses">My expense claims</a></p>
</section>

<?php require __DIR__ . '/part-documents.php'; ?>

<section class="panel narrow" id="bank">
  <h3>Salary account</h3>
  <?php if ($employee['bank_verified_at']): ?>
    <p>Your pay goes to <strong><?= staff_e($bankName ?? 'your bank') ?></strong>, account ending <strong><?= staff_e($employee['bank_last4'] ?? '') ?></strong>. <span class="muted">Verified by Finance on <?= staff_e(staff_when($employee['bank_verified_at'])) ?>.</span></p>
  <?php else: ?>
    <p class="attention">No verified salary account yet. Add one below so you can be paid.</p>
  <?php endif; ?>
  <?php if ($pendingBank): ?>
    <p class="notice">Waiting for Finance: a new account ending <?= staff_e($pendingBank['last4']) ?>, sent <?= staff_e(staff_when($pendingBank['created_at'])) ?>. Your pay keeps going to the verified account until then.</p>
    <form method="post" action="/me/bank/cancel"><?= staff_csrf_field($session) ?><button class="link" type="submit">Cancel this change</button></form>
  <?php else: ?>
    <?php if ($lastDeclined && $lastDeclined['review_note']): ?><p class="attention small">Your last change was declined: <?= staff_e($lastDeclined['review_note']) ?></p><?php endif; ?>
    <details<?= !empty($bankError) || !$employee['bank_verified_at'] ? ' open' : '' ?>>
      <summary class="link"><?= $employee['bank_verified_at'] ? 'Change salary account' : 'Add salary account' ?></summary>
      <?php if (!empty($bankError)): ?><p class="alert" role="alert"><?= staff_e($bankError) ?></p><?php endif; ?>
      <form method="post" action="/me/bank" class="form">
        <?= staff_csrf_field($session) ?>
        <label>Bank
          <select name="bank_code" required>
            <option value="">Choose…</option>
            <?php foreach (STAFF_BANKS as $code => $name): ?><option value="<?= staff_e((string) $code) ?>"<?= ($bankInput['bank_code'] ?? '') === (string) $code ? ' selected' : '' ?>><?= staff_e($name) ?></option><?php endforeach; ?>
            <option value="other"<?= ($bankInput['bank_code'] ?? '') === 'other' ? ' selected' : '' ?>>Another bank</option>
          </select>
        </label>
        <label>If another bank, its name
          <input name="other_bank" maxlength="80" value="<?= staff_e($bankInput['other_bank'] ?? '') ?>">
        </label>
        <label>Account number
          <input name="account_number" inputmode="numeric" maxlength="10" pattern="\d{10}" required value="<?= staff_e($bankInput['account_number'] ?? '') ?>">
        </label>
        <label>Name on the account
          <input name="account_name" maxlength="120" required value="<?= staff_e($bankInput['account_name'] ?? '') ?>">
        </label>
        <?php if (!empty($bankCheck)): ?>
        <label class="check"><input type="checkbox" name="confirm_check" value="1"> I’ve checked: this account number is correct</label>
        <?php endif; ?>
        <button class="button" type="submit">Send to Finance</button>
        <p class="muted small">Finance checks every change before it’s used for pay, and you’ll get an email about it.</p>
      </form>
    </details>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
