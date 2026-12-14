<?php
/** Accounting settings (tax and controls). */
ob_start();
require __DIR__ . '/part-acct-tabs.php';
?>
<section class="panel narrow">
  <h2>Accounting settings</h2>
  <?php if (empty($settings['confirmed'])): ?><p class="alert">These are suggested defaults. Ask your accountant to check each one, then save.</p><?php endif; ?>
  <form method="post" action="/accounts/settings" class="form">
    <?= staff_csrf_field($session) ?>
    <label>Books start on <span class="muted small">(the 1st of a month; fixed once entries are posted)</span>
      <input type="date" name="start_date" required value="<?= staff_e($settings['start_date']) ?>"<?= $locked ? ' readonly' : '' ?>></label>
    <label>Financial year starts in
      <select name="year_start_month"><?php for ($m = 1; $m <= 12; $m++): ?><option value="<?= $m ?>"<?= (int) $settings['year_start_month'] === $m ? ' selected' : '' ?>><?= date('F', mktime(0, 0, 0, $m, 1)) ?></option><?php endfor; ?></select></label>
    <div class="form-row">
      <label>VAT rate (%) <input name="vat_rate" required inputmode="decimal" value="<?= staff_e((string) $settings['vat_rate']) ?>"></label>
      <label>Withholding tax on our fees (%) <input name="wht_rate" required inputmode="decimal" value="<?= staff_e((string) $settings['wht_rate']) ?>"></label>
    </div>
    <p class="muted small">Some education services may be VAT-exempt. Whether each service is taxable is set per service when invoices arrive (Clients stage).</p>
    <label>Journals that need a second person to approve, from (₦)
      <input name="approval" required inputmode="decimal" value="<?= staff_e(number_format($settings['approval_kobo'] / 100, 2, '.', ',')) ?>"></label>
    <fieldset>
      <legend>Lateness and fines taken from pay</legend>
      <label class="check"><input type="radio" name="deductions_to" value="reduce_salary"<?= $settings['deductions_to'] === 'reduce_salary' ? ' checked' : '' ?>> Reduce the salary cost</label>
      <label class="check"><input type="radio" name="deductions_to" value="other_income"<?= $settings['deductions_to'] === 'other_income' ? ' checked' : '' ?>> Count as other income</label>
    </fieldset>
    <div class="row-buttons"><button class="button" type="submit">Save settings</button></div>
  </form>
</section>
<section class="panel narrow">
  <h3>Opening balances</h3>
  <p class="muted small">The balances brought forward from 2026.</p>
  <a class="button secondary" href="/accounts/opening">Enter opening balances</a>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
