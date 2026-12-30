<?php
/** Applicants, or the talent pool ($pool). */
$canWrite = staff_can($session['roles'], 'recruitment.write');
$action = $pool ? '/recruitment/pool' : '/recruitment/applicants';
ob_start();
require __DIR__ . '/part-rec-tabs.php';
?>
<div class="toolbar">
  <form method="get" action="<?= $action ?>" class="form inline wrap filters">
    <?php if (!$pool): ?>
    <label>Stage <select name="stage" data-autosubmit>
      <option value="active"<?= $f['stage'] === 'active' ? ' selected' : '' ?>>In progress (all)</option>
      <?php foreach (STAFF_REC_STAGES as $k => $v): ?><option value="<?= $k ?>"<?= $f['stage'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
      <option value="all"<?= $f['stage'] === 'all' ? ' selected' : '' ?>>Everyone</option>
    </select></label>
    <label>Role <select name="job" data-autosubmit><option value="">Any</option><?php foreach ($jobs as $j): ?><option value="<?= staff_e($j['id']) ?>"<?= $f['job'] === $j['id'] ? ' selected' : '' ?>><?= staff_e($j['title']) ?><?= $j['status'] === 'closed' ? ' (closed)' : '' ?></option><?php endforeach; ?></select></label>
    <label>Team <select name="team" data-autosubmit><option value="">Both</option><?php foreach (STAFF_REC_TEAMS as $k => $v): ?><option value="<?= $k ?>"<?= $f['team'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    <label>From <select name="source" data-autosubmit><option value="">Anywhere</option><?php foreach (STAFF_REC_SOURCES as $k => $v): ?><option value="<?= $k ?>"<?= $f['source'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    <label class="check"><input type="checkbox" name="needs" value="1" data-autosubmit<?= $f['needs'] ? ' checked' : '' ?>> Needs action</label>
    <?php endif; ?>
    <label>Search <input name="q" value="<?= staff_e($f['q']) ?>" placeholder="<?= $pool ? 'Name, role wanted or area' : 'Name, email or phone' ?>"></label>
    <button class="button secondary small-btn" type="submit">Search</button>
  </form>
  <?php if ($canWrite): ?><a class="button" href="/recruitment/applicants/new">Add applicant</a><?php endif; ?>
</div>
<?php if ($pool): ?>
<p class="muted small">People who registered on the website without applying for a particular job. When a role fits, open them and choose “Consider for a job”.</p>
<section class="panel flush">
  <?php if (!$applicants): ?><p class="muted pad">Nobody in the talent pool<?= $f['q'] ? ' matches' : '' ?>.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Person</th><th>Roles wanted</th><th class="opt">Lives in</th><th>Stage</th><th>Joined</th></tr></thead>
    <tbody>
    <?php foreach ($applicants as $a): ?>
      <tr>
        <td class="c-main c-top" data-label="Person"><span class="person-cell"><?= staff_avatar($a['name'], null, 'small') ?><span><a href="/recruitment/applicants/<?= staff_e($a['id']) ?>"><?= staff_e($a['name']) ?></a><br><span class="muted small"><?= staff_e(STAFF_REC_SOURCES[$a['source']] ?? '') ?></span></span></span></td>
        <td class="c-block" data-label="Roles wanted"><?= staff_e((string) ($a['roles_wanted'] ?: $a['summary'] ?: '–')) ?></td>
        <td class="opt" data-label="Lives in"><?= staff_e((string) ($a['location'] ?: '–')) ?></td>
        <td class="c-pill" data-label="Stage"><?php $stageKey = $a['stage']; require __DIR__ . '/part-rec-stage.php'; ?></td>
        <td data-label="Joined"><?= staff_e(staff_when($a['created_at'], 'j M Y')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php else: ?>
<section class="panel flush">
  <?php $list = $applicants; $showRole = $f['job'] === ''; require __DIR__ . '/part-rec-applicant-table.php'; ?>
</section>
<p class="muted small">Applicants marked not taken, or who withdrew, are deleted with their CVs <?= STAFF_REC_RETENTION_DAYS ?> days after that decision, as the website’s privacy notice promises.</p>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
