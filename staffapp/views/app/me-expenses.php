<?php
/** The person's own expense claims and the form to ask. */
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
$in = $input ?? [];
ob_start();
?>
<p><a class="small" href="/me">← My profile</a></p>
<details class="panel narrow"<?= $in || !$claims ? ' open' : '' ?>>
  <summary>New expense claim</summary>
  <p class="muted small">For money you need to spend for work, or have already spent and want back. Attach the receipt or a photo of it. Someone else approves it, then Finance pays you or the supplier.</p>
  <form method="post" action="/expenses" class="form" enctype="multipart/form-data"><?= staff_csrf_field($session) ?>
    <label>What it’s for <input name="title" required maxlength="160" value="<?= staff_e((string) ($in['title'] ?? '')) ?>" placeholder="e.g. Fuel for school visits, week 3"></label>
    <div class="form-row">
      <label>Amount (₦) <input name="amount" required inputmode="decimal" value="<?= staff_e((string) ($in['amount'] ?? '')) ?>"></label>
      <label>Kind of spending <select name="account_id" required><option value="">Choose…</option><?php foreach ($accounts as $a): ?><option value="<?= staff_e($a['id']) ?>"<?= ($in['account_id'] ?? '') === $a['id'] ? ' selected' : '' ?>><?= staff_e($a['name']) ?></option><?php endforeach; ?></select></label>
    </div>
    <div class="form-row">
      <label>Already spent on <span class="muted small">(leave blank if not yet)</span><input type="date" name="spent_on" max="<?= date('Y-m-d') ?>" value="<?= staff_e((string) ($in['spent_on'] ?? '')) ?>"></label>
      <label>Pay to <span class="muted small">(blank: you)</span><input name="payee" maxlength="160" value="<?= staff_e((string) ($in['payee'] ?? '')) ?>" placeholder="Supplier name"></label>
    </div>
    <label>Details <span class="muted small">(optional)</span><textarea name="details" rows="2" maxlength="1000"><?= staff_e((string) ($in['details'] ?? '')) ?></textarea></label>
    <label>Receipts or photos <span class="muted small">(up to 5: PDF, JPG, PNG, WebP, 4 MB each; needed if already spent)</span><input type="file" name="files[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp"></label>
    <div class="row-buttons"><button class="button" type="submit">Send for approval</button></div>
  </form>
</details>
<section class="panel flush">
  <div class="panel-head pad"><h3>My claims</h3></div>
  <?php if (!$claims): ?><p class="muted pad">You haven’t made any claims.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Date</th><th>Claim</th><th class="num">Amount</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($claims as $c): $st = $c['status']; ?>
      <tr>
        <td class="c-date" data-label="Date"><?= staff_e(staff_when($c['created_at'])) ?></td>
        <td class="c-main" data-label="Claim"><a href="/expenses/<?= staff_e($c['id']) ?>"><?= staff_e($c['title']) ?></a> <span class="muted small"><?= staff_e($c['number']) ?></span></td>
        <td class="num c-amt" data-label="Amount"><?= $money((int) $c['amount_kobo']) ?></td>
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
