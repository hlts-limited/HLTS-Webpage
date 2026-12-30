<?php
/** Add or edit a job opening. */
$in = $input;
$val = fn (string $k) => staff_e((string) ($in[$k] ?? ''));
$action = $job ? '/recruitment/jobs/' . $job['id'] : '/recruitment/jobs/new';
ob_start();
require __DIR__ . '/part-rec-tabs.php';
?>
<section class="panel narrow">
  <h2><?= $job ? 'Edit job opening' : 'New job opening' ?></h2>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="<?= staff_e($action) ?>" class="form"><?= staff_csrf_field($session) ?>
    <label>Role title <input name="title" value="<?= $val('title') ?>" maxlength="160" required placeholder="e.g. Maths teacher (JSS)"></label>
    <div class="form-row">
      <label>Team <select name="team"><?php foreach (STAFF_REC_TEAMS as $k => $v): ?><option value="<?= $k ?>"<?= ($in['team'] ?? '') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
      <label>Type <select name="job_type"><?php foreach (STAFF_REC_JOB_TYPES as $t): ?><option<?= ($in['job_type'] ?? '') === $t ? ' selected' : '' ?>><?= staff_e($t) ?></option><?php endforeach; ?></select></label>
      <label>Places to fill <input name="openings" type="number" min="1" max="50" value="<?= $val('openings') ?: 1 ?>" class="tiny-wide"></label>
    </div>
    <label>Where <input name="location" value="<?= $val('location') ?>" maxlength="160" required placeholder="e.g. Lekki, Lagos"></label>
    <label>For a client <span class="muted small">(optional: the school or family the teacher will work with)</span>
      <select name="client_id"><option value="">Not for a client</option><?php foreach ($clients as $c): ?><option value="<?= staff_e($c['id']) ?>"<?= ($in['client_id'] ?? '') === $c['id'] ? ' selected' : '' ?>><?= staff_e($c['name']) ?></option><?php endforeach; ?></select>
    </label>
    <div class="form-row">
      <label>Starts <input type="date" name="starts_on" value="<?= $val('starts_on') ?>"></label>
      <label class="grow">Or say when <input name="start_note" value="<?= $val('start_note') ?>" maxlength="80" placeholder="e.g. ASAP, If the contract is won"></label>
      <label>Applications close <input type="date" name="closes_on" value="<?= $val('closes_on') ?>"></label>
    </div>
    <label>Summary <span class="muted small">(one or two lines; shows on the careers page)</span><textarea name="summary" rows="2" maxlength="300" required><?= $val('summary') ?></textarea></label>
    <label>Role details <span class="muted small">(optional; use “## ” for headings and “- ” for bullet points)</span><textarea name="body" rows="10" maxlength="8000"><?= $val('body') ?></textarea></label>
    <label>Handled by <select name="owner_id"><option value="">Nobody yet</option><?php foreach ($owners as $uid => $uname): ?><option value="<?= staff_e($uid) ?>"<?= ($in['owner_id'] ?? '') === $uid ? ' selected' : '' ?>><?= staff_e($uname) ?></option><?php endforeach; ?></select></label>
    <label class="check"><input type="checkbox" name="on_website" value="1"<?= !empty($in['on_website']) ? ' checked' : '' ?>> Advertise on hltsltd.com/careers while it’s open</label>
    <div class="row-buttons">
      <?php if ($job): ?>
        <button class="button" type="submit">Save</button>
      <?php else: ?>
        <button class="button" type="submit" name="status" value="open">Open and advertise</button>
        <button class="button secondary" type="submit" name="status" value="draft">Save as draft</button>
      <?php endif; ?>
      <a href="<?= $job ? '/recruitment/jobs/' . staff_e($job['id']) : '/recruitment/jobs' ?>">Cancel</a>
    </div>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
