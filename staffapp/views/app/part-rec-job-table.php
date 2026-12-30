<?php
/** Job openings as a table (cards on phones). Expects $jobList. */
if (!$jobList): ?>
  <p class="muted pad">No job openings here.<?= staff_can($session['roles'], 'recruitment.write') ? ' <a href="/recruitment/jobs/new">Add one</a>.' : '' ?></p>
<?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Role</th><th>Where and when</th><th class="opt">Team</th><th>Status</th><th>Applicants</th></tr></thead>
    <tbody>
    <?php foreach ($jobList as $j): ?>
      <tr>
        <td class="c-main c-top" data-label="Role"><a href="/recruitment/jobs/<?= staff_e($j['id']) ?>"><?= staff_e($j['title']) ?></a><br><span class="muted small"><?= staff_e($j['job_type']) ?><?= (int) $j['openings'] > 1 ? ' · ' . (int) $j['openings'] . ' places' : '' ?><?= (int) $j['on_website'] ? '' : ' · not on the website' ?></span></td>
        <td data-label="Where"><?= staff_e($j['client_name'] ?: $j['location']) ?><br><span class="muted small"><?= $j['start_note'] ? staff_e($j['start_note']) : ($j['starts_on'] ? 'Starts ' . staff_e(date('j M', strtotime($j['starts_on']))) : 'Start date not set') ?></span></td>
        <td class="opt" data-label="Team"><?= staff_e(STAFF_REC_TEAMS[$j['team']] ?? $j['team']) ?></td>
        <td class="c-pill" data-label="Status"><span class="chip<?= $j['status'] === 'draft' ? ' warn' : (in_array($j['status'], ['closed', 'paused'], true) ? ' muted-chip' : '') ?>"><?= staff_e(STAFF_REC_JOB_STATUS[$j['status']]) ?></span></td>
        <td data-label="Applicants"><span class="small"><?= staff_e($j['next']) ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif;
