<?php
/** Add an applicant by hand. */
$in = $input;
$val = fn (string $k) => staff_e((string) ($in[$k] ?? ''));
ob_start();
require __DIR__ . '/part-rec-tabs.php';
?>
<section class="panel narrow">
  <h2>Add an applicant</h2>
  <p class="muted small">For referrals, job boards and CVs dropped at the office. Website applications arrive by themselves.</p>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/recruitment/applicants/new" class="form" enctype="multipart/form-data"><?= staff_csrf_field($session) ?>
    <label>Full name <input name="name" value="<?= $val('name') ?>" maxlength="160" required></label>
    <label>For <select name="job_id"><option value="">Talent pool (no particular job)</option><?php foreach ($jobs as $j): ?><option value="<?= staff_e($j['id']) ?>"<?= ($in['job_id'] ?? '') === $j['id'] ? ' selected' : '' ?>><?= staff_e($j['title']) ?><?= $j['status'] !== 'open' ? ' (' . strtolower(STAFF_REC_JOB_STATUS[$j['status']]) . ')' : '' ?></option><?php endforeach; ?></select></label>
    <div class="form-row">
      <label>Came from <select name="source"><?php foreach (STAFF_REC_SOURCES as $k => $v): if ($k === 'website') { continue; } ?><option value="<?= $k ?>"<?= ($in['source'] ?? '') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
      <label class="grow">Details <span class="muted small">(who referred them, which job board)</span><input name="source_note" value="<?= $val('source_note') ?>" maxlength="120" placeholder="e.g. Kemi A., Jobberman"></label>
    </div>
    <div class="form-row">
      <label class="grow">Email <input type="email" name="email" value="<?= $val('email') ?>" maxlength="191" autocomplete="off"></label>
      <label class="grow">Phone <input type="tel" name="phone" value="<?= $val('phone') ?>" maxlength="20"></label>
      <label class="grow">WhatsApp <input type="tel" name="whatsapp" value="<?= $val('whatsapp') ?>" maxlength="20"></label>
    </div>
    <label>Lives in <input name="location" value="<?= $val('location') ?>" maxlength="160" placeholder="e.g. Somolu, Lagos"></label>
    <label>Roles they want <input name="roles_wanted" value="<?= $val('roles_wanted') ?>" maxlength="300"></label>
    <label>Summary <span class="muted small">(experience, qualifications)</span><textarea name="summary" rows="2" maxlength="300"><?= $val('summary') ?></textarea></label>
    <label>CV <span class="muted small">(PDF or Word, up to 4 MB)</span><input type="file" name="cv" accept=".pdf,.docx,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document"></label>
    <p class="muted small">Tell them we keep their details and CV to consider them for roles, and delete them <?= STAFF_REC_RETENTION_DAYS ?> days after a decision not to go ahead.</p>
    <div class="row-buttons"><button class="button" type="submit">Add applicant</button><a href="/recruitment/applicants">Cancel</a></div>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
