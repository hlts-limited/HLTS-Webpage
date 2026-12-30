<?php
/** The head teacher's monthly yes/no (no sign-in). Expects $f (or null with $gone), $token, $teachers, $open, optional $error, $input. */
$title = 'Monthly confirmation';
$foot = 'Questions? Contact HLTS through <a href="https://hltsltd.com/contact">hltsltd.com</a>.';
ob_start();
?>
<?php if (!$f): ?>
<h1>Link not available</h1>
<p class="muted"><?= staff_e($gone) ?></p>
<?php elseif ($f['answered_at']): ?>
<h1>Thank you</h1>
<p>Your answer for <?= staff_e($f['client_name']) ?> (<?= staff_e(staff_kpi_period_label($f['period'])) ?>) has been recorded: <strong><?= $f['answer'] === 'yes' ? 'Yes' : 'No' ?></strong>.</p>
<?php elseif (!$open): ?>
<h1>Link expired</h1>
<p class="muted">Please ask HLTS for a new link.</p>
<?php else: ?>
<h1><?= staff_e($f['client_name']) ?></h1>
<p class="muted"><?= staff_e(staff_kpi_period_label($f['period'])) ?></p>
<?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
<form method="post" action="/confirm/<?= staff_e($token) ?>" class="form">
  <fieldset>
    <legend class="confirm-q">In <?= staff_e(date('F', strtotime($f['period'] . '-01'))) ?>, did HLTS’s ICT teacher<?= count($teachers) > 1 ? 's' : '' ?><?= $teachers ? ' (' . staff_e(implode(', ', array_column($teachers, 'full_name'))) . ')' : '' ?> hold the classes on the timetable, give and mark the work, and do the practicals as planned?</legend>
    <div class="day-picks">
      <label class="check"><input type="radio" name="answer" value="yes"<?= ($input['answer'] ?? '') === 'yes' ? ' checked' : '' ?>> Yes</label>
      <label class="check"><input type="radio" name="answer" value="no"<?= ($input['answer'] ?? '') === 'no' ? ' checked' : '' ?>> No</label>
    </div>
  </fieldset>
  <label>If no, what went wrong? <span class="muted small">(optional for yes)</span><textarea name="comment" rows="3" maxlength="1000"><?= staff_e((string) ($input['comment'] ?? '')) ?></textarea></label>
  <label>Your name <input name="name" maxlength="120" required autocomplete="name" value="<?= staff_e((string) ($input['name'] ?? '')) ?>"></label>
  <button class="button" type="submit">Send</button>
</form>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/pay-layout.php';
