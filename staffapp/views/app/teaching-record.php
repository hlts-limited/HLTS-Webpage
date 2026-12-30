<?php
/** One teaching record. Expects $r (with lessons). */
ob_start();
require __DIR__ . '/part-teach-tabs.php';
?>
<section class="panel">
  <div class="panel-head task-head">
    <div class="person-cell big"><?= staff_avatar_for_employee($r['employee_id'], $r['full_name'], 'small') ?> <span><strong><?= staff_e($r['full_name']) ?></strong><br><span class="muted small"><?= staff_e($r['client_name']) ?> · <?= staff_e(date('l j M Y', strtotime($r['work_date']))) ?></span></span></div>
    <span><?= (int) $r['late'] ? '<span class="chip warn">Filed late</span> ' : '' ?><?php [$sl, $sc] = STAFF_REC_STATUS[$r['status']] ?? [$r['status'], '']; ?><span class="chip<?= $sc ?>"><?= staff_e($sl) ?></span></span>
  </div>
  <dl class="facts">
    <div><dt>Filed</dt><dd><?= staff_e(staff_when($r['created_at'], 'j M, H:i')) ?><?= (int) $r['returns'] ? ' · sent back ' . (int) $r['returns'] . ' time' . ((int) $r['returns'] === 1 ? '' : 's') : '' ?></dd></div>
    <div><dt>Supervisor</dt><dd><?= $r['sup_at'] ? staff_e(($names[$r['sup_by']] ?? 'Someone') . ', ' . staff_when($r['sup_at'], 'j M')) : ($r['sup_due'] ? 'Due by ' . staff_e(date('D j M', strtotime($r['sup_due']))) : '—') ?></dd></div>
    <?php if ($r['ops_due'] || $r['ops_at']): ?><div><dt>Operations</dt><dd><?= $r['ops_at'] ? staff_e(($names[$r['ops_by']] ?? 'Someone') . ', ' . staff_when($r['ops_at'], 'j M')) : 'Due by ' . staff_e(date('D j M', strtotime($r['ops_due']))) ?></dd></div><?php endif; ?>
  </dl>
  <?php if ($r['escalation_note']): ?><p class="small"><span class="muted">For the CEO:</span> <?= staff_e($r['escalation_note']) ?></p><?php endif; ?>
  <?php if ($r['review_note']): ?><p class="small"><span class="muted">Review:</span> <?= staff_e($r['review_note']) ?></p><?php endif; ?>
  <?php if ($r['note']): ?><p><?= nl2br(staff_e($r['note'])) ?></p><?php endif; ?>
  <?php if ($actions): ?>
  <form method="post" class="form review-form" action="/teaching/records/<?= staff_e($r['id']) ?>/approve"><?= staff_csrf_field($session) ?>
    <label>Note <span class="muted small"><?= in_array('approve', $actions, true) && count($actions) > 1 ? '(needed to send it back' . (in_array('escalate', $actions, true) ? ' or to the CEO' : '') . (in_array('uphold', $actions, true) ? ' or to uphold a problem' : '') . ')' : '' ?></span><textarea name="note" rows="2" maxlength="1000"></textarea></label>
    <div class="row-buttons">
      <button class="button" type="submit"><?= $r['status'] === 'submitted' && $r['supervisor_user_id'] === $session['user_id'] ? 'Approve: send to Operations' : 'Approve' ?></button>
      <?php if (in_array('return', $actions, true)): ?><button class="button secondary" type="submit" formaction="/teaching/records/<?= staff_e($r['id']) ?>/return">Send back to the teacher</button><?php endif; ?>
      <?php if (in_array('escalate', $actions, true)): ?><button class="button secondary" type="submit" formaction="/teaching/records/<?= staff_e($r['id']) ?>/escalate">Send to the CEO</button><?php endif; ?>
      <?php if (in_array('uphold', $actions, true)): ?><button class="button secondary" type="submit" formaction="/teaching/records/<?= staff_e($r['id']) ?>/uphold">Uphold the problem</button><?php endif; ?>
    </div>
  </form>
  <?php endif; ?>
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
