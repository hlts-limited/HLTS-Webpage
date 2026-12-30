<?php
/** Records waiting for this person. Expects $rows. */
ob_start();
require __DIR__ . '/part-teach-tabs.php';
$today = staff_fin_today();
?>
<p class="muted small">Supervisors approve or send back each record within 2 working days; Operations then approves it or sends it to the CEO within 3. Operations can step in where a supervisor is late.</p>
<section class="panel flush">
  <?php if (!$rows): ?><p class="muted pad">Nothing waiting for you.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Day</th><th>Teacher</th><th>School</th><th class="num">Classes</th><th>Stage</th><th>Due</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): [$sl, $sc] = STAFF_REC_STATUS[$r['status']] ?? [$r['status'], '']; $due = $r['status'] === 'submitted' ? $r['sup_due'] : ($r['status'] === 'checked' ? $r['ops_due'] : null); ?>
      <tr>
        <td class="c-main c-top" data-label="Day"><a href="/teaching/records/<?= staff_e($r['id']) ?>"><?= staff_e(date('D j M', strtotime($r['work_date']))) ?></a></td>
        <td data-label="Teacher"><span class="person-cell"><?= staff_avatar_for_employee($r['employee_id'], $r['full_name'], 'small') ?> <span><?= staff_e($r['full_name']) ?></span></span></td>
        <td data-label="School"><?= staff_e($r['client_name']) ?></td>
        <td class="num" data-label="Classes"><?= (int) $r['lessons'] ?><?= (int) $r['not_taught'] ? ' <span class="chip warn">' . (int) $r['not_taught'] . ' not taught</span>' : '' ?></td>
        <td class="c-pill" data-label="Stage"><span class="chip<?= $sc ?>"><?= staff_e($sl) ?></span></td>
        <td class="<?= $due ? '' : 'c-hide' ?>" data-label="Due"><?php if ($due): ?><?= $due < $today ? '<span class="chip bad">Overdue</span>' : staff_e(date('D j M', strtotime($due))) ?><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
