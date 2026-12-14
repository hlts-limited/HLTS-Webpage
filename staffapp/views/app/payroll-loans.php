<?php
/** Staff loans and salary advances, repaid through payroll. */
$canAdd = staff_can($session['roles'], 'payroll.prepare');
$canDecide = staff_can($session['roles'], 'payroll.approve');
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
$in = $input ?? [];
$statusChip = ['pending' => '<span class="chip warn">Waiting for approval</span>', 'active' => '<span class="chip">Being repaid</span>', 'cleared' => '<span class="muted small">Repaid</span>',
    'rejected' => '<span class="muted small">Turned down</span>', 'cancelled' => '<span class="muted small">Stopped</span>'];
ob_start();
require __DIR__ . '/part-payroll-tabs.php';
?>
<p class="muted small">Repayments come off pay after tax and penalties, never taking pay below nothing; anything not taken simply leaves the loan running longer. The person who enters a loan can’t approve it.</p>
<?php if ($canAdd): ?>
<details class="panel narrow"<?= $in ? ' open' : '' ?>>
  <summary>New loan or advance</summary>
  <form method="post" action="/payroll/loans" class="form"><?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label>Staff member <select name="employee_id" required><option value="">Choose…</option><?php foreach ($people as $p): ?><option value="<?= staff_e($p['id']) ?>"<?= ($in['employee_id'] ?? '') === $p['id'] ? ' selected' : '' ?>><?= staff_e($p['full_name']) ?></option><?php endforeach; ?></select></label>
      <label>Type <select name="kind"><option value="loan">Loan</option><option value="advance"<?= ($in['kind'] ?? '') === 'advance' ? ' selected' : '' ?>>Salary advance</option></select></label>
    </div>
    <div class="form-row">
      <label>Amount given (₦) <input name="amount" required inputmode="decimal" value="<?= staff_e((string) ($in['amount'] ?? '')) ?>"></label>
      <label>Repaid per month (₦) <input name="instalment" required inputmode="decimal" value="<?= staff_e((string) ($in['instalment'] ?? '')) ?>"></label>
      <label>First repayment <input type="month" name="start_period" required value="<?= staff_e((string) ($in['start_period'] ?? date('Y-m'))) ?>"></label>
    </div>
    <label>What it’s for <input name="reason" required maxlength="300" value="<?= staff_e((string) ($in['reason'] ?? '')) ?>"></label>
    <div class="row-buttons"><button class="button" type="submit">Enter for approval</button></div>
  </form>
</details>
<?php endif; ?>
<section class="panel flush">
  <?php if (!$loans): ?><p class="muted pad">No loans or advances yet.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Staff</th><th class="num">Amount</th><th class="num opt">Per month</th><th class="num">Still owed</th><th>Status</th><th class="opt"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($loans as $l): ?>
      <tr>
        <td class="c-main c-top" data-label="Staff"><?= staff_e($l['full_name']) ?> <span class="muted small"><?= $l['kind'] === 'advance' ? 'Advance' : 'Loan' ?> from <?= staff_e(date('M Y', strtotime($l['start_period'] . '-01'))) ?> · <?= staff_e($l['reason']) ?></span></td>
        <td class="num" data-label="Amount"><?= $money((int) $l['principal_kobo']) ?></td>
        <td class="num opt" data-label="Per month"><?= $money((int) $l['instalment_kobo']) ?></td>
        <td class="num c-amt" data-label="Still owed"><?= in_array($l['status'], ['active', 'cleared'], true) ? $money((int) $l['balance_kobo']) : '<span class="muted">–</span>' ?></td>
        <td class="c-pill" data-label="Status"><?= $statusChip[$l['status']] ?? staff_e($l['status']) ?><?= $l['decision_note'] ? ' <span class="muted small">' . staff_e($l['decision_note']) . '</span>' : '' ?></td>
        <td class="opt c-block" data-label="Actions">
          <?php if ($canDecide && $l['status'] === 'pending' && $l['created_by'] !== $session['user_id']): ?>
            <form method="post" action="/payroll/loans/<?= staff_e($l['id']) ?>/decide" class="form inline wrap"><?= staff_csrf_field($session) ?>
              <select name="paid_from" aria-label="Paid from"><option value="none">Already in the books</option><?php foreach ($bankAccounts as $b): ?><option value="<?= staff_e($b['id']) ?>"><?= staff_e('Paid from ' . $b['name']) ?></option><?php endforeach; ?></select>
              <input name="note" maxlength="300" placeholder="Note (needed to turn down)" aria-label="Note">
              <button class="button small-btn" name="decision" value="approve" type="submit">Approve</button>
              <button class="button secondary small-btn" name="decision" value="reject" type="submit">Turn down</button>
            </form>
          <?php elseif ($canDecide && in_array($l['status'], ['pending', 'active'], true)): ?>
            <details><summary class="small">Stop</summary>
              <form method="post" action="/payroll/loans/<?= staff_e($l['id']) ?>/stop" class="form inline wrap"><?= staff_csrf_field($session) ?><input name="note" required maxlength="300" placeholder="Why" aria-label="Why it’s being stopped"><button class="link small" type="submit">Stop repayments</button></form>
            </details>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
