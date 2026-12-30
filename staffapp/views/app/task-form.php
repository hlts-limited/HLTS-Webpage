<?php
/** Set a task for someone, or add a to-do for yourself. */
$in = $input;
$val = fn (string $k) => staff_e((string) ($in[$k] ?? ''));
$forMe = !$canAssign || ($in['assignee'] ?? 'me') === 'me';
ob_start();
require __DIR__ . '/part-task-tabs.php';
?>
<section class="panel narrow">
  <h2><?= $canAssign ? 'New task' : 'New to-do' ?></h2>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <?php if (!$canAssign && !$hasEmployee): ?>
    <p class="muted">You aren’t on the staff list, so you can’t keep tasks here.</p>
  <?php else: ?>
  <form method="post" action="/tasks/new" class="form"><?= staff_csrf_field($session) ?>
    <label>What needs doing <input name="title" value="<?= $val('title') ?>" maxlength="200" required placeholder="e.g. Send the replacement teacher list to Ajah"></label>
    <?php if ($canAssign): ?>
    <label>For <select name="assignee">
      <?php if ($hasEmployee): ?><option value="me"<?= $forMe ? ' selected' : '' ?>>Just me (a private to-do)</option><?php endif; ?>
      <?php foreach ($people as $p): if ($p['user_id'] === $session['user_id']) { continue; } ?>
        <option value="<?= staff_e($p['id']) ?>"<?= ($in['assignee'] ?? '') === $p['id'] ? ' selected' : '' ?>><?= staff_e($p['full_name']) ?><?= $p['position'] ? ' · ' . staff_e($p['position']) : '' ?></option>
      <?php endforeach; ?>
    </select></label>
    <?php endif; ?>
    <div class="form-row">
      <label>Due <input type="date" name="due_on" value="<?= $val('due_on') ?>" min="<?= staff_e(staff_fin_today()) ?>"></label>
      <label>Priority <select name="priority"><?php foreach (STAFF_TASK_PRIORITY as $k => $v): ?><option value="<?= $k ?>"<?= ($in['priority'] ?? 'medium') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    </div>
    <label>Details <span class="muted small">(optional)</span><textarea name="description" rows="4" maxlength="4000"><?= $val('description') ?></textarea></label>
    <?php if (!empty($in['link'])): ?><input type="hidden" name="link" value="<?= $val('link') ?>"><p class="muted small">Linked to <a href="<?= $val('link') ?>"><?= $val('link') ?></a></p><?php endif; ?>
    <?php if ($canAssign): ?><p class="muted small">A task for someone else needs a due date. They’re told now, reminded the day before, and you’re both told if it runs late.</p><?php endif; ?>
    <div class="row-buttons">
      <button class="button" type="submit">Save</button>
      <a href="/tasks">Cancel</a>
    </div>
  </form>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
