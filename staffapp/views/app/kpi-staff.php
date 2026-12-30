<?php
/** Everyone's KPI for a month. Expects $period, $periods, $rows, $settings, $closed, $first. */
ob_start();
require __DIR__ . '/part-kpi-tabs.php';
$pct = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.') . '%';
$below = array_filter($rows, fn ($r) => $r['score'] < $settings['fine_below']);
$bonus = array_filter($rows, fn ($r) => $r['bonus']);
uasort($rows, fn ($a, $b) => $a['score'] <=> $b['score']);
?>
<div class="toolbar">
  <form method="get" action="/kpi/staff" class="form inline wrap filters">
    <label>Month <select name="period" data-autosubmit><?php foreach ($periods as $p): ?><option value="<?= $p ?>"<?= $p === $period ? ' selected' : '' ?>><?= staff_e(staff_kpi_period_label($p)) ?></option><?php endforeach; ?></select></label>
    <noscript><button class="button secondary small-btn" type="submit">Show</button></noscript>
  </form>
  <p class="muted small"><?= $closed ? 'Final scores.' : 'Scores so far; they close on the ' . STAFF_KPI_CLOSE_DAY . 'th of next month.' ?><?= $first === $period ? ' First month: no fines.' : '' ?><?= !$settings['fine_naira'] ? ' No fine amount is set yet.' : '' ?></p>
</div>
<div class="stats">
  <div class="stat"><span class="stat-label">Scored</span><span class="stat-value"><?= count($rows) ?></span></div>
  <div class="stat"><span class="stat-label">Below <?= (int) $settings['fine_below'] ?>%</span><span class="stat-value"><?= count($below) ?></span></div>
  <div class="stat"><span class="stat-label">Above <?= (int) $settings['bonus_above'] ?>%</span><span class="stat-value"><?= count($bonus) ?></span></div>
</div>
<section class="panel flush">
  <?php if (!$rows): ?><p class="muted pad">No scores for this month.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Name</th><th>As</th><th class="num">Score</th><th>Outcome</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td class="c-main c-top" data-label="Name"><span class="person-cell"><?= staff_avatar_for_employee($r['employee_id'], $r['full_name'], 'small') ?> <a href="/kpi/people/<?= staff_e($r['employee_id']) ?>?period=<?= staff_e($period) ?>"><?= staff_e($r['full_name']) ?></a></span></td>
        <td data-label="As"><?= $r['kind'] === 'supervisor' ? 'Supervisor' : 'Teacher' ?></td>
        <td class="num" data-label="Score"><?= $pct($r['score']) ?></td>
        <td class="c-pill" data-label="Outcome"><?php if ($r['fine_kobo']): ?><span class="chip bad">Fine ₦<?= number_format($r['fine_kobo'] / 100) ?></span><?php elseif ($r['score'] < $settings['fine_below']): ?><span class="chip warn">Below the line</span><?php elseif ($r['bonus']): ?><span class="chip">Bonus-eligible</span><?php else: ?><span class="muted small">—</span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<p class="muted small">Bonuses are at the CEO’s discretion: add them in payroll as a bonus adjustment.</p>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
