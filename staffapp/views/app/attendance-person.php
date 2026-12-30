<?php
/** One person's month. Expects $emp, $month, $from, $to, $days, $expected, $history, $holidays, $payroll, $postings, $balances. */
$canEdit = staff_can($session['roles'], 'attendance.edit');
$prevM = date('Y-m', strtotime("$month-01 -1 month"));
$nextM = date('Y-m', strtotime("$month-01 +1 month"));
ob_start();
require __DIR__ . '/part-att-tabs.php';
?>
<div class="toolbar">
  <div class="person-cell big"><?= staff_avatar_for_employee($emp['id'], $emp['full_name'], 'small') ?> <span><strong><?= staff_e($emp['full_name']) ?></strong><br><span class="muted small"><?= staff_e(trim(($emp['position'] ?? '') . ' · ' . $emp['employee_code'], ' ·')) ?></span></span></div>
  <div class="row-buttons">
    <a class="button secondary small-btn" href="?month=<?= $prevM ?>" aria-label="Month before">‹</a>
    <strong><?= staff_e(date('F Y', strtotime("$month-01"))) ?></strong>
    <?php if ($nextM <= substr(staff_fin_today(), 0, 7)): ?><a class="button secondary small-btn" href="?month=<?= $nextM ?>" aria-label="Next month">›</a><?php endif; ?>
  </div>
</div>

<div class="stat-grid three">
  <section class="panel stat"><h3>Late days</h3><p class="stat-num<?= $payroll['late_days'] ? ' warn-text' : '' ?>"><?= (int) $payroll['late_days'] ?></p><p class="muted small">Count toward payroll</p></section>
  <section class="panel stat"><h3>Absent days</h3><p class="stat-num<?= $payroll['absent_days'] ? ' warn-text' : '' ?>"><?= (int) $payroll['absent_days'] ?></p><p class="muted small">Leave and holidays don’t count</p></section>
  <section class="panel stat"><h3>Posted to</h3><p class="stat-text"><?= $postings ? staff_e(implode(', ', array_map(fn ($p) => $p['client_name'] . ' (' . staff_posting_days_label($p['days']) . ')', $postings))) : '<span class="muted">No school: every weekday</span>' ?></p></section>
</div>

<section class="panel flush">
  <table class="table dense cards att-table">
    <thead><tr><th>Day</th><th>Status</th><th>In</th><th>Out</th><th class="opt">Note</th><?php if ($canEdit): ?><th><span class="visually-hidden">Change</span></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach (array_reverse($days) as $d): $r = $history[$d] ?? null; $s = $r['status'] ?? (isset($holidays[$d]) ? 'holiday' : null); ?>
      <tr<?= !$r && !isset($expected[$d]) ? ' class="dim"' : '' ?>>
        <td class="c-main c-top" data-label="Day"><?= staff_e(date('D j M', strtotime($d))) ?></td>
        <td class="c-pill" data-label="Status"><?php if ($s): ?><span class="chip<?= in_array($s, ['late', 'absent'], true) ? ' warn' : '' ?>"><?= staff_e(STAFF_ATT_STATUS[$s]) ?></span><?php else: ?><span class="muted small"><?= isset($expected[$d]) ? ($d === staff_fin_today() ? 'Not in yet' : 'No record') : 'Not due' ?></span><?php endif; ?></td>
        <td class="<?= empty($r['clock_in']) ? 'c-hide' : '' ?>" data-label="In"><?= !empty($r['clock_in']) ? staff_e(staff_when($r['clock_in'], 'H:i')) : '—' ?></td>
        <td class="<?= empty($r['clock_out']) ? 'c-hide' : '' ?>" data-label="Out"><?= !empty($r['clock_out']) ? staff_e(staff_when($r['clock_out'], 'H:i')) : '—' ?></td>
        <td class="opt c-block<?= empty($r['site_name']) && empty($r['note']) && empty($r['geo_flag']) ? ' c-hide' : '' ?>" data-label="Note"><span class="small"><?= staff_e(trim(($r['site_name'] ?? '') . ($r && $r['note'] ? ' · ' . $r['note'] : ''), ' ·')) ?></span><?php if (!empty($r['geo_flag'])): ?> <span class="chip bad" title="<?= staff_e($r['geo_flag']) ?>">Check location</span><?php endif; ?></td>
        <?php if ($canEdit): ?>
        <td class="c-block actions-cell">
          <details class="inline-edit"><summary class="small">Change</summary>
            <form method="post" action="/attendance/register/correct" class="form"><?= staff_csrf_field($session) ?>
              <input type="hidden" name="employee_id" value="<?= staff_e($emp['id']) ?>"><input type="hidden" name="work_date" value="<?= $d ?>"><input type="hidden" name="back" value="person">
              <label>Status <select name="status"><?php foreach (STAFF_ATT_STATUS as $k => $l): ?><option value="<?= $k ?>"<?= ($s ?? '') === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
              <label>Reason <input name="note" required minlength="3" maxlength="300"></label>
              <button class="button small-btn" type="submit">Save</button>
            </form>
          </details>
        </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<section class="panel flush">
  <div class="panel-head pad"><h3>Leave in <?= substr($month, 0, 4) ?></h3></div>
  <table class="table dense cards">
    <thead><tr><th>Kind</th><th class="num">Taken</th><th class="num">Waiting</th><th class="num">Left</th></tr></thead>
    <tbody><?php foreach ($balances as $b): if (!(int) $b['used'] && !(int) $b['pending']) { continue; } ?>
      <tr><td class="c-main c-top" data-label="Kind"><?= staff_e($b['name']) ?></td><td class="num" data-label="Taken"><?= (int) $b['used'] ?></td><td class="num" data-label="Waiting"><?= (int) $b['pending'] ?></td><td class="num" data-label="Left"><?= $b['left'] === null ? '—' : (int) $b['left'] ?></td></tr>
    <?php endforeach; ?></tbody>
  </table>
  <?php if (!array_filter($balances, fn ($b) => $b['used'] || $b['pending'])): ?><p class="muted pad">None taken.</p><?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
