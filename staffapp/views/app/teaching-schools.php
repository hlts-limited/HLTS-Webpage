<?php
/** Term plans overview. Expects $term, $terms, $schools. */
$ttChip = fn (string $s) => '<span class="chip' . (in_array($s, ['draft', 'returned', 'none', 'submitted'], true) ? ' warn' : '') . '">' . STAFF_TT_STATUS[$s] . '</span>';
ob_start();
require __DIR__ . '/part-teach-tabs.php';
?>
<?php if (!$term): ?>
<p class="notice">No terms yet. Add the term dates under Clients → Terms first.</p>
<?php else: ?>
<div class="toolbar"><?php $action = '/teaching/schools'; require __DIR__ . '/part-term-pick.php'; ?>
  <p class="muted small"><?= staff_e(date('j M', strtotime($term['start_date']))) ?> – <?= staff_e(date('j M Y', strtotime($term['end_date']))) ?></p></div>
<?php endif; ?>
<section class="panel flush">
  <?php if (!$schools): ?><p class="muted pad">No schools here yet. Schools show once staff are posted to them<?= staff_can($session['roles'], 'curriculum.manage') ? '' : ' and you’re set as their supervisor' ?>.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>School</th><th class="num">Staff</th><th class="num">Classes</th><th>Term dates</th><th class="num">Class plans</th><th>Timetable</th></tr></thead>
    <tbody>
    <?php foreach ($schools as $s): ?>
      <tr>
        <td class="c-main c-top" data-label="School"><a href="/teaching/schools/<?= staff_e($s['id']) ?><?= $term ? '?term=' . staff_e($term['id']) : '' ?>"><?= staff_e($s['name']) ?></a></td>
        <td class="num" data-label="Staff"><?= (int) $s['staff'] ?></td>
        <td class="num" data-label="Classes"><?= (int) $s['classes'] ?></td>
        <td data-label="Term dates"><?= $s['term_set'] ? 'Set' : '<span class="chip warn">Not set</span>' ?></td>
        <td class="num" data-label="Class plans"><?= (int) $s['plans'] ?> of <?= (int) $s['classes'] ?></td>
        <td class="c-pill" data-label="Timetable"><?= $ttChip($s['tt_status']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
