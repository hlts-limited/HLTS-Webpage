<?php
/** One client: what they owe, their invoices and payments. */
$c = $client;
$canWrite = staff_can($session['roles'], 'invoices.write');
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
$in = $input;
ob_start();
require __DIR__ . '/part-finance-tabs.php';
?>
<section class="panel">
  <div class="panel-head">
    <div><h2><?= staff_e($c['name']) ?></h2><p class="muted small"><?= staff_e(STAFF_FIN_KINDS[$c['kind']] ?? $c['kind']) ?><?= (int) $c['active'] ? '' : ' · inactive' ?><?= $c['contact_person'] ? ' · ' . staff_e($c['contact_person']) : '' ?><?= $c['email'] ? ' · ' . staff_e($c['email']) : '' ?><?= $c['phone'] ? ' · ' . staff_e($c['phone']) : '' ?></p></div>
    <?php if ($canWrite && (int) $c['active']): ?><a class="button" href="/finance/invoices/new?client=<?= staff_e($c['id']) ?>">New invoice</a><?php endif; ?>
  </div>
  <p>Owes us <strong class="<?= $owed ? 'up' : '' ?>"><?= $money($owed) ?></strong></p>
</section>

<section class="panel flush">
  <div class="panel-head pad"><h3>Invoices</h3></div>
  <?php if (!$invoices): ?><p class="muted pad">No invoices yet.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Date</th><th>Invoice</th><th class="num">Total</th><th class="num">Still owed</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($invoices as $i): $state = $i['state']; ?>
      <tr>
        <td class="c-date" data-label="Date"><?= staff_e(date('j M Y', strtotime($i['issue_date']))) ?></td>
        <td class="c-main" data-label="Invoice"><a href="/finance/invoices/<?= staff_e($i['id']) ?>"><?= staff_e($i['number'] ?: 'Draft') ?></a> <span class="muted small">due <?= staff_e(date('j M Y', strtotime($i['due_date']))) ?></span></td>
        <td class="num c-amt" data-label="Total"><?= $money((int) $i['total_kobo']) ?></td>
        <td class="num<?= $i['status'] === 'issued' && $i['balance_kobo'] ? ' up' : ' c-hide' ?>" data-label="Still owed"><?= $i['status'] === 'issued' && $i['balance_kobo'] ? $money($i['balance_kobo']) : '<span class="muted">–</span>' ?></td>
        <td class="c-pill" data-label="Status"><?php require __DIR__ . '/part-invoice-state.php'; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<?php if ($payments): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Payments</h3></div>
  <table class="table dense cards">
    <thead><tr><th>Date</th><th>Receipt</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
      <tr>
        <td class="c-date" data-label="Date"><?= staff_e(date('j M Y', strtotime($p['paid_on']))) ?></td>
        <td class="c-main" data-label="Receipt"><a href="/finance/payments/<?= staff_e($p['id']) ?>/receipt" target="_blank" rel="noopener"><?= staff_e($p['number']) ?></a> <span class="muted small">for <?= staff_e((string) $p['invoice_number']) ?> · <?= staff_e(STAFF_FIN_METHODS[$p['method']] ?? $p['method']) ?><?= $p['status'] === 'void' ? ' · voided' : '' ?></span></td>
        <td class="num c-amt <?= $p['status'] === 'void' ? 'muted' : 'up' ?>" data-label="Amount"><?= $money((int) $p['amount_kobo']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>

<?php if ($canWrite): ?>
<details class="panel"<?= !empty($error) ? ' open' : '' ?>>
  <summary>Edit details</summary>
  <form method="post" action="/finance/clients/<?= staff_e($c['id']) ?>" class="form"><?= staff_csrf_field($session) ?>
    <?php require __DIR__ . '/part-client-fields.php'; ?>
    <label class="check"><input type="checkbox" name="inactive" value="1"<?= (isset($in['inactive']) ? !empty($in['inactive']) : !(int) ($in['active'] ?? 1)) ? ' checked' : '' ?>> No longer a client (hidden when raising invoices)</label>
    <div class="row-buttons"><button class="button" type="submit">Save</button></div>
  </form>
</details>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
