<?php
/** A school's weekly summary. Expects $schools, $client, $week, $recent, $summary, $row, $deadline, $now, $canFile. */
ob_start();
require __DIR__ . '/part-teach-tabs.php';
$wkLabel = fn (string $w) => date('j M', strtotime($w)) . ' – ' . date('j M', strtotime("$w +4 days"));
?>
<?php if (!$schools): ?>
<section class="panel"><p class="muted">No schools with daily records yet. Summaries start once a school’s timetable is approved.</p></section>
<?php else: ?>
<div class="toolbar">
  <form method="get" action="/teaching/weeks" class="form inline wrap filters">
    <label>School <select name="school" data-autosubmit><?php foreach ($schools as $s): ?><option value="<?= staff_e($s['id']) ?>"<?= $client && $client['id'] === $s['id'] ? ' selected' : '' ?>><?= staff_e($s['name']) ?></option><?php endforeach; ?></select></label>
    <label>Week <select name="week" data-autosubmit><?php foreach ($recent as $w): ?><option value="<?= staff_e($w['week']) ?>"<?= $w['week'] === $week ? ' selected' : '' ?>><?= staff_e($wkLabel($w['week'])) ?><?= $w['row'] ? ' · filed' : '' ?></option><?php endforeach; ?></select></label>
    <noscript><button class="button secondary small-btn" type="submit">Show</button></noscript>
  </form>
</div>

<section class="panel flush">
  <div class="panel-head pad"><h3>Week of <?= staff_e($wkLabel($week)) ?></h3>
    <?php if ($row): ?><span class="chip<?= (int) $row['late'] ? ' warn' : '' ?>"><?= (int) $row['late'] ? 'Filed late' : 'Filed' ?></span>
    <?php elseif ($now > $deadline['due']): ?><span class="chip bad">Not filed</span>
    <?php else: ?><span class="muted small">Due <?= staff_e(date('D j M, H:i', strtotime($deadline['due']))) ?></span><?php endif; ?></div>
  <?php if (!$summary): ?><p class="muted pad">Nobody is on this school’s timetable.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Teacher</th><th class="num">Records</th><th class="num">Lessons</th><th>Done this week</th></tr></thead>
    <tbody>
    <?php foreach ($summary as $p): $missing = max(0, $p['due'] - $p['filed']); ?>
      <tr>
        <td class="c-main c-top" data-label="Teacher"><?= staff_e($p['name']) ?></td>
        <td class="num" data-label="Records"><?= (int) $p['filed'] ?> of <?= (int) max($p['due'], $p['filed']) ?><?= $missing ? ' <span class="chip warn">' . $missing . ' missing</span>' : '' ?><?= $p['late'] ? ' <span class="muted small">(' . (int) $p['late'] . ' late)</span>' : '' ?></td>
        <td class="num" data-label="Lessons"><?= (int) $p['lessons'] ?><?= $p['not_taught'] ? ' <span class="chip warn">' . (int) $p['not_taught'] . ' not taught</span>' : '' ?></td>
        <td data-label="Done"><span class="small"><?= $p['done'] ? staff_e(implode(' · ', array_map(fn ($k, $n) => STAFF_TEACH_ITEMS[$k] . ($n > 1 ? " ×$n" : ''), array_keys($p['done']), $p['done']))) : '—' ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <?php if ($row): ?>
    <div class="pad"><p class="small muted">Filed by <?= staff_e((string) $row['filed_name']) ?>, <?= staff_e(staff_when($row['filed_at'], 'D j M, H:i')) ?></p>
    <p><?= $row['concerns'] ? nl2br(staff_e($row['concerns'])) : '<span class="muted">No concerns raised.</span>' ?></p></div>
  <?php elseif ($canFile): ?>
    <?php if ($now < $deadline['opens']): ?><p class="muted pad">You can file this week’s summary from Friday 12:00.</p>
    <?php else: ?>
    <form method="post" action="/teaching/weeks/<?= staff_e($client['id']) ?>" class="form pad"><?= staff_csrf_field($session) ?>
      <input type="hidden" name="week" value="<?= staff_e($week) ?>">
      <label>Concerns and complaints <span class="muted small">(anything the records don’t show: the school’s complaints, a teacher’s conduct, equipment; leave empty if none)</span><textarea name="concerns" rows="4" maxlength="4000"></textarea></label>
      <p class="muted small">On time until Monday 10:00. Late summaries count half in your KPI.</p>
      <div class="row-buttons"><button class="button" type="submit">File weekly summary</button></div>
    </form>
    <?php endif; ?>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
