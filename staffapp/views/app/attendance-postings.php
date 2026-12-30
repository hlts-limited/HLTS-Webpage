<?php
/** Postings of staff to schools. Expects $show, $client, $postings, $schools, $people, $canWrite, $input, $unposted, optional $error. */
$today = staff_fin_today();
ob_start();
require __DIR__ . '/part-att-tabs.php';
?>
<p class="muted small">A teacher posted to schools is expected only on their posting days, and clocks in at that school. Office staff, and teachers not yet posted, are expected every weekday.</p>

<?php if ($unposted): ?>
<p class="notice">Teachers with no school: <?= staff_e(implode(', ', array_column($unposted, 'full_name'))) ?>. They’re expected every weekday at the office.</p>
<?php endif; ?>

<div class="toolbar">
  <form method="get" action="/attendance/postings" class="form inline wrap filters">
    <label>Show <select name="show" data-autosubmit><?php foreach (['current' => 'Current', 'coming' => 'Starting later', 'ended' => 'Ended', 'all' => 'All'] as $k => $l): ?><option value="<?= $k ?>"<?= $show === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
    <label>School <select name="school" data-autosubmit><option value="">All</option><?php foreach ($schools as $s): ?><option value="<?= staff_e($s['id']) ?>"<?= $client === $s['id'] ? ' selected' : '' ?>><?= staff_e($s['name']) ?></option><?php endforeach; ?></select></label>
  </form>
</div>

<section class="panel flush">
  <?php if (!$postings): ?><p class="muted pad">No postings here.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>School</th><th>Who</th><th>Role</th><th>Days</th><th class="opt">Dates</th><?php if ($canWrite): ?><th><span class="visually-hidden">Change</span></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($postings as $p): $ended = $p['end_date'] !== null && $p['end_date'] < $today; ?>
      <tr>
        <td class="c-main c-top" data-label="School"><a href="/clients/<?= staff_e($p['client_id']) ?>"><?= staff_e($p['client_name']) ?></a></td>
        <td data-label="Who"><a class="person-cell" href="/attendance/people/<?= staff_e($p['employee_id']) ?>"><?= staff_avatar_for_employee($p['employee_id'], $p['full_name'], 'small') ?> <span><?= staff_e($p['full_name']) ?></span></a></td>
        <td data-label="Role"><?= staff_e(STAFF_POSTING_ROLES[$p['role']] ?? $p['role']) ?></td>
        <td data-label="Days"><?= staff_e(staff_posting_days_label($p['days'])) ?></td>
        <td class="opt" data-label="Dates"><span class="small">From <?= staff_e(date('j M Y', strtotime($p['start_date']))) ?><?= $p['end_date'] ? ' to ' . staff_e(date('j M Y', strtotime($p['end_date']))) : '' ?></span><?php if ($p['end_reason']): ?><br><span class="muted small"><?= staff_e($p['end_reason']) ?></span><?php endif; ?></td>
        <?php if ($canWrite): ?>
        <td class="c-block actions-cell"><?php if (!$ended): ?>
          <details class="inline-edit"><summary class="small">Change</summary>
            <form method="post" action="/attendance/postings/<?= staff_e($p['id']) ?>/days" class="form"><?= staff_csrf_field($session) ?>
              <fieldset class="plain-fieldset"><legend class="small">Days</legend><div class="day-picks"><?php foreach (STAFF_ATT_WEEKDAYS as $k => $l): ?><label class="check"><input type="checkbox" name="days[]" value="<?= $k ?>"<?= in_array($k, explode(',', $p['days']), true) ? ' checked' : '' ?>> <?= $l ?></label><?php endforeach; ?></div></fieldset>
              <button class="button small-btn" type="submit">Save days</button>
            </form>
            <form method="post" action="/attendance/postings/<?= staff_e($p['id']) ?>/end" class="form"><?= staff_csrf_field($session) ?>
              <label>Last day <input type="date" name="end_date" value="<?= $today ?>" min="<?= staff_e($p['start_date']) ?>" required></label>
              <label>Why it’s ending <input name="reason" maxlength="300" required placeholder="e.g. Moved to another school"></label>
              <button class="button secondary small-btn" type="submit">End posting</button>
            </form>
          </details>
        <?php endif; ?></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<?php if ($canWrite): $days = (array) ($input['days'] ?? []); ?>
<section class="panel narrow" id="new">
  <h3>Post someone to a school</h3>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/attendance/postings/new" class="form"><?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label>Who <select name="employee_id" required><option value="">Choose…</option><?php foreach ($people as $p): ?><option value="<?= staff_e($p['id']) ?>"<?= ($input['employee_id'] ?? '') === $p['id'] ? ' selected' : '' ?>><?= staff_e($p['full_name']) ?></option><?php endforeach; ?></select></label>
      <label>School or client <select name="client_id" required><option value="">Choose…</option><?php foreach ($schools as $s): ?><option value="<?= staff_e($s['id']) ?>"<?= ($input['client_id'] ?? '') === $s['id'] ? ' selected' : '' ?>><?= staff_e($s['name']) ?><?= $s['kind'] !== 'school' ? ' (home lessons)' : '' ?></option><?php endforeach; ?></select></label>
    </div>
    <div class="form-row">
      <label>Role <select name="role"><?php foreach (STAFF_POSTING_ROLES as $k => $l): ?><option value="<?= $k ?>"<?= ($input['role'] ?? '') === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
      <label>Starts <input type="date" name="start_date" required value="<?= staff_e($input['start_date'] ?? '') ?>"></label>
    </div>
    <fieldset class="plain-fieldset"><legend>Days there</legend><div class="day-picks"><?php foreach (STAFF_ATT_WEEKDAYS as $k => $l): ?><label class="check"><input type="checkbox" name="days[]" value="<?= $k ?>"<?= in_array($k, $days, true) ? ' checked' : '' ?>> <?= $l ?></label><?php endforeach; ?></div></fieldset>
    <label>Note <span class="muted small">(optional)</span><input name="note" maxlength="300" value="<?= staff_e($input['note'] ?? '') ?>"></label>
    <div class="row-buttons"><button class="button" type="submit">Post</button></div>
  </form>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
