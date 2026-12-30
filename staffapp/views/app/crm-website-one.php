<?php
/** One website form. */
ob_start();
if (staff_can($session['roles'], 'crm.read')) {
    require __DIR__ . '/part-crm-tabs.php';
}
?>
<p><a class="small" href="/clients/website">← Website forms</a></p>
<section class="panel">
  <div class="panel-head">
    <div><h2><?= staff_e((string) ($s['name'] ?: $s['organisation'] ?: $s['email'] ?: 'Someone')) ?> <span class="chip<?= $s['status'] === 'new' ? ' warn' : '' ?>"><?= staff_e(STAFF_WEB_STATUS[$s['status']] ?? $s['status']) ?></span></h2>
      <p class="muted small"><?= staff_e(STAFF_WEB_FORMS[$s['form']] ?? $s['form']) ?> · <?= staff_e(STAFF_WEB_AREAS[$s['area']][0] ?? $s['area']) ?> · sent <?= staff_e(staff_when($s['submitted_at'])) ?></p></div>
    <?php if ($s['lead_id']): ?><a class="button secondary" href="/clients/leads/<?= staff_e($s['lead_id']) ?>">Open the lead</a><?php endif; ?>
    <?php if (!empty($s['applicant_id']) && staff_can($session['roles'], 'recruitment.read')): ?><a class="button secondary" href="/recruitment/applicants/<?= staff_e($s['applicant_id']) ?>">Open in Recruitment</a><?php endif; ?>
  </div>
  <dl class="facts">
    <?php if ($s['organisation']): ?><dt>Organisation</dt><dd><?= staff_e($s['organisation']) ?></dd><?php endif; ?>
    <?php if ($s['email']): ?><dt>Email</dt><dd><a href="mailto:<?= staff_e($s['email']) ?>"><?= staff_e($s['email']) ?></a></dd><?php endif; ?>
    <?php if ($s['phone']): ?><dt>Phone</dt><dd><a href="tel:<?= staff_e(preg_replace('/[^\d+]/', '', $s['phone'])) ?>"><?= staff_e($s['phone']) ?></a></dd><?php endif; ?>
    <?php if ($s['whatsapp']): ?><dt>WhatsApp</dt><dd><?= staff_e($s['whatsapp']) ?></dd><?php endif; ?>
    <?php foreach ($s['fields_list'] as $fl): ?><dt><?= staff_e((string) $fl['label']) ?></dt><dd><?= nl2br(staff_e((string) $fl['value'])) ?></dd><?php endforeach; ?>
    <?php if ($s['file_stored']): ?><dt>CV</dt><dd><a href="/clients/website/<?= staff_e($s['id']) ?>/cv"><?= staff_e((string) $s['file_name']) ?></a> <span class="muted small"><?= staff_e(staff_file_size((int) $s['file_size'])) ?></span></dd><?php endif; ?>
    <?php if ($s['consent_at']): ?><dt>Agreed to the privacy notice</dt><dd><?= staff_e(staff_when($s['consent_at'])) ?><?= $s['consent_version'] ? ' (' . staff_e($s['consent_version']) . ')' : '' ?></dd><?php endif; ?>
    <?php if ($s['notes']): ?><dt>Notes</dt><dd><?= nl2br(staff_e($s['notes'])) ?></dd><?php endif; ?>
  </dl>
  <form method="post" action="/clients/website/<?= staff_e($s['id']) ?>" class="form"><?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label>Status <select name="status"><?php foreach (STAFF_WEB_STATUS as $k => $v): ?><option value="<?= $k ?>"<?= $s['status'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
      <label class="grow">Note <span class="muted small">(optional)</span><input name="note" maxlength="500" value=""></label>
    </div>
    <div class="row-buttons"><button class="button secondary" type="submit">Save</button></div>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
