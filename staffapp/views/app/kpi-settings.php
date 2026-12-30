<?php
/** KPI weights, lines and the fine. Expects $s, optional $error, $input. */
ob_start();
require __DIR__ . '/part-kpi-tabs.php';
$v = fn (string $kind, string $k) => staff_e((string) ($input[$kind][$k] ?? $s[$kind][$k]));
?>
<section class="panel narrow">
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/kpi/settings" class="form"><?= staff_csrf_field($session) ?>
    <fieldset><legend>Teachers’ weights <span class="muted small">(add up to 100)</span></legend>
      <?php foreach (STAFF_KPI_TEACHER_PARTS as $k => $label): ?><label><?= staff_e($label) ?> <input name="teacher[<?= $k ?>]" inputmode="numeric" value="<?= $v('teacher', $k) ?>"></label><?php endforeach; ?>
    </fieldset>
    <fieldset><legend>Supervisors’ weights <span class="muted small">(add up to 100)</span></legend>
      <?php foreach (STAFF_KPI_SUPERVISOR_PARTS as $k => $label): ?><label><?= staff_e($label) ?> <input name="supervisor[<?= $k ?>]" inputmode="numeric" value="<?= $v('supervisor', $k) ?>"></label><?php endforeach; ?>
    </fieldset>
    <div class="form-row">
      <label>Fined below (%) <input name="fine_below" inputmode="numeric" value="<?= staff_e((string) ($input['fine_below'] ?? $s['fine_below'])) ?>"></label>
      <label>Bonus-eligible above (%) <input name="bonus_above" inputmode="numeric" value="<?= staff_e((string) ($input['bonus_above'] ?? $s['bonus_above'])) ?>"></label>
    </div>
    <label>Fine (₦) <span class="muted small">0 means no fine</span><input name="fine_naira" inputmode="numeric" value="<?= staff_e((string) ($input['fine_naira'] ?? $s['fine_naira'])) ?>"></label>
    <p class="muted small">Changes apply to months that haven’t closed yet. Payroll takes a month’s fine the following month, inside the penalty cap.</p>
    <div class="row-buttons"><button class="button" type="submit">Save</button></div>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
