<?php
/** My teaching records. Expects $emp, $ctx, $forms, $onTimetable, $records, optional $formError, $errorFor, $input. */
ob_start();
require __DIR__ . '/part-teach-tabs.php';
?>
<?php if (!$emp): ?>
<section class="panel"><p>Your sign-in isn’t linked to a staff record. Ask HR.</p></section>
<?php elseif (!$onTimetable): ?>
<section class="panel"><p>You aren’t on any school’s timetable, so there are no daily teaching records for you.</p>
  <?php if (!empty($plansUser)): ?><p><a href="/teaching/schools">Open term plans and timetables</a></p><?php endif; ?></section>
<?php else: ?>
  <?php if (!$ctx['schools']): ?>
  <p class="notice">Daily records start once Operations approves your school’s timetable.</p>
  <?php elseif (!$forms): ?>
  <p class="notice">Nothing owed. A record is due each day you’re timetabled and clocked in.</p>
  <?php else: ?>
  <p class="notice"><?= count($forms) ?> record<?= count($forms) === 1 ? '' : 's' ?> to file.
    <?= $ctx['can_skip'] ? 'You can clock out first today, but not with 2 earlier days owed or on your last school day of the week.' : 'File ' . (count($forms) === 1 ? 'it' : 'them') . ' before you clock out.' ?></p>
  <?php foreach ($forms as $f): $k = $f['client_id'] . '|' . $f['date']; $old = ($errorFor ?? '') === $k ? ($input ?? null) : ($f['returned']['input'] ?? null); $err = ($errorFor ?? '') === $k ? ($formError ?? null) : null;
    require __DIR__ . '/part-record-form.php'; endforeach; ?>
  <?php endif; ?>

<section class="panel flush">
  <div class="panel-head pad"><h3>My recent records</h3></div>
  <?php if (!$records): ?><p class="muted pad">None yet.</p><?php else: $showWho = false; require __DIR__ . '/part-record-table.php'; endif; ?>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
