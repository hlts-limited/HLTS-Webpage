<?php
/** This month's spot check. Expects $period, $s, $teachers, $people, $past, optional $error, $input. */
ob_start();
require __DIR__ . '/part-kpi-tabs.php';
?>
<p class="muted small">Unannounced: only the CEO and Operations see this page. Don’t tell the school or the staff before the visit.</p>
<section class="panel">
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <?php if (!$s): ?><p class="muted">No school has daily records yet, so there’s nothing to check.</p>
  <?php else: ?>
  <div class="panel-head"><h3><?= staff_e(staff_kpi_period_label($period)) ?>: <?= staff_e($s['client_name']) ?></h3><span class="chip<?= $s['status'] === 'open' ? ' warn' : '' ?>"><?= $s['status'] === 'open' ? 'To visit' : 'Done' ?></span></div>
  <?php if ($s['chosen_note']): ?><p class="small muted"><?= staff_e($s['chosen_note']) ?></p><?php endif; ?>
  <?php if ($s['status'] === 'open'): ?>
    <p class="small">Visit without warning. Compare what you see (lesson notes, exercise books, practical work) with the teachers’ records for the last few weeks.</p>
    <form method="post" action="/kpi/spot-checks/record" class="form"><?= staff_csrf_field($session) ?>
      <label>Day of the visit <input type="date" name="visit_date" required value="<?= staff_e((string) ($input['visit_date'] ?? staff_fin_today())) ?>"></label>
      <?php foreach ($teachers as $t): $ok = (string) ($input['ok'][$t['id']] ?? ''); ?>
      <fieldset class="plain-fieldset"><legend><?= staff_e($t['full_name']) ?></legend>
        <div class="day-picks">
          <label class="check"><input type="radio" name="ok[<?= staff_e($t['id']) ?>]" value="1"<?= $ok === '1' ? ' checked' : '' ?>> Records matched</label>
          <label class="check"><input type="radio" name="ok[<?= staff_e($t['id']) ?>]" value="0"<?= $ok === '0' ? ' checked' : '' ?>> Didn’t match</label>
        </div>
        <label class="small">What didn’t match <input name="notes[<?= staff_e($t['id']) ?>]" maxlength="500" value="<?= staff_e((string) ($input['notes'][$t['id']] ?? '')) ?>"></label>
      </fieldset>
      <?php endforeach; ?>
      <label>Anything else <textarea name="note" rows="3" maxlength="4000"><?= staff_e((string) ($input['note'] ?? '')) ?></textarea></label>
      <div class="row-buttons"><button class="button" type="submit">Record the visit</button></div>
    </form>
    <details class="inline-edit"><summary class="small">Can’t visit this school?</summary>
      <form method="post" action="/kpi/spot-checks/repick" class="form"><?= staff_csrf_field($session) ?>
        <label>Why <input name="reason" maxlength="250" required></label>
        <button class="button secondary small-btn" type="submit">Choose another school</button>
      </form>
    </details>
  <?php else: ?>
    <p class="small muted">Visited <?= staff_e(date('D j M', strtotime($s['visit_date']))) ?></p>
    <ul class="plain"><?php foreach ($people as $p): ?><li><?= staff_e($p['full_name']) ?>: <?= (int) $p['ok'] ? 'matched' : '<span class="chip bad">Didn’t match</span> ' . staff_e((string) $p['note']) ?></li><?php endforeach; ?></ul>
    <?php if ($s['note']): ?><p><?= nl2br(staff_e($s['note'])) ?></p><?php endif; ?>
  <?php endif; ?>
  <?php endif; ?>
</section>
<?php if ($past): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Earlier</h3></div>
  <table class="table dense cards">
    <thead><tr><th>Month</th><th>School</th><th>Result</th></tr></thead>
    <tbody>
    <?php foreach ($past as $p): ?>
      <tr><td class="c-main c-top" data-label="Month"><?= staff_e(staff_kpi_period_label($p['period'])) ?></td><td data-label="School"><?= staff_e($p['client_name']) ?></td>
        <td class="c-pill" data-label="Result"><?= $p['status'] !== 'done' ? '<span class="chip warn">Not visited</span>' : ((int) $p['mismatches'] ? '<span class="chip bad">' . (int) $p['mismatches'] . ' didn’t match</span>' : '<span class="chip">All matched</span>') ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
