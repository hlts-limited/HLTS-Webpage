<?php /** Lead fields. Expects $in, $owners. */ ?>
<div class="form-row">
  <label>Type <select name="kind"><?php foreach (STAFF_FIN_KINDS as $k => $v): ?><option value="<?= $k ?>"<?= ($in['kind'] ?? 'school') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
  <label class="grow">School or organisation <input name="organisation" maxlength="160" value="<?= staff_e((string) ($in['organisation'] ?? '')) ?>"></label>
</div>
<div class="form-row">
  <label>Person’s name <input name="name" maxlength="160" value="<?= staff_e((string) ($in['name'] ?? '')) ?>"></label>
  <label>Phone <input name="phone" maxlength="40" value="<?= staff_e((string) ($in['phone'] ?? '')) ?>"></label>
  <label>WhatsApp <input name="whatsapp" maxlength="40" value="<?= staff_e((string) ($in['whatsapp'] ?? '')) ?>"></label>
  <label>Email <input type="email" name="email" maxlength="191" value="<?= staff_e((string) ($in['email'] ?? '')) ?>"></label>
</div>
<label>What they want <input name="summary" maxlength="300" placeholder="e.g. ICT teacher for JSS1–3, from next term" value="<?= staff_e((string) ($in['summary'] ?? '')) ?>"></label>
<div class="form-row">
  <label>Following it up <select name="owner_id"><option value="">Nobody yet</option><?php foreach ($owners as $uid => $uname): ?><option value="<?= staff_e($uid) ?>"<?= ($in['owner_id'] ?? '') === $uid ? ' selected' : '' ?>><?= staff_e($uname) ?></option><?php endforeach; ?></select></label>
  <label>Worth per term (₦) <span class="muted small">(optional)</span><input name="value" inputmode="decimal" value="<?= staff_e(isset($in['value']) ? (string) $in['value'] : (!empty($in['value_kobo']) ? staff_acct_fmt((int) $in['value_kobo']) : '')) ?>"></label>
</div>
