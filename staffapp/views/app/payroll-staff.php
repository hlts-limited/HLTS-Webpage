<?php
/** Everyone's payroll details at a glance. */
$canEdit = staff_can($session['roles'], 'employees.salary.write');
ob_start();
require __DIR__ . '/part-payroll-tabs.php';
?>
<p class="muted small">Salaries are set in HR. Here: tax and pension numbers, rent (for rent relief), a person’s own salary split, and statutory items switched off for them.</p>
<section class="panel flush">
  <table class="table dense cards">
    <thead><tr><th>Name</th><th class="num">Monthly salary</th><th class="opt">TIN</th><th class="opt">Pension</th><th>Payroll</th></tr></thead>
    <tbody>
    <?php foreach ($people as $p): $on = $p['on_payroll'] === null || (int) $p['on_payroll'] === 1; ?>
      <tr>
        <td class="c-main c-top" data-label="Name"><?php if ($canEdit): ?><a href="/payroll/staff/<?= staff_e($p['id']) ?>"><?= staff_e($p['full_name']) ?></a><?php else: ?><?= staff_e($p['full_name']) ?><?php endif; ?> <span class="muted small"><?= staff_e($p['employee_code']) ?></span></td>
        <td class="num c-amt" data-label="Salary"><?= (int) $p['salary_kobo'] ? staff_e(staff_acct_fmt((int) $p['salary_kobo'])) : '<span class="muted">Not set</span>' ?></td>
        <td class="opt" data-label="TIN"><?= $p['tin'] ? staff_e($p['tin']) : '<span class="muted">–</span>' ?></td>
        <td class="opt" data-label="Pension"><?= $p['rsa_pin'] ? staff_e((string) $p['pfa']) . ' <span class="muted small">' . staff_e($p['rsa_pin']) . '</span>' : '<span class="muted">–</span>' ?></td>
        <td class="c-pill" data-label="Payroll"><?php if (!$on): ?><span class="chip">Not on payroll</span><?php elseif (!(int) $p['salary_kobo']): ?><span class="chip warn">No salary</span><?php elseif ($p['held_reason']): ?><span class="chip warn">Held</span> <span class="muted small"><?= staff_e($p['held_reason']) ?></span><?php else: ?><span class="muted small">On payroll</span><?php endif; ?>
          <?php if ($p['off']): ?> <span class="chip" title="<?= staff_e(implode('; ', array_map(fn ($k, $r) => STAFF_PAYROLL_SWITCHABLE[$k] . ': ' . $r, array_keys($p['off']), $p['off']))) ?>"><?= staff_e(implode(', ', array_map(fn ($k) => STAFF_PAYROLL_SWITCHABLE[$k], array_keys($p['off'])))) ?> off</span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
