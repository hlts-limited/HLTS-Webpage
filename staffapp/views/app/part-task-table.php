<?php
/**
 * A list of tasks as a table (cards on phones). Expects $tasks, $session, and $showWho (show the
 * person doing it). The person doing a task can tick it done from here.
 */
$backTo = strtok($_SERVER['REQUEST_URI'] ?? '/tasks', '?') ?: '/tasks';
?>
<table class="table dense cards task-table">
  <thead><tr><th>Task</th><?php if ($showWho): ?><th>For</th><?php endif; ?><th>Due</th><th class="opt">Progress</th><th><span class="visually-hidden">Done</span></th></tr></thead>
  <tbody>
  <?php foreach ($tasks as $t): ?>
    <tr>
      <td class="c-main c-top" data-label="Task">
        <a href="/tasks/<?= staff_e($t['id']) ?>"><?= staff_e($t['title']) ?></a>
        <?php if ($t['priority'] === 'high' && $t['open']): ?> <span class="chip warn">High</span><?php endif; ?>
        <?php if ((int) $t['excused']): ?> <span class="chip">Excused</span><?php endif; ?>
        <br><span class="muted small"><?= staff_e($t['from']) ?></span>
      </td>
      <?php if ($showWho): ?><td data-label="For"><span class="person-cell"><?= staff_avatar_for_employee($t['assignee_employee_id'], $t['assignee_name'], 'small') ?> <span><?= staff_e($t['assignee_name']) ?></span></span></td><?php endif; ?>
      <td data-label="Due"><?php require __DIR__ . '/part-task-due.php'; ?></td>
      <td class="opt" data-label="Progress"><?php if ($t['open']): ?><?= $t['status'] === 'blocked' ? '<span class="chip warn">Stuck</span>' : '<span class="progress inline" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . (int) $t['progress'] . '"><span style="width: ' . (int) $t['progress'] . '%"></span></span> <span class="muted small">' . (int) $t['progress'] . '%</span>' ?><?php else: ?><span class="muted small"><?= staff_e(STAFF_TASK_STATUS[$t['status']]) ?></span><?php endif; ?></td>
      <td class="<?= $t['open'] && $t['assignee_user_id'] === $session['user_id'] ? 'c-block' : 'c-hide' ?>" data-label="">
        <?php if ($t['open'] && $t['assignee_user_id'] === $session['user_id']): ?>
        <form method="post" action="/tasks/<?= staff_e($t['id']) ?>/done" class="inline-form"><?= staff_csrf_field($session) ?><input type="hidden" name="back" value="<?= staff_e($backTo) ?>">
          <button class="button secondary small-btn" type="submit" aria-label="Mark “<?= staff_e($t['title']) ?>” done">Done</button></form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
