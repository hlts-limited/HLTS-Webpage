<?php
/** Closing and reopening months. */
$canClose = staff_can($session['roles'], 'accounts.manage');
$canReopen = staff_can($session['roles'], 'accounts.reopen');
$latestClosed = null;
foreach ($months as $m) { if ($m['closed'] && ($latestClosed === null || $m['month'] > $latestClosed)) { $latestClosed = $m['month']; } }
$nextToClose = null;
foreach (array_reverse($months) as $m) { if (!$m['closed'] && $m['month'] < date('Y-m')) { $nextToClose = $m['month']; break; } }
ob_start();
require __DIR__ . '/part-acct-tabs.php';
?>
<p class="muted small">Close a month once its bank statements are matched and its reports checked. Nothing can then be dated inside it. Months close in order; only the CEO can reopen one, with a reason that’s logged.</p>
<section class="panel flush">
  <?php if (!$months): ?><p class="muted pad">The books start on <?= staff_e(date('j M Y', strtotime($settings['start_date']))) ?>.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Month</th><th>Status</th><th class="opt"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($months as $m): ?>
      <tr>
        <td class="c-main c-top" data-label="Month"><a href="/accounts/reports/profit-loss?from=<?= $m['month'] ?>-01&amp;to=<?= date('Y-m-t', strtotime($m['month'] . '-01')) ?>"><?= staff_e($m['label']) ?></a></td>
        <td data-label="Status"><?php if ($m['closed']): ?>Closed <span class="muted small">by <?= staff_e((string) $m['closed']['closed_by_name']) ?>, <?= staff_e(staff_when($m['closed']['closed_at'])) ?></span>
          <?php elseif ($m['month'] >= date('Y-m')): ?><span class="muted">This month</span>
          <?php else: ?><span class="chip warn">Open</span><?= $m['pending'] ? ' <span class="muted small">' . $m['pending'] . ' waiting for approval</span>' : '' ?><?php endif; ?></td>
        <td class="opt c-block" data-label="Actions">
          <?php if ($canClose && $m['month'] === $nextToClose): ?>
            <form method="post" action="/accounts/months/close" data-confirm="Close <?= staff_e($m['label']) ?>? Nothing can be dated in it afterwards."><?= staff_csrf_field($session) ?><input type="hidden" name="month" value="<?= $m['month'] ?>"><button class="button secondary small-btn" type="submit">Close <?= staff_e($m['label']) ?></button></form>
          <?php elseif ($canReopen && $m['month'] === $latestClosed): ?>
            <form method="post" action="/accounts/months/reopen" class="form inline wrap"><?= staff_csrf_field($session) ?><input type="hidden" name="month" value="<?= $m['month'] ?>">
              <input name="reason" required minlength="10" maxlength="300" placeholder="Why it’s being reopened" aria-label="Why it’s being reopened"><button class="link small" type="submit">Reopen</button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
