<?php
/** My attendance. Expects $card (null without a staff record), $history, $days, $holidays, $balances, $myLeave. */
ob_start();
require __DIR__ . '/part-att-tabs.php';
?>
<?php if (!$card): ?>
<section class="panel"><p>Your sign-in isn’t linked to a staff record, so there’s nothing to clock. Ask HR.</p></section>
<?php else: ?>
<div class="grid-2">
  <?php require __DIR__ . '/part-clock-card.php'; ?>
  <section class="panel">
    <div class="panel-head"><h3>Last 6 weeks</h3><a class="small" href="/attendance/leave/new">Ask for leave</a></div>
    <ol class="att-strip" aria-label="Working days, oldest first">
      <?php foreach ($days as $d): $r = $history[$d] ?? null; $s = isset($holidays[$d]) ? 'holiday' : ($r['status'] ?? 'none');
        $label = date('D j M', strtotime($d)) . ': ' . ($s === 'none' ? 'no record' : (STAFF_ATT_STATUS[$s] ?? $s)) . (!empty($r['clock_in']) ? ', in ' . staff_when($r['clock_in'], 'H:i') : ''); ?>
      <li class="att-day s-<?= staff_e($s) ?><?= $d === staff_fin_today() ? ' today' : '' ?>" title="<?= staff_e($label) ?>"><span class="visually-hidden"><?= staff_e($label) ?></span></li>
      <?php endforeach; ?>
    </ol>
    <p class="att-key muted small"><span class="att-day s-present"></span>On time <span class="att-day s-late"></span>Late <span class="att-day s-absent"></span>Absent <span class="att-day s-leave"></span>Leave or holiday <span class="att-day s-none"></span>No record</p>
  </section>
</div>

<section class="panel flush">
  <div class="panel-head pad"><h3>Leave this year</h3><a class="button secondary small-btn" href="/attendance/leave/new">Ask for leave</a></div>
  <table class="table dense cards">
    <thead><tr><th>Kind</th><th class="num">Days a year</th><th class="num">Taken</th><th class="num">Waiting</th><th class="num">Left</th></tr></thead>
    <tbody>
    <?php foreach ($balances as $b): ?>
      <tr><td class="c-main c-top" data-label="Kind"><?= staff_e($b['name']) ?><?= (int) $b['paid'] ? '' : ' <span class="muted small">(unpaid)</span>' ?></td>
        <td class="num" data-label="Days a year"><?= (int) $b['days_a_year'] ?: '—' ?></td>
        <td class="num" data-label="Taken"><?= (int) $b['used'] ?></td>
        <td class="num" data-label="Waiting"><?= (int) $b['pending'] ?></td>
        <td class="num" data-label="Left"><?= $b['left'] === null ? '—' : (int) $b['left'] ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<?php if ($myLeave): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>My recent requests</h3><a class="small" href="/attendance/leave">All</a></div>
  <?php $rows = $myLeave; $showWho = false; require __DIR__ . '/part-leave-table.php'; ?>
</section>
<?php endif; ?>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
