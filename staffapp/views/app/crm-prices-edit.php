<?php
/** CEO: change the price list. Posted values win over saved ones after an error. */
$p = $prices;
$val = function (array $path, $saved) {
    $v = $_POST ?: null;
    foreach ($path as $k) {
        $v = is_array($v) ? ($v[$k] ?? null) : null;
    }
    return $v !== null ? (string) $v : ($saved === null ? '' : staff_acct_fmt((int) $saved));
};
ob_start();
require __DIR__ . '/part-crm-tabs.php';
?>
<section class="panel">
  <h2>Change prices</h2>
  <p class="muted small">Amounts in naira, per term. The website picks up the new prices within the hour. Wording on the website (what each package includes) is changed there.</p>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/clients/prices/edit" class="form"><?= staff_csrf_field($session) ?>
    <h3>Per pupil</h3>
    <table class="table dense lines">
      <thead><tr><th>Package</th><th class="num">Base</th><th class="num">Per pupil</th><th class="num">Minimum</th></tr></thead>
      <tbody>
      <?php foreach (STAFF_PRICE_PACKAGES as $k => $name): ?>
        <tr><td><?= $name ?></td>
          <?php foreach (['base', 'per_pupil', 'minimum'] as $f): ?><td><input class="num" inputmode="decimal" name="packages[<?= $k ?>][<?= $f ?>]" aria-label="<?= $name ?> <?= str_replace('_', ' ', $f) ?>" value="<?= staff_e($val(['packages', $k, $f], $p['packages'][$k][$f])) ?>"></td><?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <h3>By teachers</h3>
    <table class="table dense lines">
      <thead><tr><th>Teachers</th><?php foreach (STAFF_PRICE_PACKAGES as $name): ?><th class="num"><?= $name ?></th><?php endforeach; ?><th class="num">Part-time</th></tr></thead>
      <tbody>
      <?php foreach (STAFF_PRICE_COUNTS as $n): ?>
        <tr><td><?= $n ?></td>
          <?php foreach (STAFF_PRICE_PACKAGES as $k => $name): ?><td><input class="num" inputmode="decimal" name="full_time[<?= $n ?>][<?= $k ?>]" aria-label="<?= $name ?>, <?= $n ?> full-time" value="<?= staff_e($val(['full_time', $n, $k], $p['full_time'][$n][$k] ?? null)) ?>"></td><?php endforeach; ?>
          <td><input class="num" inputmode="decimal" name="part_time[<?= $n ?>]" aria-label="<?= $n ?> part-time" value="<?= staff_e($val(['part_time', $n], $p['part_time'][$n] ?? null)) ?>"></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <h3>Add-ons</h3>
    <p class="muted small">Leave “from” and “to” blank for a custom quote. Clear a name to remove that add-on.</p>
    <table class="table dense lines">
      <thead><tr><th>Name</th><th class="num">From</th><th class="num">To</th><th>Unit</th></tr></thead>
      <tbody>
      <?php $rows = $_POST['add_ons'] ?? array_map(fn ($a) => ['name' => $a['name'], 'from' => $a['from'] === null ? '' : staff_acct_fmt((int) $a['from']), 'to' => $a['to'] === null ? '' : staff_acct_fmt((int) $a['to']), 'unit' => $a['unit']], $p['add_ons']);
      $rows[] = ['name' => '', 'from' => '', 'to' => '', 'unit' => ''];
      foreach (array_values($rows) as $i => $a): ?>
        <tr>
          <td><input name="add_ons[<?= $i ?>][name]" maxlength="80" aria-label="Add-on name" placeholder="<?= $a['name'] === '' ? 'New add-on' : '' ?>" value="<?= staff_e((string) $a['name']) ?>"></td>
          <td><input class="num" inputmode="decimal" name="add_ons[<?= $i ?>][from]" aria-label="From" value="<?= staff_e((string) $a['from']) ?>"></td>
          <td><input class="num" inputmode="decimal" name="add_ons[<?= $i ?>][to]" aria-label="To" value="<?= staff_e((string) $a['to']) ?>"></td>
          <td><input name="add_ons[<?= $i ?>][unit]" maxlength="30" aria-label="Unit" placeholder="per term" value="<?= staff_e((string) $a['unit']) ?>"></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <div class="row-buttons"><button class="button" type="submit">Save prices</button><a href="/clients/prices">Cancel</a></div>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
