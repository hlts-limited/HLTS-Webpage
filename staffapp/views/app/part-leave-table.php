<?php
/** A list of leave requests. Expects $rows and $showWho. */
$leaveChip = fn (string $s) => '<span class="chip' . ($s === 'pending' ? ' warn' : '') . '">' . ['pending' => 'Waiting', 'approved' => 'Approved', 'declined' => 'Declined', 'cancelled' => 'Withdrawn'][$s] . '</span>';
?>
<table class="table dense cards">
  <thead><tr><?php if ($showWho): ?><th>Who</th><?php endif; ?><th>Kind</th><th>Dates</th><th class="num">Days</th><th>Status</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $l): $dates = date('j M', strtotime($l['start_date'])) . ($l['end_date'] !== $l['start_date'] ? ' – ' . date('j M Y', strtotime($l['end_date'])) : date(' Y', strtotime($l['start_date']))); ?>
    <tr>
      <?php if ($showWho): ?><td class="c-main c-top" data-label="Who"><a class="person-cell" href="/attendance/leave/<?= staff_e($l['id']) ?>"><?= staff_avatar_for_employee($l['employee_id'], $l['full_name'], 'small') ?> <span><?= staff_e($l['full_name']) ?></span></a></td><?php endif; ?>
      <td class="<?= $showWho ? '' : 'c-main c-top' ?>" data-label="Kind"><?php if ($showWho): ?><?= staff_e($l['type_name']) ?><?php else: ?><a href="/attendance/leave/<?= staff_e($l['id']) ?>"><?= staff_e($l['type_name']) ?></a><?php endif; ?></td>
      <td data-label="Dates"><?= staff_e($dates) ?></td>
      <td class="num" data-label="Days"><?= (int) $l['days'] ?></td>
      <td class="c-pill" data-label="Status"><?= $leaveChip($l['status']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
