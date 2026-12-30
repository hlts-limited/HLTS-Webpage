<?php
/** One master scheme. Expects $t, $items, $text, $terms, $term, $levelClasses, optional $error. */
ob_start();
require __DIR__ . '/part-teach-tabs.php';
?>
<section class="panel">
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/teaching/plans/<?= staff_e($t['id']) ?>" class="form" enctype="multipart/form-data"><?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label>Name <input name="title" maxlength="120" required value="<?= staff_e($t['title']) ?>"></label>
      <label>Class level <input name="level" maxlength="40" required value="<?= staff_e($t['level']) ?>"></label>
      <label>Subject <input name="subject" maxlength="60" value="<?= staff_e($t['subject']) ?>"></label>
    </div>
    <?php require __DIR__ . '/part-scheme-editor.php'; ?>
    <label>Or upload a CSV file <span class="muted small">(in Excel: File → Save as → CSV)</span><input type="file" name="file" accept=".csv,text/csv"></label>
    <div class="row-buttons"><button class="button" type="submit">Save</button></div>
  </form>
</section>

<?php if ($items): ?>
<section class="panel flush"><div class="panel-head pad"><h3><?= count(array_unique(array_column($items, 'week'))) ?> weeks, <?= count($items) ?> topics</h3></div><?php require __DIR__ . '/part-scheme-items.php'; ?></section>
<?php if ($terms): ?>
<section class="panel">
  <h3>Copy to classes</h3>
  <p class="muted small"><?= $levelClasses ?> active <?= staff_e($t['level']) ?> class<?= $levelClasses === 1 ? '' : 'es' ?> across all schools. Classes that already have a plan for the term are left as they are.</p>
  <form method="post" action="/teaching/plans/<?= staff_e($t['id']) ?>/copy" class="form inline wrap"><?= staff_csrf_field($session) ?>
    <label>Term <select name="term_id"><?php foreach ($terms as $tm): ?><option value="<?= staff_e($tm['id']) ?>"<?= ($term['id'] ?? '') === $tm['id'] ? ' selected' : '' ?>><?= staff_e($tm['name']) ?></option><?php endforeach; ?></select></label>
    <button class="button secondary small-btn" type="submit"<?= $levelClasses ? '' : ' disabled' ?>>Copy to every <?= staff_e($t['level']) ?> class</button>
  </form>
</section>
<?php endif; ?>
<?php endif; ?>

<form method="post" action="/teaching/plans/<?= staff_e($t['id']) ?>/archive" class="row-buttons"><?= staff_csrf_field($session) ?>
  <button class="button secondary" type="submit" data-confirm="Archive this scheme? Classes keep their copies.">Archive scheme</button>
</form>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
