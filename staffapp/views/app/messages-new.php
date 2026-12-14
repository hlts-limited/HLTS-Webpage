<?php
/** @var array $session @var array $people @var bool $group */
$listId = 'people-list';
ob_start();
?>
<section class="panel narrow">
  <h2><?= $group ? 'New group' : 'New message' ?></h2>
  <?php require __DIR__ . '/part-new-chat.php'; ?>
  <p class="small"><a href="/messages">Cancel</a></p>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
