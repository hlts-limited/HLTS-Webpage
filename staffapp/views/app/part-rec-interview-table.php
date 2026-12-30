<?php
/** Interviews as a table (cards on phones). Expects $ivList. */
$nowUtc = staff_now();
?>
<table class="table dense cards">
  <thead><tr><th>When</th><th>Applicant</th><th class="opt">Where</th><th>Panel</th><th class="num">Mark</th></tr></thead>
  <tbody>
  <?php foreach ($ivList as $i): ?>
    <tr>
      <td class="c-date" data-label="When"><?= staff_e(staff_when($i['starts_at'], 'D j M, H:i')) ?></td>
      <td class="c-main" data-label="Applicant"><a href="/recruitment/interviews/<?= staff_e($i['id']) ?>"><?= staff_e($i['applicant_name']) ?></a><br><span class="muted small"><?= staff_e(STAFF_REC_KINDS[$i['kind']]) ?> · <?= staff_e($i['topic'] ?: $i['role']) ?></span><?php if ($i['status'] !== 'booked'): ?> <span class="chip muted-chip"><?= staff_e(STAFF_REC_INTERVIEW_STATUS[$i['status']]) ?></span><?php elseif ($i['starts_at'] < $nowUtc): ?> <span class="chip warn">Record how it went</span><?php endif; ?></td>
      <td class="opt" data-label="Where"><?= staff_e($i['place']) ?></td>
      <td data-label="Panel"><span class="avatar-row"><?php foreach ($i['panel'] as $p): ?><?= staff_avatar_for_user($p['user_id'], $p['name'], 'small') ?><?php endforeach; ?></span> <span class="muted small"><?= $i['scored'] ?>/<?= count($i['panel']) ?> marked</span></td>
      <td class="num c-amt" data-label="Mark"><?= $i['score'] !== null ? staff_e(number_format((float) $i['score'], 1)) : '<span class="muted">–</span>' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
