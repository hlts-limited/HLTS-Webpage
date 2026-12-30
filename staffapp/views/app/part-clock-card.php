<?php
/** The clock-in card. Expects $session, $card (from staff_att_today) and optional $back ('/' on Home). */
$row = $card['row'];
$in = $row['clock_in'] ?? null;
$out = $row['clock_out'] ?? null;
$back = $back ?? '/attendance';
?>
<section class="panel clock-card">
  <div class="panel-head"><h3>Clock in</h3><span class="muted small"><?= staff_e(date('l j F', strtotime(staff_fin_today()))) ?></span></div>
  <?php if ($card['holiday']): ?>
    <p><strong><?= staff_e($card['holiday']['name']) ?></strong>: a public holiday. No need to clock in.</p>
  <?php elseif ($card['weekend'] && !$in): ?>
    <p class="muted">It’s the weekend. No need to clock in.</p>
  <?php elseif ($card['leave'] && !$in): ?>
    <p>You’re on <?= staff_e(mb_strtolower($card['leave']['type_name'])) ?> until <?= staff_e(date('j M', strtotime($card['leave']['end_date']))) ?>.</p>
  <?php else: ?>
    <div class="clock-times">
      <div><span class="muted small">In</span><strong><?= $in ? staff_e(staff_when($in, 'H:i')) : '—' ?></strong></div>
      <div><span class="muted small">Out</span><strong><?= $out ? staff_e(staff_when($out, 'H:i')) : '—' ?></strong></div>
      <div><span class="muted small">Today</span><?php if ($row): ?><span class="chip<?= in_array($row['status'], ['late', 'absent'], true) ? ' warn' : '' ?>"><?= staff_e(STAFF_ATT_STATUS[$row['status']] ?? $row['status']) ?></span><?php else: ?><span class="muted">Not in yet</span><?php endif; ?></div>
    </div>
    <?php if (!$card['expected'] && !$in): ?>
      <p class="muted small">You aren’t posted to a school today.</p>
    <?php elseif (!$in || !$out): $tc = $card['teaching']; ?>
    <?php if ($in && $tc['owed']): $n = count($tc['owed']); ?>
    <p class="notice"><?= $tc['can_skip'] ? 'Before you clock out, file today’s teaching record.' : 'File your teaching record' . ($n > 1 ? 's' : '') . ' before you clock out' . ($tc['last_day'] ? ': it’s your last school day this week.' : ': ' . $n . ' days are owed.') ?> <a href="/teaching">File <?= $n > 1 ? "$n records" : 'it' ?> now</a></p>
    <?php endif; ?>
    <form method="post" action="/attendance/clock" class="clock-form"<?= $card['needs_location'] && !$in ? ' data-clock-location' : '' ?>><?= staff_csrf_field($session) ?>
      <input type="hidden" name="kind" value="<?= $in ? 'out' : 'in' ?>">
      <input type="hidden" name="back" value="<?= staff_e($back) ?>">
      <input type="hidden" name="lat"><input type="hidden" name="lng"><input type="hidden" name="accuracy">
      <button class="button wide" type="submit"><?= $in ? 'Clock out' : 'Clock in' ?></button>
      <p class="muted small clock-hint" aria-live="polite"><?php if (!$in): ?>Late after <?= staff_e($card['late_after']) ?>.<?= $card['needs_location'] ? ' Your phone’s location is checked: allow it when asked.' : '' ?><?php endif; ?></p>
    </form>
    <?php else: ?>
      <p class="muted small">Done for today.</p>
    <?php endif; ?>
  <?php endif; ?>
</section>
