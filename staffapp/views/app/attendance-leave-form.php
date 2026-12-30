<?php
/** Ask for leave. Expects $emp, $types, $balances, $input, optional $error. */
$left = array_column($balances, 'left', 'id');
ob_start();
require __DIR__ . '/part-att-tabs.php';
?>
<section class="panel narrow">
  <?php if (!$emp): ?>
  <p>Your sign-in isn’t linked to a staff record. Ask HR.</p>
  <?php else: ?>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/attendance/leave/new" class="form" enctype="multipart/form-data"><?= staff_csrf_field($session) ?>
    <label>Kind of leave <select name="leave_type_id" required>
      <?php foreach ($types as $t): $l = $left[$t['id']] ?? null; ?><option value="<?= staff_e($t['id']) ?>"<?= ($input['leave_type_id'] ?? '') === $t['id'] ? ' selected' : '' ?>><?= staff_e($t['name']) ?><?= $l !== null ? " ($l days left)" : '' ?></option><?php endforeach; ?>
    </select></label>
    <div class="form-row">
      <label>First day <input type="date" name="start_date" required value="<?= staff_e($input['start_date'] ?? '') ?>"></label>
      <label>Last day <input type="date" name="end_date" value="<?= staff_e($input['end_date'] ?? '') ?>"><span class="muted small">Leave blank for one day</span></label>
    </div>
    <label>What it’s for <textarea name="reason" rows="3" maxlength="600" required><?= staff_e($input['reason'] ?? '') ?></textarea></label>
    <label>Document <span class="muted small">(optional: a sick note or letter; PDF or photo, up to 4 MB)</span><input type="file" name="document" accept=".pdf,image/jpeg,image/png,image/webp"></label>
    <div class="row-buttons"><button class="button" type="submit">Send request</button><a class="button secondary" href="/attendance/leave">Cancel</a></div>
  </form>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
