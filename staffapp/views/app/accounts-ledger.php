<?php
/** General ledger for one account. */
$q = 'account=' . rawurlencode($accountId) . '&from=' . $from . '&to=' . $to;
ob_start();
require __DIR__ . '/part-acct-tabs.php';
?>
<form method="get" action="/accounts/ledger" class="filters toolbar" role="search">
  <label class="visually-hidden" for="account">Account</label>
  <select id="account" name="account" required>
    <option value="">Choose an account</option>
    <?php foreach (STAFF_ACCT_TYPES as $type => $label): ?><optgroup label="<?= staff_e($label) ?>">
      <?php foreach ($accounts as $a): if ($a['type'] !== $type) { continue; } ?><option value="<?= staff_e($a['id']) ?>"<?= $a['id'] === $accountId ? ' selected' : '' ?>><?= staff_e($a['code'] . ' ' . $a['name']) ?></option><?php endforeach; ?>
    </optgroup><?php endforeach; ?>
  </select>
  <label class="date-field"><span>From</span><input type="date" name="from" value="<?= staff_e($from) ?>"></label>
  <label class="date-field"><span>To</span><input type="date" name="to" value="<?= staff_e($to) ?>"></label>
  <button class="button secondary" type="submit">Show</button>
</form>
<?php $atype = $data ? $data['account']['type'] : 'asset'; if (!$data): ?>
  <p class="muted">Choose an account to see its entries.</p>
<?php else: ?>
<section class="panel flush">
  <div class="panel-head pad"><h3><?= staff_e($data['account']['code'] . ' ' . $data['account']['name']) ?></h3><span class="muted small"><?= staff_e(date('j M Y', strtotime($from))) ?> to <?= staff_e(date('j M Y', strtotime($to))) ?></span></div>
  <table class="table dense cards">
    <thead><tr><th>Date</th><th>Details</th><th class="num opt">Debit</th><th class="num opt">Credit</th><th class="num">Balance</th></tr></thead>
    <tbody>
      <tr class="muted"><td></td><td class="c-main c-top" data-label="Details">Brought forward</td><td class="opt"></td><td class="opt"></td><td class="num c-amt <?= staff_acct_balance_tone($atype, $data['opening']) ?>" data-label="Balance"><?= staff_e(staff_acct_fmt($data['opening'])) ?></td></tr>
      <?php foreach ($data['rows'] as $r): ?>
      <tr>
        <td class="nowrap c-date" data-label="Date"><?= staff_e(date('j M Y', strtotime($r['entry_date']))) ?></td>
        <td class="c-main" data-label="Details"><a href="/accounts/journals/<?= (int) $r['entry_id'] ?>" class="mono small"><?= staff_e($r['number']) ?></a> <?= staff_e($r['description'] ?: $r['memo']) ?>
          <div class="compact-only c-pill small mono <?= (int) $r['debit_kobo'] ? staff_acct_side_tone($atype, 'debit', (int) $r['debit_kobo']) : staff_acct_side_tone($atype, 'credit', (int) $r['credit_kobo']) ?>"><?= (int) $r['debit_kobo'] ? 'Dr ' . staff_e(staff_acct_fmt((int) $r['debit_kobo'])) : 'Cr ' . staff_e(staff_acct_fmt((int) $r['credit_kobo'])) ?></div></td>
        <td class="num opt c-hide <?= staff_acct_side_tone($atype, 'debit', (int) $r['debit_kobo']) ?>" data-label="Debit"><?= staff_e(staff_acct_fmt((int) $r['debit_kobo'], true)) ?></td>
        <td class="num opt c-hide <?= staff_acct_side_tone($atype, 'credit', (int) $r['credit_kobo']) ?>" data-label="Credit"><?= staff_e(staff_acct_fmt((int) $r['credit_kobo'], true)) ?></td>
        <td class="num c-amt <?= staff_acct_balance_tone($atype, $r['balance']) ?>" data-label="Balance"><?= staff_e(staff_acct_fmt($r['balance'])) ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td></td><td class="strong">Totals and closing balance</td><td class="num opt strong"><?= staff_e(staff_acct_fmt($data['debits'])) ?></td><td class="num opt strong"><?= staff_e(staff_acct_fmt($data['credits'])) ?></td><td class="num strong"><?= staff_e(staff_acct_fmt($data['closing'])) ?></td></tr></tfoot>
  </table>
</section>
<p class="muted small export-links">Download: <a href="/accounts/ledger?<?= staff_e($q) ?>&amp;export=xlsx">Excel</a> · <a href="/accounts/ledger?<?= staff_e($q) ?>&amp;export=csv">CSV</a></p>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
