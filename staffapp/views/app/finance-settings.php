<?php
/** Finance settings. CEO changes them; others can see them. */
$s = $settings;
$canEdit = staff_can($session['roles'], 'settings.manage');
$dis = $canEdit ? '' : ' disabled';
ob_start();
require __DIR__ . '/part-finance-tabs.php';
?>
<section class="panel narrow">
  <h2>Finance settings</h2>
  <?php if (!$canEdit): ?><p class="muted small">Only the CEO can change these.</p><?php endif; ?>
  <form method="post" action="/finance/settings" class="form"><?= staff_csrf_field($session) ?>
    <h3>Where clients pay</h3>
    <p class="muted small">Shown on every invoice and pay link. Changing it tells the CEO and Finance at once, by notification and email, and asks for your password first.</p>
    <div class="form-row">
      <label>Bank <input name="bank_name" maxlength="80" value="<?= staff_e((string) $s['bank_name']) ?>"<?= $dis ?>></label>
      <label>Account number <input name="account_number" inputmode="numeric" maxlength="10" value="<?= staff_e((string) $s['account_number']) ?>"<?= $dis ?>></label>
    </div>
    <label>Account name <input name="account_name" maxlength="120" value="<?= staff_e((string) $s['account_name']) ?>"<?= $dis ?>></label>
    <h3>Invoices</h3>
    <div class="form-row">
      <label>Days to pay (default due date) <input name="due_days" inputmode="numeric" value="<?= (int) $s['due_days'] ?>"<?= $dis ?>></label>
    </div>
    <label>Footer note on invoices <input name="invoice_note" maxlength="300" value="<?= staff_e((string) $s['invoice_note']) ?>" placeholder="e.g. RC 1234567 · TIN 12345678-0001"<?= $dis ?>></label>
    <h3>Expenses and budgets</h3>
    <div class="form-row">
      <label>Claims needing the CEO, from (₦) <input name="expense_ceo" inputmode="decimal" value="<?= staff_e(number_format($s['expense_ceo_kobo'] / 100, 2, '.', '')) ?>"<?= $dis ?>></label>
      <label>Buffer on suggested budgets (%) <input name="budget_buffer" inputmode="numeric" value="<?= (int) $s['budget_buffer'] ?>"<?= $dis ?>></label>
    </div>
    <?php if ($canEdit): ?><div class="row-buttons"><button class="button" type="submit">Save settings</button></div><?php endif; ?>
  </form>
</section>
<section class="panel narrow">
  <h3>Online payments</h3>
  <p class="small"><?= [
      'live' => 'Paystack is connected (live). Clients can pay invoices online from their pay link.',
      'test' => 'Paystack is connected in test mode: no real money moves.',
      'mock' => 'Practice mode on this computer: online payments are pretended.',
      'off' => 'Paystack isn’t connected yet, so pay links show bank details only. The Paystack secret key goes in the server settings.',
  ][$mode] ?? staff_e($mode) ?></p>
  <p class="muted small">In Paystack’s dashboard the webhook address should be <span class="mono"><?= staff_e(staff_fin_base_url()) ?>/webhooks/paystack</span>, so payments are recorded even if the client closes the page.</p>
  <p class="muted small">VAT and withholding tax rates are in <a href="/accounts/settings">Accounts settings</a>.</p>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
