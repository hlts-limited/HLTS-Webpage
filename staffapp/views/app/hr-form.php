<?php
/** @var array $session @var ?array $employee @var array $input @var array $departments @var bool $canSalary */
$action = $employee ? '/hr/' . $employee['id'] . '/edit' : '/hr/new';
$val = fn (string $k) => staff_e((string) ($input[$k] ?? ''));
ob_start();
?>
<section class="panel narrow">
  <h2><?= $employee ? 'Edit staff record' : 'Add a staff member' ?></h2>
  <?php if (!$employee): ?><p class="muted">They get the next staff code automatically. You can create their sign-in on the next page.</p><?php endif; ?>
  <form method="post" action="<?= staff_e($action) ?>" class="form">
    <?= staff_csrf_field($session) ?>
    <label>Full name <input name="full_name" value="<?= $val('full_name') ?>" maxlength="191" required></label>
    <label>Email <input type="email" name="email" value="<?= $val('email') ?>" maxlength="191" autocomplete="off"></label>
    <label>Phone <input type="tel" name="phone" value="<?= $val('phone') ?>" maxlength="20"></label>
    <label>Department
      <input name="department" value="<?= $val('department') ?>" maxlength="120" list="departments">
      <datalist id="departments"><?php foreach ($departments as $d): ?><option value="<?= staff_e($d) ?>"><?php endforeach; ?></datalist>
    </label>
    <label>Position <input name="position" value="<?= $val('position') ?>" maxlength="120"></label>
    <label>Start date <input type="date" name="hire_date" value="<?= $val('hire_date') ?>"></label>
    <?php if ($canSalary): ?>
    <label>Monthly salary (₦) <input name="salary" value="<?= $val('salary') ?>" inputmode="decimal" placeholder="e.g. 85000">
      <span class="muted small">Gross, before tax and deductions. Changing it asks for your password again.</span>
    </label>
    <?php endif; ?>
    <label>Notes <textarea name="notes" rows="3" maxlength="2000"><?= $val('notes') ?></textarea></label>
    <div class="row-buttons">
      <button class="button" type="submit"><?= $employee ? 'Save' : 'Add staff' ?></button>
      <a href="<?= $employee ? '/hr/' . staff_e($employee['id']) : '/hr' ?>">Cancel</a>
    </div>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
