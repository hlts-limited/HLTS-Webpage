<?php
/** Term picker. Expects $terms, $term, $action. */
?>
<form method="get" action="<?= staff_e($action) ?>" class="form inline wrap filters">
  <label>Term <select name="term" data-autosubmit><?php foreach ($terms as $t): ?><option value="<?= staff_e($t['id']) ?>"<?= ($term['id'] ?? '') === $t['id'] ? ' selected' : '' ?>><?= staff_e($t['name']) ?></option><?php endforeach; ?></select></label>
</form>
