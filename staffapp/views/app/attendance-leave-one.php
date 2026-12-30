<?php
/** One leave request. Expects $lr, $balances, $year, $clash, $canDecide, $canCancel. */
$statusLabel = ['pending' => 'Waiting for a decision', 'approved' => 'Approved', 'declined' => 'Declined', 'cancelled' => 'Withdrawn'][$lr['status']];
$bal = current(array_filter($balances, fn ($b) => $b['id'] === $lr['leave_type_id'])) ?: null;
ob_start();
require __DIR__ . '/part-att-tabs.php';
?>
<section class="panel">
  <div class="panel-head task-head">
    <div class="person-cell big"><?= staff_avatar_for_employee($lr['employee_id'], $lr['full_name'], 'small') ?> <span><strong><?= staff_e($lr['full_name']) ?></strong><br><span class="muted small"><?= staff_e($lr['type_name']) ?><?= (int) $lr['paid'] ? '' : ' (unpaid)' ?></span></span></div>
    <span class="chip<?= $lr['status'] === 'pending' ? ' warn' : '' ?>"><?= $statusLabel ?></span>
  </div>
  <dl class="facts">
    <div><dt>Dates</dt><dd><?= staff_e(date('D j M Y', strtotime($lr['start_date']))) ?><?= $lr['end_date'] !== $lr['start_date'] ? ' – ' . staff_e(date('D j M Y', strtotime($lr['end_date']))) : '' ?></dd></div>
    <div><dt>Working days</dt><dd><?= (int) $lr['days'] ?></dd></div>
    <?php if ($bal && $bal['left'] !== null): ?><div><dt><?= $year ?> balance</dt><dd><?= (int) $bal['days_a_year'] ?> a year · <?= (int) $bal['used'] ?> taken · <?= (int) $bal['pending'] ?> waiting · <?= (int) $bal['left'] ?> left</dd></div><?php endif; ?>
    <div><dt>Reason</dt><dd><?= nl2br(staff_e((string) $lr['reason'])) ?></dd></div>
    <?php if ($lr['document_stored']): ?><div><dt>Document</dt><dd><a href="/attendance/leave/<?= staff_e($lr['id']) ?>/document" target="_blank" rel="noopener"><?= staff_e($lr['document_name']) ?></a></dd></div><?php endif; ?>
    <div><dt>Asked</dt><dd><?= staff_e(staff_when($lr['created_at'], 'j M Y, H:i')) ?></dd></div>
    <?php if ($lr['decided_at']): ?><div><dt>Decided</dt><dd><?= staff_e($lr['decided_by_name'] ?? '') ?>, <?= staff_e(staff_when($lr['decided_at'], 'j M Y')) ?><?= $lr['decision_note'] ? ': ' . staff_e($lr['decision_note']) : '' ?></dd></div><?php endif; ?>
  </dl>
</section>

<?php if ($clash): ?>
<section class="panel">
  <h3>Also away then</h3>
  <ul class="plain"><?php foreach ($clash as $c): ?><li><strong><?= staff_e($c['full_name']) ?></strong> <span class="muted small"><?= staff_e($c['type_name']) ?>, <?= staff_e(date('j M', strtotime($c['start_date']))) ?> – <?= staff_e(date('j M', strtotime($c['end_date']))) ?></span></li><?php endforeach; ?></ul>
</section>
<?php endif; ?>

<?php if ($canDecide): ?>
<section class="panel">
  <h3>Decide</h3>
  <form method="post" class="form"><?= staff_csrf_field($session) ?>
    <label>Note to them <span class="muted small">(needed if you decline)</span><input name="note" maxlength="300"></label>
    <div class="row-buttons">
      <button class="button" type="submit" formaction="/attendance/leave/<?= staff_e($lr['id']) ?>/approve">Approve</button>
      <button class="button secondary" type="submit" formaction="/attendance/leave/<?= staff_e($lr['id']) ?>/decline">Decline</button>
    </div>
  </form>
</section>
<?php endif; ?>

<?php if ($canCancel): ?>
<form method="post" action="/attendance/leave/<?= staff_e($lr['id']) ?>/cancel" class="row-buttons"><?= staff_csrf_field($session) ?>
  <button class="button secondary" type="submit" data-confirm="Withdraw this request?">Withdraw request</button>
</form>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
