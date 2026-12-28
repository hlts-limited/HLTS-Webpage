<?php
/** New or draft invoice. */
$in = $input;
$rowsIn = max(1, count((array) ($in['description'] ?? [])));
$accOptions = function (string $selected) use ($income): string {
    $html = '';
    foreach ($income as $a) {
        $sel = $a['id'] === $selected || ($selected === '' && $a['system_key'] === 'income_schools');
        $html .= '<option value="' . staff_e($a['id']) . '"' . ($sel ? ' selected' : '') . '>' . staff_e($a['name']) . '</option>';
    }
    return $html;
};
ob_start();
require __DIR__ . '/part-finance-tabs.php';
?>
<section class="panel">
  <h2><?= $invoice ? 'Edit draft invoice' : 'New invoice' ?></h2>
  <p class="muted small">Saved as a draft first. A draft has no number and isn’t in the books until you issue it.</p>
  <?php if (!$clients): ?>
    <p class="alert">Add the client first. <a href="/clients/new?invoice=1">New client</a></p>
  <?php else: ?>
  <form method="post" action="<?= $invoice ? '/finance/invoices/' . staff_e($invoice['id']) . '/edit' : '/finance/invoices/new' ?>" class="form" data-invoice data-vat-rate="<?= staff_e((string) $vatRate) ?>">
    <?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label class="grow">Client <select name="client_id" required><option value="">Choose…</option><?php foreach ($clients as $c): ?><option value="<?= staff_e($c['id']) ?>"<?= ($in['client_id'] ?? '') === $c['id'] ? ' selected' : '' ?>><?= staff_e($c['name']) ?></option><?php endforeach; ?></select></label>
      <label>Invoice date <input type="date" name="issue_date" required value="<?= staff_e((string) ($in['issue_date'] ?? '')) ?>"></label>
      <label>Due date <input type="date" name="due_date" required value="<?= staff_e((string) ($in['due_date'] ?? '')) ?>"></label>
    </div>
    <p class="small"><a href="/clients/new?invoice=1">New client</a></p>
    <table class="table lines inv-lines">
      <thead><tr><th>Description</th><th class="num">Qty</th><th class="num">Unit price (₦)</th><th>Income</th><th class="num">Amount</th><th><span class="visually-hidden">Remove</span></th></tr></thead>
      <tbody data-lines>
      <?php for ($i = 0; $i < $rowsIn; $i++): ?>
        <tr>
          <td><input name="description[]" maxlength="200" aria-label="Description" placeholder="e.g. Coding club, 2nd term 2027" value="<?= staff_e((string) ($in['description'][$i] ?? '')) ?>"></td>
          <td><input name="quantity[]" inputmode="numeric" class="num tiny" aria-label="Quantity" placeholder="Qty" title="Quantity" value="<?= staff_e((string) ($in['quantity'][$i] ?? '1')) ?>"></td>
          <td><input name="unit[]" inputmode="decimal" class="num" aria-label="Unit price" placeholder="Unit price (₦)" value="<?= staff_e((string) ($in['unit'][$i] ?? '')) ?>"></td>
          <td class="inv-acc"><select name="account[]" aria-label="Income account"><?= $accOptions((string) ($in['account'][$i] ?? '')) ?></select></td>
          <td class="num" data-line-amount>0.00</td>
          <td><button type="button" class="icon-btn" data-remove-line aria-label="Remove line">×</button></td>
        </tr>
      <?php endfor; ?>
      </tbody>
      <tfoot>
        <tr><td colspan="4"><button type="button" class="link" data-add-line>Add a line</button></td><td class="num" data-sub>0.00</td><td></td></tr>
        <tr><td colspan="4"><label class="check"><input type="checkbox" name="vat" value="1"<?= !empty($in['vat']) ? ' checked' : '' ?>> Add VAT at <?= staff_e((string) $vatRate) ?>%</label></td><td class="num" data-vat>0.00</td><td></td></tr>
        <tr><td colspan="4" class="strong">Total</td><td class="num strong" data-grand>0.00</td><td></td></tr>
      </tfoot>
    </table>
    <label>Note on the invoice <span class="muted small">(optional)</span><textarea name="notes" rows="2" maxlength="500"><?= staff_e((string) ($in['notes'] ?? '')) ?></textarea></label>
    <div class="row-buttons"><button class="button" type="submit">Save draft</button><a href="<?= $invoice ? '/finance/invoices/' . staff_e($invoice['id']) : '/finance/invoices' ?>">Cancel</a></div>
  </form>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
