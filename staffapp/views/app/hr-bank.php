<?php
/** @var array $session @var array $rows */
ob_start();
?>
<p><a href="/hr">← Staff list</a></p>
<p class="muted">Check each account with the bank or a test transfer before verifying. Payroll keeps paying the old account until you do.</p>
<?php if (!$rows): ?>
  <section class="panel"><p class="muted">Nothing waiting.</p></section>
<?php endif; ?>
<?php foreach ($rows as $r): $own = $r['employee_user_id'] === $session['user_id'] || $r['requested_by'] === $session['user_id']; ?>
<section class="panel narrow">
  <h3 class="person-cell"><?= staff_avatar_for_employee($r['employee_id'], $r['full_name']) ?><a href="/hr/<?= staff_e($r['employee_id']) ?>"><?= staff_e($r['full_name']) ?></a> <span class="muted small"><?= staff_e($r['employee_code']) ?></span></h3>
  <dl class="facts">
    <div><dt>Bank</dt><dd><?= staff_e((string) $r['bank_name']) ?></dd></div>
    <div><dt>Account number</dt><dd><code><?= staff_e((string) $r['account_number']) ?></code>
      <?php if ($r['check_digit_ok'] !== null && !(int) $r['check_digit_ok']): ?><br><span class="attention small">The number fails the bank’s check digit. The staff member confirmed it anyway.</span><?php endif; ?></dd></div>
    <div><dt>Name on account</dt><dd><?= staff_e((string) $r['account_name']) ?>
      <?php if (!(int) $r['name_matches']): ?><br><span class="attention small">Doesn’t match the staff name.</span><?php endif; ?></dd></div>
    <div><dt>Replaces</dt><dd><?= $r['current_last4'] ? '·· ' . staff_e($r['current_last4']) : 'No account yet' ?></dd></div>
    <div><dt>Sent</dt><dd><?= staff_e(staff_when($r['created_at'], 'j M Y, H:i')) ?></dd></div>
  </dl>
  <?php if ($own): ?>
    <p class="muted">These are your own details: someone else has to verify them.</p>
  <?php else: ?>
  <form method="post" action="/hr/bank/<?= staff_e($r['id']) ?>" class="form">
    <?= staff_csrf_field($session) ?>
    <label>Note (needed if declining)<input name="note" maxlength="300"></label>
    <div class="row-buttons">
      <button class="button" name="decision" value="approve" type="submit" data-confirm="Verify this account? Payroll will pay into it from now on.">Verify</button>
      <button class="button secondary" name="decision" value="reject" type="submit">Decline</button>
    </div>
  </form>
  <?php endif; ?>
</section>
<?php endforeach; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
