<?php
/** All clients. */
$money = fn (int $k) => staff_e(staff_naira($k));
$finance = staff_can($session['roles'], 'finance.read');
$today = staff_fin_today();
ob_start();
require __DIR__ . '/part-crm-tabs.php';
?>
<div class="toolbar">
  <form method="get" action="/clients/list" class="form inline wrap filters">
    <label>Type <select name="kind" data-autosubmit><option value="">All</option><?php foreach (STAFF_FIN_KINDS as $k => $v): ?><option value="<?= $k ?>"<?= $f['kind'] === $k ? ' selected' : '' ?>><?= $v ?>s</option><?php endforeach; ?></select></label>
    <label>Show <select name="status" data-autosubmit><?php foreach (['active' => 'Current clients', 'inactive' => 'Past clients', 'all' => 'Everyone'] as $k => $v): ?><option value="<?= $k ?>"<?= $f['status'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    <label>Looked after by <select name="owner" data-autosubmit><option value="">Anyone</option><?php foreach ($owners as $uid => $uname): ?><option value="<?= staff_e($uid) ?>"<?= $f['owner'] === $uid ? ' selected' : '' ?>><?= staff_e($uname) ?></option><?php endforeach; ?></select></label>
    <label>Search <input name="q" value="<?= staff_e($f['q']) ?>" placeholder="Name, code, contact, email or phone"></label>
    <button class="button secondary small-btn" type="submit">Search</button>
  </form>
  <?php if (staff_crm_can_edit_client($session)): ?><a class="button" href="/clients/new">New client</a><?php endif; ?>
</div>
<section class="panel flush">
  <?php if (!$clients): ?><p class="muted pad">No clients<?= $f['q'] || $f['kind'] || $f['owner'] ? ' match' : ' yet' ?>.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Client</th><th class="opt">Looked after by</th><th>Contract</th><th class="opt">Last contact</th><?php if ($finance): ?><th class="num">Owes us</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($clients as $c): ?>
      <tr>
        <td class="c-main c-top" data-label="Client"><a href="/clients/<?= staff_e($c['id']) ?>"><?= staff_e($c['name']) ?></a> <span class="muted small"><?= staff_e(STAFF_FIN_KINDS[$c['kind']] ?? $c['kind']) ?><?= $c['code'] ? ' · ' . staff_e($c['code']) : '' ?><?= (int) $c['active'] ? '' : ' · past client' ?></span></td>
        <td class="opt" data-label="Looked after by"><?= staff_e((string) ($c['owner_name'] ?: '–')) ?></td>
        <td class="c-date" data-label="Contract"><?php if ($c['contract_end'] && $c['contract_end'] >= $today): ?>to <?= staff_e(date('j M Y', strtotime($c['contract_end']))) ?><?php elseif ($c['contract_end']): ?><span class="muted small">ended <?= staff_e(date('M Y', strtotime($c['contract_end']))) ?></span><?php else: ?><span class="muted small">–</span><?php endif; ?></td>
        <td class="opt" data-label="Last contact"><?= $c['last_contact'] ? staff_e(date('j M Y', strtotime($c['last_contact']))) : '<span class="muted">–</span>' ?><?= $c['next_follow_up'] ? ' <span class="chip' . ($c['next_follow_up'] <= $today ? ' warn' : '') . '">follow up ' . staff_e(date('j M', strtotime($c['next_follow_up']))) . '</span>' : '' ?></td>
        <?php if ($finance): ?><td class="num c-amt <?= (int) $c['owed_kobo'] ? 'up' : '' ?>" data-label="Owes us"><?= (int) $c['owed_kobo'] ? $money((int) $c['owed_kobo']) : '<span class="muted">–</span>' ?></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
