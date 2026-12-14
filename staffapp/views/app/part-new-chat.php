<?php
/**
 * The New message / New group form. Expects $session, $people, $group (bool), $listId (unique id).
 * Used in the pop-up on Messages and on the /messages/new page.
 */
?>
<?php if ($group): ?>
<form method="post" action="/messages/new" class="form">
  <?= staff_csrf_field($session) ?><input type="hidden" name="kind" value="group">
  <label>Group name <input name="name" maxlength="120" required placeholder="e.g. Lekki supervisors"></label>
  <fieldset class="people">
    <legend>Who’s in it</legend>
    <input type="search" placeholder="Filter names" aria-label="Filter names" data-filter="<?= staff_e($listId) ?>">
    <div id="<?= staff_e($listId) ?>" class="people-list">
      <?php foreach ($people as $p): ?>
        <label class="check" data-name="<?= staff_e(mb_strtolower($p['name'])) ?>"><input type="checkbox" name="members[]" value="<?= staff_e($p['id']) ?>"> <?= staff_avatar_for_user($p['id'], $p['name'], 'small') ?><?= staff_e($p['name']) ?> <span class="muted small"><?= staff_e(STAFF_ROLE_LABELS[$p['role']] ?? '') ?></span></label>
      <?php endforeach; ?>
    </div>
  </fieldset>
  <button class="button" type="submit">Make group</button>
</form>
<?php else: ?>
<form method="post" action="/messages/new" class="form">
  <?= staff_csrf_field($session) ?><input type="hidden" name="kind" value="direct">
  <input type="search" placeholder="Filter names" aria-label="Filter names" data-filter="<?= staff_e($listId) ?>">
  <div id="<?= staff_e($listId) ?>" class="people-list">
    <?php foreach ($people as $p): ?>
      <label class="check" data-name="<?= staff_e(mb_strtolower($p['name'])) ?>"><input type="radio" name="user" value="<?= staff_e($p['id']) ?>" required> <?= staff_avatar_for_user($p['id'], $p['name'], 'small') ?><?= staff_e($p['name']) ?> <span class="muted small"><?= staff_e(STAFF_ROLE_LABELS[$p['role']] ?? '') ?></span></label>
    <?php endforeach; ?>
  </div>
  <button class="button" type="submit">Open chat</button>
</form>
<?php endif; ?>
