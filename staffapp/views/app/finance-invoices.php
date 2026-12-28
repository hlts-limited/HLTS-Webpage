<?php
/** All invoices, with filters. */
$canWrite = staff_can($session['roles'], 'invoices.write');
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
ob_start();
require __DIR__ . '/part-finance-tabs.php';
$states = ['' => 'All', 'unpaid' => 'Unpaid', 'overdue' => 'Overdue', 'paid' => 'Paid', 'draft' => 'Drafts', 'void' => 'Void'];
?>
<div class="toolbar">
  <form method="get" action="/finance/invoices" class="form inline wrap filters">
    <label>Show <select name="state" data-autosubmit><?php foreach ($states as $k => $v): ?><option value="<?= $k ?>"<?= $filters['state'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    <label>Client <select name="client" data-autosubmit><option value="">All clients</option><?php foreach ($clients as $c): ?><option value="<?= staff_e($c['id']) ?>"<?= $filters['client'] === $c['id'] ? ' selected' : '' ?>><?= staff_e($c['name']) ?></option><?php endforeach; ?></select></label>
    <label>Search <input name="q" value="<?= staff_e($filters['q']) ?>" placeholder="Number or client"></label>
    <button class="button secondary small-btn" type="submit">Filter</button>
  </form>
  <?php if ($canWrite): ?><a class="button" href="/finance/invoices/new">New invoice</a><?php endif; ?>
</div>
<section class="panel flush">
  <?php if (!$invoices): ?><p class="muted pad">No invoices<?= $filters['state'] || $filters['client'] || $filters['q'] ? ' match' : ' yet' ?>.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Date</th><th>Invoice</th><th class="opt">Due</th><th class="num">Total</th><th class="num">Still owed</th><th>Status</th></tr></thead>
    <tbody>
    <?php $sumTotal = 0; $sumOwed = 0; foreach ($invoices as $i): $state = $i['state'];
        if ($i['status'] === 'issued') { $sumTotal += (int) $i['total_kobo']; $sumOwed += $i['balance_kobo']; } ?>
      <tr>
        <td class="c-date" data-label="Date"><?= staff_e(date('j M Y', strtotime($i['issue_date']))) ?></td>
        <td class="c-main" data-label="Invoice"><a href="/finance/invoices/<?= staff_e($i['id']) ?>"><?= staff_e($i['number'] ?: 'Draft') ?></a> <span class="muted small"><?= staff_e($i['client_name']) ?></span></td>
        <td class="opt" data-label="Due"><?= staff_e(date('j M Y', strtotime($i['due_date']))) ?></td>
        <td class="num c-amt" data-label="Total"><?= $money((int) $i['total_kobo']) ?></td>
        <td class="num <?= $i['status'] === 'issued' && $i['balance_kobo'] ? 'up' : '' ?><?= $i['status'] !== 'issued' || !$i['balance_kobo'] ? ' c-hide' : '' ?>" data-label="Still owed"><?= $i['status'] === 'issued' && $i['balance_kobo'] ? $money($i['balance_kobo']) : '<span class="muted">–</span>' ?></td>
        <td class="c-pill" data-label="Status"><?php require __DIR__ . '/part-invoice-state.php'; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td colspan="3" class="strong">Issued invoices shown</td><td class="num strong"><?= $money($sumTotal) ?></td><td class="num strong up"><?= $money($sumOwed) ?></td><td></td></tr></tfoot>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
