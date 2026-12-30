<?php
/** Repeating tasks. */
ob_start();
require __DIR__ . '/part-task-tabs.php';
?>
<div class="toolbar">
  <p class="muted small">Each one makes a fresh task a few days before it’s due, for the same person. Pause one to stop it.</p>
  <a class="button" href="/tasks/repeating/new">New repeating task</a>
</div>
<section class="panel flush">
  <?php if (!$series): ?><p class="muted pad">No repeating tasks yet. Use them for things like weekly reports, monthly stock checks or booking school visits each term.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Task</th><th>For</th><th>How often</th><th>Next due</th><th class="opt"><span class="visually-hidden">Status</span></th></tr></thead>
    <tbody>
    <?php foreach ($series as $s): ?>
      <tr>
        <td class="c-main c-top" data-label="Task"><a href="/tasks/repeating/<?= staff_e($s['id']) ?>"><?= staff_e($s['title']) ?></a><?php if (staff_can($session['roles'], 'tasks.readAll') && $s['created_by'] !== $session['user_id']): ?><br><span class="muted small">Set by <?= staff_e((string) $s['creator_name']) ?></span><?php endif; ?></td>
        <td data-label="For"><?= staff_e($s['assignee_name']) ?></td>
        <td data-label="How often"><?= staff_e(staff_task_series_rule($s)) ?></td>
        <td data-label="Next due"><?= (int) $s['active'] ? staff_e(staff_task_due_label($s['next_due'])) : '<span class="muted">–</span>' ?></td>
        <td class="<?= (int) $s['active'] ? 'c-hide opt' : 'c-pill' ?>" data-label="Status"><?= (int) $s['active'] ? '' : '<span class="chip muted-chip">Paused</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
