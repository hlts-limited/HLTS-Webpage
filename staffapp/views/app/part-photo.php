<?php
/**
 * A person's big photo with Change / Remove. Expects $session, $employee, $photoAction, $canPhoto.
 */
$photoUrl = !empty($employee['photo_name']) ? staff_photo_url($employee['id'], $employee['photo_name']) : null;
?>
<div class="photo-box">
  <?= staff_avatar($employee['full_name'], $photoUrl, 'big') ?>
  <?php if ($canPhoto): ?>
  <div class="photo-actions">
    <form method="post" action="<?= staff_e($photoAction) ?>" enctype="multipart/form-data" data-photo-form>
      <?= staff_csrf_field($session) ?>
      <label class="link small photo-pick"><?= $photoUrl ? 'Change photo' : 'Add photo' ?>
        <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" class="visually-hidden">
      </label>
      <noscript><button class="link small" type="submit">Upload</button></noscript>
    </form>
    <?php if ($photoUrl): ?>
    <form method="post" action="<?= staff_e($photoAction) ?>" data-confirm="Remove this photo?">
      <?= staff_csrf_field($session) ?><input type="hidden" name="remove" value="1">
      <button class="link small muted-link" type="submit">Remove</button>
    </form>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>
