<?php
/** New client. */
$in = $input;
ob_start();
require __DIR__ . '/part-crm-tabs.php';
?>
<section class="panel narrow">
  <h2>New client</h2>
  <p class="muted small">A school, organisation or individual we work for. A lead that’s won becomes a client by itself.</p>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/clients/new" class="form"><?= staff_csrf_field($session) ?>
    <?php require __DIR__ . '/part-client-fields.php'; ?>
    <div class="row-buttons">
      <?php if ($thenInvoice && staff_can($session['roles'], 'invoices.write')): ?>
        <button class="button" type="submit" name="then_invoice" value="1">Save and raise an invoice</button><button class="button secondary" type="submit">Save client</button><a href="/finance/invoices/new">Cancel</a>
      <?php else: ?>
        <button class="button" type="submit">Save client</button><a href="/clients/list">Cancel</a>
      <?php endif; ?>
    </div>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
