<?php
/** One school: term dates, classes and plans, timetable. Expects $client, $term, $terms, $schoolTerm, $classes, $slots, $review, $posted, $plans, $templates, $canEdit, $canManage, $canApprove. */
$tq = $term ? '<input type="hidden" name="term_id" value="' . staff_e($term['id']) . '">' : '';
$status = $review['status'];
ob_start();
require __DIR__ . '/part-teach-tabs.php';
?>
<div class="toolbar">
  <?php if ($term): $action = '/teaching/schools/' . $client['id']; require __DIR__ . '/part-term-pick.php'; endif; ?>
  <a class="small" href="/teaching/schools">All schools</a>
</div>

<section class="panel">
  <h3>Term dates<?= $term ? ': ' . staff_e($term['name']) : '' ?></h3>
  <?php if (!$term): ?><p class="muted">No terms yet.</p>
  <?php else: ?>
    <p><?= $schoolTerm ? 'Week 1 starts ' . staff_e(date('D j M Y', strtotime($schoolTerm['resumes_on']))) . ($schoolTerm['break_weeks'] ? '. Closed the weeks of ' . staff_e(implode(', ', array_map(fn ($d) => date('j M', strtotime($d)), staff_teach_breaks($schoolTerm['break_weeks'])))) : '') . '.' : '<span class="chip warn">Not set</span> Week numbers (and so the week’s plan) need the resumption date.' ?></p>
    <?php if ($canManage): ?>
    <form method="post" action="/teaching/schools/<?= staff_e($client['id']) ?>/term" class="form"><?= staff_csrf_field($session) ?><?= $tq ?>
      <div class="form-row">
        <label>Resumes on <input type="date" name="resumes_on" required value="<?= staff_e($schoolTerm['resumes_on'] ?? $term['start_date']) ?>"></label>
        <label>Break weeks <span class="muted small">(any date in each week, comma-separated)</span><input name="break_weeks" value="<?= staff_e(str_replace(',', ', ', (string) ($schoolTerm['break_weeks'] ?? ''))) ?>" placeholder="2027-02-15"></label>
      </div>
      <div class="row-buttons"><button class="button secondary small-btn" type="submit">Save term dates</button></div>
    </form>
    <?php endif; ?>
  <?php endif; ?>
</section>

<section class="panel flush">
  <div class="panel-head pad"><h3>Classes</h3><span class="muted small"><?= $canManage ? 'Copy a scheme of work to each class for the term' : 'Operations sets each class’s plan' ?></span></div>
  <?php if ($classes): ?>
  <table class="table dense cards">
    <thead><tr><th>Class</th><th>Level</th><th>Plan this term</th><?php if ($canEdit || $canManage): ?><th><span class="visually-hidden">Change</span></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($classes as $c): $p = $plans[$c['id']] ?? null; $match = array_filter($templates, fn ($t) => mb_strtolower($t['level']) === mb_strtolower($c['level'])); ?>
      <tr>
        <td class="c-main c-top" data-label="Class"><?= staff_e($c['name']) ?></td>
        <td data-label="Level"><?= staff_e($c['level']) ?></td>
        <td data-label="Plan"><?php if ($p): ?><a href="/teaching/class-plans/<?= staff_e($p['id']) ?>"><?= staff_e($p['source_title'] ?? 'Own plan') ?></a> <span class="muted small"><?= (int) $p['items'] ?> topics</span><?php else: ?><span class="chip warn">None</span><?php endif; ?></td>
        <?php if ($canEdit || $canManage): ?>
        <td class="c-block actions-cell">
          <details class="inline-edit"><summary class="small">Change</summary>
            <?php if ($canManage && $term && $templates): ?>
            <form method="post" action="/teaching/schools/<?= staff_e($client['id']) ?>/plan" class="form"><?= staff_csrf_field($session) ?><?= $tq ?>
              <input type="hidden" name="class_id" value="<?= staff_e($c['id']) ?>">
              <label>Copy a scheme <select name="template_id"><?php foreach (($match ?: $templates) as $t): ?><option value="<?= staff_e($t['id']) ?>"><?= staff_e($t['title']) ?></option><?php endforeach; ?></select></label>
              <button class="button small-btn" type="submit"<?= $p ? ' data-confirm="Replace this class’s plan for the term (and any changes made to it)?"' : '' ?>><?= $p ? 'Replace plan' : 'Copy plan' ?></button>
            </form>
            <?php endif; ?>
            <?php if ($canEdit): ?>
            <form method="post" action="/teaching/schools/<?= staff_e($client['id']) ?>/class-remove/<?= staff_e($c['id']) ?>" class="form"><?= staff_csrf_field($session) ?><?= $tq ?>
              <button class="button secondary small-btn" type="submit" data-confirm="Take <?= staff_e($c['name']) ?> off the list and the timetable? Past records stay.">Remove class</button>
            </form>
            <?php endif; ?>
          </details>
        </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php else: ?><p class="muted pad">No classes yet.</p><?php endif; ?>
  <?php if ($canEdit): ?>
  <form method="post" action="/teaching/schools/<?= staff_e($client['id']) ?>/class" class="form pad"><?= staff_csrf_field($session) ?><?= $tq ?>
    <div class="form-row">
      <label>New class <input name="name" maxlength="60" required placeholder="e.g. JSS1 Gold"></label>
      <label>Level <input name="level" maxlength="40" required placeholder="e.g. JSS1" list="levels"></label>
    </div>
    <datalist id="levels"><?php foreach (array_unique(array_column($templates, 'level')) as $lv): ?><option value="<?= staff_e($lv) ?>"><?php endforeach; ?></datalist>
    <div class="row-buttons"><button class="button secondary small-btn" type="submit">Add class</button></div>
  </form>
  <?php endif; ?>
</section>

<section class="panel flush" id="timetable">
  <div class="panel-head pad"><h3>Timetable</h3><span class="chip<?= in_array($status, ['approved'], true) ? '' : ' warn' ?>"><?= STAFF_TT_STATUS[$status] ?></span></div>
  <?php if ($status === 'returned' && $review['note']): ?><p class="alert pad-x">Returned: <?= staff_e($review['note']) ?></p><?php endif; ?>
  <?php if ($review['records_from']): ?><p class="muted small pad-x">Daily records started <?= staff_e(date('j M Y', strtotime($review['records_from']))) ?>. Changes go back to Operations for approval.</p><?php endif; ?>
  <?php if ($slots): ?>
  <table class="table dense cards">
    <thead><tr><th>Day</th><th>Class</th><th>Teacher</th><th>Period</th><?php if ($canEdit): ?><th><span class="visually-hidden">Remove</span></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($slots as $s): ?>
      <tr>
        <td class="c-main c-top" data-label="Day"><?= staff_e(STAFF_ATT_WEEKDAYS[$s['weekday']] ?? $s['weekday']) ?></td>
        <td data-label="Class"><?= staff_e($s['class_name']) ?></td>
        <td data-label="Teacher"><?= staff_e($s['full_name']) ?></td>
        <td class="<?= $s['period'] ? '' : 'c-hide' ?>" data-label="Period"><?= staff_e((string) $s['period']) ?></td>
        <?php if ($canEdit): ?><td class="c-block actions-cell"><form method="post" action="/teaching/schools/<?= staff_e($client['id']) ?>/slot-remove/<?= staff_e($s['id']) ?>" class="inline"><?= staff_csrf_field($session) ?><?= $tq ?><button class="link small" type="submit">Remove</button></form></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php else: ?><p class="muted pad">No lessons yet.</p><?php endif; ?>

  <?php if ($canEdit && $classes): ?>
  <form method="post" action="/teaching/schools/<?= staff_e($client['id']) ?>/slot" class="form pad"><?= staff_csrf_field($session) ?><?= $tq ?>
    <h4>Add a lesson</h4>
    <?php if (!$posted): ?><p class="muted small">Nobody is posted to this school yet. Ops posts staff under Attendance → Postings.</p><?php endif; ?>
    <div class="form-row">
      <label>Class <select name="class_id" required><?php foreach ($classes as $c): ?><option value="<?= staff_e($c['id']) ?>"><?= staff_e($c['name']) ?></option><?php endforeach; ?></select></label>
      <label>Teacher <select name="employee_id" required><?php foreach ($posted as $p): ?><option value="<?= staff_e($p['id']) ?>"><?= staff_e($p['full_name']) ?></option><?php endforeach; ?></select></label>
    </div>
    <fieldset class="plain-fieldset"><legend>Days</legend><div class="day-picks"><?php foreach (STAFF_ATT_WEEKDAYS as $k => $l): ?><label class="check"><input type="checkbox" name="weekdays[]" value="<?= $k ?>"> <?= $l ?></label><?php endforeach; ?></div></fieldset>
    <label>Period <span class="muted small">(optional, e.g. Period 3 or 10:00)</span><input name="period" maxlength="40"></label>
    <div class="row-buttons"><button class="button secondary small-btn" type="submit">Add lesson</button></div>
  </form>
  <?php endif; ?>

  <?php if ($canEdit && $slots && in_array($status, ['draft', 'returned', 'none'], true)): ?>
  <form method="post" action="/teaching/schools/<?= staff_e($client['id']) ?>/submit" class="row-buttons pad"><?= staff_csrf_field($session) ?><?= $tq ?>
    <button class="button" type="submit">Send to Operations for approval</button>
  </form>
  <?php endif; ?>
  <?php if ($canApprove && $status === 'submitted'): ?>
  <form method="post" action="/teaching/schools/<?= staff_e($client['id']) ?>/review" class="form pad"><?= staff_csrf_field($session) ?><?= $tq ?>
    <label>Note <span class="muted small">(needed to return it)</span><input name="note" maxlength="1000"></label>
    <div class="row-buttons">
      <button class="button" type="submit" name="decision" value="approve"><?= $review['records_from'] ? 'Approve' : 'Approve: daily records start today' ?></button>
      <button class="button secondary" type="submit" name="decision" value="return">Return to the supervisor</button>
    </div>
  </form>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
