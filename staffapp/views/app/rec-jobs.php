<?php
/** Job openings. */
ob_start();
require __DIR__ . '/part-rec-tabs.php';
?>
<div class="toolbar">
  <form method="get" action="/recruitment/jobs" class="form inline wrap filters">
    <label>Show <select name="status" data-autosubmit>
      <option value="live"<?= $f['status'] === 'live' ? ' selected' : '' ?>>Open, paused and drafts</option>
      <?php foreach (STAFF_REC_JOB_STATUS as $k => $v): ?><option value="<?= $k ?>"<?= $f['status'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
      <option value="all"<?= $f['status'] === 'all' ? ' selected' : '' ?>>Everything</option>
    </select></label>
    <label>Team <select name="team" data-autosubmit><option value="">Both</option><?php foreach (STAFF_REC_TEAMS as $k => $v): ?><option value="<?= $k ?>"<?= $f['team'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    <label>Search <input name="q" value="<?= staff_e($f['q']) ?>" placeholder="Role, place or client"></label>
    <button class="button secondary small-btn" type="submit">Search</button>
  </form>
  <?php if (staff_can($session['roles'], 'recruitment.write')): ?><a class="button" href="/recruitment/jobs/new">New job opening</a><?php endif; ?>
</div>
<section class="panel flush">
  <?php $jobList = $jobs; require __DIR__ . '/part-rec-job-table.php'; ?>
</section>
<p class="muted small">Open roles marked for the website show on hltsltd.com/careers within the hour. Paused and closed roles come off it; their applicants stay here.</p>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
