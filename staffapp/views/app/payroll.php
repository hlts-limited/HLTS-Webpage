<?php
/** Payroll months. */
$canPrepare = staff_can($session['roles'], 'payroll.prepare');
ob_start();
require __DIR__ . '/part-payroll-tabs.php';
?>
<div class="toolbar">
  <p class="muted small">Each month goes through three stages (statutory, tax, penalties and bonuses), each calculated then reviewed. Someone who didn’t prepare it approves it; the CEO pays.</p>
  <?php if ($canPrepare && $startable): ?>
  <form method="post" action="/payroll/start" class="form inline align-end"><?= staff_csrf_field($session) ?>
    <label>Month <select name="period"><?php foreach ($startable as $p): ?><option value="<?= $p ?>"><?= staff_e(staff_payroll_label($p)) ?></option><?php endforeach; ?></select></label>
    <button class="button" type="submit">Start month</button>
  </form>
  <?php endif; ?>
</div>

<?php if ($pendingLoans || $heldCount): ?>
<div class="tasks">
  <?php if ($pendingLoans): ?><a class="task" href="/payroll/loans"><strong><?= $pendingLoans ?></strong> loan<?= $pendingLoans === 1 ? '' : 's' ?> waiting for approval</a><?php endif; ?>
  <?php if ($heldCount): ?><a class="task" href="/payroll/staff"><strong><?= $heldCount ?></strong> on the payroll without verified bank details (their pay is held)</a><?php endif; ?>
</div>
<?php endif; ?>

<section class="panel flush">
  <?php if (!$runs): ?>
    <p class="muted pad">No months yet.<?= $canPrepare ? ' Start one above.' : '' ?></p>
  <?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Month</th><th>Status</th><th class="num opt">Staff</th><th class="num opt">Gross</th><th class="num">Net pay</th></tr></thead>
    <tbody>
    <?php foreach ($runs as $r): $st = $r['status']; ?>
      <tr>
        <td class="c-main c-top" data-label="Month"><a href="/payroll/<?= staff_e($r['period']) ?>"><?= staff_e(staff_payroll_label($r['period'])) ?></a></td>
        <td class="c-pill" data-label="Status"><span class="chip<?= $st === 'defaults_reviewed' || $st === 'approved' ? ' warn' : '' ?>"><?= staff_e(STAFF_PAYROLL_STATUS_LABELS[$st] ?? $st) ?></span></td>
        <td class="num opt" data-label="Staff"><?= (int) $r['staff_count'] ?: '<span class="muted">–</span>' ?></td>
        <td class="num opt" data-label="Gross"><?= $r['gross_total'] !== null ? staff_e(staff_acct_fmt((int) $r['gross_total'])) : '<span class="muted">–</span>' ?></td>
        <td class="num c-amt" data-label="Net pay"><?= $r['net_total'] !== null && $r['defaults_calc_at'] || in_array($st, STAFF_PAYROLL_FINAL, true) ? staff_e(staff_acct_fmt((int) $r['net_total'])) : '<span class="muted">Not worked out yet</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
