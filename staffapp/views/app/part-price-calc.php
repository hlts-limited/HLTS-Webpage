<?php
/**
 * The price calculator form. Expects $prices, $calcIn (last input), $calcAction (GET address).
 * Fields: basis, package, pupils, teachers, add_ons[].
 */
$calcIn = $calcIn ?? [];
$basis = (string) ($calcIn['basis'] ?? 'pupils');
?>
<form method="get" action="<?= staff_e($calcAction) ?>" class="form price-calc">
  <fieldset class="plain-fieldset"><legend class="small">How the school pays</legend>
    <div class="choice-row">
      <?php foreach (['pupils' => 'Per pupil', 'fulltime' => 'Full-time teachers', 'parttime' => 'Part-time teachers (2 days a week)'] as $k => $v): ?>
      <label class="check"><input type="radio" name="basis" value="<?= $k ?>"<?= $basis === $k ? ' checked' : '' ?>> <?= $v ?></label>
      <?php endforeach; ?>
    </div>
  </fieldset>
  <div class="form-row">
    <label>Package <select name="package"><?php foreach (STAFF_PRICE_PACKAGES as $k => $v): ?><option value="<?= $k ?>"<?= ($calcIn['package'] ?? 'professional') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    <label>Pupils <input name="pupils" inputmode="numeric" maxlength="5" placeholder="e.g. 150" value="<?= staff_e((string) ($calcIn['pupils'] ?? '')) ?>"></label>
    <label>Teachers <select name="teachers"><?php for ($n = 1; $n <= 6; $n++): ?><option value="<?= $n ?>"<?= (string) ($calcIn['teachers'] ?? '1') === (string) $n ? ' selected' : '' ?>><?= $n === 6 ? '6 or more' : $n ?></option><?php endfor; ?></select></label>
  </div>
  <details class="small"><summary>Add-ons</summary>
    <div class="choice-grid">
      <?php foreach ($prices['add_ons'] as $a): ?>
      <label class="check"><input type="checkbox" name="add_ons[]" value="<?= staff_e($a['name']) ?>"<?= in_array($a['name'], (array) ($calcIn['add_ons'] ?? []), true) ? ' checked' : '' ?>> <?= staff_e($a['name']) ?></label>
      <?php endforeach; ?>
    </div>
  </details>
  <div class="row-buttons"><button class="button secondary" type="submit">Work it out</button></div>
</form>
