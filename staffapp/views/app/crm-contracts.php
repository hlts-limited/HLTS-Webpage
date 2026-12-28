<?php
/** School terms, running contracts and each term's billing. */
$money = fn (int $k) => staff_e(staff_naira($k));
$can = fn (string $p) => staff_can($session['roles'], $p);
$today = staff_fin_today();
$termIn = $termIn ?? [];
ob_start();
require __DIR__ . '/part-crm-tabs.php';
?>
<?php if ($can('contracts.read') && $term && $billing): $todo = array_filter($billing['contracts'], fn ($k) => !$k['raised']); ?>
<section class="panel flush">
  <div class="panel-head pad">
    <div><h3>Billing for <?= staff_e($term['name']) ?></h3><p class="muted small"><?= staff_e(date('j M', strtotime($term['start_date']))) ?> to <?= staff_e(date('j M Y', strtotime($term['end_date']))) ?> · contracts running in this term</p></div>
    <?php if (count($terms) > 1): ?>
    <form method="get" action="/clients/contracts" class="form inline"><label class="visually-hidden" for="term-pick">Term</label><select id="term-pick" name="term" data-autosubmit><?php foreach ($terms as $t): ?><option value="<?= staff_e($t['id']) ?>"<?= $t['id'] === $term['id'] ? ' selected' : '' ?>><?= staff_e($t['name']) ?></option><?php endforeach; ?></select></form>
    <?php endif; ?>
  </div>
  <?php if (!$billing['contracts']): ?><p class="muted pad">No contracts run in this term.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Client</th><th class="num">Per term</th><th class="opt">Paid in</th><th>This term</th></tr></thead>
    <tbody>
    <?php foreach ($billing['contracts'] as $k): ?>
      <tr>
        <td class="c-main" data-label="Client"><a href="/clients/<?= staff_e($k['client_id']) ?>#contracts"><?= staff_e($k['client_name']) ?></a><?= (int) $k['client_active'] ? '' : ' <span class="muted small">past client</span>' ?></td>
        <td class="num c-amt" data-label="Per term"><?= $money((int) $k['fee_per_term_kobo']) ?></td>
        <td class="opt" data-label="Paid in"><?= (int) $k['instalments'] === 1 ? 'Full' : (int) $k['instalments'] . ' parts' ?></td>
        <td class="c-pill" data-label="This term"><?php if ($k['raised']): ?><?php foreach ($k['raised'] as $i): ?><a href="/finance/invoices/<?= staff_e($i['id']) ?>"><?= staff_e($i['number'] ?: 'Draft') ?></a> <?php endforeach; ?><?php else: ?><span class="chip warn">Not invoiced</span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <?php if ($todo && $can('contracts.write')): ?>
  <form method="post" action="/clients/terms/<?= staff_e($term['id']) ?>/invoices" class="pad" data-confirm="Make draft invoices for <?= count($todo) ?> contract<?= count($todo) === 1 ? '' : 's' ?> for <?= staff_e($term['name']) ?>? Finance checks and issues them."><?= staff_csrf_field($session) ?>
    <button class="button" type="submit">Raise <?= staff_e($term['name']) ?> invoices (<?= count($todo) ?>)</button>
    <p class="muted small">Made as drafts, one per contract (or one per instalment, due on their own dates). Nothing is billed twice.</p>
  </form>
  <?php endif; ?>
</section>
<?php elseif ($can('contracts.read') && !$terms): ?>
<p class="notice">Add the school terms below first. Each term’s invoices are raised from the contracts running in it.</p>
<?php endif; ?>

<?php if ($can('contracts.read')): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Running contracts</h3><span class="muted small"><?= count($contracts) ?> · <?= $money(array_sum(array_map(fn ($k) => (int) $k['fee_per_term_kobo'], $contracts))) ?> a term</span></div>
  <?php if (!$contracts): ?><p class="muted pad">No contracts running today. Add one from a client’s page.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Client</th><th>Ends</th><th class="num">Per term</th><th class="opt">Staff</th></tr></thead>
    <tbody>
    <?php foreach ($contracts as $k): ?>
      <tr>
        <td class="c-main" data-label="Client"><a href="/clients/<?= staff_e($k['client_id']) ?>#contracts"><?= staff_e($k['client_name']) ?></a><?= $k['services'] ? ' <span class="muted small">' . staff_e(mb_strimwidth((string) $k['services'], 0, 60, '…')) . '</span>' : '' ?></td>
        <td class="c-date" data-label="Ends"><?= in_array($k['id'], array_column($ending, 'id'), true) ? '<span class="chip warn">' . staff_e(date('j M Y', strtotime($k['end_date']))) . '</span>' : staff_e(date('j M Y', strtotime($k['end_date']))) ?></td>
        <td class="num c-amt" data-label="Per term"><?= $money((int) $k['fee_per_term_kobo']) ?></td>
        <td class="opt" data-label="Staff"><?= (int) $k['staff_count'] ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="panel" id="terms">
  <div class="panel-head"><h3>School terms</h3></div>
  <?php if (!empty($termError)): ?><p class="alert" role="alert"><?= staff_e($termError) ?></p><?php endif; ?>
  <?php if (!$terms): ?><p class="muted">No terms yet.</p><?php else: ?>
  <table class="table dense">
    <thead><tr><th>Term</th><th>Dates</th><?php if ($can('terms.manage')): ?><th><span class="visually-hidden">Change</span></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($terms as $t): $ti = ($termIn['id'] ?? null) === $t['id'] ? $termIn : $t; ?>
      <tr>
        <td><?= staff_e($t['name']) ?><?= $t['start_date'] <= $today && $t['end_date'] >= $today ? ' <span class="chip">Now</span>' : '' ?></td>
        <td><?= staff_e(date('j M Y', strtotime($t['start_date']))) ?> – <?= staff_e(date('j M Y', strtotime($t['end_date']))) ?></td>
        <?php if ($can('terms.manage')): ?>
        <td><details class="pop"<?= ($termIn['id'] ?? null) === $t['id'] ? ' open' : '' ?>><summary class="link small">Change</summary>
          <form method="post" action="/clients/terms/<?= staff_e($t['id']) ?>" class="form"><?= staff_csrf_field($session) ?>
            <label>Name <input name="name" maxlength="60" required value="<?= staff_e((string) $ti['name']) ?>"></label>
            <label>First day <input type="date" name="start_date" required value="<?= staff_e((string) $ti['start_date']) ?>"></label>
            <label>Last day <input type="date" name="end_date" required value="<?= staff_e((string) $ti['end_date']) ?>"></label>
            <button class="button" type="submit">Save</button>
          </form>
        </details></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <?php if ($can('terms.manage')): $ti = empty($termIn['id']) ? $termIn : []; ?>
  <details<?= !empty($termError) && empty($termIn['id']) ? ' open' : '' ?>><summary class="button secondary small-btn">Add a term</summary>
    <form method="post" action="/clients/terms" class="form"><?= staff_csrf_field($session) ?>
      <div class="form-row">
        <label class="grow">Name <input name="name" maxlength="60" required placeholder="e.g. 2026/27 Second term" value="<?= staff_e((string) ($ti['name'] ?? '')) ?>"></label>
        <label>First day <input type="date" name="start_date" required value="<?= staff_e((string) ($ti['start_date'] ?? '')) ?>"></label>
        <label>Last day <input type="date" name="end_date" required value="<?= staff_e((string) ($ti['end_date'] ?? '')) ?>"></label>
      </div>
      <div class="row-buttons"><button class="button" type="submit">Add term</button></div>
    </form>
  </details>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
