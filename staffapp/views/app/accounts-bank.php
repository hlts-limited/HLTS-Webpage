<?php
/** Bank reconciliation. */
$canPost = staff_can($session['roles'], 'accounts.post');
$acctId = $account['id'] ?? '';
$otherOptions = function () use ($accounts, $acctId): string {
    $html = '<option value="">Other side…</option>';
    foreach (STAFF_ACCT_TYPES as $type => $label) {
        $html .= '<optgroup label="' . staff_e($label) . '">';
        foreach ($accounts as $a) {
            if ($a['type'] === $type && $a['id'] !== $acctId) {
                $html .= '<option value="' . staff_e($a['id']) . '"' . ($a['system_key'] === 'bank_charges' ? ' data-charges' : '') . '>' . staff_e($a['code'] . ' ' . $a['name']) . '</option>';
            }
        }
        $html .= '</optgroup>';
    }
    return $html;
};
ob_start();
require __DIR__ . '/part-acct-tabs.php';
?>
<?php if (!$account): ?>
  <p class="muted">There are no bank or cash accounts. Add one in the <a href="/accounts/chart">chart of accounts</a>.</p>
<?php else: ?>
<div class="toolbar">
  <form method="get" action="/accounts/bank" class="filters">
    <label class="visually-hidden" for="bank-account">Account</label>
    <select id="bank-account" name="account" data-autosubmit>
      <?php foreach ($banks as $b): ?><option value="<?= staff_e($b['id']) ?>"<?= $b['id'] === $acctId ? ' selected' : '' ?>><?= staff_e($b['code'] . ' ' . $b['name']) ?></option><?php endforeach; ?>
    </select>
    <label class="visually-hidden" for="show">Show</label>
    <select id="show" name="show" data-autosubmit>
      <?php foreach (['unmatched' => 'Still to match', 'matched' => 'Matched', 'all' => 'Everything'] as $k => $v): ?><option value="<?= $k ?>"<?= $show === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
    </select>
    <noscript><button class="button secondary" type="submit">Show</button></noscript>
  </form>
  <?php if ($canPost && $summary['statement_unmatched']): ?>
  <form method="post" action="/accounts/bank/auto"><?= staff_csrf_field($session) ?><input type="hidden" name="account" value="<?= staff_e($acctId) ?>"><button class="button" type="submit">Match the sure ones</button></form>
  <?php endif; ?>
</div>

<div class="stat-grid three">
  <section class="panel stat"><h3>Balance in the books</h3><p class="stat-num <?= staff_acct_tone($summary['balance']) ?>"><?= staff_e(staff_acct_fmt($summary['balance'])) ?></p></section>
  <section class="panel stat"><h3>Statement lines to match</h3><p class="stat-num"><?= (int) $summary['statement_unmatched'] ?></p><p class="muted small">Net <?= staff_e(staff_acct_fmt($summary['statement_unmatched_total'])) ?> (money in less money out)</p></section>
  <section class="panel stat"><h3>Statement up to</h3><p class="stat-num small-num"><?= $summary['last_statement_date'] ? staff_e(date('j M Y', strtotime($summary['last_statement_date']))) : '—' ?></p></section>
</div>

<?php if ($canPost): ?>
<details class="panel"<?= !$summary['imports'] ? ' open' : '' ?>>
  <summary class="link">Bring in a statement</summary>
  <form method="post" action="/accounts/bank/import" enctype="multipart/form-data" class="form">
    <?= staff_csrf_field($session) ?><input type="hidden" name="account" value="<?= staff_e($acctId) ?>">
    <p class="muted small">Download the statement from your bank as CSV or Excel (.xlsx). It needs a date column and either an amount column or debit and credit columns; the header row is found automatically. Lines already brought in are skipped.</p>
    <label>Statement for <?= staff_e($account['name']) ?> <input type="file" name="statement" required accept=".csv,.xlsx,text/csv"></label>
    <button class="button secondary" type="submit">Bring it in</button>
  </form>
  <?php if ($summary['imports']): ?><p class="muted small">Recent: <?php foreach ($summary['imports'] as $i => $imp): ?><?= $i ? ' · ' : '' ?><?= staff_e($imp['file_name']) ?> (<?= (int) $imp['rows_added'] ?> lines, <?= staff_e(staff_when($imp['created_at'])) ?>)<?php endforeach; ?></p><?php endif; ?>
</details>
<?php endif; ?>

<section class="panel flush">
  <div class="panel-head pad"><h3>On the statement</h3></div>
  <?php if (!$lines): ?>
    <p class="muted pad"><?= $show === 'unmatched' ? 'Everything on the statement is matched.' : 'No statement lines yet.' ?></p>
  <?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Date</th><th>Statement says</th><th class="num">Amount</th><th class="opt">In the books</th></tr></thead>
    <tbody>
    <?php foreach ($lines as $l): ?>
      <tr>
        <td class="nowrap c-date" data-label="Date"><?= staff_e(date('j M Y', strtotime($l['line_date']))) ?></td>
        <td class="c-main" data-label="Statement says"><?= staff_e($l['description']) ?><?= $l['reference'] ? ' <span class="muted small mono">' . staff_e($l['reference']) . '</span>' : '' ?></td>
        <td class="num c-amt <?= staff_acct_tone((int) $l['amount_kobo']) ?>" data-label="Amount"><?= staff_e(staff_acct_fmt((int) $l['amount_kobo'])) ?></td>
        <td class="opt c-block" data-label="In the books">
          <?php if ($l['matched_line_id']): ?>
            Matched to <a class="mono" href="/accounts/journals/<?= (int) $l['entry_id'] ?>"><?= staff_e((string) $l['entry_number']) ?></a>
            <?php if ($canPost): ?><form method="post" action="/accounts/bank/unmatch" class="inline-form"><?= staff_csrf_field($session) ?><input type="hidden" name="account" value="<?= staff_e($acctId) ?>"><input type="hidden" name="bank_line" value="<?= (int) $l['id'] ?>"><button class="link small" type="submit">Unmatch</button></form><?php endif; ?>
          <?php elseif ($canPost): ?>
            <?php foreach ($l['suggestions'] as $s): ?>
              <form method="post" action="/accounts/bank/match" class="suggestion"><?= staff_csrf_field($session) ?><input type="hidden" name="account" value="<?= staff_e($acctId) ?>"><input type="hidden" name="bank_line" value="<?= (int) $l['id'] ?>"><input type="hidden" name="ledger_line" value="<?= (int) $s['id'] ?>">
                <span><span class="mono small"><?= staff_e($s['number']) ?></span> <?= staff_e(date('j M', strtotime($s['entry_date']))) ?> · <?= staff_e(mb_strimwidth($s['memo'], 0, 60, '…')) ?></span>
                <button class="button secondary small-btn" type="submit">Match</button></form>
            <?php endforeach; ?>
            <?php if (!$l['suggestions']): ?><p class="muted small">Nothing in the books with this amount within 10 days.</p><?php endif; ?>
            <form method="post" action="/accounts/bank/post-line" class="form inline wrap post-line"><?= staff_csrf_field($session) ?><input type="hidden" name="account" value="<?= staff_e($acctId) ?>"><input type="hidden" name="bank_line" value="<?= (int) $l['id'] ?>">
              <label class="visually-hidden">Other side</label><select name="other_account" required aria-label="Other side of the entry"><?= $otherOptions() ?></select>
              <input name="memo" maxlength="300" placeholder="Details (optional)" aria-label="Details">
              <button class="button secondary small-btn" type="submit">Post it</button></form>
          <?php else: ?><span class="muted small">Not matched</span><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<?php if ($bookOnly && $show !== 'matched'): ?>
<details class="panel flush">
  <summary class="link pad"><?= count($bookOnly) ?> entr<?= count($bookOnly) === 1 ? 'y' : 'ies' ?> in the books not on any statement yet</summary>
  <table class="table dense cards">
    <thead><tr><th>Date</th><th>Entry</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($bookOnly as $b): ?>
      <tr><td class="nowrap c-date" data-label="Date"><?= staff_e(date('j M Y', strtotime($b['entry_date']))) ?></td><td class="c-main" data-label="Entry"><a class="mono small" href="/accounts/journals/<?= (int) $b['entry_id'] ?>"><?= staff_e($b['number']) ?></a> <?= staff_e($b['memo']) ?></td><td class="num c-amt <?= staff_acct_tone((int) $b['debit_kobo'] - (int) $b['credit_kobo']) ?>" data-label="Amount"><?= staff_e(staff_acct_fmt((int) $b['debit_kobo'] - (int) $b['credit_kobo'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted small pad">Usually cheques or transfers the bank hasn’t processed yet. If one never appears, check it was posted to the right account.</p>
</details>
<?php endif; ?>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
