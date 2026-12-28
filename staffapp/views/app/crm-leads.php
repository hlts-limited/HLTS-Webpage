<?php
/** The leads pipeline as a list. */
$money = fn (int $k) => staff_e(staff_naira($k));
$today = staff_fin_today();
ob_start();
require __DIR__ . '/part-crm-tabs.php';
?>
<div class="toolbar">
  <form method="get" action="/clients/leads" class="form inline wrap filters">
    <label>Stage <select name="stage" data-autosubmit>
      <option value="open"<?= $f['stage'] === 'open' ? ' selected' : '' ?>>Open (all)</option>
      <?php foreach (STAFF_CRM_STAGES as $k => $v): ?><option value="<?= $k ?>"<?= $f['stage'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
      <option value="all"<?= $f['stage'] === 'all' ? ' selected' : '' ?>>Everything</option>
    </select></label>
    <label>Who <select name="owner" data-autosubmit><option value="">Anyone</option><option value="none"<?= $f['owner'] === 'none' ? ' selected' : '' ?>>Nobody yet</option><?php foreach ($owners as $uid => $uname): ?><option value="<?= staff_e($uid) ?>"<?= $f['owner'] === $uid ? ' selected' : '' ?>><?= staff_e($uname) ?></option><?php endforeach; ?></select></label>
    <label>Type <select name="kind" data-autosubmit><option value="">All</option><?php foreach (STAFF_FIN_KINDS as $k => $v): ?><option value="<?= $k ?>"<?= $f['kind'] === $k ? ' selected' : '' ?>><?= $v ?>s</option><?php endforeach; ?></select></label>
    <label>Search <input name="q" value="<?= staff_e($f['q']) ?>" placeholder="Name, school, email or phone"></label>
    <button class="button secondary small-btn" type="submit">Search</button>
  </form>
  <?php if (staff_can($session['roles'], 'crm.write')): ?><a class="button" href="/clients/leads/new">New lead</a><?php endif; ?>
</div>

<ol class="pipeline compact">
  <?php foreach ($pipeline as $stage => $p): ?>
  <li><a href="/clients/leads?stage=<?= $stage ?>"<?= $f['stage'] === $stage ? ' aria-current="page"' : '' ?>><span class="small muted"><?= staff_e(STAFF_CRM_STAGES[$stage]) ?></span><strong><?= $p['count'] ?></strong></a></li>
  <?php endforeach; ?>
</ol>

<section class="panel flush">
  <?php if (!$leads): ?><p class="muted pad">No leads<?= $f['q'] || $f['owner'] || $f['kind'] ? ' match' : ' here' ?>.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Lead</th><th>Stage</th><th class="opt">Who</th><th>Next step</th><th class="num">Per term</th></tr></thead>
    <tbody>
    <?php foreach ($leads as $l): ?>
      <tr>
        <td class="c-main c-top" data-label="Lead"><a href="/clients/leads/<?= staff_e($l['id']) ?>"><?= staff_e($l['title']) ?></a><br><span class="muted small"><?= staff_e(STAFF_FIN_KINDS[$l['kind']] ?? '') ?><?= $l['organisation'] && $l['name'] ? ' · ' . staff_e($l['name']) : '' ?><?= $l['source'] === 'website' ? ' · website' : '' ?></span></td>
        <td class="c-pill" data-label="Stage"><span class="chip<?= $l['stage'] === 'new' ? ' warn' : ($l['stage'] === 'lost' ? ' muted-chip' : '') ?>"><?= staff_e(STAFF_CRM_STAGES[$l['stage']] ?? $l['stage']) ?></span></td>
        <td class="opt" data-label="Who"><?= staff_e((string) ($l['owner_name'] ?: '–')) ?></td>
        <td class="c-date" data-label="Next step"><?php if ($l['next_follow_up']): ?><?= $l['next_follow_up'] <= $today ? '<span class="chip warn">' : '' ?>Follow up <?= staff_e(date('j M', strtotime($l['next_follow_up']))) ?><?= $l['next_follow_up'] <= $today ? '</span>' : '' ?><?php elseif (in_array($l['stage'], STAFF_CRM_OPEN, true)): ?><span class="muted small">None set<?= $l['last_contact'] ? ' · last contact ' . staff_e(date('j M', strtotime($l['last_contact']))) : '' ?></span><?php else: ?><span class="muted small"><?= staff_e($l['closed_at'] ? date('j M Y', strtotime($l['closed_at'])) : '') ?></span><?php endif; ?></td>
        <td class="num c-amt" data-label="Per term"><?= $l['value_kobo'] ? $money((int) $l['value_kobo']) : '<span class="muted">–</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
