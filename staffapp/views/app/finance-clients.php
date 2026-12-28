<?php
/** Clients we invoice. */
$canWrite = staff_can($session['roles'], 'invoices.write');
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
ob_start();
require __DIR__ . '/part-finance-tabs.php';
?>
<div class="toolbar">
  <form method="get" action="/finance/clients" class="form inline wrap filters">
    <label>Type <select name="kind" data-autosubmit><option value="">All</option><?php foreach (STAFF_FIN_KINDS as $k => $v): ?><option value="<?= $k ?>"<?= $kind === $k ? ' selected' : '' ?>><?= $v ?>s</option><?php endforeach; ?></select></label>
    <label>Search <input name="q" value="<?= staff_e($q) ?>" placeholder="Name, contact or email"></label>
    <button class="button secondary small-btn" type="submit">Search</button>
  </form>
  <?php if ($canWrite): ?><a class="button" href="/finance/clients/new">New client</a><?php endif; ?>
</div>
<p class="muted small">Schools and individual clients we invoice. The Clients section (CRM, coming next) builds on these same records.</p>
<section class="panel flush">
  <?php if (!$clients): ?><p class="muted pad">No clients<?= $q || $kind ? ' match' : ' yet' ?>.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Client</th><th class="opt">Contact</th><th class="num opt">Invoices</th><th class="num">Owes us</th></tr></thead>
    <tbody>
    <?php foreach ($clients as $c): ?>
      <tr>
        <td class="c-main c-top" data-label="Client"><a href="/finance/clients/<?= staff_e($c['id']) ?>"><?= staff_e($c['name']) ?></a> <span class="muted small"><?= staff_e(STAFF_FIN_KINDS[$c['kind']] ?? $c['kind']) ?><?= (int) $c['active'] ? '' : ' · inactive' ?></span></td>
        <td class="opt" data-label="Contact"><?= staff_e((string) ($c['contact_person'] ?: $c['email'] ?: '–')) ?></td>
        <td class="num opt" data-label="Invoices"><?= (int) $c['invoice_count'] ?></td>
        <td class="num c-amt <?= (int) $c['owed_kobo'] ? 'up' : '' ?>" data-label="Owes us"><?= (int) $c['owed_kobo'] ? $money((int) $c['owed_kobo']) : '<span class="muted">–</span>' ?><?= (int) $c['overdue_kobo'] ? ' <span class="chip bad">' . $money((int) $c['overdue_kobo']) . ' overdue</span>' : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
