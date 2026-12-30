<?php
/** Records at the schools this person can see. Expects $schools, $client, $from, $to, $records. */
ob_start();
require __DIR__ . '/part-teach-tabs.php';
?>
<div class="toolbar">
  <form method="get" action="/teaching/records" class="form inline wrap filters">
    <label>School <select name="school" data-autosubmit><option value="">All my schools</option><?php foreach ($schools as $s): ?><option value="<?= staff_e($s['id']) ?>"<?= $client === $s['id'] ? ' selected' : '' ?>><?= staff_e($s['name']) ?></option><?php endforeach; ?></select></label>
    <label>From <input type="date" name="from" value="<?= staff_e($from) ?>"></label>
    <label>To <input type="date" name="to" value="<?= staff_e($to) ?>"></label>
    <button class="button secondary small-btn" type="submit">Show</button>
  </form>
</div>
<section class="panel flush">
  <?php if (!$records): ?><p class="muted pad">No records in these dates.</p><?php else: $showWho = true; require __DIR__ . '/part-record-table.php'; endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
