<?php
/** One teaching record. Expects $r (with lessons). */
ob_start();
require __DIR__ . '/part-teach-tabs.php';
?>
<section class="panel">
  <div class="panel-head task-head">
    <div class="person-cell big"><?= staff_avatar_for_employee($r['employee_id'], $r['full_name'], 'small') ?> <span><strong><?= staff_e($r['full_name']) ?></strong><br><span class="muted small"><?= staff_e($r['client_name']) ?> · <?= staff_e(date('l j M Y', strtotime($r['work_date']))) ?></span></span></div>
    <span><?= (int) $r['late'] ? '<span class="chip warn">Filed late</span> ' : '' ?><span class="chip<?= $r['status'] === 'returned' ? ' warn' : '' ?>"><?= ['submitted' => 'Filed', 'approved' => 'Approved', 'returned' => 'Returned'][$r['status']] ?? staff_e($r['status']) ?></span></span>
  </div>
  <p class="muted small">Filed <?= staff_e(staff_when($r['created_at'], 'j M, H:i')) ?><?= $r['review_note'] ? ' · Review: ' . staff_e($r['review_note']) : '' ?></p>
  <?php if ($r['note']): ?><p><?= nl2br(staff_e($r['note'])) ?></p><?php endif; ?>
</section>
<?php foreach ($r['lessons'] as $l): ?>
<section class="panel">
  <div class="panel-head"><h3><?= staff_e($l['class_name']) ?><?= $l['period'] ? ' <span class="muted small">' . staff_e($l['period']) . '</span>' : '' ?></h3>
    <span><?= (int) $l['scheduled'] ? '' : '<span class="chip">Extra lesson</span> ' ?><span class="chip<?= (int) $l['taught'] ? '' : ' warn' ?>"><?= (int) $l['taught'] ? 'Taught' : 'Not taught' ?></span></span></div>
  <?php if (!(int) $l['taught']): ?><p><?= staff_e((string) $l['reason']) ?></p>
  <?php else: ?>
    <ul class="plain"><?php foreach ($l['topics'] as $t): ?><li><?= staff_e($t) ?></li><?php endforeach; ?></ul>
    <?php if ($l['done']): ?><p class="small"><?= staff_e(implode(' · ', array_map(fn ($d) => STAFF_TEACH_ITEMS[$d] ?? $d, $l['done']))) ?></p><?php endif; ?>
  <?php endif; ?>
  <?php foreach ($l['reasons'] as $k => $why): ?><p class="small"><span class="muted"><?= staff_e(STAFF_TEACH_ITEMS[$k] ?? $k) ?> not done:</span> <?= staff_e($why) ?></p><?php endforeach; ?>
</section>
<?php endforeach; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
