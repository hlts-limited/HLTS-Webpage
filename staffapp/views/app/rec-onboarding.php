<?php
/** New staff being set up. */
ob_start();
require __DIR__ . '/part-rec-tabs.php';
?>
<p class="muted small">Everyone hired through Recruitment until their five onboarding steps are done. Bank details and the sign-in are ticked by themselves from the HR profile.</p>
<?php if (!$people): ?><section class="panel"><p class="muted">Nobody is being onboarded.</p></section><?php endif; ?>
<div class="grid-2">
<?php foreach ($people as $p): ?>
  <section class="panel">
    <div class="panel-head"><h3 class="person-cell"><?= staff_avatar_for_employee($p['employee_id'], $p['name'], 'small') ?><a href="/recruitment/applicants/<?= staff_e($p['id']) ?>#onboarding"><?= staff_e($p['name']) ?></a></h3><span class="muted small"><?= $p['done'] ?> of <?= count($p['checklist']) ?></span></div>
    <p class="muted small"><?= staff_e($p['role']) ?> · hired <?= staff_e(staff_when($p['hired_at'])) ?> · <a href="/hr/<?= staff_e((string) $p['employee_id']) ?>">HR profile</a></p>
    <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="<?= count($p['checklist']) ?>" aria-valuenow="<?= $p['done'] ?>"><span style="width: <?= (int) round($p['done'] * 100 / count($p['checklist'])) ?>%"></span></div>
    <ul class="checklist">
      <?php foreach ($p['checklist'] as $c): ?><li class="<?= $c['done'] ? 'done' : '' ?>"><?= staff_e($c['label']) ?></li><?php endforeach; ?>
    </ul>
  </section>
<?php endforeach; ?>
</div>
<?php if ($done): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Recently finished</h3></div>
  <table class="table dense cards">
    <thead><tr><th>Person</th><th>Role</th><th>Finished</th></tr></thead>
    <tbody>
    <?php foreach ($done as $p): ?>
      <tr><td class="c-main" data-label="Person"><a href="/hr/<?= staff_e((string) $p['employee_id']) ?>"><?= staff_e($p['name']) ?></a></td><td data-label="Role"><?= staff_e(staff_rec_role($p)) ?></td><td class="c-date" data-label="Finished"><?= staff_e(staff_when($p['onboarded_at'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
