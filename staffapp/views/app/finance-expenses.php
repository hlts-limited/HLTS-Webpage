<?php
/** Everyone's expense claims, for Finance and the CEO. */
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
ob_start();
require __DIR__ . '/part-finance-tabs.php';
$filters = ['open' => 'To decide or pay', 'pending' => 'Waiting for approval', 'approved' => 'Approved, to pay', 'paid' => 'Paid', 'declined' => 'Turned down', 'cancelled' => 'Cancelled', 'all' => 'All'];
?>
<div class="toolbar">
  <form method="get" action="/finance/expenses" class="form inline wrap filters">
    <label>Show <select name="status" data-autosubmit><?php foreach ($filters as $k => $v): ?><option value="<?= $k ?>"<?= $status === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    <label>Search <input name="q" value="<?= staff_e($q) ?>" placeholder="Number, person or what for"></label>
    <button class="button secondary small-btn" type="submit">Filter</button>
  </form>
  <a class="button secondary" href="/expenses">My claims / new claim</a>
</div>
<p class="muted small">Anyone can claim from their own page. Someone other than the person asking approves; claims of <?= staff_e(staff_naira($limit)) ?> or more need the CEO. Paying a claim posts it to the books.</p>
<section class="panel flush">
  <?php if (!$claims): ?><p class="muted pad">No claims here.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Date</th><th>Claim</th><th class="opt">Kind of spending</th><th class="num">Amount</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($claims as $c): $st = $c['status']; ?>
      <tr>
        <td class="c-date" data-label="Date"><?= staff_e(staff_when($c['created_at'])) ?></td>
        <td class="c-main" data-label="Claim"><a href="/expenses/<?= staff_e($c['id']) ?>"><?= staff_e($c['title']) ?></a> <span class="muted small"><?= staff_e($c['number'] . ' · ' . $c['requester_name']) ?><?= (int) $c['file_count'] ? ' · ' . (int) $c['file_count'] . ' file' . ((int) $c['file_count'] === 1 ? '' : 's') : '' ?><?= (int) $c['needs_ceo'] ? ' · CEO to approve' : '' ?></span></td>
        <td class="opt" data-label="Kind"><?= staff_e((string) $c['account_name']) ?></td>
        <td class="num c-amt down" data-label="Amount"><?= $money((int) $c['amount_kobo']) ?></td>
        <td class="c-pill" data-label="Status"><?php require __DIR__ . '/part-expense-chip.php'; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
