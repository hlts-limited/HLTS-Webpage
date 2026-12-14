<?php
/** Each person's pay and tax for a calendar year (approved months). */
$money = fn ($k) => staff_e(staff_acct_fmt((int) $k));
$sum = fn (string $f) => array_sum(array_map(fn ($r) => (int) $r[$f], $rows));
ob_start();
require __DIR__ . '/part-payroll-tabs.php';
?>
<div class="toolbar">
  <form method="get" class="form inline align-end"><label>Year <select name="year" data-autosubmit><?php foreach ($years as $y): ?><option<?= $y === $year ? ' selected' : '' ?>><?= staff_e($y) ?></option><?php endforeach; ?></select></label></form>
  <?php if ($rows): ?><div class="row-buttons"><a class="button secondary small-btn" href="?year=<?= staff_e($year) ?>&amp;format=xlsx">Excel</a><a class="button secondary small-btn" href="?year=<?= staff_e($year) ?>&amp;format=csv">CSV</a></div><?php endif; ?>
</div>
<p class="muted small">For each person’s annual tax return and the employer’s yearly PAYE return.</p>
<section class="panel flush">
  <?php if (!$rows): ?><p class="muted pad">No approved months in <?= staff_e($year) ?>.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Name</th><th class="opt">TIN</th><th class="num opt">Months</th><th class="num">Gross</th><th class="num opt">Pension</th><th class="num opt">NHF</th><th class="num">PAYE</th><th class="num opt">Net pay</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td class="c-main c-top" data-label="Name"><?= staff_e($r['full_name']) ?> <span class="muted small"><?= staff_e($r['employee_code']) ?></span></td>
        <td class="opt" data-label="TIN"><?= $r['tin'] ? staff_e($r['tin']) : '<span class="chip warn">Missing</span>' ?></td>
        <td class="num opt" data-label="Months"><?= (int) $r['months'] ?></td>
        <td class="num" data-label="Gross"><?= $money($r['gross']) ?></td>
        <td class="num opt" data-label="Pension"><?= $money($r['pension']) ?></td>
        <td class="num opt" data-label="NHF"><?= $money($r['nhf']) ?></td>
        <td class="num c-amt" data-label="PAYE"><?= $money($r['tax']) ?></td>
        <td class="num opt" data-label="Net pay"><?= $money($r['net']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><th>Total</th><th class="opt"></th><th class="opt"></th><th class="num"><?= $money($sum('gross')) ?></th><th class="num opt"><?= $money($sum('pension')) ?></th><th class="num opt"><?= $money($sum('nhf')) ?></th><th class="num"><?= $money($sum('tax')) ?></th><th class="num opt"><?= $money($sum('net')) ?></th></tr></tfoot>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
