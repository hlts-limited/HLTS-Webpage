<?php /** Contract fields. Expects $k (input). */ ?>
<div class="form-row">
  <label>Starts <input type="date" name="start_date" required value="<?= staff_e((string) ($k['start_date'] ?? '')) ?>"></label>
  <label>Ends <input type="date" name="end_date" required value="<?= staff_e((string) ($k['end_date'] ?? '')) ?>"></label>
  <label>Fee per term (₦) <input name="fee" inputmode="decimal" required value="<?= staff_e(isset($k['fee']) ? (string) $k['fee'] : (!empty($k['fee_per_term_kobo']) ? staff_acct_fmt((int) $k['fee_per_term_kobo']) : '')) ?>"></label>
</div>
<div class="form-row">
  <label>Paid in <select name="instalments"><?php for ($n = 1; $n <= STAFF_CRM_MAX_INSTALMENTS; $n++): ?><option value="<?= $n ?>"<?= (int) ($k['instalments'] ?? 1) === $n ? ' selected' : '' ?>><?= $n === 1 ? 'Full each term' : $n . ' instalments a term' ?></option><?php endfor; ?></select></label>
  <label>Our staff there <input name="staff_count" inputmode="numeric" class="tiny" value="<?= staff_e((string) ($k['staff_count'] ?? '1')) ?>"></label>
  <label class="grow">Services <input name="services" maxlength="500" placeholder="e.g. Professional package, 2 teachers" value="<?= staff_e((string) ($k['services'] ?? '')) ?>"></label>
</div>
<label>Notes <textarea name="notes" rows="2" maxlength="1000"><?= staff_e((string) ($k['notes'] ?? '')) ?></textarea></label>
