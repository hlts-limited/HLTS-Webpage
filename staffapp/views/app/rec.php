<?php
/** Recruitment overview. */
$canWrite = staff_can($session['roles'], 'recruitment.write');
$funnel = $o['funnel'];
$applied = max(1, $funnel['applied']);
$late = count($mine['to_mark']);
ob_start();
require __DIR__ . '/part-rec-tabs.php';
?>
<div class="toolbar">
  <p class="muted small">Open roles go on the <a href="https://hltsltd.com/careers" target="_blank" rel="noopener">careers page</a> on hltsltd.com; applications arrive here with their CVs.</p>
  <?php if ($canWrite): ?>
  <div class="row-buttons">
    <a class="button secondary" href="/recruitment/applicants/new">Add applicant</a>
    <a class="button" href="/recruitment/jobs/new">New job opening</a>
  </div>
  <?php endif; ?>
</div>

<?php if ($late || $chips['needs']): ?>
<div class="tasks">
  <?php if ($chips['needs']): ?><a class="task" href="/recruitment/applicants?needs=1"><strong><?= $chips['needs'] ?></strong> applicant<?= $chips['needs'] === 1 ? '' : 's' ?> need<?= $chips['needs'] === 1 ? 's' : '' ?> action</a><?php endif; ?>
  <?php if ($late): ?><a class="task" href="/recruitment/interviews/<?= staff_e($mine['to_mark'][0]['id']) ?>"><strong><?= $late ?></strong> interview<?= $late === 1 ? '' : 's' ?> waiting for your mark</a><?php endif; ?>
</div>
<?php endif; ?>

<div class="stat-grid">
  <section class="panel stat"><h3>Open roles</h3><p class="stat-num"><?= $o['open_roles'] ?></p><p class="muted small"><?= $o['open_teaching'] ?> teaching · <?= $o['open_office'] ?> office</p></section>
  <section class="panel stat"><h3>New applicants</h3><p class="stat-num"><?= $o['new'] ?></p><p class="muted small"><?= $o['new_week'] ? '+' . $o['new_week'] . ' this week' : 'None this week' ?></p></section>
  <section class="panel stat"><h3>Interviews this week</h3><p class="stat-num"><?= $o['interviews_week'] ?></p><p class="muted small"><?= $o['interviews_today'] ? $o['interviews_today'] . ' today' : 'None today' ?></p></section>
  <section class="panel stat"><h3>Demo lessons</h3><p class="stat-num"><?= $o['demos'] ?></p><p class="muted small"><?= $o['demo_reviewers'] ? 'Marked by ' . $o['demo_reviewers'] . ' reviewer' . ($o['demo_reviewers'] === 1 ? '' : 's') : 'Not marked yet' ?></p></section>
  <section class="panel stat"><h3>Offers out</h3><p class="stat-num"><?= $o['offers'] ?></p><p class="muted small"><?= $o['offers_expiring'] ? $o['offers_expiring'] . ' expire' . ($o['offers_expiring'] === 1 ? 's' : '') . ' this week' : '&nbsp;' ?></p></section>
  <section class="panel stat"><h3>Hired this term</h3><p class="stat-num"><?= $o['hired'] ?></p><p class="muted small"><?= $o['avg_days'] !== null ? 'Average ' . $o['avg_days'] . ' days to hire' : '&nbsp;' ?></p></section>
</div>

<section class="panel">
  <div class="panel-head"><h3>Hiring stages, this term</h3><span class="muted small"><?= $funnel['applied'] ?> applied → <?= $funnel['hired'] ?> hired<?= $funnel['applied'] ? ' · ' . (int) round($funnel['hired'] * 100 / $applied) . '%' : '' ?></span></div>
  <ol class="funnel">
    <?php foreach ($funnel as $stage => $n): ?>
    <li><span class="small muted"><?= staff_e(STAFF_REC_STAGES[$stage]) ?></span><strong><?= $n ?></strong><span class="bar" style="--w: <?= $funnel['applied'] ? max(2, (int) round($n * 100 / $applied)) : 0 ?>%"></span></li>
    <?php endforeach; ?>
  </ol>
</section>

<div class="grid-main-side">
<section class="panel flush">
  <div class="panel-head pad"><h3>Applicants</h3><a class="small" href="/recruitment/applicants">All applicants</a></div>
  <nav class="chip-tabs pad-x" aria-label="Show">
    <?php foreach (['active' => 'Active', 'teaching' => 'Teaching', 'office' => 'Office', 'needs' => 'Needs action'] as $k => $label): ?>
    <a href="/recruitment?chip=<?= $k ?>"<?= $f['chip'] === $k ? ' aria-current="page"' : '' ?>><?= $label ?> <span class="muted"><?= $chips[$k] ?></span></a>
    <?php endforeach; ?>
  </nav>
  <?php $list = $applicants; $showRole = true; require __DIR__ . '/part-rec-applicant-table.php'; ?>
  <p class="muted small pad">Score is the average of the panel’s interview and demo-lesson marks, out of 5.</p>
</section>

<div class="stack">
  <section class="panel">
    <div class="panel-head"><h3>Interviews today</h3><a class="small" href="/recruitment/interviews">Calendar</a></div>
    <?php if (!$o['today']): ?><p class="muted small">Nothing booked for today.</p><?php else: ?>
    <ul class="agenda">
      <?php foreach ($o['today'] as $i): ?>
      <li<?= $i['status'] === 'cancelled' ? ' class="muted"' : '' ?>>
        <span class="agenda-time"><?= staff_e(staff_when($i['starts_at'], 'H:i')) ?></span>
        <div><a href="/recruitment/interviews/<?= staff_e($i['id']) ?>"><?= staff_e($i['applicant_name']) ?></a>
          <p class="small muted"><?= staff_e(STAFF_REC_KINDS[$i['kind']]) ?> · <?= staff_e($i['topic'] ?: $i['role']) ?> · <?= staff_e($i['place']) ?><?= $i['status'] !== 'booked' ? ' · ' . staff_e(strtolower(STAFF_REC_INTERVIEW_STATUS[$i['status']])) : '' ?></p></div>
        <span class="avatar-row"><?php foreach (array_slice($i['panel'], 0, 3) as $p): ?><?= staff_avatar_for_user($p['user_id'], $p['name'], 'small') ?><?php endforeach; ?></span>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>

  <?php foreach (array_slice($onboarding, 0, 2) as $p): ?>
  <section class="panel">
    <div class="panel-head"><h3>Onboarding: <a href="/recruitment/applicants/<?= staff_e($p['id']) ?>#onboarding"><?= staff_e($p['name']) ?></a></h3><span class="muted small"><?= $p['done'] ?> of <?= count($p['checklist']) ?></span></div>
    <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="<?= count($p['checklist']) ?>" aria-valuenow="<?= $p['done'] ?>"><span style="width: <?= (int) round($p['done'] * 100 / count($p['checklist'])) ?>%"></span></div>
    <ul class="checklist">
      <?php foreach ($p['checklist'] as $c): ?><li class="<?= $c['done'] ? 'done' : '' ?>"><?= staff_e($c['label']) ?></li><?php endforeach; ?>
    </ul>
  </section>
  <?php endforeach; ?>
  <?php if (count($onboarding) > 2): ?><p class="small"><a href="/recruitment/onboarding"><?= count($onboarding) - 2 ?> more being onboarded</a></p><?php endif; ?>
</div>
</div>

<section class="panel flush">
  <div class="panel-head pad"><h3>Open roles</h3><a class="small" href="/recruitment/jobs">All openings</a></div>
  <?php $jobList = $jobs; require __DIR__ . '/part-rec-job-table.php'; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
