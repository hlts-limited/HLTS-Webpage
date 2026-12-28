<?php
/** New client. */
$in = $input;
ob_start();
require __DIR__ . '/part-finance-tabs.php';
?>
<section class="panel narrow">
  <h2>New client</h2>
  <form method="post" action="/finance/clients/new" class="form"><?= staff_csrf_field($session) ?>
    <?php require __DIR__ . '/part-client-fields.php'; ?>
    <div class="row-buttons"><button class="button" type="submit">Save client</button><button class="button secondary" type="submit" name="then_invoice" value="1">Save and raise an invoice</button><a href="/finance/clients">Cancel</a></div>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
