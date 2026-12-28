<?php
/** One invoice: lines, actions, payments. */
$inv = $invoice;
$canWrite = staff_can($session['roles'], 'invoices.write');
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
$state = $inv['state'];
$pin = $payInput ?? [];
ob_start();
require __DIR__ . '/part-finance-tabs.php';
?>
<section class="panel">
  <div class="panel-head">
    <div>
      <h2><?= staff_e($inv['number'] ?: 'Draft invoice') ?> <?php require __DIR__ . '/part-invoice-state.php'; ?></h2>
      <p class="muted small"><a href="/finance/clients/<?= staff_e($inv['client_id']) ?>"><?= staff_e($inv['client_name']) ?></a> · dated <?= staff_e(date('j M Y', strtotime($inv['issue_date']))) ?> · due <?= staff_e(date('j M Y', strtotime($inv['due_date']))) ?></p>
    </div>
    <a class="button secondary small-btn" href="/finance/invoices/<?= staff_e($inv['id']) ?>/pdf" target="_blank" rel="noopener">PDF</a>
  </div>
  <table class="table dense cards">
    <thead><tr><th>Description</th><th class="num opt">Qty</th><th class="num opt">Unit price</th><th class="opt">Income</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($inv['lines'] as $l): ?>
      <tr>
        <td class="c-main" data-label="Description"><?= staff_e($l['description']) ?></td>
        <td class="num opt" data-label="Qty"><?= (int) $l['quantity'] ?></td>
        <td class="num opt" data-label="Unit price"><?= $money((int) $l['unit_kobo']) ?></td>
        <td class="opt" data-label="Income"><span class="muted small"><?= staff_e((string) $l['account_name']) ?></span></td>
        <td class="num c-amt" data-label="Amount"><?= $money((int) $l['amount_kobo']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <dl class="totals">
    <dt>Subtotal</dt><dd class="num"><?= $money((int) $inv['subtotal_kobo']) ?></dd>
    <?php if ((int) $inv['vat_kobo']): ?><dt>VAT <?= staff_e(rtrim(rtrim(number_format($inv['vat_bp'] / 100, 2), '0'), '.')) ?>%</dt><dd class="num"><?= $money((int) $inv['vat_kobo']) ?></dd><?php endif; ?>
    <dt class="strong">Total</dt><dd class="num strong"><?= $money((int) $inv['total_kobo']) ?></dd>
    <?php if ($inv['status'] === 'issued'): ?>
    <dt>Paid or settled</dt><dd class="num"><?= $money((int) $inv['paid_kobo']) ?></dd>
    <dt class="strong">Still owed</dt><dd class="num strong <?= $inv['balance_kobo'] ? 'up' : '' ?>"><?= $money($inv['balance_kobo']) ?></dd>
    <?php endif; ?>
  </dl>
  <?php if ($inv['notes']): ?><p class="small"><?= nl2br(staff_e($inv['notes'])) ?></p><?php endif; ?>
  <?php if ($inv['status'] === 'void'): ?><p class="alert">Voided by <?= staff_e($names[$inv['voided_by']] ?? 'someone') ?> on <?= staff_e(staff_when($inv['voided_at'])) ?>: <?= staff_e((string) $inv['void_reason']) ?></p><?php endif; ?>
  <p class="muted small">
    Raised by <?= staff_e($names[$inv['created_by']] ?? '–') ?><?= $inv['issued_by'] ? ', issued by ' . staff_e($names[$inv['issued_by']] ?? '–') : '' ?><?= $inv['sent_at'] ? ' · sent ' . staff_e(staff_when($inv['sent_at'])) : '' ?>
    <?php foreach ($entries as $e): ?> · <a href="/accounts/journals/<?= (int) $e['id'] ?>"><?= staff_e($e['number']) ?></a><?php endforeach; ?>
  </p>

  <?php if ($canWrite && $inv['status'] === 'draft'): ?>
  <div class="row-buttons">
    <form method="post" action="/finance/invoices/<?= staff_e($inv['id']) ?>/issue" data-confirm="Issue this invoice? It gets the next number and goes into the books. After this it can only be voided, not changed."><?= staff_csrf_field($session) ?><button class="button" type="submit">Issue invoice</button></form>
    <a class="button secondary" href="/finance/invoices/<?= staff_e($inv['id']) ?>/edit">Edit</a>
    <form method="post" action="/finance/invoices/<?= staff_e($inv['id']) ?>/delete" data-confirm="Delete this draft?"><?= staff_csrf_field($session) ?><button class="link" type="submit">Delete draft</button></form>
  </div>
  <?php endif; ?>
</section>

<?php if ($inv['status'] === 'issued' && $canWrite): ?>
<section class="panel" id="share">
  <h3>Send to the client</h3>
  <?php if (!$settings['account_number']): ?><p class="alert small">The bank account clients pay into isn’t set yet, so the invoice only shows the online option. The CEO sets it in <a href="/finance/settings">Finance settings</a>.</p><?php endif; ?>
  <div class="two-col">
    <form method="post" action="/finance/invoices/<?= staff_e($inv['id']) ?>/send" class="form"><?= staff_csrf_field($session) ?>
      <label>Email to <input type="email" name="to" placeholder="<?= staff_e((string) ($inv['client_email'] ?: 'name@school.com')) ?>" value=""></label>
      <p class="muted small">Leave blank to use the client’s address<?= $inv['client_email'] ? ' (' . staff_e($inv['client_email']) . ')' : ' (none saved)' ?>. The email has the pay link; the PDF is on that page.</p>
      <button class="button secondary small-btn" type="submit">Email invoice</button>
    </form>
    <div>
      <?php if ($payUrl): ?>
        <label>Pay link <input readonly value="<?= staff_e($payUrl) ?>" data-copy-source></label>
        <p class="row-buttons"><button type="button" class="button secondary small-btn" data-copy>Copy link</button><a class="small" href="<?= staff_e($payUrl) ?>" target="_blank" rel="noopener">Open</a></p>
        <p class="muted small">Works without signing in, and shows only this invoice. It stops working <?= STAFF_FIN_LINK_DAYS ?> days after the invoice is paid or voided.<?= $paystackMode === 'off' ? ' Online payment needs the Paystack key on the server; until then the page shows bank details only.' : '' ?></p>
      <?php else: ?>
        <form method="post" action="/finance/invoices/<?= staff_e($inv['id']) ?>/link"><?= staff_csrf_field($session) ?><button class="button secondary small-btn" type="submit">Get pay link (for WhatsApp)</button></form>
      <?php endif; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<?php if ($inv['status'] === 'issued' || $inv['payments']): ?>
<section class="panel flush" id="payments">
  <div class="panel-head pad"><h3>Payments</h3></div>
  <?php if (!$inv['payments']): ?><p class="muted pad">Nothing received yet.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Date</th><th>Receipt</th><th class="opt">Into</th><th class="num opt">Tax withheld</th><th class="num">Received</th><th class="opt"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($inv['payments'] as $p): $void = $p['status'] === 'void'; ?>
      <tr>
        <td class="c-date" data-label="Date"><?= staff_e(date('j M Y', strtotime($p['paid_on']))) ?></td>
        <td class="c-main" data-label="Receipt"><a href="/finance/payments/<?= staff_e($p['id']) ?>/receipt" target="_blank" rel="noopener"><?= staff_e($p['number']) ?></a>
          <span class="muted small"><?= staff_e(STAFF_FIN_METHODS[$p['method']] ?? $p['method']) ?><?= $p['reference'] ? ' · ' . staff_e($p['reference']) : '' ?><?= (int) $p['fee_kobo'] ? ' · fee ' . $money((int) $p['fee_kobo']) : '' ?><?= (int) $p['excess_kobo'] ? ' · ' . $money((int) $p['excess_kobo']) . ' above the balance, held as paid in advance' : '' ?><?= $void ? ' · voided: ' . staff_e((string) $p['void_reason']) : '' ?></span></td>
        <td class="opt" data-label="Into"><?= staff_e((string) $p['account_name']) ?></td>
        <td class="num opt<?= (int) $p['wht_kobo'] ? '' : ' c-hide' ?>" data-label="Tax withheld"><?= (int) $p['wht_kobo'] ? $money((int) $p['wht_kobo']) : '<span class="muted">–</span>' ?></td>
        <td class="num c-amt <?= $void ? 'muted' : 'up' ?>" data-label="Received"><?= $void ? '<s>' . $money((int) $p['amount_kobo']) . '</s>' : $money((int) $p['amount_kobo']) ?></td>
        <td class="opt c-block" data-label="Actions">
          <?php if (!$void && $canWrite): ?>
          <details><summary class="small">Void</summary>
            <form method="post" action="/finance/payments/<?= staff_e($p['id']) ?>/void" class="form inline wrap" data-confirm="Void this payment? The invoice will owe this amount again."><?= staff_csrf_field($session) ?><input name="reason" required minlength="5" maxlength="300" placeholder="Why" aria-label="Why it’s being voided"><button class="link small" type="submit">Void payment</button></form>
          </details>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <?php if ($canWrite && $inv['status'] === 'issued' && $inv['balance_kobo'] > 0): ?>
  <details class="pad"<?= $pin ? ' open' : '' ?>>
    <summary>Record a payment</summary>
    <form method="post" action="/finance/invoices/<?= staff_e($inv['id']) ?>/payments" class="form"><?= staff_csrf_field($session) ?>
      <div class="form-row">
        <label>Amount received (₦) <input name="amount" required inputmode="decimal" value="<?= staff_e((string) ($pin['amount'] ?? number_format($inv['balance_kobo'] / 100, 2, '.', ''))) ?>"></label>
        <label>Tax withheld (₦) <input name="wht" inputmode="decimal" value="<?= staff_e((string) ($pin['wht'] ?? '')) ?>" placeholder="0"></label>
        <label>Date received <input type="date" name="date" required value="<?= staff_e((string) ($pin['date'] ?? date('Y-m-d'))) ?>" max="<?= date('Y-m-d') ?>"></label>
      </div>
      <div class="form-row">
        <label>How <select name="method"><?php foreach (STAFF_FIN_METHODS as $k => $v): if ($k === 'paystack') continue; ?><option value="<?= $k ?>"<?= ($pin['method'] ?? 'transfer') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
        <label>Into <select name="account"><?php foreach ($bankAccounts as $b): ?><option value="<?= staff_e($b['id']) ?>"<?= ($pin['account'] ?? '') === $b['id'] ? ' selected' : '' ?>><?= staff_e($b['name']) ?></option><?php endforeach; ?></select></label>
        <label class="grow">Bank reference <input name="reference" maxlength="100" value="<?= staff_e((string) ($pin['reference'] ?? '')) ?>"></label>
      </div>
      <p class="muted small">If the school deducted withholding tax (usually <?= staff_e((string) $whtRate) ?>%) and gave you a credit note, put it under tax withheld: it settles that part of the invoice. Online payments record themselves.</p>
      <div class="row-buttons"><button class="button" type="submit">Record payment</button></div>
    </form>
  </details>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($canWrite && $inv['status'] === 'issued'): ?>
<details class="panel">
  <summary>Void this invoice</summary>
  <p class="muted small">For an invoice raised in error. Its entry is reversed and it stays on record as void. Payments on it must be voided first.</p>
  <form method="post" action="/finance/invoices/<?= staff_e($inv['id']) ?>/void" class="form inline wrap" data-confirm="Void this invoice? This can’t be undone."><?= staff_csrf_field($session) ?>
    <input name="reason" required minlength="5" maxlength="300" placeholder="Why it’s being voided" aria-label="Why it’s being voided">
    <button class="button secondary small-btn" type="submit">Void invoice</button>
  </form>
</details>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
