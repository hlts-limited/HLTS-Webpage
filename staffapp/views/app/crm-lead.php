<?php
/** One lead. */
$l = $lead;
$money = fn (int $k) => staff_e(staff_naira($k));
$canWrite = staff_can($session['roles'], 'crm.write');
$isOpen = in_array($l['stage'], STAFF_CRM_OPEN, true);
$in = $input;
$digits = fn (?string $p) => preg_replace('/\D/', '', (string) $p);
$wa = $digits($l['whatsapp'] ?: $l['phone']);
if (str_starts_with($wa, '0')) {
    $wa = '234' . substr($wa, 1);
}
ob_start();
require __DIR__ . '/part-crm-tabs.php';
?>
<section class="panel">
  <div class="panel-head">
    <div>
      <h2><?= staff_e($l['title']) ?> <span class="chip<?= $l['stage'] === 'new' ? ' warn' : '' ?>"><?= staff_e(STAFF_CRM_STAGES[$l['stage']]) ?></span></h2>
      <p class="muted small"><?= staff_e(STAFF_FIN_KINDS[$l['kind']] ?? '') ?> · <?= $l['source'] === 'website' ? 'from the website (' . staff_e(STAFF_WEB_FORMS[$l['form']] ?? 'form') . ')' : 'added by staff' ?> · <?= staff_e(staff_when($l['created_at'])) ?><?= $l['owner_name'] ? ' · ' . staff_e($l['owner_name']) . ' is following it up' : ' · nobody following it up yet' ?></p>
    </div>
    <?php if ($l['value_kobo']): ?><p class="stat-num"><?= $money((int) $l['value_kobo']) ?><span class="muted small"> a term</span></p><?php endif; ?>
  </div>
  <dl class="facts">
    <?php if ($l['name']): ?><dt>Person</dt><dd><?= staff_e($l['name']) ?></dd><?php endif; ?>
    <?php if ($l['phone']): ?><dt>Phone</dt><dd><a href="tel:<?= staff_e($digits($l['phone'])) ?>"><?= staff_e($l['phone']) ?></a></dd><?php endif; ?>
    <?php if (strlen($wa) >= 10): ?><dt>WhatsApp</dt><dd><a href="https://wa.me/<?= staff_e($wa) ?>" target="_blank" rel="noopener"><?= staff_e($l['whatsapp'] ?: $l['phone']) ?></a></dd><?php endif; ?>
    <?php if ($l['email']): ?><dt>Email</dt><dd><a href="mailto:<?= staff_e($l['email']) ?>"><?= staff_e($l['email']) ?></a></dd><?php endif; ?>
    <?php if ($l['summary']): ?><dt>What they want</dt><dd><?= staff_e($l['summary']) ?></dd><?php endif; ?>
    <?php if ($l['quote_note']): ?><dt>Price worked out</dt><dd><?= staff_e($l['quote_note']) ?></dd><?php endif; ?>
    <?php if ($l['stage'] === 'lost'): ?><dt>Lost</dt><dd><?= staff_e((string) $l['lost_reason']) ?> <span class="muted small">(<?= staff_e(staff_when($l['closed_at'])) ?>)</span></dd><?php endif; ?>
    <?php if ($l['stage'] === 'won' && $l['client_id']): ?><dt>Won</dt><dd>Now a client: <a href="/clients/<?= staff_e($l['client_id']) ?>"><?= staff_e((string) $l['client_name']) ?></a></dd><?php endif; ?>
  </dl>

  <?php if ($matches): ?>
  <p class="notice small">Already a client? We have <?php foreach ($matches as $i => $m): ?><?= $i ? ', ' : '' ?><a href="/clients/<?= staff_e($m['id']) ?>"><?= staff_e($m['name']) ?></a><?= (int) $m['active'] ? '' : ' (inactive)' ?><?php endforeach; ?>. When it’s won, add it to that client instead of making a new one.</p>
  <?php endif; ?>

  <?php if ($canWrite && $isOpen): ?>
  <div class="lead-actions">
    <form method="post" action="/clients/leads/<?= staff_e($l['id']) ?>/stage" class="form inline wrap"><?= staff_csrf_field($session) ?>
      <label>Stage <select name="stage"><?php foreach (STAFF_CRM_OPEN as $s): ?><option value="<?= $s ?>"<?= $l['stage'] === $s ? ' selected' : '' ?>><?= STAFF_CRM_STAGES[$s] ?></option><?php endforeach; ?></select></label>
      <button class="button secondary small-btn" type="submit">Move</button>
    </form>
    <details class="pop"><summary class="button small-btn">Won</summary>
      <form method="post" action="/clients/leads/<?= staff_e($l['id']) ?>/won" class="form"><?= staff_csrf_field($session) ?>
        <label>Client <select name="client_id">
          <option value="">Make a new client from these details</option>
          <?php $matchIds = array_column($matches, 'id'); foreach ($clients as $c): ?><option value="<?= staff_e($c['id']) ?>"<?= ($matchIds[0] ?? '') === $c['id'] ? ' selected' : '' ?>><?= staff_e($c['name']) ?></option><?php endforeach; ?>
        </select></label>
        <button class="button" type="submit">Mark won</button>
      </form>
    </details>
    <details class="pop"><summary class="button secondary small-btn">Lost</summary>
      <form method="post" action="/clients/leads/<?= staff_e($l['id']) ?>/lost" class="form"><?= staff_csrf_field($session) ?>
        <label>Why <input name="reason" maxlength="300" required placeholder="e.g. price, chose another provider, no reply"></label>
        <button class="button secondary" type="submit">Mark lost</button>
      </form>
    </details>
  </div>
  <?php elseif ($canWrite && $l['stage'] === 'lost'): ?>
  <form method="post" action="/clients/leads/<?= staff_e($l['id']) ?>/reopen"><?= staff_csrf_field($session) ?><button class="button secondary small-btn" type="submit">Reopen</button></form>
  <?php endif; ?>
</section>

<?php if ($canWrite && $isOpen && staff_can($session['roles'], 'sales.guide')): ?>
<details class="panel" id="price"<?= $quote ? ' open' : '' ?>>
  <summary>Work out the price</summary>
  <?php $calcIn = $quoteIn ?? []; $calcAction = '/clients/leads/' . $l['id'] . '#price'; require __DIR__ . '/part-price-calc.php'; ?>
  <?php if ($quote): ?>
    <div class="quote-result">
      <?php foreach ($quote['lines'] as $line): ?><p><?= staff_e($line) ?></p><?php endforeach; ?>
      <?php if ($quote['total'] !== null): ?><p class="stat-num"><?= $money($quote['total']) ?> <span class="muted small">a term</span></p><?php endif; ?>
      <?php foreach ($quote['add_ons'] as $line): ?><p class="small muted">+ <?= staff_e($line) ?></p><?php endforeach; ?>
      <?php if ($quote['total'] !== null): ?>
      <form method="post" action="/clients/leads/<?= staff_e($l['id']) ?>/value"><?= staff_csrf_field($session) ?>
        <input type="hidden" name="use" value="quote">
        <?php foreach (['basis', 'package', 'pupils', 'teachers'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= staff_e((string) ($quoteIn[$k] ?? '')) ?>"><?php endforeach; ?>
        <?php foreach ((array) ($quoteIn['add_ons'] ?? []) as $a): ?><input type="hidden" name="add_ons[]" value="<?= staff_e((string) $a) ?>"><?php endforeach; ?>
        <button class="button" type="submit">Use this as the lead’s value</button>
      </form>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <form method="post" action="/clients/leads/<?= staff_e($l['id']) ?>/value" class="form inline wrap"><?= staff_csrf_field($session) ?>
    <label>Or type the agreed amount per term (₦) <input name="value" inputmode="decimal" value="<?= $l['value_kobo'] ? staff_e(staff_acct_fmt((int) $l['value_kobo'])) : '' ?>"></label>
    <input type="hidden" name="note" value="Typed in">
    <button class="button secondary small-btn" type="submit">Save</button>
  </form>
  <p class="small muted"><a href="/clients/prices">Full price guide and sales advice</a></p>
</details>
<?php endif; ?>

<?php if ($l['details_list']): ?>
<details class="panel"<?= $l['stage'] === 'new' ? ' open' : '' ?>>
  <summary>What they wrote on the website</summary>
  <dl class="facts">
    <?php foreach ($l['details_list'] as $d): ?><dt><?= staff_e((string) $d['label']) ?></dt><dd><?= nl2br(staff_e((string) $d['value'])) ?></dd><?php endforeach; ?>
  </dl>
</details>
<?php endif; ?>

<?php $canLog = $canWrite; $logAction = '/clients/leads/' . $l['id'] . '/log'; $back = '/clients/leads/' . $l['id']; require __DIR__ . '/part-crm-log.php'; ?>

<?php if ($canWrite): ?>
<details class="panel"<?= ($open ?? '') === 'edit' ? ' open' : '' ?>>
  <summary>Edit details</summary>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/clients/leads/<?= staff_e($l['id']) ?>" class="form"><?= staff_csrf_field($session) ?>
    <?php require __DIR__ . '/part-lead-fields.php'; ?>
    <div class="row-buttons"><button class="button" type="submit">Save</button></div>
  </form>
</details>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
