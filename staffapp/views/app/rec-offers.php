<?php
/** Offers out, and recent answers. */
$seeSalary = staff_can($session['roles'], 'employees.salary.read');
$today = staff_fin_today();
ob_start();
require __DIR__ . '/part-rec-tabs.php';
?>
<section class="panel flush">
  <div class="panel-head pad"><h3>Waiting for an answer, or to be added as staff</h3></div>
  <?php if (!$open): ?><p class="muted pad">No offers out.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Applicant</th><th>Position</th><?php if ($seeSalary): ?><th class="num opt">Monthly</th><?php endif; ?><th>Status</th><th>Answer by</th></tr></thead>
    <tbody>
    <?php foreach ($open as $o): $late = $o['status'] === 'sent' && $o['expires_on'] <= date('Y-m-d', strtotime($today . ' +1 day')); ?>
      <tr>
        <td class="c-main c-top" data-label="Applicant"><a href="/recruitment/applicants/<?= staff_e($o['applicant_id']) ?>#offer-panel"><?= staff_e($o['applicant_name']) ?></a></td>
        <td data-label="Position"><?= staff_e($o['position']) ?><br><span class="muted small"><?= staff_e((string) ($o['job_name'] ?: $o['job_title'] ?: 'From the talent pool')) ?></span></td>
        <?php if ($seeSalary): ?><td class="num opt" data-label="Monthly"><?= $o['salary_kobo'] ? staff_e(staff_naira((int) $o['salary_kobo'])) : '<span class="muted">–</span>' ?></td><?php endif; ?>
        <td class="c-pill" data-label="Status"><span class="chip<?= $o['status'] === 'accepted' ? ' warn' : '' ?>"><?= $o['status'] === 'accepted' ? 'Accepted · add as staff' : 'Sent' ?></span></td>
        <td data-label="Answer by"><?= $late ? '<span class="chip warn">' : '' ?><?= staff_e(date('D j M', strtotime($o['expires_on']))) ?><?= $late ? '</span>' : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<section class="panel flush">
  <div class="panel-head pad"><h3>Answered in the last 90 days</h3></div>
  <?php if (!$recent): ?><p class="muted pad">Nothing yet.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Applicant</th><th>Position</th><th>Outcome</th><th>When</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $o): ?>
      <tr>
        <td class="c-main c-top" data-label="Applicant"><a href="/recruitment/applicants/<?= staff_e($o['applicant_id']) ?>"><?= staff_e($o['applicant_name']) ?></a></td>
        <td data-label="Position"><?= staff_e($o['position']) ?></td>
        <td class="c-pill" data-label="Outcome"><span class="chip<?= $o['status'] === 'accepted' ? '' : ' muted-chip' ?>"><?= staff_e(STAFF_REC_OFFER_STATUS[$o['status']]) ?></span></td>
        <td data-label="When"><?= staff_e(staff_when($o['decided_at'] ?: $o['updated_at'], 'j M Y')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<p class="muted small">An offer with no answer by its date expires by itself, and whoever is handling the applicant is told.</p>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
