<?php
/** Chart of accounts. */
$canManage = staff_can($session['roles'], 'accounts.manage');
ob_start();
require __DIR__ . '/part-acct-tabs.php';
?>
<div class="toolbar">
  <p class="muted small">A standard Nigerian layout to start with. Your accountant can rename, renumber and add accounts; ones marked “used by the app” can’t be switched off.</p>
  <?php if ($canManage): ?><a class="button" href="/accounts/chart/new">Add account</a><?php endif; ?>
</div>
<?php foreach (STAFF_ACCT_TYPES as $type => $label): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3><?= staff_e($label) ?></h3></div>
  <table class="table dense cards">
    <thead><tr><th>Code</th><th>Account</th><th class="opt">Kind</th><th class="num">Balance</th></tr></thead>
    <tbody>
    <?php foreach ($accounts as $a): if ($a['type'] !== $type) { continue; } ?>
      <tr<?= (int) $a['active'] ? '' : ' class="muted"' ?>>
        <td class="mono c-date" data-label="Code"><?= staff_e($a['code']) ?></td>
        <td class="c-main" data-label="Account"><?php if ($canManage): ?><a href="/accounts/chart/<?= staff_e($a['id']) ?>"><?= staff_e($a['name']) ?></a><?php else: ?><?= staff_e($a['name']) ?><?php endif; ?>
          <?= $a['system_key'] ? ' <span class="muted small">used by the app</span>' : '' ?><?= (int) $a['active'] ? '' : ' <span class="chip">Off</span>' ?></td>
        <td class="opt" data-label="Kind"><?= staff_e(STAFF_ACCT_SUBTYPES[$a['type']][$a['subtype']] ?? $a['subtype']) ?></td>
        <td class="num c-amt <?= staff_acct_balance_tone($a['type'], $balances[$a['id']] ?? 0) ?>" data-label="Balance"><a href="/accounts/ledger?account=<?= staff_e($a['id']) ?>"><?= staff_e(staff_acct_fmt($balances[$a['id']] ?? 0)) ?></a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endforeach; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
