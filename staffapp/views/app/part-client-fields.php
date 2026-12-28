<?php /** Client form fields. Expects $in, $owners, $teachers. */
$kindNow = (string) ($in['kind'] ?? 'school'); ?>
<div class="form-row">
  <label class="grow">Name <input name="name" required maxlength="160" value="<?= staff_e((string) ($in['name'] ?? '')) ?>"></label>
  <label>Type <select name="kind" data-kind-switch><?php foreach (STAFF_FIN_KINDS as $k => $v): ?><option value="<?= $k ?>"<?= $kindNow === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
  <label>Short code <span class="muted small">(optional)</span><input name="code" maxlength="20" class="tiny-wide" placeholder="e.g. NAZ" value="<?= staff_e((string) ($in['code'] ?? '')) ?>"></label>
</div>
<div class="form-row">
  <label>Main contact <input name="contact_person" maxlength="120" value="<?= staff_e((string) ($in['contact_person'] ?? '')) ?>"></label>
  <label>Email (invoices go here) <input type="email" name="email" maxlength="191" value="<?= staff_e((string) ($in['email'] ?? '')) ?>"></label>
  <label>Phone <input name="phone" maxlength="40" value="<?= staff_e((string) ($in['phone'] ?? '')) ?>"></label>
</div>
<label>Address <input name="address" maxlength="300" value="<?= staff_e((string) ($in['address'] ?? '')) ?>"></label>
<div class="form-row">
  <label>Looked after by <select name="owner_id"><option value="">Nobody yet</option><?php foreach ($owners as $uid => $uname): ?><option value="<?= staff_e($uid) ?>"<?= ($in['owner_id'] ?? '') === $uid ? ' selected' : '' ?>><?= staff_e($uname) ?></option><?php endforeach; ?></select></label>
  <label class="grow">What we provide <input name="service" maxlength="160" placeholder="e.g. ICT teaching, Professional package" value="<?= staff_e((string) ($in['service'] ?? '')) ?>"></label>
</div>
<fieldset class="plain-fieldset" data-kind-only="individual"<?= $kindNow === 'individual' ? '' : ' hidden' ?>>
  <legend class="small muted">For individual clients</legend>
  <div class="form-row">
    <label class="grow">Learners <input name="learners" maxlength="300" placeholder="e.g. Ada (JSS2), Tobi (Primary 5)" value="<?= staff_e((string) ($in['learners'] ?? '')) ?>"></label>
    <label>Schedule <input name="schedule" maxlength="160" placeholder="e.g. Tue and Thu, 4–6pm" value="<?= staff_e((string) ($in['schedule'] ?? '')) ?>"></label>
    <label>Teacher <select name="teacher_id"><option value="">Not assigned</option><?php foreach ($teachers as $eid => $ename): ?><option value="<?= staff_e($eid) ?>"<?= ($in['teacher_id'] ?? '') === $eid ? ' selected' : '' ?>><?= staff_e($ename) ?></option><?php endforeach; ?></select></label>
  </div>
</fieldset>
<label>Notes <span class="muted small">(staff only)</span><textarea name="notes" rows="2" maxlength="500"><?= staff_e((string) ($in['notes'] ?? '')) ?></textarea></label>
