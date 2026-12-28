<?php
/** One client. */
$c = $client;
$money = fn (int $k) => staff_e(staff_naira($k));
$can = fn (string $p) => staff_can($session['roles'], $p);
$canEdit = staff_crm_can_edit_client($session);
$canWrite = $can('crm.write');
$today = staff_fin_today();
$in = $input;
$liveContract = null;
foreach ($c['contracts'] as $k) {
    if ($k['start_date'] <= $today && $k['end_date'] >= $today) {
        $liveContract = $k;
    }
}
$lastEnd = $c['contracts'][0]['end_date'] ?? null;
ob_start();
require __DIR__ . '/part-crm-tabs.php';
?>
<section class="panel">
  <div class="panel-head">
    <div>
      <h2><?= staff_e($c['name']) ?><?= (int) $c['active'] ? '' : ' <span class="chip">Past client</span>' ?></h2>
      <p class="muted small"><?= staff_e(STAFF_FIN_KINDS[$c['kind']] ?? $c['kind']) ?><?= $c['code'] ? ' · ' . staff_e($c['code']) : '' ?><?= $c['owner_name'] ? ' · looked after by ' . staff_e($c['owner_name']) : '' ?><?= $liveContract ? ' · contract to ' . staff_e(date('j M Y', strtotime($liveContract['end_date']))) : ($lastEnd ? ' · last contract ended ' . staff_e(date('j M Y', strtotime($lastEnd))) : ' · no contract yet') ?></p>
    </div>
    <?php if ($can('invoices.write') && (int) $c['active']): ?><a class="button secondary" href="/finance/invoices/new?client=<?= staff_e($c['id']) ?>">New invoice</a><?php endif; ?>
  </div>
  <dl class="facts">
    <?php if ($c['contact_person']): ?><dt>Main contact</dt><dd><?= staff_e($c['contact_person']) ?></dd><?php endif; ?>
    <?php if ($c['phone']): ?><dt>Phone</dt><dd><a href="tel:<?= staff_e(preg_replace('/[^\d+]/', '', $c['phone'])) ?>"><?= staff_e($c['phone']) ?></a></dd><?php endif; ?>
    <?php if ($c['email']): ?><dt>Email</dt><dd><a href="mailto:<?= staff_e($c['email']) ?>"><?= staff_e($c['email']) ?></a> <span class="muted small">(invoices go here)</span></dd><?php endif; ?>
    <?php if ($c['address']): ?><dt>Address</dt><dd><?= staff_e($c['address']) ?></dd><?php endif; ?>
    <?php if ($c['service']): ?><dt>What we provide</dt><dd><?= staff_e($c['service']) ?></dd><?php endif; ?>
    <?php if ($c['kind'] === 'individual'): ?>
      <?php if ($c['learners']): ?><dt>Learners</dt><dd><?= staff_e($c['learners']) ?></dd><?php endif; ?>
      <?php if ($c['schedule']): ?><dt>Schedule</dt><dd><?= staff_e($c['schedule']) ?></dd><?php endif; ?>
      <dt>Teacher</dt><dd><?= staff_e((string) ($c['teacher_name'] ?: 'Not assigned')) ?></dd>
    <?php endif; ?>
    <?php if ($lead): ?><dt>Came from</dt><dd><a href="/clients/leads/<?= staff_e($lead['id']) ?>">A lead</a> <span class="muted small">(<?= staff_e(staff_when($lead['created_at'])) ?>)</span></dd><?php endif; ?>
    <?php if ($c['notes']): ?><dt>Notes</dt><dd><?= nl2br(staff_e($c['notes'])) ?></dd><?php endif; ?>
  </dl>
</section>

<section class="panel" id="people">
  <div class="panel-head"><h3>People there</h3></div>
  <?php $contactIn = $contactIn ?? []; if (!empty($contactError)): ?><p class="alert" role="alert"><?= staff_e($contactError) ?></p><?php endif; ?>
  <?php if (!$c['contacts']): ?><p class="muted small">Only the main contact so far.</p><?php else: ?>
  <ul class="people-rows">
    <?php foreach ($c['contacts'] as $p): ?>
    <li>
      <div><strong><?= staff_e($p['name']) ?></strong><?= $p['role_title'] ? ' <span class="muted small">' . staff_e($p['role_title']) . '</span>' : '' ?><br>
        <span class="small"><?= $p['phone'] ? '<a href="tel:' . staff_e(preg_replace('/[^\d+]/', '', $p['phone'])) . '">' . staff_e($p['phone']) . '</a>' : '' ?><?= $p['phone'] && $p['email'] ? ' · ' : '' ?><?= $p['email'] ? '<a href="mailto:' . staff_e($p['email']) . '">' . staff_e($p['email']) . '</a>' : '' ?></span>
        <?= $p['notes'] ? '<br><span class="muted small">' . staff_e($p['notes']) . '</span>' : '' ?></div>
      <?php if ($canWrite): ?>
      <details class="pop"><summary class="link small">Change</summary>
        <form method="post" action="/clients/<?= staff_e($c['id']) ?>/contact/<?= staff_e($p['id']) ?>" class="form"><?= staff_csrf_field($session) ?>
          <?php $pc = ($contactIn['id'] ?? null) === $p['id'] ? $contactIn : $p; ?>
          <label>Name <input name="name" maxlength="120" required value="<?= staff_e((string) $pc['name']) ?>"></label>
          <label>Role <input name="role_title" maxlength="80" value="<?= staff_e((string) $pc['role_title']) ?>"></label>
          <label>Phone <input name="phone" maxlength="40" value="<?= staff_e((string) $pc['phone']) ?>"></label>
          <label>Email <input type="email" name="email" maxlength="191" value="<?= staff_e((string) $pc['email']) ?>"></label>
          <label>Notes <input name="notes" maxlength="300" value="<?= staff_e((string) $pc['notes']) ?>"></label>
          <div class="row-buttons"><button class="button" type="submit">Save</button></div>
        </form>
        <form method="post" action="/clients/<?= staff_e($c['id']) ?>/contact-remove/<?= staff_e($p['id']) ?>" data-confirm="Remove <?= staff_e($p['name']) ?> from the list?"><?= staff_csrf_field($session) ?><button class="link small" type="submit">Remove from the list</button></form>
      </details>
      <?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if ($canWrite): ?>
  <details<?= !empty($contactError) && empty($contactIn['id']) ? ' open' : '' ?>><summary class="button secondary small-btn">Add a person</summary>
    <form method="post" action="/clients/<?= staff_e($c['id']) ?>/contact" class="form"><?= staff_csrf_field($session) ?>
      <?php $pc = empty($contactIn['id']) ? $contactIn : []; ?>
      <div class="form-row">
        <label>Name <input name="name" maxlength="120" required value="<?= staff_e((string) ($pc['name'] ?? '')) ?>"></label>
        <label>Role <input name="role_title" maxlength="80" placeholder="e.g. Bursar, Proprietor" value="<?= staff_e((string) ($pc['role_title'] ?? '')) ?>"></label>
      </div>
      <div class="form-row">
        <label>Phone <input name="phone" maxlength="40" value="<?= staff_e((string) ($pc['phone'] ?? '')) ?>"></label>
        <label>Email <input type="email" name="email" maxlength="191" value="<?= staff_e((string) ($pc['email'] ?? '')) ?>"></label>
      </div>
      <label>Notes <input name="notes" maxlength="300" value="<?= staff_e((string) ($pc['notes'] ?? '')) ?>"></label>
      <div class="row-buttons"><button class="button" type="submit">Add</button></div>
    </form>
  </details>
  <?php endif; ?>
</section>

<?php if ($can('contracts.read')): $contractIn = $contractIn ?? []; ?>
<section class="panel flush" id="contracts">
  <div class="panel-head pad"><h3>Contracts</h3><?php if ($can('contracts.read')): ?><a class="small" href="/clients/contracts">Terms and billing</a><?php endif; ?></div>
  <?php if (!empty($contractError)): ?><p class="alert pad" role="alert"><?= staff_e($contractError) ?></p><?php endif; ?>
  <?php if (!$c['contracts']): ?><p class="muted pad">No contract yet. Add it so each term’s invoices can be raised.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Period</th><th class="num">Per term</th><th class="opt">Paid in</th><th class="opt">Services</th><?php if ($can('contracts.write')): ?><th><span class="visually-hidden">Change</span></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($c['contracts'] as $row): $k = $row; $kin = ($contractIn['id'] ?? null) === $row['id'] ? $contractIn + $row : $row; ?>
      <tr>
        <td class="c-main" data-label="Period"><?= staff_e(date('j M Y', strtotime($k['start_date']))) ?> to <?= staff_e(date('j M Y', strtotime($k['end_date']))) ?><?= $k['start_date'] <= $today && $k['end_date'] >= $today ? ' <span class="chip">Running</span>' : ($k['end_date'] < $today ? ' <span class="muted small">ended</span>' : ' <span class="muted small">not started</span>') ?></td>
        <td class="num c-amt" data-label="Per term"><?= $money((int) $k['fee_per_term_kobo']) ?></td>
        <td class="opt" data-label="Paid in"><?= (int) $k['instalments'] === 1 ? 'Full' : (int) $k['instalments'] . ' parts' ?> · <?= (int) $k['staff_count'] ?> staff</td>
        <td class="opt" data-label="Services"><?= staff_e((string) ($k['services'] ?: '–')) ?></td>
        <?php if ($can('contracts.write')): ?>
        <td class="c-block" data-label="">
          <details class="pop"<?= ($contractIn['id'] ?? null) === $k['id'] ? ' open' : '' ?>><summary class="link small">Change</summary>
            <form method="post" action="/clients/<?= staff_e($c['id']) ?>/contract/<?= staff_e($k['id']) ?>" class="form"><?= staff_csrf_field($session) ?>
              <?php $k = $kin; require __DIR__ . '/part-contract-fields.php'; ?>
              <div class="row-buttons"><button class="button" type="submit">Save</button></div>
            </form>
            <?php if (!(int) $row['invoice_count']): ?>
            <form method="post" action="/clients/<?= staff_e($c['id']) ?>/contract-remove/<?= staff_e($row['id']) ?>" data-confirm="Remove this contract? Only do this if it was entered by mistake."><?= staff_csrf_field($session) ?><button class="link small" type="submit">Remove (entered by mistake)</button></form>
            <?php endif; ?>
          </details>
        </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <?php if ($can('contracts.write')): ?>
  <details class="pad"<?= !empty($contractError) && empty($contractIn['id']) ? ' open' : '' ?>><summary class="button secondary small-btn">Add a contract</summary>
    <form method="post" action="/clients/<?= staff_e($c['id']) ?>/contract" class="form"><?= staff_csrf_field($session) ?>
      <?php $k = empty($contractIn['id']) ? $contractIn : []; require __DIR__ . '/part-contract-fields.php'; ?>
      <div class="row-buttons"><button class="button" type="submit">Add contract</button></div>
    </form>
  </details>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($can('finance.read')): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Invoices</h3><span class="small">Owes us <strong class="<?= $owed ? 'up' : '' ?>"><?= $money($owed) ?></strong></span></div>
  <?php if (!$invoices): ?><p class="muted pad">No invoices yet.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Date</th><th>Invoice</th><th class="num">Total</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($invoices as $i): $state = staff_fin_state($i); ?>
      <tr>
        <td class="c-date" data-label="Date"><?= staff_e(date('j M Y', strtotime($i['issue_date']))) ?></td>
        <td class="c-main" data-label="Invoice"><a href="/finance/invoices/<?= staff_e($i['id']) ?>"><?= staff_e($i['number'] ?: 'Draft') ?></a> <span class="muted small">due <?= staff_e(date('j M Y', strtotime($i['due_date']))) ?></span></td>
        <td class="num c-amt" data-label="Total"><?= $money((int) $i['total_kobo']) ?></td>
        <td class="c-pill" data-label="Status"><?php require __DIR__ . '/part-invoice-state.php'; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="pad small"><a href="/finance/invoices?client=<?= staff_e($c['id']) ?>">All invoices for <?= staff_e($c['name']) ?></a></p>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php $canLog = $canWrite; $logAction = '/clients/' . $c['id'] . '/log'; $back = '/clients/' . $c['id'] . '#log'; $showLeadMark = true; require __DIR__ . '/part-crm-log.php'; ?>

<?php if ($canEdit): ?>
<details class="panel"<?= ($open ?? '') === 'edit' ? ' open' : '' ?>>
  <summary>Edit details</summary>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/clients/<?= staff_e($c['id']) ?>" class="form"><?= staff_csrf_field($session) ?>
    <?php require __DIR__ . '/part-client-fields.php'; ?>
    <label class="check"><input type="checkbox" name="inactive" value="1"<?= (isset($in['inactive']) ? !empty($in['inactive']) : !(int) ($in['active'] ?? 1)) ? ' checked' : '' ?>> No longer a client (hidden when raising invoices)</label>
    <div class="row-buttons"><button class="button" type="submit">Save</button></div>
  </form>
</details>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
