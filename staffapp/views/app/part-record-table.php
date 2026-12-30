<?php
/** A list of teaching records. Expects $records and $showWho. */
$recChip = ['submitted' => ['Filed', ''], 'approved' => ['Approved', ''], 'returned' => ['Returned', ' warn']];
?>
<table class="table dense cards">
  <thead><tr><th>Day</th><?php if ($showWho): ?><th>Teacher</th><?php endif; ?><th>School</th><th class="num">Classes</th><th>Status</th></tr></thead>
  <tbody>
  <?php foreach ($records as $r): [$cl, $cc] = $recChip[$r['status']] ?? [$r['status'], '']; ?>
    <tr>
      <td class="c-main c-top" data-label="Day"><a href="/teaching/records/<?= staff_e($r['id']) ?>"><?= staff_e(date('D j M', strtotime($r['work_date']))) ?></a></td>
      <?php if ($showWho): ?><td data-label="Teacher"><span class="person-cell"><?= staff_avatar_for_employee($r['employee_id'], $r['full_name'], 'small') ?> <span><?= staff_e($r['full_name']) ?></span></span></td><?php endif; ?>
      <td data-label="School"><?= staff_e($r['client_name']) ?></td>
      <td class="num" data-label="Classes"><?= (int) $r['lessons'] ?><?= (int) $r['not_taught'] ? ' <span class="muted small">(' . (int) $r['not_taught'] . ' not taught)</span>' : '' ?></td>
      <td class="c-pill" data-label="Status"><span class="chip<?= $cc ?>"><?= $cl ?></span><?= (int) $r['late'] ? ' <span class="chip warn">Filed late</span>' : '' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
