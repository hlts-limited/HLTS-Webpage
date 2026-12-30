<?php
/** A person's KPI. Expects $emp, $period, $periods, $k, $history, $settings, $first, optional $other. */
ob_start();
require __DIR__ . '/part-kpi-tabs.php';
$pct = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.') . '%';
?>
<div class="toolbar">
  <form method="get" class="form inline wrap filters">
    <label>Month <select name="period" data-autosubmit><?php foreach ($periods as $p): ?><option value="<?= $p ?>"<?= $p === $period ? ' selected' : '' ?>><?= staff_e(staff_kpi_period_label($p)) ?></option><?php endforeach; ?></select></label>
    <noscript><button class="button secondary small-btn" type="submit">Show</button></noscript>
  </form>
  <?php if (!empty($other)): ?><a class="small" href="/kpi/staff?period=<?= staff_e($period) ?>">All staff</a><?php endif; ?>
</div>
<section class="panel">
  <?php if (!$emp): ?><p class="muted">Your sign-in isn’t linked to a staff record.</p>
  <?php elseif (!$k): ?><p class="muted"><?= !empty($other) ? 'No KPI' : 'You have no KPI' ?> for <?= staff_e(staff_kpi_period_label($period)) ?>. Teachers have one once their school’s timetable is approved and records are due; supervisors once one of their schools has records.</p>
  <?php else: ?>
    <?php require __DIR__ . '/part-kpi-score.php'; ?>
    <?php if ($first === $period): ?><p class="muted small">This is the first month with records, so scores show but nobody is fined.</p><?php endif; ?>
    <p class="muted small">Attendance isn’t part of the KPI: lateness and absence have their own fines. A part with nothing to count is left out and the others are scaled up.<?= $k['closed'] ? '' : ' Scores close on the ' . STAFF_KPI_CLOSE_DAY . 'th of next month, once reviews are in; any fine comes off that month’s pay.' ?></p>
  <?php endif; ?>
</section>
<?php if ($history): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Past months</h3></div>
  <table class="table dense cards">
    <thead><tr><th>Month</th><th class="num">Score</th><th>Outcome</th></tr></thead>
    <tbody>
    <?php foreach ($history as $h): ?>
      <tr><td class="c-main c-top" data-label="Month"><a href="?period=<?= staff_e($h['period']) ?>"><?= staff_e(staff_kpi_period_label($h['period'])) ?></a></td>
        <td class="num" data-label="Score"><?= $pct($h['score_x10'] / 10) ?></td>
        <td class="c-pill" data-label="Outcome"><?= (int) $h['fine_kobo'] ? '<span class="chip bad">Fine ₦' . number_format($h['fine_kobo'] / 100) . '</span>' : ((int) $h['bonus_eligible'] ? '<span class="chip">Bonus-eligible</span>' : '<span class="muted small">—</span>') ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
