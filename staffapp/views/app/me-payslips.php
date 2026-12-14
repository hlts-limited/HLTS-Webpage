<?php
/** My payslips. */
ob_start();
?>
<div class="toolbar"><p><a class="small" href="/me">‹ My profile</a></p></div>
<section class="panel flush">
  <div class="panel-head pad"><h2>My payslips</h2></div>
  <?php if (!$employee): ?>
    <p class="muted pad">Your sign-in isn’t linked to a staff record yet. Ask HR.</p>
  <?php elseif (!$slips): ?>
    <p class="muted pad">No payslips yet. Each month’s appears here once its payroll is approved.</p>
  <?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Month</th><th class="num opt">Gross</th><th class="num opt">Deductions</th><th class="num">Net pay</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($slips as $s): $ded = (int) $s['pension_kobo'] + (int) $s['nhf_kobo'] + (int) $s['nhis_kobo'] + (int) $s['tax_kobo'] + (int) $s['penalties_kobo'] + (int) $s['loans_kobo']; ?>
      <tr>
        <td class="c-main c-top" data-label="Month"><a href="/payslips/<?= staff_e($s['id']) ?>" target="_blank" rel="noopener"><?= staff_e(staff_payroll_label($s['period'])) ?></a></td>
        <td class="num opt" data-label="Gross"><?= staff_e(staff_acct_fmt((int) $s['gross_kobo'])) ?></td>
        <td class="num opt down" data-label="Deductions"><?= staff_e(staff_acct_fmt($ded)) ?></td>
        <td class="num c-amt" data-label="Net pay"><strong><?= staff_e(staff_acct_fmt((int) $s['net_kobo'])) ?></strong></td>
        <td class="c-pill" data-label="Status"><?= (int) $s['paid'] ? '<span class="chip">Paid</span>' : ((int) $s['held'] ? '<span class="chip warn">Held: ' . staff_e((string) $s['held_reason']) . '</span>' : '<span class="muted small">Approved</span>') ?>
          <a class="small" href="/payslips/<?= staff_e($s['id']) ?>?download=1">Download PDF</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
