<?php
/** Opening balances brought forward. */
$val = fn (string $id, string $side) => isset($openingNow[$id]) && $openingNow[$id][$side] ? staff_acct_fmt($openingNow[$id][$side]) : '';
ob_start();
require __DIR__ . '/part-acct-tabs.php';
?>
<section class="panel">
  <h2>Opening balances</h2>
  <p class="muted small">The balances on <?= staff_e(date('j M Y', strtotime($settings['start_date']))) ?>, from the accountant’s 2026 closing figures: bank, cash, money owed in and out, assets, loans and capital. Any difference goes to <strong>Opening balance equity</strong> for the accountant to clear. Saving again replaces the earlier figures (the old entry is reversed, not deleted).</p>
  <?php if ($entry): ?><p class="small">Current figures: <a class="mono" href="/accounts/journals/<?= (int) $entry['id'] ?>"><?= staff_e($entry['number']) ?></a></p><?php endif; ?>
  <?php if ($locked): ?><p class="alert">The first month is closed, so these can’t change unless it’s reopened.</p><?php endif; ?>
</section>
<form method="post" action="/accounts/opening" class="form" data-opening>
  <?= staff_csrf_field($session) ?>
  <section class="panel flush">
    <table class="table dense lines">
      <thead><tr><th>Account</th><th class="num">Debit</th><th class="num">Credit</th></tr></thead>
      <tbody>
      <?php foreach (['asset', 'liability', 'equity'] as $type): ?>
        <tr class="group"><th colspan="3"><?= staff_e(STAFF_ACCT_TYPES[$type]) ?></th></tr>
        <?php foreach ($accounts as $a): if ($a['type'] !== $type || $a['system_key'] === 'opening_equity') { continue; } ?>
          <tr><td><?= staff_e($a['name']) ?> <span class="muted small"><?= staff_e($a['code']) ?></span></td>
            <td><input name="debit[<?= staff_e($a['id']) ?>]" inputmode="decimal" class="num" placeholder="Debit" aria-label="<?= staff_e($a['name']) ?> debit" value="<?= staff_e($val($a['id'], 'debit')) ?>"<?= $locked ? ' disabled' : '' ?>></td>
            <td><input name="credit[<?= staff_e($a['id']) ?>]" inputmode="decimal" class="num" placeholder="Credit" aria-label="<?= staff_e($a['name']) ?> credit" value="<?= staff_e($val($a['id'], 'credit')) ?>"<?= $locked ? ' disabled' : '' ?>></td></tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr><td class="strong">Totals</td><td class="num strong" data-total="debit">0.00</td><td class="num strong" data-total="credit">0.00</td></tr>
        <tr><td colspan="3" class="small muted" data-balance-note></td></tr></tfoot>
    </table>
  </section>
  <?php if (!$locked): ?><button class="button" type="submit">Save opening balances</button><?php endif; ?>
</form>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
