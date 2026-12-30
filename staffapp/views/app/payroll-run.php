<?php
/** One month's payroll: the three stages, approval, paying. */
$canPrepare = staff_can($session['roles'], 'payroll.prepare');
$canApprove = staff_can($session['roles'], 'payroll.approve');
$canPay = staff_can($session['roles'], 'payroll.disburse');
$st = $run['status'];
$open = in_array($st, STAFF_PAYROLL_OPEN, true);
$final = in_array($st, STAFF_PAYROLL_FINAL, true);
$pos = array_search($st, STAFF_PAYROLL_ORDER, true);
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
$who = fn (?string $id) => staff_e($names[$id] ?? 'someone');
$stages = [
    1 => ['Statutory', 'Pension, NHF and NHIS from each salary; employer pension, NSITF and ITF on top.', 'statutory_calc_at', 'statutory_by', 'statutory_at', 'draft'],
    2 => ['Tax (PAYE)', 'Income tax on each person’s taxable income for the year, after pension, NHF, NHIS and rent relief.', 'tax_calc_at', 'tax_by', 'tax_at', 'statutory_reviewed'],
    3 => ['Penalties, loans and bonuses', 'Lateness, absence and other penalties (capped), loan repayments, then bonuses (not taxed).', 'defaults_calc_at', 'defaults_by', 'defaults_at', 'tax_reviewed'],
];
$subTabs = '';
ob_start();
require __DIR__ . '/part-payroll-tabs.php';
?>
<div class="toolbar">
  <p><a class="small" href="/payroll">‹ All months</a> <span class="chip<?= in_array($st, ['defaults_reviewed', 'approved'], true) ? ' warn' : '' ?>"><?= staff_e(STAFF_PAYROLL_STATUS_LABELS[$st]) ?></span></p>
  <div class="row-buttons">
    <?php if ($items): ?><a class="button secondary small-btn" href="/payroll/<?= $run['period'] ?>/export">Excel</a><a class="button secondary small-btn" href="/payroll/<?= $run['period'] ?>/export?format=csv">CSV</a><?php endif; ?>
    <?php if ($final): ?><a class="button secondary small-btn" href="/payroll/<?= $run['period'] ?>/remittances">Remittances</a><?php endif; ?>
  </div>
</div>
<?php if ($run['sent_back_note'] && $open): ?><p class="alert">Sent back: <?= staff_e($run['sent_back_note']) ?></p><?php endif; ?>
<?php if ($run['journal_note']): ?><p class="alert"><?= staff_e($run['journal_note']) ?> Post it by hand in Accounts once that’s fixed.</p><?php endif; ?>

<div class="pay-steps">
<?php foreach ($stages as $n => [$name, $what, $calcAt, $by, $at, $needs]):
    $reviewed = !empty($run[$at]) || $final;
    $calculated = !empty($run[$calcAt]) || $final;
    $reachable = $open && $pos >= array_search($needs, STAFF_PAYROLL_ORDER, true);
    $canCalc = $canPrepare && $reachable;
    $canReview = $canPrepare && $open && $st === $needs && !empty($run[$calcAt]);
?>
  <section class="panel pay-step<?= $reviewed ? ' done' : ($reachable ? ' current' : '') ?>" id="stage-<?= $n ?>">
    <p class="muted small">Stage <?= $n ?></p>
    <h3><?= $name ?></h3>
    <p class="muted small"><?= $what ?></p>
    <p class="small"><?php if ($reviewed): ?>✓ Reviewed<?= $run[$by] ? ' by ' . $who($run[$by]) : '' ?>
      <?php elseif ($calculated): ?><span class="chip warn">Calculated, needs review</span>
      <?php elseif ($reachable): ?>Not calculated yet<?php else: ?><span class="muted">Waits for stage <?= $n - 1 ?></span><?php endif; ?></p>
    <?php if ($canCalc || $canReview): ?>
    <div class="row-buttons">
      <?php if ($canCalc): ?><form method="post" action="/payroll/<?= $run['period'] ?>/calculate"<?= $calculated ? ' data-confirm="Calculate stage ' . $n . ' again? The month goes back to this stage, the later stages need doing again, and you will count as a preparer (so you can’t approve it)."' : '' ?>><?= staff_csrf_field($session) ?><input type="hidden" name="stage" value="<?= $n ?>"><button class="button<?= $canReview || $calculated ? ' secondary' : '' ?> small-btn" type="submit"><?= $calculated ? 'Calculate again' : 'Calculate' ?></button></form><?php endif; ?>
      <?php if ($canReview): ?><form method="post" action="/payroll/<?= $run['period'] ?>/review" data-confirm="Mark stage <?= $n ?> as reviewed? Check every person’s figures first."><?= staff_csrf_field($session) ?><input type="hidden" name="stage" value="<?= $n ?>"><button class="button small-btn" type="submit">Mark reviewed</button></form><?php endif; ?>
    </div>
    <?php endif; ?>
  </section>
<?php endforeach; ?>
</div>

<?php if ($items): ?>
<div class="stat-grid">
  <section class="panel stat"><h3>Staff</h3><p class="stat-num"><?= $totals['staff'] ?></p><p class="muted small"><?= $totals['held'] ? $totals['held'] . ' held (bank details)' : 'None held' ?></p></section>
  <section class="panel stat"><h3>Gross salaries</h3><p class="stat-num"><?= $money($totals['gross']) ?></p><p class="muted small">Employer pension, NSITF, ITF on top: <?= $money($totals['employer_pension'] + $totals['nsitf'] + $totals['itf']) ?></p></section>
  <section class="panel stat"><h3>Statutory and tax</h3><p class="stat-num down"><?= $money($totals['statutory'] + $totals['tax']) ?></p><p class="muted small">Pension <?= $money($totals['pension']) ?> · NHF <?= $money($totals['nhf']) ?><?= $shown >= 2 ? ' · PAYE ' . $money($totals['tax']) : '' ?></p></section>
  <?php if ($shown >= 3): ?>
  <section class="panel stat"><h3>Net pay</h3><p class="stat-num"><?= $money($totals['net']) ?></p><p class="muted small">To pay now <?= $money($totals['net_payable']) ?><?php if ($prevNet !== null): $chg = $totals['net_payable'] - $prevNet; ?> · <?= $chg >= 0 ? '+' : '−' ?><?= $money(abs($chg)) ?> on <?= staff_e(date('M', strtotime($prevPeriod . '-01'))) ?><?php endif; ?></p></section>
  <?php endif; ?>
</div>

<section class="panel flush">
  <div class="panel-head pad"><h3>Staff this month</h3><span class="muted small"><?= $shown < 3 ? 'Figures up to stage ' . $shown : 'All three stages' ?></span></div>
  <table class="table dense cards pay-table">
    <thead><tr><th>Name</th><th class="num opt">Gross</th><th class="num opt">Statutory</th><?php if ($shown >= 2): ?><th class="num opt">PAYE</th><?php endif; ?>
      <?php if ($shown >= 3): ?><th class="num opt">Penalties</th><th class="num opt">Loans</th><th class="num opt">Bonus</th><?php endif; ?><th class="num"><?= $shown >= 3 ? 'Net pay' : 'Pay so far' ?></th><th class="opt"><span class="visually-hidden">Status</span></th></tr></thead>
    <tbody>
    <?php foreach ($items as $i):
        $d = $i['detail']['defaults'] ?? null;
        $penNote = $d && $d['carry_forward'] ? 'Capped; ' . staff_acct_fmt((int) $d['carry_forward']) . ' carried to next month' : '';
    ?>
      <tr>
        <td class="c-main c-top" data-label="Name"><?= staff_e($i['full_name']) ?> <span class="muted small"><?= staff_e($i['employee_code']) ?></span></td>
        <td class="num opt" data-label="Gross"><?= $money((int) $i['gross_kobo']) ?></td>
        <td class="num opt down" data-label="Statutory" title="Pension <?= staff_e(staff_acct_fmt((int) $i['pension_kobo'])) ?>, NHF <?= staff_e(staff_acct_fmt((int) $i['nhf_kobo'])) ?>, NHIS <?= staff_e(staff_acct_fmt((int) $i['nhis_kobo'])) ?>"><?= $money((int) $i['pension_kobo'] + (int) $i['nhf_kobo'] + (int) $i['nhis_kobo']) ?></td>
        <?php if ($shown >= 2): ?><td class="num opt down" data-label="PAYE"><?= $money((int) $i['tax_kobo']) ?></td><?php endif; ?>
        <?php if ($shown >= 3): ?>
          <td class="num opt<?= (int) $i['penalties_kobo'] ? ' down' : ' c-hide' ?>" data-label="Penalties" title="<?= staff_e($penNote) ?>"><?= staff_e(staff_acct_fmt((int) $i['penalties_kobo'], true)) ?><?= $penNote ? ' <span class="chip warn">capped</span>' : '' ?></td>
          <td class="num opt<?= (int) $i['loans_kobo'] ? ' down' : ' c-hide' ?>" data-label="Loans"><?= staff_e(staff_acct_fmt((int) $i['loans_kobo'], true)) ?></td>
          <td class="num opt<?= (int) $i['bonus_kobo'] ? ' up' : ' c-hide' ?>" data-label="Bonus"><?= staff_e(staff_acct_fmt((int) $i['bonus_kobo'], true)) ?></td>
        <?php endif; ?>
        <td class="num c-amt" data-label="<?= $shown >= 3 ? 'Net pay' : 'Pay so far' ?>"><strong><?= $money((int) $i['net_kobo']) ?></strong></td>
        <td class="opt <?= (int) $i['held'] || (int) $i['paid'] || (int) $i['waiting'] || $final ? 'c-pill' : 'c-hide' ?>" data-label="Status"><?php if ((int) $i['held']): ?><span class="chip warn">Held</span> <span class="muted small"><?= staff_e($i['held_reason']) ?></span>
          <?php elseif ((int) $i['paid']): ?><span class="chip">Paid</span><?php elseif ((int) $i['waiting']): ?><span class="chip warn">Waiting for Paystack</span><?php endif; ?>
          <?php if ($final): ?> <a class="small" href="/payslips/<?= staff_e($i['id']) ?>" target="_blank" rel="noopener">Payslip</a><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>

<?php if ($open && $canPrepare && $people): ?>
<section class="panel flush" id="days">
  <div class="panel-head pad"><h3>Late and absent days</h3><span class="muted small"><?= $workingDays ?> working days · late ₦<?= number_format((int) $rates['late_naira']) ?>/day · absent <?= $rates['absence_rule'] === 'fixed' ? '₦' . number_format((int) $rates['absence_naira']) . '/day' : 'a day’s pay' ?></span></div>
  <?php if (!empty($daysFromRegister)): ?>
  <p class="muted small pad-x">From the <a href="/attendance/register">attendance register</a> (late = after <?= staff_e(staff_att_late_after($rates)) ?>). Days on approved leave or public holidays don’t count. Correct a day in the register, then calculate stage 3 again.</p>
  <table class="table dense days-table">
    <thead><tr><th>Name</th><th class="num">Late days</th><th class="num">Absent days</th></tr></thead>
    <tbody>
    <?php foreach ($people as $p): $dd = $days[$p['id']] ?? null; ?>
      <tr><td><a href="/attendance/people/<?= staff_e($p['id']) ?>?month=<?= $run['period'] ?>"><?= staff_e($p['name']) ?></a></td>
        <td class="num"><?= (int) ($dd['late_days'] ?? 0) ?></td><td class="num"><?= (int) ($dd['absent_days'] ?? 0) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php else: ?>
  <p class="muted small pad-x">Nobody clocked in this month, so type the days in. Once staff clock in, the attendance register fills these in.</p>
  <form method="post" action="/payroll/<?= $run['period'] ?>/days"><?= staff_csrf_field($session) ?>
  <table class="table dense days-table">
    <thead><tr><th>Name</th><th class="num">Late days</th><th class="num">Absent days</th></tr></thead>
    <tbody>
    <?php foreach ($people as $p): $dd = $days[$p['id']] ?? null; ?>
      <tr><td><?= staff_e($p['name']) ?></td>
        <td class="num"><input class="tiny" name="late[<?= staff_e($p['id']) ?>]" inputmode="numeric" pattern="\d{0,2}" value="<?= (int) ($dd['late_days'] ?? 0) ?>" aria-label="Late days for <?= staff_e($p['name']) ?>"></td>
        <td class="num"><input class="tiny" name="absent[<?= staff_e($p['id']) ?>]" inputmode="numeric" pattern="\d{0,2}" value="<?= (int) ($dd['absent_days'] ?? 0) ?>" aria-label="Absent days for <?= staff_e($p['name']) ?>"></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="row-buttons pad"><button class="button secondary" type="submit">Save days</button></div>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="panel" id="adjustments">
  <h3>Penalties, waivers and bonuses</h3>
  <?php if (!empty($adjError)): ?><p class="alert" role="alert"><?= staff_e($adjError) ?></p><?php endif; ?>
  <?php if ($open && $canPrepare && $people): $ai = $adjInput ?? []; ?>
  <form method="post" action="/payroll/<?= $run['period'] ?>/adjustments" class="form adj-form"><?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label>Staff member <select name="employee_id" required><option value="">Choose…</option><?php foreach ($people as $p): ?><option value="<?= staff_e($p['id']) ?>"<?= ($ai['employee_id'] ?? '') === $p['id'] ? ' selected' : '' ?>><?= staff_e($p['name']) ?></option><?php endforeach; ?></select></label>
      <label>Type <select name="kind" data-adj-kind><?php foreach (['penalty' => 'Penalty', 'waiver' => 'Waiver (takes off penalties)', 'bonus' => 'Bonus'] as $k => $l): ?><option value="<?= $k ?>"<?= ($ai['kind'] ?? '') === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
    </div>
    <div class="form-row">
      <label>Category <select name="category">
        <optgroup label="Penalty"><?php foreach ($rates['penalty_categories'] as $c): ?><option<?= ($ai['category'] ?? '') === $c ? ' selected' : '' ?>><?= staff_e($c) ?></option><?php endforeach; ?></optgroup>
        <optgroup label="Bonus"><?php foreach ($rates['bonus_types'] as $c): ?><option<?= ($ai['category'] ?? '') === $c ? ' selected' : '' ?>><?= staff_e($c) ?></option><?php endforeach; ?></optgroup>
      </select></label>
      <label>Amount (₦) <input name="amount" required inputmode="decimal" value="<?= staff_e((string) ($ai['amount'] ?? '')) ?>"></label>
    </div>
    <label>Reason <span class="muted small">(shows on the payslip)</span><input name="reason" required maxlength="300" value="<?= staff_e((string) ($ai['reason'] ?? '')) ?>"></label>
    <div class="row-buttons"><button class="button secondary" type="submit">Add</button></div>
  </form>
  <?php elseif (!$open): ?><p class="muted small">This month is approved. Anything new goes into next month.</p><?php endif; ?>
  <?php if ($adjustments): ?>
  <table class="table dense cards">
    <thead><tr><th>Staff</th><th>Type</th><th class="num">Amount</th><th class="opt">Reason</th><th class="opt"><span class="visually-hidden">Remove</span></th></tr></thead>
    <tbody>
    <?php foreach ($adjustments as $a): ?>
      <tr>
        <td class="c-main c-top" data-label="Staff"><?= staff_e($a['full_name']) ?></td>
        <td data-label="Type"><?= staff_e(ucfirst($a['kind'])) ?><?= $a['category'] ? ' <span class="muted small">' . staff_e($a['category']) . '</span>' : '' ?></td>
        <td class="num c-amt <?= $a['kind'] === 'penalty' ? 'down' : 'up' ?>" data-label="Amount"><?= $money((int) $a['amount_kobo']) ?></td>
        <td class="opt c-block" data-label="Reason"><?= staff_e($a['reason']) ?> <span class="muted small">by <?= staff_e((string) $a['by_name']) ?></span></td>
        <td class="opt c-block" data-label="Remove"><?php if ($open && $canPrepare): ?><form method="post" action="/payroll/adjustments/<?= staff_e($a['id']) ?>/remove" data-confirm="Remove this <?= staff_e($a['kind']) ?>?"><?= staff_csrf_field($session) ?><button class="link small" type="submit">Remove</button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php elseif (!$open || !$people): ?><p class="muted small">None this month.</p><?php endif; ?>
</section>

<?php if ($st === 'defaults_reviewed'): ?>
<section class="panel narrow" id="approve">
  <h3>Approval</h3>
  <p>Net pay <strong><?= $money($totals['net_payable']) ?></strong> to <?= $totals['staff'] - $totals['held'] ?> staff<?= $totals['held'] ? ', plus ' . $totals['held'] . ' held' : '' ?>.
    <?php if ($prevNet !== null): ?><span class="muted">Last approved month (<?= staff_e(staff_payroll_label($prevPeriod)) ?>): <?= $money($prevNet) ?>.</span><?php endif; ?></p>
  <p class="muted small">Prepared by <?= implode(', ', array_map($who, $run['preparers'])) ?: 'nobody' ?>. They can’t approve it, nor can anyone who entered penalties or bonuses for this month.</p>
  <?php if ($canApprove && !in_array($session['user_id'], $run['preparers'], true)): ?>
  <form method="post" action="/payroll/<?= $run['period'] ?>/approve" data-confirm="Approve <?= staff_e(staff_payroll_label($run['period'])) ?> payroll? It is posted to the books and can then be paid."><?= staff_csrf_field($session) ?>
    <div class="row-buttons"><button class="button" type="submit">Approve payroll</button></div></form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($st === 'approved' && $canPay && $preview): ?>
<section class="panel narrow" id="pay">
  <h3>Pay</h3>
  <?php if (!empty($payError)): ?><p class="alert" role="alert"><?= staff_e($payError) ?></p><?php endif; ?>
  <?php if ($preview['count']): ?>
    <p><?= $preview['count'] ?> salar<?= $preview['count'] === 1 ? 'y' : 'ies' ?> to send: <strong><?= $money($preview['total']) ?></strong>, plus about <?= $money($preview['fees']) ?> Paystack fees.
      <?php if ($preview['balance'] !== null): ?>Paystack balance: <?= $money($preview['balance']) ?>.<?php endif; ?></p>
    <?php if ($preview['mode'] === 'mock'): ?><p class="notice">Practice mode: no Paystack key on this computer, so nothing real is sent.</p>
    <?php elseif ($preview['mode'] === 'test'): ?><p class="notice">Paystack test key: transfers are pretend.</p>
    <?php elseif ($preview['mode'] === 'off'): ?><p class="alert">Paystack isn’t connected here. Pay by bank transfer and record each payment below.</p><?php endif; ?>
    <p class="alert">If any of these salaries were already paid outside the app, don’t press Pay: record those as paid outside below first.</p>
    <?php if ($preview['mode'] !== 'off'): ?>
    <form method="post" action="/payroll/<?= $run['period'] ?>/pay" class="form" data-confirm="Send <?= staff_e(staff_naira($preview['total'], true)) ?> to <?= $preview['count'] ?> staff through Paystack now?"><?= staff_csrf_field($session) ?>
      <label>Type the total to confirm (<?= staff_e(number_format($preview['total'] / 100, 2)) ?>) <input name="confirm_total" required inputmode="decimal" autocomplete="off"></label>
      <div class="row-buttons"><button class="button" type="submit">Pay through Paystack</button></div>
    </form>
    <?php endif; ?>
  <?php else: ?><p class="muted">Everyone due has been paid or is waiting for Paystack.</p><?php endif; ?>
</section>
<?php endif; ?>

<?php if ($canApprove && in_array($st, ['defaults_reviewed', 'approved'], true) && !$payments): ?>
<details class="panel narrow">
  <summary>Send back to be prepared again</summary>
  <form method="post" action="/payroll/<?= $run['period'] ?>/send-back" class="form"><?= staff_csrf_field($session) ?>
    <label>What needs changing <input name="note" required minlength="5" maxlength="300"></label>
    <div class="row-buttons"><button class="button secondary" type="submit">Send back</button></div>
  </form>
</details>
<?php endif; ?>

<?php if ($final): ?>
<section class="panel flush" id="payments">
  <div class="panel-head pad"><h3>Payments</h3>
    <?php if ($canPay && array_filter($payments, fn ($p) => $p['status'] === 'pending')): ?><form method="post" action="/payroll/<?= $run['period'] ?>/refresh"><?= staff_csrf_field($session) ?><button class="button secondary small-btn" type="submit">Check Paystack</button></form><?php endif; ?></div>
  <?php $unpaid = array_filter($items, fn ($i) => !(int) $i['paid'] && !(int) $i['waiting'] && (int) $i['net_kobo'] > 0); ?>
  <?php if ($unpaid && $canPay): ?>
  <h4 class="pad-x">Not paid yet</h4>
  <table class="table dense cards">
    <thead><tr><th>Name</th><th class="num">Net pay</th><th>Record a payment made outside the app</th></tr></thead>
    <tbody>
    <?php foreach ($unpaid as $i): ?>
      <tr>
        <td class="c-main c-top" data-label="Name"><?= staff_e($i['full_name']) ?><?= (int) $i['held'] ? ' <span class="chip warn">Held</span>' : '' ?></td>
        <td class="num c-amt" data-label="Net pay"><?= $money((int) $i['net_kobo']) ?></td>
        <td class="c-block" data-label="Record">
          <form method="post" action="/payroll/items/<?= staff_e($i['id']) ?>/outside" class="form inline wrap" data-confirm="Record <?= staff_e(staff_naira((int) $i['net_kobo'], true)) ?> to <?= staff_e($i['full_name']) ?> as paid?"><?= staff_csrf_field($session) ?>
            <select name="paid_from" aria-label="Paid from"><?php foreach ($bankAccounts as $b): ?><option value="<?= staff_e($b['id']) ?>"<?= $b['system_key'] === 'bank_main' ? ' selected' : '' ?>><?= staff_e($b['name']) ?></option><?php endforeach; ?></select>
            <input name="bank_reference" required maxlength="80" placeholder="Bank reference" aria-label="Bank reference">
            <button class="button secondary small-btn" type="submit">Record paid</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <?php if ($payments): ?>
  <table class="table dense cards">
    <thead><tr><th>Name</th><th class="num">Amount</th><th>How</th><th class="opt">Reference</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
      <tr>
        <td class="c-main c-top" data-label="Name"><?= staff_e($p['full_name']) ?></td>
        <td class="num c-amt" data-label="Amount"><?= $money((int) $p['amount_kobo']) ?></td>
        <td data-label="How"><?= $p['method'] === 'outside' ? 'Bank transfer' . ($p['paid_from_name'] ? ' <span class="muted small">from ' . staff_e($p['paid_from_name']) . '</span>' : '') : 'Paystack' . ($p['mode'] && $p['mode'] !== 'live' ? ' <span class="muted small">(' . staff_e($p['mode'] === 'mock' ? 'practice' : 'test') . ')</span>' : '') ?></td>
        <td class="opt c-block" data-label="Reference"><span class="small"><?= staff_e((string) ($p['bank_reference'] ?: $p['reference'])) ?></span></td>
        <td class="c-pill" data-label="Status"><?php if ($p['status'] === 'success'): ?><span class="chip">Paid</span><?php elseif ($p['status'] === 'pending'): ?><span class="chip warn">Waiting</span><?php else: ?><span class="chip bad" title="<?= staff_e((string) $p['fail_reason']) ?>">Failed</span> <span class="muted small"><?= staff_e((string) $p['fail_reason']) ?></span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php elseif (!$unpaid || !$canPay): ?><p class="muted pad">No payments yet.</p><?php endif; ?>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
