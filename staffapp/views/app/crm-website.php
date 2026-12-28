<?php
/** What the website sent: enquiries (also leads), job seekers, IT support, courses and general messages. */
$money = fn (int $k) => staff_e(staff_naira($k));
ob_start();
if (staff_can($session['roles'], 'crm.read')) {
    require __DIR__ . '/part-crm-tabs.php';
}
?>
<div class="toolbar">
  <form method="get" action="/clients/website" class="form inline wrap filters">
    <label>Area <select name="area" data-autosubmit><option value="">All mine</option><?php foreach ($areas as $a): ?><option value="<?= $a ?>"<?= $f['area'] === $a ? ' selected' : '' ?>><?= staff_e(STAFF_WEB_AREAS[$a][0]) ?><?= !empty($counts[$a]) ? ' (' . $counts[$a] . ' new)' : '' ?></option><?php endforeach; ?></select></label>
    <label>Show <select name="status" data-autosubmit><?php foreach (STAFF_WEB_STATUS + ['all' => 'Everything'] as $k => $v): ?><option value="<?= $k ?>"<?= $f['status'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    <label>Search <input name="q" value="<?= staff_e($f['q']) ?>" placeholder="Name, email, phone or school"></label>
    <button class="button secondary small-btn" type="submit">Search</button>
  </form>
</div>
<p class="muted small">Forms sent from hltsltd.com. School and project enquiries also go straight into Leads.</p>
<section class="panel flush">
  <?php if (!$rows): ?><p class="muted pad">Nothing here.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>From</th><th>Form</th><th>Sent</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $s): ?>
      <tr>
        <td class="c-main c-top" data-label="From"><a href="/clients/website/<?= staff_e($s['id']) ?>"><?= staff_e((string) ($s['name'] ?: $s['organisation'] ?: $s['email'] ?: 'Someone')) ?></a><?= $s['organisation'] && $s['name'] ? ' <span class="muted small">' . staff_e($s['organisation']) . '</span>' : '' ?><?= $s['summary'] ? '<br><span class="muted small">' . staff_e(mb_strimwidth((string) $s['summary'], 0, 120, '…')) . '</span>' : '' ?></td>
        <td data-label="Form"><?= staff_e(STAFF_WEB_FORMS[$s['form']] ?? $s['form']) ?></td>
        <td class="c-date" data-label="Sent"><?= staff_e(staff_when_short($s['submitted_at'])) ?></td>
        <td class="c-pill" data-label="Status"><span class="chip<?= $s['status'] === 'new' ? ' warn' : '' ?>"><?= staff_e(STAFF_WEB_STATUS[$s['status']] ?? $s['status']) ?></span><?= $s['lead_id'] ? ' <a class="small" href="/clients/leads/' . staff_e($s['lead_id']) . '">Lead</a>' : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<?php if ($payments): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Course fees paid on the website</h3></div>
  <table class="table dense cards">
    <thead><tr><th>Paid</th><th>Who</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
      <tr>
        <td class="c-date" data-label="Paid"><?= staff_e(staff_when_short($p['paid_at'])) ?></td>
        <td class="c-main" data-label="Who"><?= staff_e((string) ($p['name'] ?: $p['email'] ?: '–')) ?><br><span class="muted small"><?= staff_e((string) $p['course']) ?><?= $p['plan'] ? ' · ' . staff_e($p['plan']) : '' ?><?= $p['note'] ? ' · ' . staff_e($p['note']) : '' ?></span></td>
        <td class="num c-amt up" data-label="Amount"><?= $money((int) $p['amount_kobo']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
