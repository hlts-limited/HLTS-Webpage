<?php
/** One entry, with approval and reversal. */
$e = $entry;
$canApprove = staff_can($session['roles'], 'accounts.approve') && $e['status'] === 'pending' && $e['created_by'] !== $session['user_id'];
$canReverse = staff_can($session['roles'], 'accounts.post') && $e['status'] === 'posted' && !$e['reversed_by_id'] && !$e['reverses_id'];
$debits = array_sum(array_map(fn ($l) => (int) $l['debit_kobo'], $e['lines']));
$credits = array_sum(array_map(fn ($l) => (int) $l['credit_kobo'], $e['lines']));
ob_start();
require __DIR__ . '/part-acct-tabs.php';
?>
<section class="panel">
  <div class="head-row">
    <div class="grow">
      <h2 class="mono"><?= staff_e($e['number']) ?>
        <?php if ($e['status'] === 'pending'): ?><span class="chip warn">Waiting for approval</span><?php elseif ($e['status'] === 'rejected'): ?><span class="chip">Rejected</span><?php elseif ($e['reversed_by_id']): ?><span class="chip">Reversed</span><?php endif; ?></h2>
      <p><?= staff_e($e['memo']) ?></p>
    </div>
  </div>
  <dl class="facts cols">
    <div><dt>Date</dt><dd><?= staff_e(date('j M Y', strtotime($e['entry_date']))) ?></dd></div>
    <div><dt>Type</dt><dd><?= staff_e(STAFF_ACCT_SOURCES[$e['source']] ?? ucfirst($e['source'])) ?></dd></div>
    <div><dt>Written by</dt><dd><?= staff_e($e['created_by_name'] ?? 'The app') ?> <span class="muted small"><?= staff_e(staff_when($e['created_at'])) ?></span></dd></div>
    <?php if ($e['approved_by']): ?><div><dt><?= $e['status'] === 'rejected' ? 'Rejected by' : 'Approved by' ?></dt><dd><?= staff_e($e['approved_by_name'] ?? '') ?> <span class="muted small"><?= staff_e(staff_when((string) $e['approved_at'])) ?></span></dd></div><?php endif; ?>
    <?php if ($e['rejected_reason']): ?><div><dt>Reason</dt><dd><?= staff_e($e['rejected_reason']) ?></dd></div><?php endif; ?>
    <?php if ($e['reverses_id']): ?><div><dt>Reverses</dt><dd><a href="/accounts/journals/<?= (int) $e['reverses_id'] ?>" class="mono"><?= staff_e((string) $e['reverses_number']) ?></a></dd></div><?php endif; ?>
    <?php if ($e['reversed_by_id']): ?><div><dt>Reversed by</dt><dd><a href="/accounts/journals/<?= (int) $e['reversed_by_id'] ?>" class="mono"><?= staff_e((string) $e['reversed_by_number']) ?></a></dd></div><?php endif; ?>
  </dl>
</section>

<section class="panel flush">
  <table class="table dense cards">
    <thead><tr><th>Account</th><th class="opt">Note</th><th class="num">Debit</th><th class="num">Credit</th></tr></thead>
    <tbody>
    <?php foreach ($e['lines'] as $l): ?>
      <tr>
        <td class="c-main c-top" data-label="Account"><a href="/accounts/ledger?account=<?= staff_e($l['account_id']) ?>&amp;from=<?= staff_e($e['entry_date']) ?>&amp;to=<?= staff_e($e['entry_date']) ?>"><?= staff_e($l['account_name']) ?></a> <span class="muted small"><?= staff_e($l['code']) ?></span></td>
        <td class="opt" data-label="Note"><?= staff_e((string) $l['description']) ?></td>
        <td data-label="Debit" class="num c-amt <?= staff_acct_side_tone((string) $l['type'], 'debit', (int) $l['debit_kobo']) ?>"><?= staff_e(staff_acct_fmt((int) $l['debit_kobo'], true)) ?></td>
        <td data-label="Credit" class="num c-amt <?= staff_acct_side_tone((string) $l['type'], 'credit', (int) $l['credit_kobo']) ?>"><?= staff_e(staff_acct_fmt((int) $l['credit_kobo'], true)) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td class="strong">Total</td><td class="opt"></td><td class="num strong"><?= staff_e(staff_acct_fmt($debits)) ?></td><td class="num strong"><?= staff_e(staff_acct_fmt($credits)) ?></td></tr></tfoot>
  </table>
</section>

<?php if ($e['attachments']): ?>
<section class="panel">
  <h3>Supporting documents</h3>
  <ul class="plain"><?php foreach ($e['attachments'] as $a): ?><li><a href="/accounts/attachments/<?= staff_e($a['id']) ?>"><?= staff_e($a['original_name']) ?></a> <span class="muted small"><?= staff_e(staff_file_size((int) $a['size_bytes'])) ?></span></li><?php endforeach; ?></ul>
</section>
<?php endif; ?>

<?php if ($canApprove): ?>
<section class="panel">
  <h3>Approve this journal?</h3>
  <p class="muted small">It only counts in the books once approved.</p>
  <div class="row-buttons">
    <form method="post" action="/accounts/journals/<?= (int) $e['id'] ?>/decide"><?= staff_csrf_field($session) ?><input type="hidden" name="decision" value="approve"><button class="button" type="submit">Approve and post</button></form>
  </div>
  <form method="post" action="/accounts/journals/<?= (int) $e['id'] ?>/decide" class="form inline wrap">
    <?= staff_csrf_field($session) ?><input type="hidden" name="decision" value="reject">
    <input name="reason" maxlength="300" placeholder="Reason for rejecting" aria-label="Reason for rejecting" required>
    <button class="button secondary" type="submit">Reject</button>
  </form>
</section>
<?php elseif ($e['status'] === 'pending'): ?>
<p class="muted small">Waiting for someone else with approval rights. You can’t approve a journal you wrote.</p>
<?php endif; ?>

<?php if ($canReverse): ?>
<details class="panel">
  <summary class="link">Reverse this entry</summary>
  <p class="muted small">Posts an equal and opposite entry. Nothing is deleted, so the history stays.</p>
  <form method="post" action="/accounts/journals/<?= (int) $e['id'] ?>/reverse" class="form" data-confirm="Post a reversal of <?= staff_e($e['number']) ?>?">
    <?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label>Date of the reversal <input type="date" name="date" required value="<?= staff_e(max($e['entry_date'], date('Y-m-d'))) ?>"></label>
      <label class="grow">Why <input name="reason" required maxlength="200" placeholder="e.g. Posted to the wrong account"></label>
    </div>
    <button class="button secondary" type="submit">Post reversal</button>
  </form>
</details>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
