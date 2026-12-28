<?php
/** The client's view of one invoice, with ways to pay. No sign-in. */
$inv = $invoice;
$s = $settings;
$m = fn (int $k) => staff_e(staff_naira($k, true));
$open = $inv['status'] === 'issued' && $inv['balance_kobo'] > 0;
$title = 'Invoice ' . $inv['number'];
ob_start();
?>
<div class="pay-head">
  <div>
    <h1>Invoice <?= staff_e($inv['number']) ?></h1>
    <p class="muted small">To <?= staff_e($inv['client_name']) ?> · dated <?= staff_e(date('j M Y', strtotime($inv['issue_date']))) ?> · due <?= staff_e(date('j M Y', strtotime($inv['due_date']))) ?></p>
  </div>
  <a class="button secondary small-btn" href="/pay/<?= staff_e($token) ?>/pdf" target="_blank" rel="noopener">Download PDF</a>
</div>

<?php if (!empty($paid)): ?><p class="notice" role="status">Thank you. We received your payment of <?= $m((int) $paid) ?>. A receipt is on its way from Paystack.</p><?php endif; ?>
<?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
<?php if ($inv['status'] === 'void'): ?><p class="alert">This invoice was cancelled. Nothing is due on it.</p><?php endif; ?>

<table class="table dense">
  <thead><tr><th>Description</th><th class="num">Amount</th></tr></thead>
  <tbody>
  <?php foreach ($inv['lines'] as $l): ?>
    <tr><td><?= staff_e($l['description']) ?><?= (int) $l['quantity'] > 1 ? ' <span class="muted small">' . (int) $l['quantity'] . ' × ' . $m((int) $l['unit_kobo']) . '</span>' : '' ?></td><td class="num"><?= $m((int) $l['amount_kobo']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
  <tfoot>
    <?php if ((int) $inv['vat_kobo']): ?><tr><td>VAT</td><td class="num"><?= $m((int) $inv['vat_kobo']) ?></td></tr><?php endif; ?>
    <tr><td class="strong">Total</td><td class="num strong"><?= $m((int) $inv['total_kobo']) ?></td></tr>
    <?php if ((int) $inv['paid_kobo']): ?><tr><td>Paid</td><td class="num"><?= $m((int) $inv['paid_kobo']) ?></td></tr><?php endif; ?>
    <tr><td class="strong">Balance due</td><td class="num strong"><?= $m($inv['status'] === 'void' ? 0 : $inv['balance_kobo']) ?></td></tr>
  </tfoot>
</table>

<?php if ($open): ?>
<div class="two-col pay-ways">
  <?php if ($mode !== 'off'): ?>
  <section>
    <h2>Pay online</h2>
    <p class="muted small">Card, bank transfer or USSD through Paystack. You’ll come back here when it’s done.</p>
    <form method="post" action="/pay/<?= staff_e($token) ?>/checkout" class="form">
      <label>Your email (for the receipt) <input type="email" name="email" required maxlength="191" value="<?= staff_e((string) ($email ?? $inv['client_email'] ?? '')) ?>"></label>
      <button class="button" type="submit">Pay <?= $m($inv['balance_kobo']) ?></button>
      <?php if ($mode === 'mock'): ?><p class="muted small">Practice mode: no real payment is made.</p><?php elseif ($mode === 'test'): ?><p class="muted small">Test mode: no real money moves.</p><?php endif; ?>
    </form>
  </section>
  <?php endif; ?>
  <?php if ($s['account_number']): ?>
  <section>
    <h2>Pay by bank transfer</h2>
    <dl class="facts">
      <dt>Bank</dt><dd><?= staff_e($s['bank_name']) ?></dd>
      <dt>Account name</dt><dd><?= staff_e($s['account_name']) ?></dd>
      <dt>Account number</dt><dd class="mono strong"><?= staff_e($s['account_number']) ?></dd>
      <dt>Reference</dt><dd class="mono strong"><?= staff_e($inv['number']) ?></dd>
    </dl>
    <p class="muted small">Please use the invoice number as the reference so we can match your payment.</p>
  </section>
  <?php endif; ?>
</div>
<?php elseif ($inv['status'] === 'issued'): ?>
<p class="notice">This invoice is paid in full. Thank you.</p>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/pay-layout.php';
