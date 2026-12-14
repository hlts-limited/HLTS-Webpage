<?php /** A list of entries. Expects $rows. */ ?>
<table class="table dense cards">
  <thead><tr><th>Date</th><th>Entry</th><th class="opt">Details</th><th class="opt">Type</th><th class="opt">By</th><th class="num">Amount</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $e): ?>
    <tr>
      <td data-label="Date" class="nowrap c-date"><?= staff_e(date('j M Y', strtotime($e['entry_date']))) ?></td>
      <td class="c-main" data-label="Entry"><a href="/accounts/journals/<?= (int) $e['id'] ?>" class="mono"><?= staff_e($e['number']) ?></a>
        <?php if ($e['status'] === 'pending'): ?> <span class="chip warn">Waiting</span><?php elseif ($e['status'] === 'rejected'): ?> <span class="chip">Rejected</span><?php elseif ($e['reversed_by_id']): ?> <span class="chip">Reversed</span><?php endif; ?>
        <div class="muted small clip compact-only"><?= staff_e($e['memo']) ?></div></td>
      <td class="opt c-hide" data-label="Details"><?= staff_e($e['memo']) ?></td>
      <td class="opt" data-label="Type"><?= staff_e(STAFF_ACCT_SOURCES[$e['source']] ?? ucfirst($e['source'])) ?></td>
      <td class="opt" data-label="By"><?= staff_e($e['created_by_name'] ?? 'The app') ?></td>
      <td class="num c-amt" data-label="Amount"><?= staff_e(staff_acct_fmt((int) $e['total_kobo'])) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
