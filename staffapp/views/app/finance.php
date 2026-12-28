<?php
/** Finance overview. */
$canWrite = staff_can($session['roles'], 'invoices.write');
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
ob_start();
require __DIR__ . '/part-finance-tabs.php';
?>
<div class="toolbar">
  <p class="muted small">Amounts in naira. Invoices, receipts and paid expenses post to the books by themselves.</p>
  <?php if ($canWrite): ?><a class="button" href="/finance/invoices/new">New invoice</a><?php endif; ?>
</div>

<?php if ($o['overdue_count'] || $o['drafts'] || $o['claims_waiting'] || $o['claims_to_pay'] || (!$o['last_month_closed'] && staff_can($session['roles'], 'accounts.manage')) || (!$settings['account_number'] && staff_can($session['roles'], 'settings.manage'))): ?>
<div class="tasks">
  <?php if ($o['overdue_count']): ?><a class="task" href="/finance/invoices?state=overdue"><strong><?= $o['overdue_count'] ?></strong> overdue invoice<?= $o['overdue_count'] === 1 ? '' : 's' ?> (<?= $money($o['overdue']) ?>)</a><?php endif; ?>
  <?php if ($o['drafts']): ?><a class="task" href="/finance/invoices?state=draft"><strong><?= $o['drafts'] ?></strong> draft invoice<?= $o['drafts'] === 1 ? '' : 's' ?> not issued</a><?php endif; ?>
  <?php if ($o['claims_waiting']): ?><a class="task" href="/finance/expenses?status=pending"><strong><?= $o['claims_waiting'] ?></strong> expense claim<?= $o['claims_waiting'] === 1 ? '' : 's' ?> to decide</a><?php endif; ?>
  <?php if ($o['claims_to_pay']): ?><a class="task" href="/finance/expenses?status=approved"><strong><?= $o['claims_to_pay'] ?></strong> approved claim<?= $o['claims_to_pay'] === 1 ? '' : 's' ?> to pay</a><?php endif; ?>
  <?php if (!$o['last_month_closed'] && staff_can($session['roles'], 'accounts.manage')): ?><a class="task" href="/accounts/months"><strong><?= staff_e(date('F', strtotime($o['last_month'] . '-01'))) ?></strong> isn’t closed in the books yet</a><?php endif; ?>
  <?php if (!$settings['account_number'] && staff_can($session['roles'], 'settings.manage')): ?><a class="task" href="/finance/settings"><strong>Bank details</strong> for invoices not set</a><?php endif; ?>
</div>
<?php endif; ?>

<div class="stat-grid">
  <section class="panel stat"><h3>Bank and cash</h3><p class="stat-num <?= staff_acct_tone($o['cash']) ?>"><?= $money($o['cash']) ?></p><p class="muted small">All bank, cash and Paystack accounts</p></section>
  <section class="panel stat"><h3>Owed to us</h3><p class="stat-num up"><?= $money($o['owed']) ?></p><p class="muted small"><?= $o['overdue'] ? $money($o['overdue']) . ' overdue · ' : '' ?><a href="/finance/owed">By client</a></p></section>
  <section class="panel stat"><h3>We owe</h3><p class="stat-num <?= $o['we_owe'] ? 'down' : '' ?>"><?= $money($o['we_owe']) ?></p><p class="muted small">Suppliers, salaries, tax and statutory</p></section>
  <section class="panel stat"><h3>Profit this month</h3><p class="stat-num <?= staff_acct_tone($o['profit']) ?>"><?= $money($o['profit']) ?></p><p class="muted small"><span class="up"><?= $money($o['income']) ?></span> in · <span class="down"><?= $money($o['expense']) ?></span> out</p></section>
</div>

<?php $b = $budget; if ($b['plan'] && $b['plan']['status'] === 'approved' && $b['totals']['budget'] > 0): $pct = (int) round($b['totals']['spent'] * 100 / $b['totals']['budget']); ?>
<section class="panel">
  <div class="panel-head"><h3><?= staff_e(staff_budget_label($b['period'])) ?> budget</h3><a class="small" href="/finance/budget">Details</a></div>
  <p><strong><?= $pct ?>%</strong> used: <?= $money($b['totals']['spent']) ?> of <?= $money($b['totals']['budget']) ?> <span class="muted small">· likely month end <?= $money($b['totals']['forecast']) ?></span></p>
  <?php $over = array_filter($b['lines'], fn ($l) => $l['pct'] !== null && $l['pct'] >= STAFF_BUDGET_WARN); if ($over): ?>
  <p class="small"><?php foreach ($over as $l): ?><span class="chip <?= $l['pct'] >= 100 ? 'bad' : 'warn' ?>"><?= staff_e($l['account']['name']) ?> <?= $l['pct'] ?>%</span> <?php endforeach; ?></p>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="panel flush">
  <div class="panel-head pad"><h3>Overdue invoices</h3><a class="small" href="/finance/invoices?state=overdue">All</a></div>
  <?php if (!$overdueList): ?><p class="muted pad">Nothing overdue.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Invoice</th><th>Due</th><th class="num">Still owed</th></tr></thead>
    <tbody>
    <?php foreach ($overdueList as $i): ?>
      <tr>
        <td class="c-main" data-label="Invoice"><a href="/finance/invoices/<?= staff_e($i['id']) ?>"><?= staff_e($i['number']) ?></a> <span class="muted small"><?= staff_e($i['client_name']) ?></span></td>
        <td class="c-date" data-label="Due"><?= staff_e(date('j M Y', strtotime($i['due_date']))) ?></td>
        <td class="num c-amt up" data-label="Still owed"><?= $money($i['balance_kobo']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<section class="panel flush">
  <div class="panel-head pad"><h3>Latest payments received</h3><a class="small" href="/finance/invoices?state=paid">Paid invoices</a></div>
  <?php if (!$recent): ?><p class="muted pad">No payments recorded yet.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Date</th><th>From</th><th class="opt">How</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $p): ?>
      <tr>
        <td class="c-date" data-label="Date"><?= staff_e(date('j M Y', strtotime($p['paid_on']))) ?></td>
        <td class="c-main" data-label="From"><a href="/finance/invoices/<?= staff_e($p['invoice_id']) ?>"><?= staff_e($p['client_name']) ?></a> <span class="muted small"><?= staff_e($p['number'] . ' · ' . ($p['invoice_number'] ?? '')) ?></span></td>
        <td class="opt" data-label="How"><?= staff_e(STAFF_FIN_METHODS[$p['method']] ?? $p['method']) ?></td>
        <td class="num c-amt <?= $p['status'] === 'void' ? 'muted' : 'up' ?>" data-label="Amount"><?= $p['status'] === 'void' ? '<s>' . $money((int) $p['amount_kobo']) . '</s>' : $money((int) $p['amount_kobo']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
