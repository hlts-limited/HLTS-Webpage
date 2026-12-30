<?php
/** Payroll rates: components, statutory, tax bands, penalties and bonuses. Only the CEO changes them. */
$r = $rates;
$in = $input ?? null;
$v = fn (string $k) => staff_e((string) ($in[$k] ?? $r[$k]));
$on = fn (string $k) => ($in ? !empty($in[$k]) : !empty($r[$k])) ? ' checked' : '';
$dis = $canEdit ? '' : ' disabled';
$comps = $r['components'];
while (count($comps) < count($r['components']) + 2) {
    $comps[] = ['key' => '', 'name' => '', 'share' => '', 'pension' => false, 'nhf' => false, 'active' => true];
}
$bands = $r['tax_bands'];
while (count($bands) < 8) {
    $bands[] = ['', ''];
}
ob_start();
require __DIR__ . '/part-payroll-tabs.php';
?>
<form method="post" action="/payroll/settings" class="form"><?= staff_csrf_field($session) ?>
<?php if (!$canEdit): ?><p class="notice">Only the CEO can change these.</p><?php endif; ?>
<?php if (empty($r['confirmed'])): ?><p class="alert">Suggested defaults (Nigeria Tax Act 2025, Pension Reform Act 2014, NHF Act). Ask your accountant to check them, and your lawyer or HR adviser to check the penalty rules and cap, then tick “Checked” and save.</p><?php endif; ?>
<p class="muted small">Saving sends months still being prepared back to stage 1. Approved months keep the rates they were worked out with.</p>

<section class="panel">
  <h3>Salary components</h3>
  <p class="muted small">How a salary is split when a person has no own split. Shares of components that are on must add up to 100%. Pension is worked out on the ticked components, NHF on its ticked ones.</p>
  <table class="table dense comp-table">
    <thead><tr><th>Name</th><th class="num">Share %</th><th>Pension</th><th>NHF</th><th>On</th></tr></thead>
    <tbody>
    <?php foreach ($comps as $i => $c): ?>
      <tr>
        <td><input name="comp_name[<?= $i ?>]" maxlength="40" value="<?= staff_e((string) ($in['comp_name'][$i] ?? $c['name'])) ?>" aria-label="Component name"<?= $dis ?>></td>
        <td class="num"><input class="tiny" name="comp_share[<?= $i ?>]" inputmode="decimal" value="<?= staff_e((string) ($in['comp_share'][$i] ?? $c['share'])) ?>" aria-label="Share"<?= $dis ?>></td>
        <td><input type="checkbox" name="comp_pension[<?= $i ?>]" value="1"<?= ($in ? !empty($in['comp_pension'][$i]) : $c['pension']) ? ' checked' : '' ?> aria-label="Pension on this"<?= $dis ?>></td>
        <td><input type="checkbox" name="comp_nhf[<?= $i ?>]" value="1"<?= ($in ? !empty($in['comp_nhf'][$i]) : $c['nhf']) ? ' checked' : '' ?> aria-label="NHF on this"<?= $dis ?>></td>
        <td><input type="checkbox" name="comp_active[<?= $i ?>]" value="1"<?= ($in ? !empty($in['comp_active'][$i]) : ($c['active'] && $c['name'] !== '')) ? ' checked' : '' ?> aria-label="Switched on"<?= $dis ?>></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <fieldset>
    <legend>Pension and NHF worked out on</legend>
    <label class="check"><input type="radio" name="statutory_base" value="components"<?= ($in['statutory_base'] ?? $r['statutory_base']) === 'components' ? ' checked' : '' ?><?= $dis ?>> The ticked components (usual)</label>
    <label class="check"><input type="radio" name="statutory_base" value="gross"<?= ($in['statutory_base'] ?? $r['statutory_base']) === 'gross' ? ' checked' : '' ?><?= $dis ?>> The whole salary</label>
  </fieldset>
</section>

<section class="panel">
  <h3>Statutory</h3>
  <div class="form-row">
    <label class="check"><input type="checkbox" name="pension_on" value="1"<?= $on('pension_on') ?><?= $dis ?>> Pension</label>
    <label>Staff % <input name="pension_pct" inputmode="decimal" value="<?= $v('pension_pct') ?>"<?= $dis ?>></label>
    <label>Employer % <input name="employer_pension_pct" inputmode="decimal" value="<?= $v('employer_pension_pct') ?>"<?= $dis ?>></label>
  </div>
  <div class="form-row">
    <label class="check"><input type="checkbox" name="nhf_on" value="1"<?= $on('nhf_on') ?><?= $dis ?>> NHF</label>
    <label>% <input name="nhf_pct" inputmode="decimal" value="<?= $v('nhf_pct') ?>"<?= $dis ?>></label>
    <label class="check"><input type="checkbox" name="nhis_on" value="1"<?= $on('nhis_on') ?><?= $dis ?>> NHIS (staff share)</label>
    <label>% <input name="nhis_pct" inputmode="decimal" value="<?= $v('nhis_pct') ?>"<?= $dis ?>></label>
  </div>
  <div class="form-row">
    <label class="check"><input type="checkbox" name="nsitf_on" value="1"<?= $on('nsitf_on') ?><?= $dis ?>> NSITF (employer)</label>
    <label>% <input name="nsitf_pct" inputmode="decimal" value="<?= $v('nsitf_pct') ?>"<?= $dis ?>></label>
    <label class="check"><input type="checkbox" name="itf_on" value="1"<?= $on('itf_on') ?><?= $dis ?>> ITF (employer)</label>
    <label>% <input name="itf_pct" inputmode="decimal" value="<?= $v('itf_pct') ?>"<?= $dis ?>></label>
  </div>
</section>

<section class="panel">
  <h3>Income tax (PAYE)</h3>
  <label class="check"><input type="checkbox" name="paye_on" value="1"<?= $on('paye_on') ?><?= $dis ?>> Take PAYE from pay</label>
  <div class="form-row">
    <label>Rent relief % of yearly rent <input name="rent_relief_pct" inputmode="decimal" value="<?= $v('rent_relief_pct') ?>"<?= $dis ?>></label>
    <label>Rent relief up to (₦) <input name="rent_relief_cap_naira" inputmode="decimal" value="<?= staff_e((string) ($in['rent_relief_cap_naira'] ?? number_format((int) $r['rent_relief_cap_naira']))) ?>"<?= $dis ?>></label>
  </div>
  <p class="muted small">Bands on yearly taxable income (salary less pension, NHF, NHIS and rent relief). Leave the last band’s “up to” empty.</p>
  <table class="table dense band-table">
    <thead><tr><th>Up to (₦ a year)</th><th class="num">Rate %</th></tr></thead>
    <tbody>
    <?php foreach ($bands as $i => [$to, $rate]): ?>
      <tr><td><input name="band_to[<?= $i ?>]" inputmode="decimal" value="<?= staff_e((string) ($in['band_to'][$i] ?? ($to === null || $to === '' ? '' : number_format((int) $to)))) ?>" placeholder="<?= $to === null ? 'No limit' : '' ?>" aria-label="Band up to"<?= $dis ?>></td>
        <td class="num"><input class="tiny" name="band_rate[<?= $i ?>]" inputmode="decimal" value="<?= staff_e((string) ($in['band_rate'][$i] ?? $rate)) ?>" aria-label="Rate"<?= $dis ?>></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<section class="panel">
  <h3>Penalties and bonuses</h3>
  <div class="form-row">
    <label>Work starts at <input name="work_start" type="time" value="<?= $v('work_start') ?>"<?= $dis ?>></label>
    <label>Lateness per day (₦) <input name="late_naira" inputmode="decimal" value="<?= $v('late_naira') ?>"<?= $dis ?>></label>
    <label>Grace before late (minutes) <input name="late_grace_minutes" inputmode="numeric" value="<?= $v('late_grace_minutes') ?>"<?= $dis ?>></label>
  </div>
  <fieldset>
    <legend>Absence without permission</legend>
    <label class="check"><input type="radio" name="absence_rule" value="day_pay"<?= ($in['absence_rule'] ?? $r['absence_rule']) === 'day_pay' ? ' checked' : '' ?><?= $dis ?>> A day’s pay per day (salary ÷ working days)</label>
    <label class="check"><input type="radio" name="absence_rule" value="fixed"<?= ($in['absence_rule'] ?? $r['absence_rule']) === 'fixed' ? ' checked' : '' ?><?= $dis ?>> A fixed amount per day</label>
    <label>Fixed amount (₦) <input name="absence_naira" inputmode="decimal" value="<?= $v('absence_naira') ?>"<?= $dis ?>></label>
  </fieldset>
  <fieldset>
    <legend>Missed tasks</legend>
    <label class="check"><input type="checkbox" name="overdue_task_on" value="1"<?= $on('overdue_task_on') ?><?= $dis ?>> Fine each task set by someone else that’s done late or still open after its due date</label>
    <label>Fine per missed task (₦) <input name="overdue_task_naira" inputmode="decimal" value="<?= $v('overdue_task_naira') ?>"<?= $dis ?>></label>
    <p class="muted small">Counted in the month the task was due. The CEO or Ops can excuse a deadline on the task, and then there’s no fine.</p>
  </fieldset>
  <label>Most that penalties can take, as % of pay after tax <span class="muted small">(the rest carries to next month)</span><input name="max_penalty_pct" inputmode="decimal" value="<?= $v('max_penalty_pct') ?>"<?= $dis ?>></label>
  <div class="form-row">
    <label>Penalty categories <span class="muted small">one per line</span><textarea name="penalty_categories" rows="5"<?= $dis ?>><?= staff_e((string) ($in['penalty_categories'] ?? implode("\n", $r['penalty_categories']))) ?></textarea></label>
    <label>Bonus types <span class="muted small">one per line; bonuses are not taxed</span><textarea name="bonus_types" rows="5"<?= $dis ?>><?= staff_e((string) ($in['bonus_types'] ?? implode("\n", $r['bonus_types']))) ?></textarea></label>
  </div>
</section>

<?php if ($canEdit): ?>
<section class="panel narrow">
  <label class="check"><input type="checkbox" name="confirmed" value="1"<?= $on('confirmed') ?>> Checked by our accountant and HR adviser</label>
  <div class="row-buttons"><button class="button" type="submit">Save rates</button></div>
</section>
<?php endif; ?>
</form>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
