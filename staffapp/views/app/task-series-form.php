<?php
/** Add or change a repeating task. */
$in = $input;
$val = fn (string $k) => staff_e((string) ($in[$k] ?? ''));
$every = (string) ($in['every'] ?? 'week');
ob_start();
require __DIR__ . '/part-task-tabs.php';
?>
<section class="panel narrow">
  <h2><?= $s ? 'Repeating task' : 'New repeating task' ?></h2>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="<?= $s ? '/tasks/repeating/' . staff_e($s['id']) : '/tasks/repeating/new' ?>" class="form"><?= staff_csrf_field($session) ?>
    <label>What needs doing each time <input name="title" value="<?= $val('title') ?>" maxlength="200" required placeholder="e.g. Send the weekly attendance summary"></label>
    <label>For <select name="assignee"><option value="">Choose…</option><?php foreach ($people as $p): ?><option value="<?= staff_e($p['id']) ?>"<?= ($in['assignee'] ?? '') === $p['id'] ? ' selected' : '' ?>><?= staff_e($p['full_name']) ?></option><?php endforeach; ?></select></label>
    <fieldset>
      <legend>How often</legend>
      <?php foreach (STAFF_TASK_EVERY as $k => $label): ?>
        <label class="check"><input type="radio" name="every" value="<?= $k ?>"<?= $every === $k ? ' checked' : '' ?>> <?= $label ?></label>
      <?php endforeach; ?>
      <div class="form-row">
        <label>Weekly, on <select name="weekday"><?php foreach (STAFF_TASK_WEEKDAYS as $k => $v): ?><option value="<?= $k ?>"<?= (int) ($in['weekday'] ?? 1) === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
        <label>Monthly, on <select name="month_day"><option value="0"<?= (string) ($in['month_day'] ?? '0') === '0' ? ' selected' : '' ?>>Last day</option><?php for ($i = 1; $i <= 28; $i++): ?><option value="<?= $i ?>"<?= (string) ($in['month_day'] ?? '') === (string) $i ? ' selected' : '' ?>>Day <?= $i ?></option><?php endfor; ?></select></label>
        <label>Each term, days after it starts <input name="term_offset" type="number" min="0" max="99" value="<?= $val('term_offset') ?: 0 ?>" class="tiny-wide"></label>
      </div>
      <?php if (!$hasTerms): ?><p class="muted small">“Every school term” uses the term dates in Clients → Terms. None are set up for the coming term yet.</p><?php endif; ?>
    </fieldset>
    <div class="form-row">
      <label>Show it this many days ahead <input name="lead_days" type="number" min="0" max="30" value="<?= $val('lead_days') ?>" class="tiny-wide"></label>
      <label>Priority <select name="priority"><?php foreach (STAFF_TASK_PRIORITY as $k => $v): ?><option value="<?= $k ?>"<?= ($in['priority'] ?? 'medium') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    </div>
    <p class="muted small">Weekday tasks always appear on the day.</p>
    <label>Details <span class="muted small">(optional)</span><textarea name="description" rows="3" maxlength="4000"><?= $val('description') ?></textarea></label>
    <div class="row-buttons">
      <button class="button" type="submit">Save</button>
      <a href="/tasks/repeating">Cancel</a>
    </div>
  </form>
  <?php if ($s): ?>
  <hr>
  <p class="small"><?= (int) $s['active'] ? 'Next due ' . staff_e(staff_task_due_label($s['next_due'])) . '.' : 'Paused.' ?> Tasks already made stay on the person’s list.</p>
  <form method="post" action="/tasks/repeating/<?= staff_e($s['id']) ?>" class="inline-form"><?= staff_csrf_field($session) ?>
    <input type="hidden" name="active" value="<?= (int) $s['active'] ? '0' : '1' ?>">
    <button class="button secondary small-btn" type="submit"><?= (int) $s['active'] ? 'Pause' : 'Start again' ?></button></form>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
