<?php
/** One applicant. */
$canWrite = staff_can($session['roles'], 'recruitment.write');
$seeSalary = staff_can($session['roles'], 'employees.salary.read');
$active = in_array($a['stage'], STAFF_REC_ACTIVE, true);
$offer = $a['offer'];
$today = staff_fin_today();
$open = $open ?? '';
$digits = fn (?string $p) => preg_replace('/\D/', '', (string) $p);
$wa = $digits($a['whatsapp'] ?: $a['phone']);
if (str_starts_with($wa, '0')) {
    $wa = '234' . substr($wa, 1);
}
$bookIn = $bookIn ?? ['kind' => in_array($a['stage'], ['interview', 'demo'], true) ? 'demo' : ($a['stage'] === 'applied' ? 'phone' : 'interview'), 'minutes' => 45, 'email_applicant' => 1, 'panel' => [$session['user_id']]];
$offerIn = $offerIn ?? ['position' => $a['role'] !== 'Talent pool' ? $a['role'] : '', 'department' => ($a['team'] ?? '') === 'office' ? '' : 'Teaching', 'expires_on' => date('Y-m-d', strtotime($today . ' +' . STAFF_REC_OFFER_DAYS . ' days')), 'email_applicant' => 1];
$in = $input;
ob_start();
require __DIR__ . '/part-rec-tabs.php';
?>
<?php if (!empty($error) && $open !== 'edit'): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
<section class="panel">
  <div class="panel-head">
    <div class="person-head">
      <?= staff_avatar($a['name'], null, 'big') ?>
      <div>
        <h2><?= staff_e($a['name']) ?> <?php $stageKey = $a['stage']; require __DIR__ . '/part-rec-stage.php'; ?></h2>
        <p class="muted small"><?= $a['job_id'] ? '<a href="/recruitment/jobs/' . staff_e($a['job_id']) . '">' . staff_e($a['role']) . '</a>' : staff_e($a['role']) ?> · <?= staff_e(STAFF_REC_SOURCES[$a['source']] ?? $a['source']) ?><?= $a['source_note'] ? ' (' . staff_e($a['source_note']) . ')' : '' ?> · applied <?= staff_e(staff_when($a['created_at'])) ?><?= $a['owner_name'] ? ' · ' . staff_e($a['owner_name']) . ' is handling it' : '' ?></p>
      </div>
    </div>
    <?php if ($a['score'] !== null): ?><p class="stat-num"><?= staff_e(number_format((float) $a['score'], 1)) ?><span class="muted small"> / 5 from <?= (int) $a['marks'] ?> mark<?= (int) $a['marks'] === 1 ? '' : 's' ?></span></p><?php endif; ?>
  </div>
  <dl class="facts">
    <?php if ($a['email']): ?><dt>Email</dt><dd><a href="mailto:<?= staff_e($a['email']) ?>"><?= staff_e($a['email']) ?></a></dd><?php endif; ?>
    <?php if ($a['phone']): ?><dt>Phone</dt><dd><a href="tel:<?= staff_e($digits($a['phone'])) ?>"><?= staff_e($a['phone']) ?></a></dd><?php endif; ?>
    <?php if (strlen($wa) >= 10): ?><dt>WhatsApp</dt><dd><a href="https://wa.me/<?= staff_e($wa) ?>" target="_blank" rel="noopener"><?= staff_e($a['whatsapp'] ?: $a['phone']) ?></a></dd><?php endif; ?>
    <?php if ($a['location']): ?><dt>Lives in</dt><dd><?= staff_e($a['location']) ?></dd><?php endif; ?>
    <?php if ($a['roles_wanted']): ?><dt>Roles wanted</dt><dd><?= staff_e($a['roles_wanted']) ?></dd><?php endif; ?>
    <?php if ($a['summary']): ?><dt>Summary</dt><dd><?= staff_e($a['summary']) ?></dd><?php endif; ?>
    <dt>CV</dt><dd><?php if ($a['cv_stored']): ?><a href="/recruitment/applicants/<?= staff_e($a['id']) ?>/cv"><?= staff_e((string) $a['cv_name']) ?></a> <span class="muted small"><?= staff_e(staff_file_size((int) $a['cv_size'])) ?> · each download is recorded</span><?php else: ?><span class="muted">None sent</span><?php endif; ?></dd>
    <dt>Next step</dt><dd><?= $a['next_step']['needs'] && $active ? '<span class="chip warn">' . staff_e($a['next_step']['text']) . '</span>' : staff_e($a['next_step']['text']) ?></dd>
    <?php if (!$active && $a['stage'] !== 'hired'): ?><dt><?= staff_e(STAFF_REC_STAGES[$a['stage']]) ?></dt><dd><?= staff_e((string) $a['reason']) ?> <span class="muted small">(<?= staff_e(staff_when($a['decided_at'])) ?>; deleted <?= staff_e(date('j M Y', strtotime($a['decided_at'] . ' +' . STAFF_REC_RETENTION_DAYS . ' days'))) ?>)</span></dd><?php endif; ?>
    <?php if ($a['employee_id']): ?><dt>Staff record</dt><dd><a href="/hr/<?= staff_e($a['employee_id']) ?>"><?= staff_e((string) $a['employee_name']) ?></a> <span class="muted small"><?= staff_e((string) $a['employee_code']) ?></span></dd><?php endif; ?>
  </dl>

  <?php if ($canWrite && $active): ?>
  <div class="lead-actions">
    <form method="post" action="/recruitment/applicants/<?= staff_e($a['id']) ?>/stage" class="form inline wrap"><?= staff_csrf_field($session) ?>
      <label>Stage <select name="stage"><?php foreach (['applied', 'screened', 'interview', 'demo'] as $s): ?><option value="<?= $s ?>"<?= $a['stage'] === $s ? ' selected' : '' ?>><?= STAFF_REC_STAGES[$s] ?></option><?php endforeach; ?><?php if ($a['stage'] === 'offer'): ?><option value="offer" selected>Offer</option><?php endif; ?></select></label>
      <button class="button secondary small-btn" type="submit">Move</button>
    </form>

    <details class="pop" id="book"<?= $open === 'book' ? ' open' : '' ?>><summary class="button small-btn">Book interview</summary>
      <form method="post" action="/recruitment/applicants/<?= staff_e($a['id']) ?>/book" class="form"><?= staff_csrf_field($session) ?>
        <fieldset class="plain-fieldset"><legend>What</legend><div class="choice-row">
          <?php foreach (STAFF_REC_KINDS as $k => $v): ?><label class="check"><input type="radio" name="kind" value="<?= $k ?>"<?= ($bookIn['kind'] ?? '') === $k ? ' checked' : '' ?>> <?= $v ?></label><?php endforeach; ?>
        </div></fieldset>
        <div class="form-row">
          <label>Date <input type="date" name="date" min="<?= $today ?>" value="<?= staff_e((string) ($bookIn['date'] ?? '')) ?>" required></label>
          <label>Time <input type="time" name="time" value="<?= staff_e((string) ($bookIn['time'] ?? '10:00')) ?>" required></label>
          <label>Minutes <input type="number" name="minutes" min="10" max="240" step="5" class="tiny-wide" value="<?= (int) ($bookIn['minutes'] ?? 45) ?>"></label>
        </div>
        <label>Where <input name="place" maxlength="200" value="<?= staff_e((string) ($bookIn['place'] ?? '')) ?>" required placeholder="Head office, a school, or “Video call” with the link"></label>
        <label>Lesson or topic <span class="muted small">(for a demo lesson: subject and class)</span><input name="topic" maxlength="200" value="<?= staff_e((string) ($bookIn['topic'] ?? '')) ?>" placeholder="e.g. Maths, JSS 2, fractions"></label>
        <fieldset class="plain-fieldset"><legend>Panel <span class="muted small">(they’re told, and each gives a mark out of 5)</span></legend>
          <div class="choice-grid">
            <?php foreach ($panelChoices as $uid => $uname): ?><label class="check"><input type="checkbox" name="panel[]" value="<?= staff_e($uid) ?>"<?= in_array($uid, (array) ($bookIn['panel'] ?? []), true) ? ' checked' : '' ?>> <?= staff_e($uname) ?></label><?php endforeach; ?>
          </div>
        </fieldset>
        <?php if ($a['email']): ?><label class="check"><input type="checkbox" name="email_applicant" value="1"<?= !empty($bookIn['email_applicant']) ? ' checked' : '' ?>> Email <?= staff_e(staff_rec_first_name($a)) ?> the time and place</label><?php endif; ?>
        <div class="row-buttons"><button class="button" type="submit">Book</button></div>
      </form>
    </details>

    <?php if (!$offer || !in_array($offer['status'], ['sent', 'accepted'], true)): ?>
    <details class="pop" id="offer"<?= $open === 'offer' ? ' open' : '' ?>><summary class="button secondary small-btn">Make an offer</summary>
      <form method="post" action="/recruitment/applicants/<?= staff_e($a['id']) ?>/offer" class="form"><?= staff_csrf_field($session) ?>
        <div class="form-row">
          <label class="grow">Position <input name="position" maxlength="120" value="<?= staff_e((string) ($offerIn['position'] ?? '')) ?>" required></label>
          <label class="grow">Department <input name="department" maxlength="120" value="<?= staff_e((string) ($offerIn['department'] ?? '')) ?>"></label>
        </div>
        <div class="form-row">
          <?php if ($seeSalary): ?><label>Monthly salary (₦) <input name="salary" inputmode="decimal" value="<?= staff_e((string) ($offerIn['salary'] ?? '')) ?>" placeholder="e.g. 120000"></label><?php endif; ?>
          <label>Start date <input type="date" name="start_date" value="<?= staff_e((string) ($offerIn['start_date'] ?? '')) ?>"></label>
          <label>Answer by <input type="date" name="expires_on" min="<?= $today ?>" value="<?= staff_e((string) ($offerIn['expires_on'] ?? '')) ?>"></label>
        </div>
        <label>Other terms <span class="muted small">(optional)</span><textarea name="terms" rows="3" maxlength="1000" placeholder="e.g. Three-month probation. Monday to Friday, 7:30am to 3:30pm."><?= staff_e((string) ($offerIn['terms'] ?? '')) ?></textarea></label>
        <?php if ($a['email']): ?><label class="check"><input type="checkbox" name="email_applicant" value="1"<?= !empty($offerIn['email_applicant']) ? ' checked' : '' ?>> Email <?= staff_e(staff_rec_first_name($a)) ?> the offer</label><?php endif; ?>
        <div class="row-buttons"><button class="button" type="submit">Record the offer</button></div>
      </form>
    </details>
    <?php endif; ?>

    <details class="pop"><summary class="button secondary small-btn"><?= staff_rec_in_pool($a) ? 'Consider for a job' : 'Change role' ?></summary>
      <form method="post" action="/recruitment/applicants/<?= staff_e($a['id']) ?>/assign" class="form"><?= staff_csrf_field($session) ?>
        <label>Role <select name="job_id"><option value="">Talent pool (no particular job)</option><?php foreach ($jobs as $j): if ($j['status'] === 'closed') { continue; } ?><option value="<?= staff_e($j['id']) ?>"<?= $a['job_id'] === $j['id'] ? ' selected' : '' ?>><?= staff_e($j['title']) ?></option><?php endforeach; ?></select></label>
        <button class="button" type="submit">Save</button>
      </form>
    </details>

    <details class="pop"><summary class="button secondary small-btn">Not taken</summary>
      <form method="post" action="/recruitment/applicants/<?= staff_e($a['id']) ?>/reject" class="form"><?= staff_csrf_field($session) ?>
        <label>Why <span class="muted small">(only staff see this)</span><input name="reason" maxlength="300" required placeholder="e.g. Demo lesson not strong enough, lives too far"></label>
        <?php if ($a['email']): ?><label class="check"><input type="checkbox" name="email" value="1" checked> Send a polite “not this time” email</label><?php endif; ?>
        <p class="muted small">Booked interviews are cancelled. Their details and CV are deleted <?= STAFF_REC_RETENTION_DAYS ?> days from today.</p>
        <button class="button secondary" type="submit">Mark not taken</button>
      </form>
    </details>
    <details class="pop"><summary class="button secondary small-btn">Withdrew</summary>
      <form method="post" action="/recruitment/applicants/<?= staff_e($a['id']) ?>/withdraw" class="form"><?= staff_csrf_field($session) ?>
        <label>Reason <input name="reason" maxlength="300" placeholder="e.g. Took another job"></label>
        <button class="button secondary" type="submit">Mark as withdrawn</button>
      </form>
    </details>
  </div>
  <?php elseif ($canWrite && in_array($a['stage'], ['not_taken', 'withdrawn'], true)): ?>
  <form method="post" action="/recruitment/applicants/<?= staff_e($a['id']) ?>/reopen"><?= staff_csrf_field($session) ?><button class="button secondary small-btn" type="submit">Reopen</button></form>
  <?php endif; ?>
</section>

<?php if ($offer): ?>
<section class="panel" id="offer-panel">
  <div class="panel-head"><h3>Offer</h3><span class="chip<?= $offer['status'] === 'accepted' ? ' warn' : (in_array($offer['status'], ['declined', 'expired', 'withdrawn'], true) ? ' muted-chip' : '') ?>"><?= staff_e(STAFF_REC_OFFER_STATUS[$offer['status']]) ?></span></div>
  <dl class="facts">
    <dt>Position</dt><dd><?= staff_e($offer['position']) ?><?= $offer['department'] ? ' · ' . staff_e($offer['department']) : '' ?></dd>
    <?php if ($seeSalary && $offer['salary_kobo']): ?><dt>Monthly salary</dt><dd><?= staff_e(staff_naira((int) $offer['salary_kobo'])) ?></dd><?php endif; ?>
    <dt>Start date</dt><dd><?= $offer['start_date'] ? staff_e(date('j M Y', strtotime($offer['start_date']))) : '<span class="muted">Not set</span>' ?></dd>
    <dt>Answer by</dt><dd><?= staff_e(date('D j M Y', strtotime($offer['expires_on']))) ?></dd>
    <?php if ($offer['terms']): ?><dt>Other terms</dt><dd><?= nl2br(staff_e($offer['terms'])) ?></dd><?php endif; ?>
    <dt>Made by</dt><dd><?= staff_e((string) $offer['by_name']) ?>, <?= staff_e(staff_when($offer['created_at'])) ?></dd>
  </dl>
  <?php if ($canWrite && $a['stage'] === 'offer' && in_array($offer['status'], ['sent', 'expired'], true)): ?>
  <div class="lead-actions">
    <form method="post" action="/recruitment/offers/<?= staff_e($offer['id']) ?>"><?= staff_csrf_field($session) ?><input type="hidden" name="answer" value="accepted"><button class="button small-btn" type="submit">They accepted</button></form>
    <details class="pop"><summary class="button secondary small-btn">They declined</summary>
      <form method="post" action="/recruitment/offers/<?= staff_e($offer['id']) ?>" class="form"><?= staff_csrf_field($session) ?><input type="hidden" name="answer" value="declined">
        <label>Why <span class="muted small">(optional)</span><input name="note" maxlength="300" placeholder="e.g. Salary, distance"></label>
        <button class="button secondary" type="submit">Record</button>
      </form>
    </details>
    <form method="post" action="/recruitment/offers/<?= staff_e($offer['id']) ?>" data-confirm="Withdraw this offer?"><?= staff_csrf_field($session) ?><input type="hidden" name="answer" value="withdrawn"><button class="button secondary small-btn" type="submit">Withdraw it</button></form>
  </div>
  <?php elseif ($canWrite && $a['stage'] === 'offer' && $offer['status'] === 'accepted'): ?>
  <div id="hire">
    <?php if (staff_can($session['roles'], 'employees.write')): ?>
    <h3>Add <?= staff_e(staff_rec_first_name($a)) ?> as staff</h3>
    <p class="muted small">Makes their HR record with the next staff code, files their CV under their documents, and starts onboarding. <?= staff_can($session['roles'], 'employees.salary.write') ? 'The offered salary goes on their record.' : 'Finance is asked to set the salary.' ?></p>
    <form method="post" action="/recruitment/applicants/<?= staff_e($a['id']) ?>/hire" class="form"><?= staff_csrf_field($session) ?>
      <div class="form-row">
        <label class="grow">Full name <input name="full_name" value="<?= staff_e($a['name']) ?>" maxlength="191" required></label>
        <label class="grow">Email <input type="email" name="email" value="<?= staff_e((string) $a['email']) ?>" maxlength="191" required></label>
        <label class="grow">Phone <input type="tel" name="phone" value="<?= staff_e((string) ($a['phone'] ?: $a['whatsapp'])) ?>" maxlength="20"></label>
      </div>
      <div class="form-row">
        <label class="grow">Position <input name="position" value="<?= staff_e($offer['position']) ?>" maxlength="120"></label>
        <label class="grow">Department <input name="department" value="<?= staff_e((string) $offer['department']) ?>" maxlength="120"></label>
        <label>Start date <input type="date" name="hire_date" value="<?= staff_e((string) $offer['start_date']) ?>"></label>
      </div>
      <div class="row-buttons"><button class="button" type="submit">Add as staff</button></div>
    </form>
    <?php else: ?><p class="muted">Ask HR to add them as staff.</p><?php endif; ?>
    <form method="post" action="/recruitment/offers/<?= staff_e($offer['id']) ?>" class="inline-form" data-confirm="Withdraw this offer?"><?= staff_csrf_field($session) ?><input type="hidden" name="answer" value="withdrawn"><button class="link small" type="submit">Withdraw the offer instead</button></form>
  </div>
  <?php endif; ?>
  <?php if (count($a['offers']) > 1): ?><p class="muted small">Earlier offers: <?php foreach (array_slice($a['offers'], 1) as $k => $o): ?><?= $k ? '; ' : '' ?><?= staff_e($o['position']) ?> (<?= staff_e(strtolower(STAFF_REC_OFFER_STATUS[$o['status']])) ?>, <?= staff_e(staff_when($o['created_at'], 'j M')) ?>)<?php endforeach; ?></p><?php endif; ?>
</section>
<?php endif; ?>

<?php if ($a['stage'] === 'hired'): $doneCount = count(array_filter(array_column($onboarding, 'done'))); ?>
<section class="panel" id="onboarding">
  <div class="panel-head"><h3>Onboarding</h3><span class="muted small"><?= $a['onboarded_at'] ? 'All done ' . staff_e(staff_when($a['onboarded_at'])) : $doneCount . ' of ' . count($onboarding) ?></span></div>
  <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="<?= count($onboarding) ?>" aria-valuenow="<?= $doneCount ?>"><span style="width: <?= (int) round($doneCount * 100 / count($onboarding)) ?>%"></span></div>
  <ul class="checklist">
    <?php foreach ($onboarding as $key => $c): ?>
    <li class="<?= $c['done'] ? 'done' : '' ?>">
      <span><?= staff_e($c['label']) ?><?php if ($c['auto']): ?> <span class="muted small"><?= $c['done'] ? '' : '· done in <a href="/hr/' . staff_e((string) $a['employee_id']) . '">their HR profile</a>' ?></span><?php endif; ?></span>
      <?php if (!$c['auto'] && $canWrite): ?>
      <form method="post" action="/recruitment/applicants/<?= staff_e($a['id']) ?>/onboarding" class="inline-form"><?= staff_csrf_field($session) ?><input type="hidden" name="item" value="<?= $key ?>"><input type="hidden" name="done" value="<?= $c['done'] ? '0' : '1' ?>"><button class="link small" type="submit"><?= $c['done'] ? 'Undo' : 'Mark done' ?></button></form>
      <?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ul>
  <p class="muted small">When all <?= count($onboarding) ?> are done they’re fully set up as staff, with their sign-in and payroll record ready.</p>
</section>
<?php endif; ?>

<section class="panel flush" id="interviews">
  <div class="panel-head pad"><h3>Interviews and demo lessons</h3></div>
  <?php if (!$a['interviews']): ?><p class="muted pad">None booked yet.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>When</th><th>What</th><th>Panel</th><th class="num">Mark</th></tr></thead>
    <tbody>
    <?php foreach ($a['interviews'] as $i): ?>
      <tr>
        <td class="c-date" data-label="When"><a href="/recruitment/interviews/<?= staff_e($i['id']) ?>"><?= staff_e(staff_when($i['starts_at'], 'D j M, H:i')) ?></a></td>
        <td class="c-main" data-label="What"><?= staff_e(STAFF_REC_KINDS[$i['kind']]) ?> <span class="chip<?= $i['status'] === 'booked' && $i['starts_at'] < staff_now() ? ' warn' : ($i['status'] === 'booked' ? '' : ' muted-chip') ?>"><?= staff_e(STAFF_REC_INTERVIEW_STATUS[$i['status']]) ?></span><br><span class="muted small"><?= staff_e($i['place']) ?><?= $i['topic'] ? ' · ' . staff_e($i['topic']) : '' ?></span></td>
        <td data-label="Panel"><?= staff_e(implode(', ', array_column($i['panel'], 'name'))) ?><br><span class="muted small"><?= $i['scored'] ?> of <?= count($i['panel']) ?> marked</span></td>
        <td class="num c-amt" data-label="Mark"><?= $i['score'] !== null ? staff_e(number_format((float) $i['score'], 1)) : '<span class="muted">–</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<?php if ($a['details_list']): ?>
<details class="panel"<?= $a['stage'] === 'applied' ? ' open' : '' ?>>
  <summary>What they wrote on the website</summary>
  <dl class="facts">
    <?php foreach ($a['details_list'] as $d): if (in_array($d['key'] ?? '', ['cv', 'terms'], true)) { continue; } ?><dt><?= staff_e((string) $d['label']) ?></dt><dd><?= nl2br(staff_e((string) $d['value'])) ?></dd><?php endforeach; ?>
    <?php if ($a['consent_at']): ?><dt>Agreed to the privacy notice</dt><dd><?= staff_e(staff_when($a['consent_at'])) ?></dd><?php endif; ?>
  </dl>
</details>
<?php endif; ?>

<section class="panel" id="log">
  <div class="panel-head"><h3>Notes and history</h3></div>
  <?php if ($canWrite): ?>
  <details class="log-add"><summary class="button secondary small-btn">Add a note</summary>
    <form method="post" action="/recruitment/applicants/<?= staff_e($a['id']) ?>/note" class="form"><?= staff_csrf_field($session) ?>
      <label>What <select name="kind"><?php foreach (STAFF_REC_NOTE_KINDS as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></label>
      <label>Note <textarea name="body" rows="3" maxlength="1000" required></textarea></label>
      <div class="row-buttons"><button class="button" type="submit">Save</button></div>
    </form>
  </details>
  <?php endif; ?>
  <?php if (!$a['notes']): ?><p class="muted">Nothing yet.</p><?php else: ?>
  <ul class="timeline">
    <?php foreach ($a['notes'] as $n): ?>
    <li><p class="small muted"><strong><?= staff_e($n['kind'] === 'stage' ? 'Update' : (STAFF_REC_NOTE_KINDS[$n['kind']] ?? $n['kind'])) ?></strong> · <?= staff_e(staff_when($n['created_at'], 'j M Y, H:i')) ?> · <?= staff_e((string) ($n['by_name'] ?: 'Automatic')) ?></p><p><?= nl2br(staff_e($n['body'])) ?></p></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<?php if ($canWrite): ?>
<details class="panel"<?= $open === 'edit' ? ' open' : '' ?>>
  <summary>Edit details</summary>
  <?php if (!empty($error) && $open === 'edit'): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/recruitment/applicants/<?= staff_e($a['id']) ?>" class="form"><?= staff_csrf_field($session) ?>
    <label>Full name <input name="name" value="<?= staff_e((string) $in['name']) ?>" maxlength="160" required></label>
    <div class="form-row">
      <label class="grow">Email <input type="email" name="email" value="<?= staff_e((string) $in['email']) ?>" maxlength="191"></label>
      <label class="grow">Phone <input type="tel" name="phone" value="<?= staff_e((string) $in['phone']) ?>" maxlength="20"></label>
      <label class="grow">WhatsApp <input type="tel" name="whatsapp" value="<?= staff_e((string) $in['whatsapp']) ?>" maxlength="20"></label>
    </div>
    <?php if ($a['source'] !== 'website'): ?>
    <div class="form-row">
      <label>Came from <select name="source"><?php foreach (STAFF_REC_SOURCES as $k => $v): if ($k === 'website') { continue; } ?><option value="<?= $k ?>"<?= $in['source'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
      <label class="grow">Details <input name="source_note" value="<?= staff_e((string) $in['source_note']) ?>" maxlength="120"></label>
    </div>
    <?php endif; ?>
    <label>Lives in <input name="location" value="<?= staff_e((string) $in['location']) ?>" maxlength="160"></label>
    <label>Roles they want <input name="roles_wanted" value="<?= staff_e((string) $in['roles_wanted']) ?>" maxlength="300"></label>
    <label>Summary <textarea name="summary" rows="2" maxlength="300"><?= staff_e((string) $in['summary']) ?></textarea></label>
    <label>Handled by <select name="owner_id" form="owner-form"><option value="">Nobody yet</option><?php foreach ($owners as $uid => $uname): ?><option value="<?= staff_e($uid) ?>"<?= $a['owner_id'] === $uid ? ' selected' : '' ?>><?= staff_e($uname) ?></option><?php endforeach; ?></select></label>
    <div class="row-buttons"><button class="button" type="submit">Save details</button><button class="button secondary" type="submit" form="owner-form">Save who’s handling it</button></div>
  </form>
  <form method="post" action="/recruitment/applicants/<?= staff_e($a['id']) ?>/owner" id="owner-form"><?= staff_csrf_field($session) ?></form>
</details>

<?php if ($a['stage'] !== 'hired'): ?>
<details class="panel">
  <summary>Delete now</summary>
  <p class="small">For spam, or when the person asks for their details to be erased. This removes them, their CV, interviews, marks and notes, and the website form they sent. It can’t be undone.</p>
  <form method="post" action="/recruitment/applicants/<?= staff_e($a['id']) ?>/delete" class="form inline wrap"><?= staff_csrf_field($session) ?>
    <label>Type DELETE to confirm <input name="confirm" autocomplete="off" required pattern="DELETE"></label>
    <button class="button danger small-btn" type="submit">Delete for good</button>
  </form>
</details>
<?php endif; ?>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
