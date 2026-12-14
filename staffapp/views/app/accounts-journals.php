<?php
/** All entries, with filters and export. */
$query = http_build_query(array_filter($filters));
ob_start();
require __DIR__ . '/part-acct-tabs.php';
?>
<div class="toolbar">
  <form method="get" action="/accounts/journals" class="filters" role="search">
    <label class="visually-hidden" for="q">Search</label>
    <input id="q" name="q" value="<?= staff_e($filters['q']) ?>" placeholder="Search details or JE number">
    <label class="date-field"><span>From</span><input type="date" name="from" value="<?= staff_e((string) $filters['from']) ?>"></label>
    <label class="date-field"><span>To</span><input type="date" name="to" value="<?= staff_e((string) $filters['to']) ?>"></label>
    <label class="visually-hidden" for="status">Status</label>
    <select id="status" name="status">
      <option value="">Any status</option>
      <?php foreach (['posted' => 'Posted', 'pending' => 'Waiting for approval', 'rejected' => 'Rejected'] as $k => $v): ?><option value="<?= $k ?>"<?= $filters['status'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
    </select>
    <label class="visually-hidden" for="source">Type</label>
    <select id="source" name="source">
      <option value="">Any type</option>
      <?php foreach (STAFF_ACCT_SOURCES as $k => $v): ?><option value="<?= $k ?>"<?= $filters['source'] === $k ? ' selected' : '' ?>><?= staff_e($v) ?></option><?php endforeach; ?>
    </select>
    <button class="button secondary" type="submit">Show</button>
  </form>
  <?php if (staff_can($session['roles'], 'accounts.post')): ?><a class="button" href="/accounts/journals/new">New journal</a><?php endif; ?>
</div>
<section class="panel flush">
  <?php if (!$rows): ?>
    <p class="muted pad">No entries match.</p>
  <?php else: require __DIR__ . '/part-acct-entries.php'; endif; ?>
</section>
<p class="muted small export-links"><?= count($rows) ?> shown<?= count($rows) >= 200 ? ' (the latest 200; narrow the dates to see others)' : '' ?>. Download with every line:
  <a href="/accounts/journals?<?= staff_e($query . ($query ? '&' : '') . 'export=xlsx') ?>">Excel</a> ·
  <a href="/accounts/journals?<?= staff_e($query . ($query ? '&' : '') . 'export=csv') ?>">CSV</a></p>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
