<?php
/** A manual journal. */
$rowsIn = max(2, count((array) ($input['account'] ?? [])));
$options = function (string $selected) use ($accounts): string {
    $html = '<option value="">Choose account</option>';
    foreach (STAFF_ACCT_TYPES as $type => $label) {
        $html .= '<optgroup label="' . staff_e($label) . '">';
        foreach ($accounts as $a) {
            if ($a['type'] === $type) {
                $html .= '<option value="' . staff_e($a['id']) . '"' . ($a['id'] === $selected ? ' selected' : '') . '>' . staff_e($a['code'] . ' ' . $a['name']) . '</option>';
            }
        }
        $html .= '</optgroup>';
    }
    return $html;
};
ob_start();
require __DIR__ . '/part-acct-tabs.php';
?>
<section class="panel">
  <h2>New journal</h2>
  <p class="muted small">For corrections, accruals and anything no other page posts. Journals of <?= staff_e(staff_naira((int) $settings['approval_kobo'])) ?> or more wait for a second person to approve them.</p>
  <form method="post" action="/accounts/journals/new" class="form" enctype="multipart/form-data" data-journal>
    <?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label>Date <input type="date" name="date" required value="<?= staff_e((string) ($input['date'] ?? '')) ?>" min="<?= staff_e($settings['start_date']) ?>"></label>
      <label class="grow">What it’s for <input name="memo" required maxlength="300" value="<?= staff_e((string) ($input['memo'] ?? '')) ?>" placeholder="e.g. Accrue December internet bill"></label>
    </div>
    <table class="table lines">
      <thead><tr><th>Account</th><th class="num">Debit</th><th class="num">Credit</th><th class="opt-wide">Line note</th><th><span class="visually-hidden">Remove</span></th></tr></thead>
      <tbody data-lines>
      <?php for ($i = 0; $i < $rowsIn; $i++): ?>
        <tr>
          <td><select name="account[]" aria-label="Account"><?= $options((string) ($input['account'][$i] ?? '')) ?></select></td>
          <td><input name="debit[]" inputmode="decimal" class="num" aria-label="Debit" placeholder="Debit" value="<?= staff_e((string) ($input['debit'][$i] ?? '')) ?>"></td>
          <td><input name="credit[]" inputmode="decimal" class="num" aria-label="Credit" placeholder="Credit" value="<?= staff_e((string) ($input['credit'][$i] ?? '')) ?>"></td>
          <td class="opt-wide"><input name="line_note[]" maxlength="300" aria-label="Line note" value="<?= staff_e((string) ($input['line_note'][$i] ?? '')) ?>"></td>
          <td><button type="button" class="icon-btn" data-remove-line aria-label="Remove line">×</button></td>
        </tr>
      <?php endfor; ?>
      </tbody>
      <tfoot><tr><td><button type="button" class="link" data-add-line>Add a line</button></td><td class="num strong" data-total="debit">0.00</td><td class="num strong" data-total="credit">0.00</td><td colspan="2" class="small" data-balance-note></td></tr></tfoot>
    </table>
    <label>Supporting documents <span class="muted small">(optional, up to 5: PDF, photos, Excel or CSV)</span><input type="file" name="files[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.xlsx,.csv"></label>
    <div class="row-buttons"><button class="button" type="submit">Post journal</button><a href="/accounts/journals">Cancel</a></div>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
