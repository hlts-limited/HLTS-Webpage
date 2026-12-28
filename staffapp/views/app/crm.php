<?php
/** Clients (CRM) overview. */
$money = fn (int $k) => staff_e(staff_naira($k));
$canWrite = staff_can($session['roles'], 'crm.write');
$today = staff_fin_today();
$open = array_sum(array_column($pipeline, 'count'));
$openValue = array_sum(array_column($pipeline, 'value'));
$closed = $results['won'] + $results['lost'];
$lateFollow = count(array_filter($followUps, fn ($a) => $a['follow_up_on'] <= $today));
$newWeb = (int) ($webCounts['enquiries'] ?? 0) + (int) ($webCounts['general'] ?? 0);
ob_start();
require __DIR__ . '/part-crm-tabs.php';
?>
<div class="toolbar">
  <p class="muted small">Schools, organisations and individual clients, the leads we’re working on, and what’s due.</p>
  <div class="row-buttons">
    <?php if (staff_crm_can_edit_client($session)): ?><a class="button secondary" href="/clients/new">New client</a><?php endif; ?>
    <?php if ($canWrite): ?><a class="button" href="/clients/leads/new">New lead</a><?php endif; ?>
  </div>
</div>

<?php if ($lateFollow || $newWeb || $ending || (!$term && (staff_can($session['roles'], 'terms.manage')))): ?>
<div class="tasks">
  <?php if ($lateFollow): ?><a class="task" href="#follow-ups"><strong><?= $lateFollow ?></strong> follow-up<?= $lateFollow === 1 ? '' : 's' ?> due</a><?php endif; ?>
  <?php if ($newWeb): ?><a class="task" href="/clients/website"><strong><?= $newWeb ?></strong> new website form<?= $newWeb === 1 ? '' : 's' ?></a><?php endif; ?>
  <?php if ($ending): ?><a class="task" href="#ending"><strong><?= count($ending) ?></strong> contract<?= count($ending) === 1 ? '' : 's' ?> ending within <?= STAFF_CRM_RENEWAL_DAYS ?> days</a><?php endif; ?>
  <?php if (!$term && staff_can($session['roles'], 'terms.manage')): ?><a class="task" href="/clients/contracts"><strong>Next term</strong> dates not added</a><?php endif; ?>
</div>
<?php endif; ?>

<div class="stat-grid">
  <section class="panel stat"><h3>Open leads</h3><p class="stat-num"><?= $open ?></p><p class="muted small"><?= $openValue ? $money($openValue) . ' a term if all are won' : 'No values given yet' ?></p></section>
  <section class="panel stat"><h3>Won this year</h3><p class="stat-num"><?= $results['won'] ?></p><p class="muted small"><?= $results['won_value'] ? $money($results['won_value']) . ' a term' : '&nbsp;' ?></p></section>
  <section class="panel stat"><h3>Win rate</h3><p class="stat-num"><?= $closed ? (int) round($results['won'] * 100 / $closed) . '%' : '–' ?></p><p class="muted small"><?= $results['won'] ?> won, <?= $results['lost'] ?> lost this year</p></section>
  <section class="panel stat"><h3>Active clients</h3><p class="stat-num"><?= $clientCount ?></p><p class="muted small"><?= $term ? staff_e($term['name']) . ($term['start_date'] > $today ? ' starts ' . staff_e(date('j M', strtotime($term['start_date']))) : ' ends ' . staff_e(date('j M', strtotime($term['end_date'])))) : 'No term dates yet' ?></p></section>
</div>

<section class="panel">
  <div class="panel-head"><h3>Pipeline</h3><a class="small" href="/clients/leads">All leads</a></div>
  <ol class="pipeline">
    <?php foreach ($pipeline as $stage => $p): ?>
    <li><a href="/clients/leads?stage=<?= $stage ?>"><span class="small muted"><?= staff_e(STAFF_CRM_STAGES[$stage]) ?></span><strong><?= $p['count'] ?></strong><span class="small muted"><?= $p['value'] ? $money($p['value']) : '&nbsp;' ?></span></a></li>
    <?php endforeach; ?>
  </ol>
</section>

<div class="grid-2">
<section class="panel flush" id="follow-ups">
  <div class="panel-head pad"><h3><?= $canWrite && !in_array('ceo', $session['roles'], true) ? 'My follow-ups' : 'Follow-ups' ?></h3><span class="muted small">this week</span></div>
  <?php if (!$followUps): ?><p class="muted pad">Nothing due this week.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Due</th><th>With</th></tr></thead>
    <tbody>
    <?php foreach ($followUps as $a): ?>
      <tr>
        <td class="c-date" data-label="Due"><?php if ($a['follow_up_on'] <= $today): ?><span class="chip warn"><?= $a['follow_up_on'] < $today ? 'Late · ' : '' ?><?= staff_e(date('j M', strtotime($a['follow_up_on']))) ?></span><?php else: ?><?= staff_e(date('D j M', strtotime($a['follow_up_on']))) ?><?php endif; ?></td>
        <td class="c-main" data-label="With"><a href="<?= staff_e($a['href']) ?>"><?= staff_e($a['target_title']) ?></a><br><span class="muted small"><?= staff_e(mb_strimwidth((string) $a['summary'], 0, 110, '…')) ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<section class="panel flush">
  <div class="panel-head pad"><h3>New leads</h3><a class="small" href="/clients/leads?stage=new">All new</a></div>
  <?php if (!$newLeads): ?><p class="muted pad">No new leads waiting.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Lead</th><th>Came in</th></tr></thead>
    <tbody>
    <?php foreach ($newLeads as $l): ?>
      <tr>
        <td class="c-main" data-label="Lead"><a href="/clients/leads/<?= staff_e($l['id']) ?>"><?= staff_e($l['title']) ?></a><br><span class="muted small"><?= staff_e($l['source'] === 'website' ? (STAFF_WEB_FORMS[$l['form']] ?? 'Website') : 'Added by staff') ?><?= $l['value_kobo'] ? ' · ' . $money((int) $l['value_kobo']) : '' ?></span></td>
        <td class="c-date" data-label="Came in"><?= staff_e(staff_when_short($l['created_at'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
</div>

<?php if ($ending): ?>
<section class="panel flush" id="ending">
  <div class="panel-head pad"><h3>Contracts ending soon</h3></div>
  <table class="table dense cards">
    <thead><tr><th>Client</th><th>Ends</th></tr></thead>
    <tbody>
    <?php foreach ($ending as $k): ?>
      <tr><td class="c-main" data-label="Client"><a href="/clients/<?= staff_e($k['client_id']) ?>"><?= staff_e($k['client_name']) ?></a></td><td class="c-date" data-label="Ends"><?= staff_e(date('j M Y', strtotime($k['end_date']))) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
