<?php
/** A scheme's weeks as a table. Expects $items. */
?>
<table class="table dense cards scheme-table">
  <thead><tr><th class="num">Week</th><th>Topic</th><th class="opt">Practical</th><th class="opt">Project</th></tr></thead>
  <tbody>
  <?php foreach ($items as $it): $subs = staff_teach_subs($it['subtopics']); ?>
    <tr><td class="num c-top" data-label="Week">Week <?= (int) $it['week'] ?></td>
      <td class="c-main c-block" data-label="Topic"><strong><?= staff_e($it['topic']) ?></strong><?php if ($subs): ?><br><span class="muted small"><?= staff_e(implode(' · ', $subs)) ?></span><?php endif; ?></td>
      <td class="opt<?= $it['practical'] ? '' : ' c-hide' ?>" data-label="Practical"><span class="small"><?= staff_e((string) $it['practical']) ?></span></td>
      <td class="opt<?= $it['project'] ? '' : ' c-hide' ?>" data-label="Project"><span class="small"><?= staff_e((string) $it['project']) ?></span></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
