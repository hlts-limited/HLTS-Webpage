<?php
/** One person's payroll details, with a preview of a month's pay. */
$in = $input ?? null;
$val = fn (string $k, $default = '') => staff_e((string) ($in[$k] ?? $default));
$money = fn (int $k) => staff_e(staff_acct_fmt($k));
$own = $in ? !empty($in['own_split']) : (bool) $profile['components'];
$split = staff_payroll_split((int) $employee['salary_kobo'], $rates, $profile['components']);
ob_start();
require __DIR__ . '/part-payroll-tabs.php';
?>
<div class="toolbar"><p><a class="small" href="/payroll/staff">‹ Staff</a></p></div>
<div class="two-col">
<section class="panel">
  <h2><?= staff_e($employee['full_name']) ?></h2>
  <p class="muted small">Monthly salary <?= $money((int) $employee['salary_kobo']) ?> (changed in <a href="/hr/<?= staff_e($employee['id']) ?>">HR</a>).</p>
  <form method="post" action="/payroll/staff/<?= staff_e($employee['id']) ?>" class="form"><?= staff_csrf_field($session) ?>
    <label class="check"><input type="checkbox" name="on_payroll" value="1"<?= ($in ? !empty($in['on_payroll']) : $profile['on_payroll']) ? ' checked' : '' ?>> On the payroll</label>
    <div class="form-row">
      <label>Tax ID (TIN) <input name="tin" maxlength="32" value="<?= $val('tin', $profile['tin']) ?>"></label>
      <label>Pension RSA PIN <input name="rsa_pin" maxlength="15" placeholder="PEN…" value="<?= $val('rsa_pin', $profile['rsa_pin']) ?>"></label>
    </div>
    <div class="form-row">
      <label>Pension fund administrator <input name="pfa" maxlength="120" value="<?= $val('pfa', $profile['pfa']) ?>"></label>
      <label>Yearly rent (₦) <span class="muted small">for rent relief</span><input name="annual_rent" inputmode="decimal" value="<?= $val('annual_rent', $profile['annual_rent_kobo'] ? number_format($profile['annual_rent_kobo'] / 100, 2) : '') ?>"></label>
    </div>
    <fieldset>
      <legend>Salary split</legend>
      <label class="check"><input type="checkbox" name="own_split" value="1"<?= $own ? ' checked' : '' ?>> Own split (instead of the standard shares)</label>
      <div class="form-row wrap">
      <?php foreach ($rates['components'] as $c): if (!$c['active']) continue; ?>
        <label><?= staff_e($c['name']) ?> (₦) <input name="comp[<?= staff_e($c['key']) ?>]" inputmode="decimal" value="<?= staff_e((string) ($in['comp'][$c['key']] ?? number_format(($split[$c['key']] ?? 0) / 100, 2))) ?>"></label>
      <?php endforeach; ?>
      </div>
      <p class="muted small">An own split must add up to the monthly salary.</p>
    </fieldset>
    <fieldset>
      <legend>Switched off for this person</legend>
      <?php foreach (STAFF_PAYROLL_SWITCHABLE as $k => $label): $isOff = $in ? !empty($in['off'][$k]) : isset($profile['switched_off'][$k]); ?>
      <div class="form-row">
        <label class="check"><input type="checkbox" name="off[<?= $k ?>]" value="1"<?= $isOff ? ' checked' : '' ?>> <?= $label ?> off</label>
        <label><span class="visually-hidden">Why <?= $label ?> is off</span><input name="off_reason[<?= $k ?>]" maxlength="200" placeholder="Why (required if off)" value="<?= staff_e((string) ($in['off_reason'][$k] ?? $profile['switched_off'][$k] ?? '')) ?>"></label>
      </div>
      <?php endforeach; ?>
    </fieldset>
    <div class="row-buttons"><button class="button" type="submit">Save</button></div>
  </form>
</section>
<section class="panel">
  <h3>A month’s pay, before penalties</h3>
  <table class="table dense">
    <tbody>
      <?php foreach ($preview['statutory']['breakdown'] as $b): ?><tr><td class="muted"><?= staff_e($b['name']) ?></td><td class="num muted"><?= $money((int) $b['monthly']) ?></td></tr><?php endforeach; ?>
      <tr><td><strong>Gross</strong></td><td class="num"><strong><?= $money($preview['gross_kobo']) ?></strong></td></tr>
      <tr><td>Pension</td><td class="num down"><?= $money($preview['pension_kobo']) ?></td></tr>
      <tr><td>NHF</td><td class="num down"><?= $money($preview['nhf_kobo']) ?></td></tr>
      <?php if ($preview['nhis_kobo']): ?><tr><td>NHIS</td><td class="num down"><?= $money($preview['nhis_kobo']) ?></td></tr><?php endif; ?>
      <tr><td>PAYE <span class="muted small">on <?= $money($preview['tax']['taxable']) ?> a year<?= $preview['tax']['rent_relief'] ? ', after ' . $money($preview['tax']['rent_relief']) . ' rent relief' : '' ?></span></td><td class="num down"><?= $money($preview['tax_kobo']) ?></td></tr>
      <tr><td><strong>Pay after tax</strong></td><td class="num"><strong><?= $money($preview['gross_kobo'] - $preview['pension_kobo'] - $preview['nhf_kobo'] - $preview['nhis_kobo'] - $preview['tax_kobo']) ?></strong></td></tr>
      <tr><td class="muted">Paid by HLTS on top: employer pension, NSITF, ITF</td><td class="num muted"><?= $money($preview['employer_pension_kobo'] + $preview['nsitf_kobo'] + $preview['itf_kobo']) ?></td></tr>
    </tbody>
  </table>
  <p class="muted small">Using the current rates and the details as saved.</p>
</section>
</div>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
