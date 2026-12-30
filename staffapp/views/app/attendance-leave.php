<?php
/** Leave: my requests and balances; for deciders, requests to decide. Expects $emp, $balances, $mine, $decide, $show, $queue, $away. */
ob_start();
require __DIR__ . '/part-att-tabs.php';
?>
<div class="toolbar">
  <p class="muted small">Leave counts working days only: weekends and public holidays are left out.</p>
  <?php if ($emp): ?><a class="button" href="/attendance/leave/new">Ask for leave</a><?php endif; ?>
</div>

<?php if ($decide): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Requests</h3>
    <form method="get" action="/attendance/leave" class="form inline"><label>Show <select name="show" data-autosubmit>
      <?php foreach (['pending' => 'Waiting for a decision', 'approved' => 'Approved', 'declined' => 'Declined', 'cancelled' => 'Withdrawn', 'all' => 'All'] as $k => $l): ?><option value="<?= $k ?>"<?= $show === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
    </select></label></form>
  </div>
  <?php if ($queue): $rows = $queue; $showWho = true; require __DIR__ . '/part-leave-table.php'; else: ?><p class="muted pad"><?= $show === 'pending' ? 'Nothing waiting.' : 'None.' ?></p><?php endif; ?>
</section>
<?php endif; ?>

<?php if ($away): ?>
<section class="panel">
  <h3>Away in the next two weeks</h3>
  <ul class="plain">
    <?php foreach ($away as $a): ?><li><strong><?= staff_e($a['full_name']) ?></strong> <span class="muted small"><?= staff_e($a['type_name']) ?>, <?= staff_e(date('j M', strtotime($a['start_date']))) ?><?= $a['end_date'] !== $a['start_date'] ? ' – ' . staff_e(date('j M', strtotime($a['end_date']))) : '' ?></span></li><?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<?php if ($emp): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>My requests</h3></div>
  <?php if ($mine): $rows = $mine; $showWho = false; require __DIR__ . '/part-leave-table.php'; else: ?><p class="muted pad">You haven’t asked for leave yet.</p><?php endif; ?>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
