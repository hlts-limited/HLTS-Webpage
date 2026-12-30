<?php
/** Applicants as a table (cards on phones). Expects $list, $showRole. */
if (!$list): ?>
  <p class="muted pad">No applicants here.</p>
<?php else: ?>
  <table class="table dense cards rec-table">
    <thead><tr><th>Applicant</th><?php if ($showRole): ?><th>Role</th><?php endif; ?><th>Stage</th><th class="num">Score</th><th>Next step</th></tr></thead>
    <tbody>
    <?php foreach ($list as $a): ?>
      <tr>
        <td class="c-main c-top" data-label="Applicant"><span class="person-cell"><?= staff_avatar($a['name'], null, 'small') ?><span><a href="/recruitment/applicants/<?= staff_e($a['id']) ?>"><?= staff_e($a['name']) ?></a><br><span class="muted small"><?= staff_e(STAFF_REC_SOURCES[$a['source']] ?? $a['source']) ?><?= $a['source_note'] ? ' · ' . staff_e($a['source_note']) : '' ?></span></span></span></td>
        <?php if ($showRole): ?><td data-label="Role"><?= staff_e($a['role']) ?></td><?php endif; ?>
        <td class="c-pill" data-label="Stage"><?php $stageKey = $a['stage']; require __DIR__ . '/part-rec-stage.php'; ?></td>
        <td class="num c-amt" data-label="Score"><?= $a['score'] !== null ? staff_e(number_format((float) $a['score'], 1)) : '<span class="muted">–</span>' ?></td>
        <td class="rec-next" data-label="Next step"><?= $a['next_step']['needs'] && in_array($a['stage'], STAFF_REC_ACTIVE, true) ? '<span class="chip warn">' . staff_e($a['next_step']['text']) . '</span>' : '<span class="small">' . staff_e($a['next_step']['text']) . '</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif;
