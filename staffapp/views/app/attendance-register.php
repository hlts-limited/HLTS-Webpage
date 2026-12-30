<?php
/** The day's register. Expects $date, $today, $register, $counts, $holiday, $weekend, $blocked, $lateAfter, $locationOn. */
$canEdit = staff_can($session['roles'], 'attendance.edit');
$canFor = staff_can($session['roles'], 'attendance.clockFor') && $date === $today;
$prev = date('Y-m-d', strtotime("$date -1 day"));
$next = date('Y-m-d', strtotime("$date +1 day"));
$waiting = $date < $today && !$weekend && !$holiday && $counts['waiting'] > 0;
ob_start();
require __DIR__ . '/part-att-tabs.php';
?>
<div class="toolbar">
  <form method="get" action="/attendance/register" class="form inline wrap filters">
    <label>Day <input type="date" name="date" value="<?= staff_e($date) ?>" max="<?= $today ?>" data-autosubmit></label>
    <a class="button secondary small-btn" href="/attendance/register?date=<?= $prev ?>">Day before</a>
    <?php if ($date < $today): ?><a class="button secondary small-btn" href="/attendance/register?date=<?= $next ?>">Next day</a><?php endif; ?>
    <?php if ($date !== $today): ?><a class="button secondary small-btn" href="/attendance/register">Today</a><?php endif; ?>
  </form>
  <p class="muted small">Late after <?= staff_e($lateAfter) ?> · location check <?= $locationOn ? 'on' : 'off' ?></p>
</div>

<?php if ($holiday || $weekend): ?>
<p class="notice"><?= $holiday ? staff_e($holiday['name']) . ' (public holiday).' : 'Weekend.' ?> Nobody is expected.</p>
<?php endif; ?>

<div class="stat-grid">
  <section class="panel stat"><h3>Clocked in</h3><p class="stat-num"><?= $counts['in'] ?></p><p class="muted small">of <?= $counts['expected'] ?> expected</p></section>
  <section class="panel stat"><h3>Late</h3><p class="stat-num<?= $counts['late'] ? ' warn-text' : '' ?>"><?= $counts['late'] ?></p><p class="muted small">After <?= staff_e($lateAfter) ?></p></section>
  <section class="panel stat"><h3>Absent</h3><p class="stat-num<?= $counts['absent'] ? ' warn-text' : '' ?>"><?= $counts['absent'] ?></p><p class="muted small"><?= $date === $today ? 'Marked after the day ends' : 'No clock-in' ?></p></section>
  <section class="panel stat"><h3>On leave</h3><p class="stat-num"><?= $counts['leave'] ?></p><p class="muted small"><?= $counts['waiting'] ?> not in yet</p></section>
</div>

<?php if ($waiting && $canEdit): ?>
<form method="post" action="/attendance/register/close" class="notice row-between"><?= staff_csrf_field($session) ?>
  <input type="hidden" name="date" value="<?= staff_e($date) ?>">
  <span><?= $counts['waiting'] ?> expected <?= $counts['waiting'] === 1 ? 'person has' : 'people have' ?> no record for this day. This happens each night by itself.</span>
  <button class="button secondary small-btn" type="submit" data-confirm="Mark everyone without a record absent (or on leave)?">Close the day now</button>
</form>
<?php endif; ?>

<section class="panel flush">
  <table class="table dense cards att-table">
    <thead><tr><th>Name</th><th>Status</th><th>In</th><th>Out</th><th class="opt">Where</th><?php if ($canEdit || $canFor): ?><th><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($register as $p): $r = $p['row']; $s = $r['status'] ?? null; ?>
      <tr<?= !$p['expected'] && !$r ? ' class="dim"' : '' ?>>
        <td class="c-main c-top" data-label="Name"><a class="person-cell" href="/attendance/people/<?= staff_e($p['id']) ?>?month=<?= substr($date, 0, 7) ?>"><?= staff_avatar_for_employee($p['id'], $p['full_name'], 'small') ?> <span><?= staff_e($p['full_name']) ?></span></a></td>
        <td class="c-pill" data-label="Status">
          <?php if ($s): ?><span class="chip<?= in_array($s, ['late', 'absent'], true) ? ' warn' : '' ?>"><?= staff_e(STAFF_ATT_STATUS[$s]) ?></span>
          <?php elseif ($p['leave']): ?><span class="chip">On leave</span>
          <?php elseif (!$p['expected']): ?><span class="muted small"><?= $p['role'] === 'ceo' ? 'Doesn’t clock in' : 'Not due today' ?></span>
          <?php else: ?><span class="muted small">Not in yet</span><?php endif; ?>
          <?php if (!empty($r['geo_flag'])): ?> <span class="chip bad" title="<?= staff_e($r['geo_flag']) ?>">Check location</span><?php endif; ?>
        </td>
        <td class="<?= empty($r['clock_in']) ? 'c-hide' : '' ?>" data-label="In"><?= !empty($r['clock_in']) ? staff_e(staff_when($r['clock_in'], 'H:i')) : '—' ?></td>
        <td class="<?= empty($r['clock_out']) ? 'c-hide' : '' ?>" data-label="Out"><?= !empty($r['clock_out']) ? staff_e(staff_when($r['clock_out'], 'H:i')) : '—' ?></td>
        <td class="opt c-block<?= empty($r['site_name']) && empty($r['note']) ? ' c-hide' : '' ?>" data-label="Where"><span class="small"><?= staff_e($r['site_name'] ?? '') ?><?php if (!empty($r['distance_meters'])): ?> <span class="muted">(<?= staff_e(staff_att_format_distance((int) $r['distance_meters'])) ?>)</span><?php endif; ?><?php if (!empty($r['note'])): ?><br><span class="muted"><?= staff_e($r['note']) ?></span><?php endif; ?></span></td>
        <?php if ($canEdit || $canFor): ?>
        <td class="c-block actions-cell">
          <?php if ($canFor && empty($r['clock_in']) && $p['role'] !== 'ceo'): ?>
          <form method="post" action="/attendance/register/clock-for" class="inline"><?= staff_csrf_field($session) ?><input type="hidden" name="employee_id" value="<?= staff_e($p['id']) ?>"><input type="hidden" name="kind" value="in"><button class="link small" type="submit" data-confirm="Clock <?= staff_e($p['full_name']) ?> in now?">Clock in</button></form>
          <?php elseif ($canFor && empty($r['clock_out']) && $p['role'] !== 'ceo'): ?>
          <form method="post" action="/attendance/register/clock-for" class="inline"><?= staff_csrf_field($session) ?><input type="hidden" name="employee_id" value="<?= staff_e($p['id']) ?>"><input type="hidden" name="kind" value="out"><button class="link small" type="submit" data-confirm="Clock <?= staff_e($p['full_name']) ?> out now?">Clock out</button></form>
          <?php endif; ?>
          <?php if ($canEdit): ?>
          <details class="inline-edit"><summary class="small">Change</summary>
            <form method="post" action="/attendance/register/correct" class="form"><?= staff_csrf_field($session) ?>
              <input type="hidden" name="employee_id" value="<?= staff_e($p['id']) ?>"><input type="hidden" name="work_date" value="<?= staff_e($date) ?>">
              <label>Status <select name="status"><?php foreach (STAFF_ATT_STATUS as $k => $l): ?><option value="<?= $k ?>"<?= ($s ?? '') === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
              <label>Reason <input name="note" required minlength="3" maxlength="300" placeholder="e.g. Was at a school visit"></label>
              <button class="button small-btn" type="submit">Save</button>
            </form>
          </details>
          <?php endif; ?>
        </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<?php if ($blocked): ?>
<section class="panel flush" id="blocked">
  <div class="panel-head pad"><h3>Blocked clock-ins</h3><span class="muted small">Last 14 days</span></div>
  <table class="table dense cards">
    <thead><tr><th>Who</th><th>When</th><th>Why</th><th class="opt">Where the phone was</th></tr></thead>
    <tbody>
    <?php foreach ($blocked as $b): ?>
      <tr><td class="c-main c-top" data-label="Who"><?= staff_e($b['full_name']) ?></td>
        <td data-label="When"><?= staff_e(staff_when_short($b['at'])) ?></td>
        <td class="c-block" data-label="Why"><?= staff_e($b['reason']) ?></td>
        <td class="opt c-block<?= empty($r['site_name']) && empty($r['note']) ? ' c-hide' : '' ?>" data-label="Where"><?php if ($b['latitude'] !== null): ?><a href="https://www.google.com/maps?q=<?= (float) $b['latitude'] ?>,<?= (float) $b['longitude'] ?>" target="_blank" rel="noopener">Map</a> <span class="muted small">±<?= (int) $b['accuracy_meters'] ?> m<?= $b['site_name'] ? ', ' . staff_e(staff_att_format_distance((int) $b['distance_meters'])) . ' from ' . staff_e($b['site_name']) : '' ?></span><?php else: ?><span class="muted small">Not shared</span><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
