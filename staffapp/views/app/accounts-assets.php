<?php
/** Fixed asset register and depreciation. */
$canPost = staff_can($session['roles'], 'accounts.post');
$v = fn ($k, $d = '') => staff_e((string) ($input[$k] ?? $d));
ob_start();
require __DIR__ . '/part-acct-tabs.php';
?>
<?php if ($canPost): ?>
<div class="toolbar">
  <form method="post" action="/accounts/assets/depreciate" class="form inline wrap align-end">
    <?= staff_csrf_field($session) ?>
    <label class="date-field"><span>Charge depreciation for</span><input type="month" name="month" value="<?= staff_e($lastMonth) ?>" required></label>
    <button class="button secondary" type="submit">Post depreciation</button>
  </form>
</div>
<p class="muted small">Straight line, a full month from the month it’s bought, down to the value left at the end. Running a month twice does nothing the second time.</p>
<?php endif; ?>

<section class="panel flush">
  <?php if (!$assets): ?>
    <p class="muted pad">No assets yet.</p>
  <?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Asset</th><th class="opt">Bought</th><th class="num opt">Cost</th><th class="num opt">Per month</th><th class="num opt">Depreciated</th><th class="num">Book value</th><th class="opt"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($assets as $a): ?>
      <tr>
        <td class="c-main c-top" data-label="Asset"><?= staff_e($a['name']) ?><div class="muted small"><?= staff_e($a['account_name']) ?><?= $a['disposed_on'] ? ' · sold or written off ' . staff_e(date('j M Y', strtotime($a['disposed_on']))) : '' ?></div></td>
        <td class="opt nowrap" data-label="Bought"><?= staff_e(date('j M Y', strtotime($a['bought_on']))) ?> · <?= (int) $a['life_months'] ?> months</td>
        <td class="num opt" data-label="Cost"><?= staff_e(staff_acct_fmt((int) $a['cost_kobo'])) ?></td>
        <td class="num opt down" data-label="Per month"><?= staff_e(staff_acct_fmt($a['monthly'])) ?></td>
        <td class="num opt down" data-label="Depreciated"><?= staff_e(staff_acct_fmt($a['depreciated'])) ?></td>
        <td class="num up c-amt" data-label="Book value"><?= staff_e(staff_acct_fmt($a['book_value'])) ?></td>
        <td class="opt c-block" data-label="Sold or written off">
          <?php if ($canPost && !$a['disposed_on']): ?>
          <form method="post" action="/accounts/assets/<?= staff_e($a['id']) ?>/dispose" class="inline-form" data-confirm="Stop depreciating <?= staff_e($a['name']) ?>?"><?= staff_csrf_field($session) ?>
            <input type="date" name="date" required aria-label="Date sold or written off"><button class="link small" type="submit">Sold or written off</button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<?php if ($canPost): ?>
<details class="panel"<?= !empty($error) ? ' open' : '' ?>>
  <summary class="link">Add an asset</summary>
  <form method="post" action="/accounts/assets" class="form">
    <?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label class="grow">Name <input name="name" required maxlength="160" value="<?= $v('name') ?>" placeholder="e.g. HP laptop for admin"></label>
      <label>Kind <select name="account" required><?php foreach ($assetAccounts as $acc): ?><option value="<?= staff_e($acc['id']) ?>"<?= ($input['account'] ?? '') === $acc['id'] ? ' selected' : '' ?>><?= staff_e($acc['name']) ?></option><?php endforeach; ?></select></label>
    </div>
    <div class="form-row">
      <label>Cost (₦) <input name="cost" required inputmode="decimal" value="<?= $v('cost') ?>"></label>
      <label>Date bought <input type="date" name="bought_on" required value="<?= $v('bought_on') ?>"></label>
      <label>Lasts (months) <input name="life_months" required inputmode="numeric" value="<?= $v('life_months', '36') ?>"></label>
      <label>Worth at the end (₦) <input name="salvage" inputmode="decimal" value="<?= $v('salvage', '0') ?>"></label>
    </div>
    <label>Paid from <span class="muted small">(for assets bought since <?= staff_e(date('j M Y', strtotime($settings['start_date']))) ?>: the purchase is posted)</span>
      <select name="paid_from"><option value="">—</option><?php foreach ($payAccounts as $acc): ?><option value="<?= staff_e($acc['id']) ?>"<?= ($input['paid_from'] ?? '') === $acc['id'] ? ' selected' : '' ?>><?= staff_e($acc['code'] . ' ' . $acc['name']) ?></option><?php endforeach; ?></select></label>
    <label>Depreciation already charged before <?= staff_e(date('j M Y', strtotime($settings['start_date']))) ?> (₦) <span class="muted small">(older assets only; they’re in the opening balances)</span>
      <input name="opening_depreciation" inputmode="decimal" value="<?= $v('opening_depreciation', '0') ?>"></label>
    <button class="button" type="submit">Add asset</button>
  </form>
</details>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
