<?php
/** Public holidays for a year. Expects $year, $holidays, $missingFixed. */
ob_start();
require __DIR__ . '/part-att-tabs.php';
?>
<div class="toolbar">
  <div class="row-buttons">
    <a class="button secondary small-btn" href="?year=<?= $year - 1 ?>" aria-label="Year before">‹</a><strong><?= $year ?></strong><a class="button secondary small-btn" href="?year=<?= $year + 1 ?>" aria-label="Next year">›</a>
  </div>
  <p class="muted small">Nobody is expected at work on a public holiday, and it isn’t counted in leave.</p>
</div>

<?php if ($missingFixed): ?>
<form method="post" action="/attendance/holidays/fixed" class="notice row-between"><?= staff_csrf_field($session) ?>
  <input type="hidden" name="year" value="<?= $year ?>">
  <span>Not added yet: <?= staff_e(implode(', ', $missingFixed)) ?>. Eid and Mawlid dates move each year: add them when the government announces them.</span>
  <button class="button secondary small-btn" type="submit">Add these</button>
</form>
<?php endif; ?>

<section class="panel flush">
  <?php if (!$holidays): ?><p class="muted pad">No holidays added for <?= $year ?>.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Date</th><th>Holiday</th><th><span class="visually-hidden">Remove</span></th></tr></thead>
    <tbody>
    <?php foreach ($holidays as $h): ?>
      <tr><td class="c-main c-top" data-label="Date"><?= staff_e(date('D j M', strtotime($h['holiday_date']))) ?></td>
        <td data-label="Holiday"><?= staff_e($h['name']) ?></td>
        <td class="c-block actions-cell"><form method="post" action="/attendance/holidays/<?= staff_e($h['id']) ?>/remove" class="inline"><?= staff_csrf_field($session) ?><button class="link small" type="submit" data-confirm="Remove <?= staff_e($h['name']) ?>?">Remove</button></form></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<section class="panel narrow">
  <h3>Add a holiday</h3>
  <form method="post" action="/attendance/holidays" class="form"><?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label>Date <input type="date" name="holiday_date" required></label>
      <label>Name <input name="name" maxlength="120" required placeholder="e.g. Eid al-Fitr"></label>
    </div>
    <div class="row-buttons"><button class="button" type="submit">Add</button></div>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
