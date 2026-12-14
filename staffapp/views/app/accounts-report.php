<?php
/** Trial balance, profit and loss, balance sheet or cash flow. */
$q = ($period ? 'from=' . $from . '&' : '') . 'to=' . $to;
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
$toned = fn (int $k, string $tone) => '<span class="' . $tone . '">' . staff_e(staff_acct_fmt($k)) . '</span>';
$groupTable = function (string $title, string $kind, array $groups, string $totalLabel, int $total) use ($money, $toned): void { ?>
  <section class="rep-sec rep-<?= $kind ?>">
  <h4 class="rep-head"><span><?= staff_e($title) ?></span><span class="num"><?= $money($total) ?></span></h4>
  <table class="table dense report">
    <tbody>
    <?php foreach ($groups as $group => $items): ?>
      <tr class="group"><th colspan="2"><?= staff_e($group) ?></th></tr>
      <?php foreach ($items as $i): ?>
        <tr><td><?php if (!empty($i['account']['id'])): ?><a href="/accounts/ledger?account=<?= staff_e($i['account']['id']) ?>"><?= staff_e($i['account']['name']) ?></a> <span class="muted small"><?= staff_e($i['account']['code']) ?></span><?php else: ?><?= staff_e($i['account']['name']) ?><?php endif; ?></td><td class="num"><?= $toned($i['amount'], staff_acct_balance_tone($i['account']['type'] ?? $kind, $i['amount'])) ?></td></tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <?php if (!$groups): ?><tr><td class="muted">Nothing yet.</td><td></td></tr><?php endif; ?>
    </tbody>
    <tfoot><tr class="rep-total"><td><?= staff_e($totalLabel) ?></td><td class="num"><?= $money($total) ?></td></tr></tfoot>
  </table>
  </section>
<?php };
$subTabs = staff_subnav('Reports', array_map(fn ($key) => ['/accounts/reports/' . $key . '?' . $q, STAFF_ACCT_REPORTS[$key], $key === $report], array_keys(STAFF_ACCT_REPORTS)), 'small-tabs');
ob_start();
require __DIR__ . '/part-acct-tabs.php';
?>

<form method="get" action="/accounts/reports/<?= staff_e($report) ?>" class="filters toolbar">
  <?php if ($period): ?><label class="date-field"><span>From</span><input type="date" name="from" value="<?= staff_e($from) ?>"></label><?php endif; ?>
  <label class="date-field"><span><?= $period ? 'To' : 'As at' ?></span><input type="date" name="to" value="<?= staff_e($to) ?>"></label>
  <button class="button secondary" type="submit">Show</button>
</form>

<section class="panel flush">
  <div class="panel-head pad"><h3><?= staff_e(STAFF_ACCT_REPORTS[$report]) ?></h3><span class="muted small"><?= $period ? staff_e(date('j M Y', strtotime($from))) . ' to ' : 'As at ' ?><?= staff_e(date('j M Y', strtotime($to))) ?></span></div>

<?php if ($report === 'trial-balance'): ?>
  <table class="table dense cards">
    <thead><tr><th>Account</th><th class="num">Debit</th><th class="num">Credit</th></tr></thead>
    <tbody>
    <?php foreach ($data['rows'] as $r): ?>
      <tr><td class="c-main c-top" data-label="Account"><a href="/accounts/ledger?account=<?= staff_e($r['account']['id']) ?>"><?= staff_e($r['account']['name']) ?></a> <span class="muted small"><?= staff_e($r['account']['code']) ?></span></td>
        <td data-label="Debit" class="num c-amt <?= staff_acct_side_tone($r['account']['type'], 'debit', $r['debit']) ?>"><?= staff_e(staff_acct_fmt($r['debit'], true)) ?></td><td data-label="Credit" class="num c-amt <?= staff_acct_side_tone($r['account']['type'], 'credit', $r['credit']) ?>"><?= staff_e(staff_acct_fmt($r['credit'], true)) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$data['rows']): ?><tr><td class="muted">Nothing posted yet.</td><td></td><td></td></tr><?php endif; ?>
    </tbody>
    <tfoot><tr><td class="strong">Total</td><td class="num strong"><?= $money($data['debits']) ?></td><td class="num strong"><?= $money($data['credits']) ?></td></tr></tfoot>
  </table>
  <p class="pad small <?= $data['debits'] === $data['credits'] ? 'muted' : 'alert' ?>"><?= $data['debits'] === $data['credits'] ? 'Debits and credits agree.' : 'Debits and credits don’t agree. Tell the developer.' ?> Income and expenses are for this financial year; earlier years’ profit is in retained earnings.</p>

<?php elseif ($report === 'profit-loss'): ?>
  <div class="report-cols">
    <?php $groupTable('Income', 'income', $data['income'], 'Total income', $data['total_income']); ?>
    <?php $groupTable('Expenses', 'expense', $data['expense'], 'Total expenses', $data['total_expense']); ?>
  </div>
  <div class="rep-result <?= $data['profit'] >= 0 ? 'is-profit' : 'is-loss' ?>">
    <span><?= $data['profit'] >= 0 ? 'Profit' : 'Loss' ?><small>Income <?= $money($data['total_income']) ?> less expenses <?= $money($data['total_expense']) ?></small></span>
    <strong class="num"><?= $money($data['profit']) ?></strong>
  </div>

<?php elseif ($report === 'balance-sheet'): ?>
  <div class="report-cols">
    <?php $groupTable('Assets', 'asset', $data['asset'], 'Total assets', $data['total_asset']); ?>
    <div>
      <?php $groupTable('Liabilities', 'liability', $data['liability'], 'Total liabilities', $data['total_liability']); ?>
      <?php $groupTable('Equity', 'equity', $data['equity'], 'Total equity', $data['total_equity']); ?>
    </div>
  </div>
  <?php $worth = $data['total_asset'] - $data['total_liability']; ?>
  <div class="rep-result <?= $worth >= 0 ? 'is-profit' : 'is-loss' ?>">
    <span>What the organisation is worth<small>Assets <?= $money($data['total_asset']) ?> less liabilities <?= $money($data['total_liability']) ?></small></span>
    <strong class="num"><?= $money($worth) ?></strong>
  </div>
  <p class="pad small <?= $data['difference'] === 0 ? 'muted' : 'alert' ?>"><?= $data['difference'] === 0 ? 'Assets equal liabilities plus equity.' : 'Out by ' . $money($data['difference']) . '. Tell the developer.' ?></p>

<?php else: ?>
  <table class="table dense report">
    <tbody>
      <tr><td class="strong">Cash at the start</td><td class="num strong"><?= $money($data['opening']) ?></td></tr>
      <?php foreach (['operating' => 'Day-to-day running', 'investing' => 'Buying and selling assets', 'financing' => 'Capital and loans'] as $k => $label): ?>
        <tr class="group"><th colspan="2"><?= $label ?></th></tr>
        <?php foreach ($data['sections'][$k] as $name => $amount): ?><tr><td><?= staff_e($name) ?></td><td class="num <?= staff_acct_tone($amount) ?>"><?= $money($amount) ?></td></tr><?php endforeach; ?>
        <tr><td class="muted">Net <?= strtolower($label) ?></td><td class="num strong <?= staff_acct_tone($data['totals'][$k]) ?>"><?= $money($data['totals'][$k]) ?></td></tr>
      <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td class="strong">Cash at the end</td><td class="num strong"><?= $money($data['closing']) ?></td></tr></tfoot>
  </table>
  <div class="rep-result <?= $data['net'] >= 0 ? 'is-profit' : 'is-loss' ?>">
    <span><?= $data['net'] >= 0 ? 'More cash than at the start' : 'Less cash than at the start' ?><small>From <?= $money($data['opening']) ?> to <?= $money($data['closing']) ?></small></span>
    <strong class="num"><?= $money($data['net']) ?></strong>
  </div>
  <p class="pad small muted">Cash means the cash, bank and Paystack accounts. Moving money between them isn’t counted.</p>
<?php endif; ?>
</section>
<p class="muted small export-links">Download: <a href="/accounts/reports/<?= staff_e($report) ?>?<?= staff_e($q) ?>&amp;export=xlsx">Excel</a> · <a href="/accounts/reports/<?= staff_e($report) ?>?<?= staff_e($q) ?>&amp;export=csv">CSV</a></p>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
