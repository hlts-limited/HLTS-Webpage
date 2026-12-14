<?php
/** Accounts overview. */
$canPost = staff_can($session['roles'], 'accounts.post');
$canManage = staff_can($session['roles'], 'accounts.manage');
ob_start();
require __DIR__ . '/part-acct-tabs.php';
?>
<div class="toolbar">
  <p class="muted small">Books start <?= staff_e(date('j M Y', strtotime($settings['start_date']))) ?>. Amounts in naira.</p>
  <?php if ($canPost): ?><a class="button" href="/accounts/journals/new">New journal</a><?php endif; ?>
</div>

<?php if ($pending || $openMonths || (!$hasOpening && $canManage)): ?>
<div class="tasks">
  <?php if ($pending): ?><a class="task" href="/accounts/journals?status=pending"><strong><?= count($pending) ?></strong> journal<?= count($pending) === 1 ? '' : 's' ?> waiting for approval</a><?php endif; ?>
  <?php if ($openMonths): ?><a class="task" href="/accounts/months"><strong><?= count($openMonths) ?></strong> finished month<?= count($openMonths) === 1 ? '' : 's' ?> not closed</a><?php endif; ?>
  <?php if (!$hasOpening && $canManage): ?><a class="task" href="/accounts/opening"><strong>Opening balances</strong> not entered yet</a><?php endif; ?>
</div>
<?php endif; ?>

<div class="stat-grid">
  <section class="panel stat"><h3>Profit this year</h3><p class="stat-num <?= staff_acct_tone($profitYear) ?>"><?= staff_e(staff_acct_fmt($profitYear)) ?></p><p class="muted small">Since <?= staff_e(date('j M Y', strtotime($yearStart))) ?> · <a href="/accounts/reports/profit-loss">Profit and loss</a></p></section>
  <section class="panel stat"><h3>Owed to us</h3><p class="stat-num <?= staff_acct_balance_tone('asset', $owedToUs) ?>"><?= staff_e(staff_acct_fmt($owedToUs)) ?></p><p class="muted small">Schools and individual clients</p></section>
  <section class="panel stat"><h3>We owe</h3><p class="stat-num <?= staff_acct_balance_tone('liability', $weOwe) ?>"><?= staff_e(staff_acct_fmt($weOwe)) ?></p><p class="muted small">Suppliers</p></section>
  <section class="panel stat"><h3>Tax and statutory to remit</h3><p class="stat-num <?= staff_acct_balance_tone('liability', $taxOwed) ?>"><?= staff_e(staff_acct_fmt($taxOwed)) ?></p><p class="muted small">PAYE, pension, NHF, VAT and others</p></section>
</div>

<section class="panel flush">
  <div class="panel-head pad"><h3>Bank and cash</h3><a class="small" href="/accounts/bank">Reconcile</a></div>
  <table class="table dense cards">
    <thead><tr><th>Account</th><th class="num">Balance</th><th class="opt">Statement lines to match</th></tr></thead>
    <tbody>
    <?php foreach ($cashAccounts as $c): ?>
      <tr>
        <td class="c-main c-top" data-label="Account"><a href="/accounts/ledger?account=<?= staff_e($c['account']['id']) ?>"><?= staff_e($c['account']['name']) ?></a> <span class="muted small"><?= staff_e($c['account']['code']) ?></span></td>
        <td class="num c-amt <?= staff_acct_tone($c['balance']) ?>" data-label="Balance"><?= staff_e(staff_acct_fmt($c['balance'])) ?></td>
        <td class="opt" data-label="To match"><?= $c['unmatched'] ? '<a class="chip warn" href="/accounts/bank?account=' . staff_e($c['account']['id']) . '">' . $c['unmatched'] . ' to match</a>' : '<span class="muted small">None</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<section class="panel flush">
  <div class="panel-head pad"><h3>Latest entries</h3><a class="small" href="/accounts/journals">All journals</a></div>
  <?php if (!$recent): ?>
    <p class="muted pad">Nothing posted yet.</p>
  <?php else: ?>
  <?php $rows = $recent; require __DIR__ . '/part-acct-entries.php'; ?>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
