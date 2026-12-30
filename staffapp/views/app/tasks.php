<?php
/** My tasks / Tasks I set / Everyone's. Expects $tasks, $f, $view, $counts; $people and $byPerson for managers. */
$canAssign = staff_can($session['roles'], 'tasks.assign');
$base = ['mine' => '/tasks', 'set' => '/tasks/set', 'all' => '/tasks/all'][$view];
$showWho = $view !== 'mine';
ob_start();
require __DIR__ . '/part-task-tabs.php';
?>
<?php if ($view === 'mine'): ?>
<div class="stat-grid three">
  <section class="panel stat"><h3>Open</h3><p class="stat-num"><?= (int) $counts['mine'] ?></p><p class="muted small">Given to you and your own</p></section>
  <section class="panel stat"><h3>Due today</h3><p class="stat-num"><?= (int) $counts['mine_today'] ?></p><p class="muted small">Reminders come the day before</p></section>
  <section class="panel stat"><h3>Overdue</h3><p class="stat-num<?= $counts['mine_overdue'] ? ' warn-text' : '' ?>"><?= (int) $counts['mine_overdue'] ?></p><p class="muted small"><?= $counts['mine_overdue'] ? 'Finish them or add a note' : 'All on time' ?></p></section>
</div>
<?php elseif ($view === 'set'): ?>
<div class="stat-grid three">
  <section class="panel stat"><h3>Open</h3><p class="stat-num"><?= (int) $counts['set'] ?></p><p class="muted small">Tasks you’ve given out</p></section>
  <section class="panel stat"><h3>Overdue</h3><p class="stat-num<?= $counts['set_overdue'] ? ' warn-text' : '' ?>"><?= (int) $counts['set_overdue'] ?></p><p class="muted small">Past their due date</p></section>
  <section class="panel stat"><h3>Stuck</h3><p class="stat-num<?= $counts['set_stuck'] ? ' warn-text' : '' ?>"><?= (int) $counts['set_stuck'] ?></p><p class="muted small">Waiting on something</p></section>
</div>
<?php endif; ?>

<div class="toolbar">
  <form method="get" action="<?= $base ?>" class="form inline wrap filters">
    <label>Show <select name="status" data-autosubmit>
      <option value="open"<?= $f['status'] === 'open' ? ' selected' : '' ?>>Open</option>
      <option value="done"<?= $f['status'] === 'done' ? ' selected' : '' ?>>Done or cancelled</option>
      <option value="all"<?= $f['status'] === 'all' ? ' selected' : '' ?>>All</option>
    </select></label>
    <?php if ($showWho && !empty($people)): ?>
    <label>For <select name="person" data-autosubmit><option value="">Anyone</option><?php foreach ($people as $p): ?><option value="<?= staff_e($p['id']) ?>"<?= $f['person'] === $p['id'] ? ' selected' : '' ?>><?= staff_e($p['full_name']) ?></option><?php endforeach; ?></select></label>
    <?php endif; ?>
    <label class="check"><input type="checkbox" name="overdue" value="1" data-autosubmit<?= $f['overdue'] ? ' checked' : '' ?>> Overdue only</label>
    <label>Search <input name="q" value="<?= staff_e($f['q']) ?>" placeholder="<?= $showWho ? 'Task or name' : 'Task' ?>"></label>
    <button class="button secondary small-btn" type="submit">Search</button>
  </form>
  <div class="row-buttons">
    <?php if ($canAssign): ?><a class="button" href="/tasks/new">Set a task</a><?php endif; ?>
    <a class="button<?= $canAssign ? ' secondary' : '' ?>" href="/tasks/new?for=me">Add a to-do</a>
  </div>
</div>

<?php if ($view === 'all' && !empty($byPerson) && $f['person'] === '' && $f['q'] === ''): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Open tasks by person</h3><span class="muted small">Not counting people’s own to-dos</span></div>
  <table class="table dense cards">
    <thead><tr><th>Person</th><th class="num">Open</th><th class="num">Overdue</th><th class="num opt">Stuck</th></tr></thead>
    <tbody>
    <?php foreach ($byPerson as $p): ?>
      <tr>
        <td class="c-main c-top" data-label="Person"><a class="person-cell" href="/tasks/all?person=<?= staff_e($p['id']) ?>"><?= staff_avatar_for_employee($p['id'], $p['full_name'], 'small') ?> <span><?= staff_e($p['full_name']) ?></span></a></td>
        <td class="num" data-label="Open"><?= (int) $p['open'] ?></td>
        <td class="num" data-label="Overdue"><?= (int) $p['overdue'] ? '<span class="chip warn">' . (int) $p['overdue'] . '</span>' : '0' ?></td>
        <td class="num opt" data-label="Stuck"><?= (int) $p['stuck'] ? '<span class="chip warn">' . (int) $p['stuck'] . '</span>' : '0' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>

<section class="panel flush">
  <?php if (!$tasks): ?>
    <p class="muted pad"><?= $f['status'] === 'open' && !$f['overdue'] && $f['q'] === '' && $f['person'] === ''
        ? ($view === 'mine' ? 'Nothing on your list. Tasks set for you show here, and you can add your own to-dos.' : 'No open tasks.')
        : 'No tasks match.' ?></p>
  <?php else: require __DIR__ . '/part-task-table.php'; endif; ?>
</section>
<?php if ($view === 'mine'): ?>
<p class="muted small">Your own to-dos are private. Tasks set by someone else that are done late or left open after their due date can carry a fine on your payslip, unless the CEO or Ops excuses the deadline. If something is holding a task up, mark it “Stuck” and say why.</p>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
