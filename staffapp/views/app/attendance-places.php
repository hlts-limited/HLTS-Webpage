<?php
/** Map positions for the clock-in check. Expects $coverage, $branches, $offices, $locationOn, $canSwitch, $supervisors. */
$pos = fn (array $r) => $r['latitude'] !== null ? sprintf('%.6f, %.6f', $r['latitude'], $r['longitude']) : '';
ob_start();
require __DIR__ . '/part-att-tabs.php';
?>
<section class="panel">
  <div class="panel-head"><h3>Location check</h3><span class="chip<?= $locationOn ? '' : ' warn' ?>"><?= $locationOn ? 'On' : 'Off' ?></span></div>
  <p class="muted small">When it’s on, clocking in needs the phone’s location, and staff must be within the allowed distance of their school (on their posting days) or their office. The CEO and the Ops Manager aren’t checked, and can clock anyone in. A refused attempt is kept on the Register and you’re told.</p>
  <p><?= $coverage['located'] ?> of <?= $coverage['total'] ?> schools with staff posted have a map position.<?= $coverage['located'] < $coverage['total'] ? ' Staff at the others can’t clock in while the check is on.' : '' ?></p>
  <?php if ($canSwitch): ?>
  <form method="post" action="/attendance/places/rule" class="row-buttons"><?= staff_csrf_field($session) ?>
    <input type="hidden" name="on" value="<?= $locationOn ? '' : '1' ?>">
    <button class="button<?= $locationOn ? ' secondary' : '' ?>" type="submit" data-confirm="<?= $locationOn ? 'Turn the location check off? Staff will be able to clock in from anywhere.' : 'Turn the location check on? Staff must then be at their school or office to clock in.' ?>"><?= $locationOn ? 'Turn it off' : 'Turn it on' ?></button>
  </form>
  <?php endif; ?>
  <p class="muted small">To get a position: in Google Maps, right-click the gate of the place and click the numbers at the top to copy them (e.g. 6.524400, 3.379200).</p>
</section>

<section class="panel flush">
  <div class="panel-head pad"><h3>Schools with staff posted</h3></div>
  <?php if (!$coverage['schools']): ?><p class="muted pad">Nobody is posted to a school yet. Add postings first.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>School</th><th>Map position</th><th class="opt">Other places</th><th><span class="visually-hidden">Change</span></th></tr></thead>
    <tbody>
    <?php foreach ($coverage['schools'] as $s): $mine = $branches[$s['id']] ?? []; ?>
      <tr>
        <td class="c-main c-top" data-label="School"><?= staff_e($s['name']) ?></td>
        <td data-label="Position"><?php if ($s['latitude'] !== null): ?><a href="https://www.google.com/maps?q=<?= (float) $s['latitude'] ?>,<?= (float) $s['longitude'] ?>" target="_blank" rel="noopener"><?= staff_e($pos($s)) ?></a> <span class="muted small">within <?= (int) $s['radius_meters'] ?> m</span><?php else: ?><span class="chip warn">Not set</span><?php endif; ?></td>
        <td class="opt c-block" data-label="Other places"><?php foreach ($mine as $b): ?><span class="small"><?= staff_e($b['name']) ?> (<?= (int) $b['radius_meters'] ?> m)</span>
          <form method="post" action="/attendance/places/branch/<?= staff_e($b['id']) ?>/remove" class="inline"><?= staff_csrf_field($session) ?><button class="link small" type="submit" data-confirm="Remove <?= staff_e($b['name']) ?>?">Remove</button></form><br><?php endforeach; ?></td>
        <td class="c-block actions-cell">
          <details class="inline-edit"><summary class="small">Change</summary>
            <form method="post" action="/attendance/places/position" class="form"><?= staff_csrf_field($session) ?>
              <input type="hidden" name="kind" value="client"><input type="hidden" name="id" value="<?= staff_e($s['id']) ?>">
              <label>Map position <input name="position" value="<?= staff_e($pos($s)) ?>" placeholder="6.524400, 3.379200"></label>
              <label>Allowed distance (m) <input name="radius" inputmode="numeric" value="<?= (int) $s['radius_meters'] ?>"></label>
              <label>Supervisor <select name="supervisor_user_id"><option value="">None</option><?php foreach ($supervisors as $u): ?><option value="<?= staff_e($u['id']) ?>"<?= $s['supervisor_user_id'] === $u['id'] ? ' selected' : '' ?>><?= staff_e($u['name']) ?></option><?php endforeach; ?></select></label>
              <button class="button small-btn" type="submit">Save</button>
            </form>
            <form method="post" action="/attendance/places/branch" class="form"><?= staff_csrf_field($session) ?>
              <input type="hidden" name="client_id" value="<?= staff_e($s['id']) ?>">
              <label>Add another place <input name="name" placeholder="e.g. Junior school"></label>
              <label>Map position <input name="position" placeholder="6.524400, 3.379200"></label>
              <label>Allowed distance (m) <input name="radius" inputmode="numeric" value="150"></label>
              <button class="button secondary small-btn" type="submit">Add place</button>
            </form>
          </details>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<section class="panel flush">
  <div class="panel-head pad"><h3>Offices</h3><span class="muted small">For office staff<?= $canSwitch ? '' : '. Only the CEO changes these' ?></span></div>
  <table class="table dense cards">
    <thead><tr><th>Office</th><th>Map position</th><?php if ($canSwitch): ?><th><span class="visually-hidden">Change</span></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($offices as $o): ?>
      <tr><td class="c-main c-top" data-label="Office"><?= staff_e($o['name']) ?></td>
        <td data-label="Position"><?php if ($o['latitude'] !== null): ?><?= staff_e($pos($o)) ?> <span class="muted small">within <?= (int) $o['radius_meters'] ?> m</span><?php else: ?><span class="chip warn">Not set</span><?php endif; ?></td>
        <?php if ($canSwitch): ?>
        <td class="c-block actions-cell"><details class="inline-edit"><summary class="small">Change</summary>
          <form method="post" action="/attendance/places/position" class="form"><?= staff_csrf_field($session) ?>
            <input type="hidden" name="kind" value="office"><input type="hidden" name="id" value="<?= staff_e($o['id']) ?>">
            <label>Map position <input name="position" value="<?= staff_e($pos($o)) ?>" placeholder="6.524400, 3.379200"></label>
            <label>Allowed distance (m) <input name="radius" inputmode="numeric" value="<?= (int) $o['radius_meters'] ?>"></label>
            <button class="button small-btn" type="submit">Save</button>
          </form></details></td>
        <?php endif; ?></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
