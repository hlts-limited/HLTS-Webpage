<?php
/** The school price guide and calculator. */
$money = fn ($k) => $k === null ? 'Custom quote' : staff_e(staff_naira((int) $k));
$p = $prices;
ob_start();
require __DIR__ . '/part-crm-tabs.php';
?>
<div class="toolbar">
  <p class="muted small">All prices are per term. The website shows “from” prices and works out quotes from this same list.</p>
  <?php if (staff_can($session['roles'], 'prices.manage')): ?><a class="button secondary" href="/clients/prices/edit">Change prices</a><?php endif; ?>
</div>

<div class="two-col">
  <section class="panel">
    <h3>Work out a price</h3>
    <?php $calcIn = $in; $calcAction = '/clients/prices'; require __DIR__ . '/part-price-calc.php'; ?>
    <?php if ($quote): ?>
    <div class="quote-result">
      <?php foreach ($quote['lines'] as $line): ?><p><?= staff_e($line) ?></p><?php endforeach; ?>
      <?php if ($quote['total'] !== null): ?><p class="stat-num"><?= $money($quote['total']) ?> <span class="muted small">a term</span></p><?php endif; ?>
      <?php foreach ($quote['add_ons'] as $line): ?><p class="small muted">+ <?= staff_e($line) ?></p><?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>
  <section class="panel">
    <h3>How to sell it</h3>
    <ul class="plain-list">
      <?php foreach (STAFF_PRICE_ADVICE as $tip): ?><li><?= staff_e($tip) ?></li><?php endforeach; ?>
    </ul>
  </section>
</div>

<section class="panel flush">
  <div class="panel-head pad"><h3>Per pupil</h3><span class="muted small">base fee + pupils × per-pupil fee, never below the minimum</span></div>
  <table class="table dense cards">
    <thead><tr><th>Package</th><th class="num">Base</th><th class="num">Per pupil</th><th class="num">Minimum</th></tr></thead>
    <tbody>
    <?php foreach (STAFF_PRICE_PACKAGES as $k => $name): ?>
      <tr><td class="c-main" data-label="Package"><?= $name ?></td><td class="num" data-label="Base"><?= $money($p['packages'][$k]['base']) ?></td><td class="num" data-label="Per pupil"><?= $money($p['packages'][$k]['per_pupil']) ?></td><td class="num" data-label="Minimum"><?= $money($p['packages'][$k]['minimum']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<section class="panel flush">
  <div class="panel-head pad"><h3>By teachers</h3><span class="muted small">other numbers are a custom quote</span></div>
  <table class="table dense cards">
    <thead><tr><th>Teachers</th><?php foreach (STAFF_PRICE_PACKAGES as $name): ?><th class="num"><?= $name ?></th><?php endforeach; ?><th class="num">Part-time</th></tr></thead>
    <tbody>
    <?php foreach (STAFF_PRICE_COUNTS as $n): ?>
      <tr><td class="c-main" data-label="Teachers"><?= $n ?><span class="phone-only"> teacher<?= $n === 1 ? '' : 's' ?></span></td><?php foreach (STAFF_PRICE_PACKAGES as $k => $name): ?><td class="num" data-label="<?= $name ?> (full-time)"><?= $money($p['full_time'][$n][$k] ?? null) ?></td><?php endforeach; ?><td class="num" data-label="Part-time"><?= $money($p['part_time'][$n] ?? null) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted small pad">Part-time teachers work 2 days a week and aren’t tied to a package.</p>
</section>

<section class="panel flush">
  <div class="panel-head pad"><h3>Add-ons</h3><span class="muted small">never included automatically</span></div>
  <table class="table dense">
    <thead><tr><th>Add-on</th><th class="num">Price</th></tr></thead>
    <tbody>
    <?php foreach ($p['add_ons'] as $a): ?>
      <tr><td><?= staff_e($a['name']) ?></td><td class="num"><?= $a['from'] === null ? '<span class="muted">' . staff_e($a['unit'] === 'custom' ? 'Custom quote' : ucfirst($a['unit'])) . '</span>' : $money($a['from']) . ' – ' . $money($a['to']) . ' <span class="muted small">' . staff_e($a['unit']) . '</span>' ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<details class="panel">
  <summary>What each package includes</summary>
  <table class="table dense">
    <thead><tr><th>Service</th><?php foreach (STAFF_PRICE_PACKAGES as $name): ?><th><?= $name ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach (STAFF_PRICE_COMPARISON as [$service, $b, $pr, $pm]): ?>
      <tr><td><?= staff_e($service) ?></td><td><?= staff_e($b ?: '–') ?></td><td><?= staff_e($pr ?: '–') ?></td><td><?= staff_e($pm ?: '–') ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</details>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
