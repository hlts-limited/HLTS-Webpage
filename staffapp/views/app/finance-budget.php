<?php
/** One month's budget. */
$plan = $m['plan'];
$status = $plan['status'] ?? null;
$period = $m['period'];
$canWrite = staff_can($session['roles'], 'budget.write');
$canApprove = staff_can($session['roles'], 'budget.approve');
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
$editing = $canWrite && $status === 'draft';
$prev = date('Y-m', strtotime($period . '-01 -1 month'));
$next = date('Y-m', strtotime($period . '-01 +1 month'));
$csrf = staff_csrf_field($session);
ob_start();
require __DIR__ . '/part-finance-tabs.php';
?>
<div class="toolbar">
  <p class="row-buttons"><a class="button secondary small-btn" href="/finance/budget?period=<?= $prev ?>" aria-label="Previous month">‹</a>
    <strong><?= staff_e(staff_budget_label($period)) ?></strong>
    <a class="button secondary small-btn" href="/finance/budget?period=<?= $next ?>" aria-label="Next month">›</a>
    <?php if ($plan): ?><span class="chip<?= $status === 'submitted' ? ' warn' : '' ?>"><?= staff_e(STAFF_BUDGET_STATUS[$status] ?? $status) ?><?= $plan['closed_at'] ? ', closed' : '' ?></span><?php endif; ?></p>
  <?php if ($plans): ?>
  <form method="get" action="/finance/budget" class="form inline"><label>Month <select name="period" data-autosubmit><?php foreach ($plans as $p): ?><option value="<?= $p['period'] ?>"<?= $p['period'] === $period ? ' selected' : '' ?>><?= staff_e(staff_budget_label($p['period'])) ?></option><?php endforeach; ?><?php if (!in_array($period, array_column($plans, 'period'), true)): ?><option value="<?= $period ?>" selected><?= staff_e(staff_budget_label($period)) ?></option><?php endif; ?></select></label></form>
  <?php endif; ?>
</div>

<?php if (!$plan): ?>
<section class="panel narrow">
  <p>No budget for <?= staff_e(staff_budget_label($period)) ?> yet.</p>
  <?php if ($canWrite && $period >= date('Y-m')): ?>
  <form method="post" action="/finance/budget/start" class="form"><?= $csrf ?><input type="hidden" name="period" value="<?= $period ?>">
    <label>Start from <select name="source">
      <option value="suggest">Last month’s spending plus <?= $buffer ?>%</option>
      <option value="copy">A copy of the latest budget</option>
      <option value="blank">Blank</option>
    </select></label>
    <div class="row-buttons"><button class="button" type="submit">Start budget</button></div>
  </form>
  <p class="muted small">Suggestions are only a starting point: change the amounts, then send it to the CEO. Every month is approved by the CEO.</p>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($plan && $plan['comment'] && $status === 'draft'): ?><p class="alert">Sent back by the CEO: <?= staff_e($plan['comment']) ?></p><?php endif; ?>

<?php if ($m['lines'] || $plan): ?>
<?php if ($status === 'approved' && $m['totals']['budget']): $pct = (int) round($m['totals']['spent'] * 100 / $m['totals']['budget']); ?>
<div class="stat-grid">
  <section class="panel stat"><h3>Budget</h3><p class="stat-num"><?= $money($m['totals']['budget']) ?></p></section>
  <section class="panel stat"><h3>Spent</h3><p class="stat-num down"><?= $money($m['totals']['spent']) ?></p><p class="muted small"><?= $pct ?>% used</p></section>
  <section class="panel stat"><h3>Left</h3><p class="stat-num <?= staff_acct_tone($m['totals']['budget'] - $m['totals']['spent']) ?>"><?= $money($m['totals']['budget'] - $m['totals']['spent']) ?></p></section>
  <section class="panel stat"><h3>Likely month end</h3><p class="stat-num"><?= $money($m['totals']['forecast']) ?></p><p class="muted small">At this month’s pace</p></section>
</div>
<?php endif; ?>
<section class="panel flush">
  <?php if ($editing): ?><form method="post" action="/finance/budget/save" class="form" id="budget-form"><?= $csrf ?><input type="hidden" name="period" value="<?= $period ?>"><?php endif; ?>
  <table class="table dense cards">
    <thead><tr><th>Account</th><th class="num">Budget</th><th class="num">Spent</th><th class="num opt">Left</th><th class="num opt">Used</th></tr></thead>
    <tbody>
    <?php foreach ($m['lines'] as $l): $a = $l['account']; ?>
      <tr>
        <td class="c-main c-top" data-label="Account"><?= staff_e($a['name']) ?> <span class="muted small"><?= staff_e($a['code']) ?><?= $l['fixed'] ? ' · fixed bill' : '' ?></span></td>
        <td class="num c-amt" data-label="Budget"><?php if ($editing && $l['line'] !== null || $editing && $a['active']): ?><input name="amount[<?= staff_e($a['id']) ?>]" inputmode="decimal" class="num" aria-label="Budget for <?= staff_e($a['name']) ?>" value="<?= $l['budget'] ? staff_e(number_format($l['budget'] / 100, 2, '.', '')) : '' ?>" placeholder="0"><?php else: ?><?= $l['budget'] ? $money($l['budget']) : '<span class="muted">–</span>' ?><?php endif; ?></td>
        <td class="num<?= $l['spent'] ? ' down' : ' c-hide' ?>" data-label="Spent"><?= $l['spent'] ? $money($l['spent']) : '<span class="muted">–</span>' ?></td>
        <td class="num opt<?= $l['budget'] ? '' : ' c-hide' ?> <?= $l['budget'] ? staff_acct_tone($l['left']) : '' ?>" data-label="Left"><?= $l['budget'] ? $money($l['left']) : '<span class="muted">–</span>' ?></td>
        <td class="num opt<?= $l['pct'] === null && !$l['spent'] ? ' c-hide' : '' ?>" data-label="Used"><?php if ($l['pct'] !== null): ?><span class="<?= $l['pct'] >= 100 ? 'chip bad' : ($l['pct'] >= STAFF_BUDGET_WARN ? 'chip warn' : '') ?>"><?= $l['pct'] ?>%</span><?php elseif ($l['spent']): ?><span class="chip bad">Not budgeted</span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td class="strong">Total</td><td class="num strong"><?= $money($m['totals']['budget']) ?></td><td class="num strong down"><?= $money($m['totals']['spent']) ?></td><td class="num strong opt"><?= $money($m['totals']['budget'] - $m['totals']['spent']) ?></td><td class="opt"></td></tr></tfoot>
  </table>
  <?php if ($editing): ?>
    <div class="row-buttons pad"><button class="button secondary" type="submit">Save draft</button><button class="button" type="submit" formaction="/finance/budget/submit" data-confirm="Send this budget to the CEO for approval?">Send to the CEO</button></div>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($status === 'submitted' && $canApprove): ?>
<section class="panel">
  <h3>Approve</h3>
  <p class="muted small">Once approved, the amounts only change through top-ups you approve.</p>
  <div class="row-buttons">
    <form method="post" action="/finance/budget/approve"><?= $csrf ?><input type="hidden" name="period" value="<?= $period ?>"><button class="button" type="submit">Approve budget</button></form>
  </div>
  <form method="post" action="/finance/budget/send-back" class="form inline wrap"><?= $csrf ?><input type="hidden" name="period" value="<?= $period ?>">
    <input name="comment" required minlength="3" maxlength="500" placeholder="What needs changing" aria-label="What needs changing"><button class="button secondary small-btn" type="submit">Send back</button>
  </form>
</section>
<?php elseif ($status === 'submitted'): ?>
<p class="muted">Waiting for the CEO to approve it.</p>
<?php endif; ?>

<?php if ($status === 'approved'): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Top-ups</h3></div>
  <?php if (!$m['topups']): ?><p class="muted pad">None.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Account</th><th class="num">Extra</th><th>Status</th><th class="opt"><span class="visually-hidden">Decide</span></th></tr></thead>
    <tbody>
    <?php foreach ($m['topups'] as $t): ?>
      <tr>
        <td class="c-main c-top" data-label="Account"><?= staff_e($t['account_name']) ?> <span class="muted small"><?= staff_e($t['reason']) ?> · <?= staff_e((string) $t['requested_by_name']) ?></span></td>
        <td class="num c-amt" data-label="Extra"><?= $money((int) $t['amount_kobo']) ?></td>
        <td class="c-pill" data-label="Status"><?= $t['status'] === 'pending' ? '<span class="chip warn">Waiting for the CEO</span>' : '<span class="muted small">' . ($t['status'] === 'approved' ? 'Approved' : 'Turned down') . ($t['decision_note'] ? ': ' . staff_e($t['decision_note']) : '') . '</span>' ?></td>
        <td class="opt c-block" data-label="Decide">
          <?php if ($t['status'] === 'pending' && $canApprove && $t['requested_by'] !== $session['user_id']): ?>
          <form method="post" action="/finance/budget/topups/<?= staff_e($t['id']) ?>" class="form inline wrap"><?= $csrf ?>
            <input name="note" maxlength="300" placeholder="Note" aria-label="Note">
            <button class="button small-btn" name="decision" value="approve" type="submit">Approve</button><button class="button secondary small-btn" name="decision" value="decline" type="submit">Turn down</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <?php if ($canWrite && !$plan['closed_at']): ?>
  <details class="pad">
    <summary>Request a top-up</summary>
    <form method="post" action="/finance/budget/topup" class="form"><?= $csrf ?><input type="hidden" name="period" value="<?= $period ?>">
      <div class="form-row">
        <label>Account <select name="account_id" required><option value="">Choose…</option><?php foreach ($accounts as $a): ?><option value="<?= staff_e($a['id']) ?>"><?= staff_e($a['name']) ?></option><?php endforeach; ?></select></label>
        <label>Extra amount (₦) <input name="amount" required inputmode="decimal"></label>
      </div>
      <label>Why <input name="reason" required minlength="5" maxlength="500"></label>
      <div class="row-buttons"><button class="button" type="submit">Request from the CEO</button></div>
    </form>
  </details>
  <?php endif; ?>
</section>

<section class="panel">
  <h3>Month-end review</h3>
  <?php if ($plan['review_note']): ?><p><?= nl2br(staff_e($plan['review_note'])) ?></p><?php elseif ($period >= date('Y-m')): ?><p class="muted small">Finance writes a short review of the biggest differences once the month is over.</p><?php endif; ?>
  <?php if ($canWrite && !$plan['closed_at'] && $period < date('Y-m')): ?>
  <form method="post" action="/finance/budget/review" class="form"><?= $csrf ?><input type="hidden" name="period" value="<?= $period ?>">
    <label><?= $plan['review_note'] ? 'Update the review' : 'Review' ?><textarea name="note" rows="3" maxlength="2000" required><?= staff_e((string) $plan['review_note']) ?></textarea></label>
    <div class="row-buttons"><button class="button secondary small-btn" type="submit">Save review</button></div>
  </form>
  <?php endif; ?>
  <?php if ($canApprove && !$plan['closed_at'] && $plan['review_note']): ?>
  <form method="post" action="/finance/budget/close" data-confirm="Close <?= staff_e(staff_budget_label($period)) ?>’s budget?"><?= $csrf ?><input type="hidden" name="period" value="<?= $period ?>"><button class="button small-btn" type="submit">Close the month</button></form>
  <?php endif; ?>
  <?php if ($plan['closed_at']): ?><p class="muted small">Closed <?= staff_e(staff_when($plan['closed_at'])) ?>.</p><?php endif; ?>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
