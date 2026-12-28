<?php /** Client form fields. Expects $in. */ ?>
<div class="form-row">
  <label class="grow">Name <input name="name" required maxlength="160" value="<?= staff_e((string) ($in['name'] ?? '')) ?>"></label>
  <label>Type <select name="kind"><?php foreach (STAFF_FIN_KINDS as $k => $v): ?><option value="<?= $k ?>"<?= ($in['kind'] ?? 'school') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
</div>
<div class="form-row">
  <label>Contact person <input name="contact_person" maxlength="120" value="<?= staff_e((string) ($in['contact_person'] ?? '')) ?>"></label>
  <label>Email (invoices go here) <input type="email" name="email" maxlength="191" value="<?= staff_e((string) ($in['email'] ?? '')) ?>"></label>
  <label>Phone <input name="phone" maxlength="40" value="<?= staff_e((string) ($in['phone'] ?? '')) ?>"></label>
</div>
<label>Address <input name="address" maxlength="300" value="<?= staff_e((string) ($in['address'] ?? '')) ?>"></label>
<label>Notes <span class="muted small">(staff only)</span><textarea name="notes" rows="2" maxlength="500"><?= staff_e((string) ($in['notes'] ?? '')) ?></textarea></label>
