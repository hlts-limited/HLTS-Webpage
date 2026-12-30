<?php
/** One class's plan for a term. Expects $p, $items, $text, $canManage, optional $error. */
ob_start();
require __DIR__ . '/part-teach-tabs.php';
?>
<div class="toolbar"><p class="muted small"><a href="/teaching/schools/<?= staff_e($p['client_id']) ?>?term=<?= staff_e($p['term_id']) ?>"><?= staff_e($p['client_name']) ?></a> · <?= staff_e($p['level']) ?> · copied from <?= staff_e($p['source_title'] ?? 'a scheme') ?></p></div>
<?php if ($items): ?><section class="panel flush"><?php require __DIR__ . '/part-scheme-items.php'; ?></section><?php endif; ?>
<?php if ($canManage): ?>
<section class="panel">
  <h3>Adjust for this class</h3>
  <p class="muted small">Changes here affect only <?= staff_e($p['class_name']) ?> this term, not the master scheme.</p>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/teaching/class-plans/<?= staff_e($p['id']) ?>" class="form"><?= staff_csrf_field($session) ?>
    <?php require __DIR__ . '/part-scheme-editor.php'; ?>
    <div class="row-buttons"><button class="button" type="submit">Save class plan</button></div>
  </form>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
