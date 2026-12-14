<?php
/** What is owed to the tax office, PFAs and others for a month, and what has been paid. */
$canRecord = staff_can($session['roles'], 'payroll.approve');
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
$in = $input ?? [];
ob_start();
require __DIR__ . '/part-payroll-tabs.php';
?>
<div class="toolbar"><p><a class="small" href="/payroll/<?= $run['period'] ?>">‹ <?= staff_e(staff_payroll_label($run['period'])) ?> payroll</a></p></div>
<p class="muted small">Download each schedule for the portal or the bank, then record the payment here so the books show it paid.</p>
<div class="stat-grid">
<?php foreach ($schedules as $kind => $s): if (!$s['total'] && !$s['paid']) continue; $left = $s['total'] - $s['paid']; ?>
  <section class="panel stat">
    <h3><?= staff_e($s['label']) ?></h3>
    <p class="stat-num"><?= $money($s['total']) ?></p>
    <p class="muted small"><?= $left > 0 ? '<span class="chip warn">' . $money($left) . ' to pay</span>' : ($left < 0 ? '<span class="chip bad">Paid ' . $money(-$left) . ' too much</span>' : 'Paid') ?>
      · <a href="?export=<?= $kind ?>">Excel</a> · <a href="?export=<?= $kind ?>&amp;format=csv">CSV</a></p>
  </section>
<?php endforeach; ?>
</div>

<?php foreach (['paye', 'pension'] as $kind): $s = $schedules[$kind]; if (!$s['rows']) continue; ?>
<section class="panel flush">
  <div class="panel-head pad"><h3><?= staff_e($s['label']) ?></h3></div>
  <table class="table dense cards">
    <thead><tr><th>Name</th><th class="opt"><?= $kind === 'pension' ? 'PFA and RSA PIN' : 'TIN' ?></th><?php if ($kind === 'pension'): ?><th class="num opt">Staff</th><th class="num opt">Employer</th><?php endif; ?><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($s['rows'] as $r): $missing = $kind === 'pension' ? (!$r['pfa'] || !$r['rsa_pin']) : !$r['tin']; ?>
      <tr>
        <td class="c-main c-top" data-label="Name"><?= staff_e($r['name']) ?></td>
        <td class="opt" data-label="<?= $kind === 'pension' ? 'PFA' : 'TIN' ?>"><?= $missing ? '<span class="chip warn">Missing</span>' : staff_e($kind === 'pension' ? $r['pfa'] . ' · ' . $r['rsa_pin'] : (string) $r['tin']) ?></td>
        <?php if ($kind === 'pension'): ?><td class="num opt" data-label="Staff"><?= $money((int) $r['staff_part']) ?></td><td class="num opt" data-label="Employer"><?= $money((int) $r['employer_part']) ?></td><?php endif; ?>
        <td class="num c-amt" data-label="Amount"><?= $money($r['amount']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endforeach; ?>

<?php if ($canRecord): ?>
<section class="panel narrow">
  <h3>Record a payment</h3>
  <form method="post" action="/payroll/<?= $run['period'] ?>/remittances" class="form"><?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label>What was paid <select name="kind"><?php foreach ($schedules as $kind => $s): if (!$s['total']) continue; ?><option value="<?= $kind ?>"<?= ($in['kind'] ?? '') === $kind ? ' selected' : '' ?>><?= staff_e($s['label']) ?></option><?php endforeach; ?></select></label>
      <label>Amount (₦) <input name="amount" required inputmode="decimal" value="<?= staff_e((string) ($in['amount'] ?? '')) ?>"></label>
    </div>
    <div class="form-row">
      <label>Paid on <input type="date" name="paid_on" required max="<?= date('Y-m-d') ?>" value="<?= staff_e((string) ($in['paid_on'] ?? date('Y-m-d'))) ?>"></label>
      <label>Paid from <select name="paid_from"><?php foreach ($bankAccounts as $b): ?><option value="<?= staff_e($b['id']) ?>"<?= ($in['paid_from'] ?? '') === $b['id'] || (!isset($in['paid_from']) && $b['system_key'] === 'bank_main') ? ' selected' : '' ?>><?= staff_e($b['name']) ?></option><?php endforeach; ?></select></label>
    </div>
    <label>Receipt or reference <input name="reference" maxlength="80" value="<?= staff_e((string) ($in['reference'] ?? '')) ?>"></label>
    <div class="row-buttons"><button class="button" type="submit">Record payment</button></div>
  </form>
</section>
<?php endif; ?>

<?php if ($paid): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Paid</h3></div>
  <table class="table dense cards">
    <thead><tr><th>Date</th><th>What</th><th class="num">Amount</th><th class="opt">From</th><th class="opt">Reference</th></tr></thead>
    <tbody>
    <?php foreach ($paid as $p): ?>
      <tr>
        <td class="c-date" data-label="Date"><?= staff_e(date('j M Y', strtotime($p['paid_on']))) ?></td>
        <td class="c-main" data-label="What"><?= staff_e(STAFF_PAYROLL_REMIT[$p['kind']][0] ?? $p['kind']) ?></td>
        <td class="num c-amt down" data-label="Amount"><?= $money((int) $p['amount_kobo']) ?></td>
        <td class="opt" data-label="From"><?= staff_e((string) $p['account_name']) ?></td>
        <td class="opt c-block" data-label="Reference"><?= staff_e((string) $p['reference']) ?><?= $p['journal_id'] ? ' <a class="small" href="/accounts/journals/' . (int) $p['journal_id'] . '">Entry</a>' : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
