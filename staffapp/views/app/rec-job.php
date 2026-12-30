<?php
/** One job opening and its applicants. */
$j = $job;
$canWrite = staff_can($session['roles'], 'recruitment.write');
$c = $j['counts'];
ob_start();
require __DIR__ . '/part-rec-tabs.php';
?>
<p><a class="small" href="/recruitment/jobs">← Job openings</a></p>
<section class="panel">
  <div class="panel-head">
    <div>
      <h2><?= staff_e($j['title']) ?> <span class="chip<?= $j['status'] === 'draft' ? ' warn' : (in_array($j['status'], ['closed', 'paused'], true) ? ' muted-chip' : '') ?>"><?= staff_e(STAFF_REC_JOB_STATUS[$j['status']]) ?></span></h2>
      <p class="muted small"><?= staff_e(STAFF_REC_TEAMS[$j['team']]) ?> · <?= staff_e($j['job_type']) ?> · <?= (int) $j['openings'] ?> place<?= (int) $j['openings'] === 1 ? '' : 's' ?><?= $j['owner_name'] ? ' · handled by ' . staff_e($j['owner_name']) : '' ?></p>
    </div>
    <?php if ($canWrite): ?><a class="button secondary" href="/recruitment/jobs/<?= staff_e($j['id']) ?>?edit=1">Edit</a><?php endif; ?>
  </div>
  <dl class="facts">
    <dt>Where</dt><dd><?= staff_e($j['location']) ?><?php if ($j['client_name']): ?> · for <a href="/clients/<?= staff_e($j['client_id']) ?>"><?= staff_e($j['client_name']) ?></a><?php endif; ?></dd>
    <dt>Starts</dt><dd><?= $j['start_note'] ? staff_e($j['start_note']) : ($j['starts_on'] ? staff_e(date('j M Y', strtotime($j['starts_on']))) : '<span class="muted">Not set</span>') ?></dd>
    <dt>Applications close</dt><dd><?= $j['closes_on'] ? staff_e(date('j M Y', strtotime($j['closes_on']))) : '<span class="muted">No closing date</span>' ?></dd>
    <dt>On the website</dt><dd><?php if ($j['status'] === 'open' && (int) $j['on_website'] && (!$j['closes_on'] || $j['closes_on'] >= staff_fin_today())): ?>Yes, at <a href="https://hltsltd.com/careers?job=<?= staff_e(rawurlencode($j['slug'])) ?>" target="_blank" rel="noopener">hltsltd.com/careers</a><?php else: ?><span class="muted">No<?= !(int) $j['on_website'] ? ' (not advertised)' : ($j['status'] !== 'open' ? ' (not open)' : ' (closing date passed)') ?></span><?php endif; ?></dd>
    <dt>Summary</dt><dd><?= staff_e($j['summary']) ?></dd>
  </dl>
  <?php if ($j['body']): ?><details><summary class="small">Role details</summary><div class="prose small"><?= nl2br(staff_e($j['body'])) ?></div></details><?php endif; ?>
  <?php if ($canWrite): ?>
  <div class="lead-actions">
    <?php foreach (['open' => $j['status'] === 'draft' ? 'Open and advertise' : 'Reopen', 'paused' => 'Pause', 'closed' => 'Close'] as $s => $label): if ($s === $j['status']) { continue; } ?>
    <form method="post" action="/recruitment/jobs/<?= staff_e($j['id']) ?>/status"<?= $s === 'closed' ? ' data-confirm="Close this opening? It comes off the careers page. Applicants stay here."' : '' ?>><?= staff_csrf_field($session) ?><input type="hidden" name="status" value="<?= $s ?>"><button class="button<?= $s === 'open' ? '' : ' secondary' ?> small-btn" type="submit"><?= $label ?></button></form>
    <?php endforeach; ?>
    <a class="button secondary small-btn" href="/recruitment/applicants/new?job=<?= staff_e($j['id']) ?>">Add applicant</a>
  </div>
  <?php endif; ?>
</section>

<ol class="pipeline compact six">
  <?php foreach (STAFF_REC_FUNNEL as $s): ?>
  <li><span><span class="small muted"><?= staff_e(STAFF_REC_STAGES[$s]) ?></span><strong><?= (int) ($c['by'][$s] ?? 0) ?></strong></span></li>
  <?php endforeach; ?>
</ol>

<section class="panel flush">
  <div class="panel-head pad"><h3>Applicants</h3><span class="muted small"><?= $c['total'] ?> in all</span></div>
  <?php $list = $applicants; $showRole = false; require __DIR__ . '/part-rec-applicant-table.php'; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
