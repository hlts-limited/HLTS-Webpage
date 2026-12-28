<?php
/** Money owed to us, by client and by how late. */
$money = fn (int $k) => $k ? staff_e(staff_acct_fmt($k)) : '<span class="muted">–</span>';
$q = $kind ? '&kind=' . rawurlencode($kind) : '';
ob_start();
require __DIR__ . '/part-finance-tabs.php';
?>
<div class="toolbar">
  <form method="get" action="/finance/owed" class="form inline filters">
    <label>Type <select name="kind" data-autosubmit><option value="">All clients</option><?php foreach (STAFF_FIN_KINDS as $k => $v): ?><option value="<?= $k ?>"<?= $kind === $k ? ' selected' : '' ?>><?= $v ?>s</option><?php endforeach; ?></select></label>
  </form>
  <p class="export-links small">Download: <a href="/finance/owed?format=xlsx<?= $q ?>">Excel</a> · <a href="/finance/owed?format=csv<?= $q ?>">CSV</a></p>
</div>
<p class="muted small">Unpaid issued invoices as at <?= staff_e(date('j M Y', strtotime($aged['as_of']))) ?>, grouped by how long past the due date they are.</p>
<div class="stat-grid">
  <section class="panel stat"><h3>Owed to us</h3><p class="stat-num up"><?= $money($aged['totals']['total']) ?></p></section>
  <section class="panel stat"><h3>Not yet due</h3><p class="stat-num"><?= $money($aged['totals']['current']) ?></p></section>
  <section class="panel stat"><h3>Overdue</h3><p class="stat-num<?= $aged['totals']['total'] - $aged['totals']['current'] ? ' down' : '' ?>"><?= $money($aged['totals']['total'] - $aged['totals']['current']) ?></p></section>
  <section class="panel stat"><h3>Over 90 days</h3><p class="stat-num<?= $aged['totals']['older'] ? ' down' : '' ?>"><?= $money($aged['totals']['older']) ?></p></section>
</div>
<section class="panel flush">
  <?php if (!$aged['clients']): ?><p class="muted pad">Nobody owes us anything.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Client</th><?php foreach (STAFF_FIN_AGE_BUCKETS as $k => $label): ?><th class="num<?= $k === 'current' ? '' : ' opt' ?>"><?= $label ?></th><?php endforeach; ?><th class="num">Total</th></tr></thead>
    <tbody>
    <?php foreach ($aged['clients'] as $c): ?>
      <tr>
        <td class="c-main c-top" data-label="Client"><a href="/finance/clients/<?= staff_e($c['client_id']) ?>"><?= staff_e($c['name']) ?></a>
          <span class="muted small"><?php foreach ($c['invoices'] as $n => $i): ?><?= $n ? ', ' : '' ?><a href="/finance/invoices/<?= staff_e($i['id']) ?>"><?= staff_e($i['number']) ?></a><?= $i['days_late'] ? ' (' . $i['days_late'] . ' days late)' : '' ?><?php endforeach; ?></span></td>
        <?php foreach (array_keys(STAFF_FIN_AGE_BUCKETS) as $k): ?><td class="num<?= $k === 'current' ? '' : ' opt' ?><?= $c[$k] ? '' : ' c-hide' ?>" data-label="<?= staff_e(STAFF_FIN_AGE_BUCKETS[$k]) ?>"><?= $money($c[$k]) ?></td><?php endforeach; ?>
        <td class="num c-amt up strong" data-label="Total"><?= $money($c['total']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td class="strong">Total</td><?php foreach (array_keys(STAFF_FIN_AGE_BUCKETS) as $k): ?><td class="num strong<?= $k === 'current' ? '' : ' opt' ?>"><?= $money($aged['totals'][$k]) ?></td><?php endforeach; ?><td class="num strong up"><?= $money($aged['totals']['total']) ?></td></tr></tfoot>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
