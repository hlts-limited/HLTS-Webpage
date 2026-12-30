<?php
/** Interviews and demo lessons: coming up, waiting to be recorded, and the last 60 days. */
ob_start();
require __DIR__ . '/part-rec-tabs.php';
?>
<?php if ($overdue): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Waiting to be recorded</h3><span class="muted small">Say whether each one happened, and remind the panel to mark it.</span></div>
  <?php $ivList = $overdue; require __DIR__ . '/part-rec-interview-table.php'; ?>
</section>
<?php endif; ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Coming up</h3><span class="muted small">Book from an applicant’s page</span></div>
  <?php if (!$upcoming): ?><p class="muted pad">Nothing booked.</p><?php else: $ivList = $upcoming; require __DIR__ . '/part-rec-interview-table.php'; endif; ?>
</section>
<section class="panel flush">
  <div class="panel-head pad"><h3>Last 60 days</h3></div>
  <?php if (!$past): ?><p class="muted pad">None yet.</p><?php else: $ivList = $past; require __DIR__ . '/part-rec-interview-table.php'; endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
