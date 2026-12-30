<?php
/** One task: details, progress (for the person doing it), notes and history, and managing it. */
$in = $input;
$val = fn (string $k) => staff_e((string) ($in[$k] ?? ''));
$personal = (int) $t['personal'];
ob_start();
require __DIR__ . '/part-task-tabs.php';
?>
<?php if (!empty($error) && $open !== 'edit'): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
<section class="panel">
  <div class="panel-head task-head">
    <div>
      <h2><?= staff_e($t['title']) ?></h2>
      <p class="muted small"><?= staff_e($t['from']) ?> · added <?= staff_e(staff_when($t['created_at'])) ?></p>
    </div>
    <div class="row-buttons"><?php require __DIR__ . '/part-task-due.php'; ?><?php if ($t['priority'] === 'high' && $t['open']): ?> <span class="chip warn">High priority</span><?php endif; ?></div>
  </div>
  <dl class="facts">
    <dt>For</dt><dd><span class="person-cell"><?= staff_avatar_for_employee($t['assignee_employee_id'], $t['assignee_name'], 'small') ?> <span><?= staff_e($t['assignee_name']) ?></span></span></dd>
    <dt>Due</dt><dd><?= $t['due_on'] ? staff_e(date('l j F Y', strtotime($t['due_on']))) : '<span class="muted">No date</span>' ?></dd>
    <dt>Where it’s at</dt><dd><?= staff_e(STAFF_TASK_STATUS[$t['status']]) ?><?= $t['open'] ? ' · ' . (int) $t['progress'] . '%' : '' ?></dd>
    <?php if ($t['link']): ?><dt>About</dt><dd><a href="<?= staff_e($t['link']) ?>">Open the page</a></dd><?php endif; ?>
    <?php if ((int) $t['excused']): ?><dt>Deadline</dt><dd>Excused, no fine: <?= staff_e((string) $t['excuse_reason']) ?></dd><?php elseif ($t['late'] && !$personal): ?><dt>Deadline</dt><dd><span class="chip warn">Missed</span> <span class="muted small">counts on <?= staff_e(date('F', strtotime((string) $t['due_on']))) ?>’s payroll if fines for missed tasks are on</span></dd><?php endif; ?>
  </dl>
  <?php if ($t['open']): ?><div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int) $t['progress'] ?>"><span style="width: <?= (int) $t['progress'] ?>%"></span></div><?php endif; ?>
  <?php if ($t['description']): ?><div class="prose"><?= nl2br(staff_e($t['description'])) ?></div><?php endif; ?>
</section>

<?php if ($mine && $t['open']): ?>
<section class="panel">
  <h3>Update progress</h3>
  <form method="post" action="/tasks/<?= staff_e($t['id']) ?>/progress" class="form"><?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label>Where it’s at <select name="status">
        <?php foreach (['todo', 'in_progress', 'blocked', 'done'] as $k): ?><option value="<?= $k ?>"<?= $t['status'] === $k ? ' selected' : '' ?>><?= STAFF_TASK_STATUS[$k] ?></option><?php endforeach; ?>
      </select></label>
      <label>Progress (%) <input name="progress" type="number" min="0" max="100" step="5" value="<?= (int) $t['progress'] ?>" class="tiny-wide"></label>
    </div>
    <label>Note <span class="muted small">(needed if it’s stuck)</span><textarea name="note" rows="2" maxlength="2000" placeholder="e.g. Waiting for the school to confirm the date"></textarea></label>
    <div class="row-buttons"><button class="button" type="submit">Save</button>
      <button class="button secondary" type="submit" name="status" value="done">Mark done</button></div>
  </form>
</section>
<?php endif; ?>

<section class="panel" id="log">
  <div class="panel-head"><h3>Notes and history</h3></div>
  <?php if (!$personal): ?>
  <details class="log-add"><summary class="button secondary small-btn">Add a note</summary>
    <form method="post" action="/tasks/<?= staff_e($t['id']) ?>/note" class="form"><?= staff_csrf_field($session) ?>
      <label>Note <textarea name="body" rows="3" maxlength="2000" required placeholder="A question, an answer, or where things are"></textarea></label>
      <div class="row-buttons"><button class="button" type="submit">Save</button></div>
    </form>
  </details>
  <?php endif; ?>
  <?php if (!$updates): ?><p class="muted">Nothing yet.</p><?php else: ?>
  <ul class="timeline">
    <?php foreach (array_reverse($updates) as $u): ?>
    <li><p class="small muted"><strong><?= $u['kind'] === 'note' ? 'Note' : 'Update' ?></strong> · <?= staff_e(staff_when($u['created_at'], 'j M Y, H:i')) ?> · <?= staff_e((string) ($u['user_name'] ?: 'Automatic')) ?></p><p><?= nl2br(staff_e($u['body'])) ?></p></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<?php if ($canExcuse && $t['due_on']): ?>
<section class="panel">
  <h3>Deadline</h3>
  <?php if ((int) $t['excused']): ?>
    <p class="small">Excused: <?= staff_e((string) $t['excuse_reason']) ?>. There’s no fine for this task.</p>
    <form method="post" action="/tasks/<?= staff_e($t['id']) ?>/excuse" class="inline-form"><?= staff_csrf_field($session) ?><input type="hidden" name="excused" value="0">
      <button class="button secondary small-btn" type="submit">Remove the excuse</button></form>
  <?php else: ?>
    <p class="muted small">If the delay wasn’t their fault, excuse the deadline so there’s no fine.</p>
    <form method="post" action="/tasks/<?= staff_e($t['id']) ?>/excuse" class="form"><?= staff_csrf_field($session) ?><input type="hidden" name="excused" value="1">
      <label>Why <input name="reason" maxlength="300" required placeholder="e.g. The school postponed the visit"></label>
      <div class="row-buttons"><button class="button secondary small-btn" type="submit">Excuse the deadline</button></div></form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($canManage && $t['open']): ?>
<details class="panel"<?= $open === 'edit' ? ' open' : '' ?>>
  <summary>Change the task</summary>
  <?php if (!empty($error) && $open === 'edit'): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/tasks/<?= staff_e($t['id']) ?>/edit" class="form"><?= staff_csrf_field($session) ?>
    <label>What needs doing <input name="title" value="<?= $val('title') ?>" maxlength="200" required></label>
    <?php if ($people): ?>
    <label>For <select name="assignee"><?php foreach ($people as $p): ?><option value="<?= staff_e($p['id']) ?>"<?= ($in['assignee'] ?? '') === $p['id'] ? ' selected' : '' ?>><?= staff_e($p['full_name']) ?></option><?php endforeach; ?></select></label>
    <?php endif; ?>
    <div class="form-row">
      <label>Due <input type="date" name="due_on" value="<?= $val('due_on') ?>"<?= $personal ? '' : ' required' ?>></label>
      <label>Priority <select name="priority"><?php foreach (STAFF_TASK_PRIORITY as $k => $v): ?><option value="<?= $k ?>"<?= ($in['priority'] ?? '') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    </div>
    <label>Details <textarea name="description" rows="4" maxlength="4000"><?= $val('description') ?></textarea></label>
    <input type="hidden" name="link" value="<?= $val('link') ?>">
    <div class="row-buttons"><button class="button" type="submit">Save</button></div>
  </form>
  <hr>
  <form method="post" action="/tasks/<?= staff_e($t['id']) ?>/cancel" class="form"><?= staff_csrf_field($session) ?>
    <?php if (!$personal): ?><label>Why it’s no longer needed <input name="reason" maxlength="300" required></label><?php endif; ?>
    <div class="row-buttons"><button class="button secondary small-btn" type="submit">Cancel the task</button></div>
  </form>
  <?php if ($personal): ?>
  <form method="post" action="/tasks/<?= staff_e($t['id']) ?>/delete" class="inline-form"><?= staff_csrf_field($session) ?>
    <button class="button danger small-btn" type="submit">Delete this to-do</button></form>
  <?php endif; ?>
</details>
<?php endif; ?>

<?php if (!$t['open'] && ($canManage || ($mine && $t['status'] === 'done'))): ?>
<form method="post" action="/tasks/<?= staff_e($t['id']) ?>/reopen" class="inline-form"><?= staff_csrf_field($session) ?>
  <button class="button secondary small-btn" type="submit">Reopen</button></form>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
