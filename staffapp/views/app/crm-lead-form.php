<?php
/** New lead. */
$in = $input;
ob_start();
require __DIR__ . '/part-crm-tabs.php';
?>
<section class="panel narrow">
  <h2>New lead</h2>
  <p class="muted small">Someone who may become a client. Website enquiries are added by themselves.</p>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/clients/leads/new" class="form"><?= staff_csrf_field($session) ?>
    <?php require __DIR__ . '/part-lead-fields.php'; ?>
    <div class="row-buttons"><button class="button" type="submit">Add lead</button><a href="/clients/leads">Cancel</a></div>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
