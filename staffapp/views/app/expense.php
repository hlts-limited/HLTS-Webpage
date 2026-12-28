<?php
/** One expense claim. */
$c = $claim;
$st = $c['status'];
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
$mine = $c['requested_by'] === $session['user_id'];
$canPay = staff_can($session['roles'], 'expenses.pay');
ob_start();
if (staff_can($session['roles'], 'finance.read')) {
    $tab = 'expenses';
    require __DIR__ . '/part-finance-tabs.php';
} else {
    echo '<p><a class="small" href="/expenses">← My expense claims</a></p>';
}
?>
<section class="panel">
  <div class="panel-head">
    <div><h2><?= staff_e($c['title']) ?> <?php require __DIR__ . '/part-expense-chip.php'; ?></h2>
      <p class="muted small"><?= staff_e($c['number']) ?> · asked by <?= staff_e($c['requester_name']) ?> on <?= staff_e(staff_when($c['created_at'])) ?></p></div>
    <p class="stat-num down"><?= $money((int) $c['amount_kobo']) ?></p>
  </div>
  <dl class="facts">
    <dt>Kind of spending</dt><dd><?= staff_e($c['account_code'] . ' ' . $c['account_name']) ?></dd>
    <dt>Pay to</dt><dd><?= staff_e($c['payee'] ?: $c['requester_name']) ?></dd>
    <dt>Already spent</dt><dd><?= $c['spent_on'] ? staff_e(date('j M Y', strtotime($c['spent_on']))) . ' (a refund)' : 'Not yet' ?></dd>
    <?php if ($c['details']): ?><dt>Details</dt><dd><?= nl2br(staff_e($c['details'])) ?></dd><?php endif; ?>
    <?php if ($c['decided_by']): ?><dt><?= $st === 'declined' ? 'Turned down' : 'Approved' ?> by</dt><dd><?= staff_e((string) $c['decided_by_name']) ?>, <?= staff_e(staff_when($c['decided_at'])) ?><?= $c['decision_note'] ? ': ' . staff_e($c['decision_note']) : '' ?></dd><?php endif; ?>
    <?php if ($st === 'paid'): ?><dt>Paid</dt><dd><?= staff_e(date('j M Y', strtotime($c['paid_on']))) ?> from <?= staff_e((string) $c['paid_from_name']) ?> by <?= staff_e((string) $c['paid_by_name']) ?><?= $c['paid_reference'] ? ' · ' . staff_e($c['paid_reference']) : '' ?><?= $entryNumber && staff_can($session['roles'], 'accounts.read') ? ' · <a href="/accounts/journals/' . (int) $c['entry_id'] . '">' . staff_e($entryNumber) . '</a>' : '' ?></dd><?php endif; ?>
  </dl>
  <h3>Receipts and photos</h3>
  <?php if (!$c['files']): ?><p class="muted small">None attached.</p><?php else: ?>
  <ul class="plain">
    <?php foreach ($c['files'] as $f): ?><li><a href="/expenses/files/<?= staff_e($f['id']) ?>" target="_blank" rel="noopener"><?= staff_e($f['original_name']) ?></a> <span class="muted small"><?= staff_e(staff_file_size((int) $f['size_bytes'])) ?></span></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if ($mine && in_array($st, ['pending', 'approved'], true) && count($c['files']) < 5): ?>
  <form method="post" action="/expenses/<?= staff_e($c['id']) ?>/files" class="form inline wrap" enctype="multipart/form-data"><?= staff_csrf_field($session) ?>
    <input type="file" name="file" required accept=".pdf,.jpg,.jpeg,.png,.webp" aria-label="Add a receipt"><button class="button secondary small-btn" type="submit">Add file</button>
  </form>
  <?php endif; ?>
  <?php if ($mine && $st === 'pending'): ?>
  <form method="post" action="/expenses/<?= staff_e($c['id']) ?>/cancel" data-confirm="Cancel this claim?"><?= staff_csrf_field($session) ?><button class="link small" type="submit">Cancel claim</button></form>
  <?php endif; ?>
</section>

<?php if ($st === 'pending' && staff_can($session['roles'], 'expenses.approve')): ?>
<section class="panel">
  <h3>Decide</h3>
  <?php if ($budget): ?>
    <p class="small"><?= $budget['budget'] ? 'This month’s budget for ' . staff_e($c['account_name']) . ': ' . $money($budget['budget']) . ', ' . $money($budget['spent']) . ' spent. Paying this takes it to <strong class="' . ($budget['pct'] >= 100 ? 'down' : '') . '">' . (int) $budget['pct'] . '%</strong>.' : 'There’s nothing in this month’s budget for ' . staff_e($c['account_name']) . '.' ?></p>
  <?php endif; ?>
  <?php if ($decideProblem): ?><p class="muted small"><?= staff_e($decideProblem) ?></p><?php else: ?>
  <form method="post" action="/expenses/<?= staff_e($c['id']) ?>/decide" class="form"><?= staff_csrf_field($session) ?>
    <label>Note <span class="muted small">(needed to turn it down)</span><input name="note" maxlength="300"></label>
    <div class="row-buttons"><button class="button" name="decision" value="approve" type="submit">Approve</button><button class="button secondary" name="decision" value="decline" type="submit">Turn down</button></div>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($st === 'approved' && $canPay): ?>
<section class="panel">
  <h3>Pay</h3>
  <?php if ($budget && $budget['budget']): ?><p class="small">Budget for <?= staff_e($c['account_name']) ?> this month: <?= $money($budget['budget']) ?>; this takes it to <strong class="<?= $budget['pct'] >= 100 ? 'down' : '' ?>"><?= (int) $budget['pct'] ?>%</strong>.</p><?php endif; ?>
  <p class="muted small">Pay <?= staff_e($c['payee'] ?: $c['requester_name']) ?> from the bank or cash, then record it here. It posts to the books.</p>
  <form method="post" action="/expenses/<?= staff_e($c['id']) ?>/pay" class="form"><?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label>Paid from <select name="paid_from"><?php foreach ($bankAccounts as $b): ?><option value="<?= staff_e($b['id']) ?>"><?= staff_e($b['name']) ?></option><?php endforeach; ?></select></label>
      <label>Date paid <input type="date" name="date" required value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"></label>
      <label class="grow">Bank reference <input name="reference" maxlength="100"></label>
    </div>
    <div class="row-buttons"><button class="button" type="submit" data-confirm="Record <?= staff_e(staff_naira((int) $c['amount_kobo'])) ?> as paid?">Record as paid</button></div>
  </form>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
