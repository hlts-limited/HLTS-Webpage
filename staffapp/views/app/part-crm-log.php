<?php
/**
 * The activity log with its "add" form. Expects $activities, $logAction (form address), $canLog,
 * $logIn (last input), $logError, $back (where "done" returns to).
 */
$logIn = $logIn ?? [];
$today = staff_fin_today();
?>
<section class="panel" id="log">
  <div class="panel-head"><h3>Calls, visits and notes</h3></div>
  <?php if ($canLog): ?>
  <details class="log-add"<?= !empty($logError) ? ' open' : '' ?>>
    <summary class="button secondary small-btn">Add to the log</summary>
    <?php if (!empty($logError)): ?><p class="alert" role="alert"><?= staff_e($logError) ?></p><?php endif; ?>
    <form method="post" action="<?= staff_e($logAction) ?>" class="form"><?= staff_csrf_field($session) ?>
      <div class="form-row">
        <label>What <select name="kind"><?php foreach (STAFF_CRM_ACTIVITY as $k => $v): ?><option value="<?= $k ?>"<?= ($logIn['kind'] ?? 'call') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
        <label>When <input type="date" name="happened_on" max="<?= $today ?>" value="<?= staff_e((string) ($logIn['happened_on'] ?? $today)) ?>"></label>
        <label>Follow up on <span class="muted small">(optional)</span><input type="date" name="follow_up_on" min="<?= $today ?>" value="<?= staff_e((string) ($logIn['follow_up_on'] ?? '')) ?>"></label>
      </div>
      <label>What was said or agreed <textarea name="summary" rows="3" maxlength="1000" required><?= staff_e((string) ($logIn['summary'] ?? '')) ?></textarea></label>
      <div class="row-buttons"><button class="button" type="submit">Save</button></div>
    </form>
  </details>
  <?php endif; ?>
  <?php if (!$activities): ?><p class="muted">Nothing logged yet.</p><?php else: ?>
  <ul class="timeline">
    <?php foreach ($activities as $a): $open = $a['follow_up_on'] && !$a['follow_up_done_at']; ?>
    <li>
      <p class="small muted"><strong><?= staff_e(STAFF_CRM_ACTIVITY[$a['kind']] ?? $a['kind']) ?></strong> · <?= staff_e(date('j M Y', strtotime($a['happened_on']))) ?> · <?= staff_e((string) $a['by_name']) ?><?= !empty($a['lead_id']) && !empty($showLeadMark) ? ' · while a lead' : '' ?></p>
      <p><?= nl2br(staff_e($a['summary'])) ?></p>
      <?php if ($a['follow_up_on']): ?>
      <p class="small">
        <?php if ($open): ?>
          <span class="chip<?= $a['follow_up_on'] <= $today ? ' warn' : '' ?>">Follow up <?= staff_e(date('j M', strtotime($a['follow_up_on']))) ?></span>
          <?php if ($canLog): ?><form method="post" action="/clients/follow-ups/<?= staff_e($a['id']) ?>/done" class="inline-form"><?= staff_csrf_field($session) ?><input type="hidden" name="back" value="<?= staff_e($back) ?>"><button class="link" type="submit">Mark done</button></form><?php endif; ?>
        <?php else: ?>
          <span class="muted">Followed up (was due <?= staff_e(date('j M', strtotime($a['follow_up_on']))) ?>)</span>
        <?php endif; ?>
      </p>
      <?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
