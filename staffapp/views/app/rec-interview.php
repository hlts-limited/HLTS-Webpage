<?php
/** One interview: the panel gives marks here; recruiters also record how it went. */
$canWrite = $recruiter && staff_can($session['roles'], 'recruitment.write');
$started = $i['starts_at'] <= staff_now();
$canMark = $mine && in_array($i['status'], ['booked', 'done'], true) && $started;
ob_start();
require __DIR__ . '/part-rec-tabs.php';
?>
<?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
<section class="panel">
  <div class="panel-head">
    <div>
      <h2><?= staff_e(STAFF_REC_KINDS[$i['kind']]) ?>: <?= $recruiter ? '<a href="/recruitment/applicants/' . staff_e($a['id']) . '">' . staff_e($a['name']) . '</a>' : staff_e($a['name']) ?> <span class="chip<?= $i['status'] === 'booked' && $started ? ' warn' : ($i['status'] === 'booked' ? '' : ' muted-chip') ?>"><?= staff_e(STAFF_REC_INTERVIEW_STATUS[$i['status']]) ?></span></h2>
      <p class="muted small">For <?= staff_e($i['role']) ?></p>
    </div>
    <?php if ($i['score'] !== null): ?><p class="stat-num"><?= staff_e(number_format((float) $i['score'], 1)) ?><span class="muted small"> / 5</span></p><?php endif; ?>
  </div>
  <dl class="facts">
    <dt>When</dt><dd><?= staff_e(staff_when($i['starts_at'], 'l j F Y, H:i')) ?> <span class="muted small">(<?= (int) $i['minutes'] ?> minutes)</span></dd>
    <dt>Where</dt><dd><?= staff_e($i['place']) ?></dd>
    <?php if ($i['topic']): ?><dt><?= $i['kind'] === 'demo' ? 'Lesson' : 'Topic' ?></dt><dd><?= staff_e($i['topic']) ?></dd><?php endif; ?>
    <?php if ($a['phone']): ?><dt>Phone</dt><dd><a href="tel:<?= staff_e(preg_replace('/[^\d+]/', '', $a['phone'])) ?>"><?= staff_e($a['phone']) ?></a></dd><?php endif; ?>
    <dt>CV</dt><dd><?php if ($a['cv_stored']): ?><a href="/recruitment/interviews/<?= staff_e($i['id']) ?>/cv"><?= staff_e((string) $a['cv_name']) ?></a> <span class="muted small">each download is recorded</span><?php else: ?><span class="muted">None sent</span><?php endif; ?></dd>
    <?php if ($a['summary']): ?><dt>Summary</dt><dd><?= staff_e($a['summary']) ?></dd><?php endif; ?>
    <?php if ($i['note']): ?><dt>Note</dt><dd><?= nl2br(staff_e($i['note'])) ?></dd><?php endif; ?>
  </dl>
</section>

<?php if ($mine): ?>
<section class="panel narrow" id="mark">
  <h3>Your mark</h3>
  <?php if ($canMark): ?>
  <form method="post" action="/recruitment/interviews/<?= staff_e($i['id']) ?>/score" class="form"><?= staff_csrf_field($session) ?>
    <fieldset class="plain-fieldset"><legend>Out of 5 <span class="muted small">(1 poor, 3 good enough, 5 excellent)</span></legend>
      <div class="choice-row score-row">
        <?php foreach (['1', '1.5', '2', '2.5', '3', '3.5', '4', '4.5', '5'] as $s): ?><label class="check"><input type="radio" name="score" value="<?= $s ?>"<?= $mine['score'] !== null && (float) $mine['score'] === (float) $s ? ' checked' : '' ?> required> <?= $s ?></label><?php endforeach; ?>
      </div>
    </fieldset>
    <label>Why <span class="muted small">(strengths, concerns; the other panel members and HR see this)</span><textarea name="comment" rows="4" maxlength="1000" required><?= staff_e((string) $mine['comment']) ?></textarea></label>
    <div class="row-buttons"><button class="button" type="submit"><?= $mine['score'] !== null ? 'Change my mark' : 'Save my mark' ?></button></div>
  </form>
  <?php elseif (!$started): ?>
  <p class="muted">You can give your mark once it has started.</p>
  <?php else: ?>
  <p class="muted">It didn’t take place, so there’s nothing to mark.</p>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="panel">
  <div class="panel-head"><h3>Panel</h3><span class="muted small"><?= $i['scored'] ?> of <?= count($i['panel']) ?> marked</span></div>
  <ul class="people-rows">
    <?php foreach ($i['panel'] as $p): $showMark = $recruiter || ($mine && $mine['score'] !== null) || $p['user_id'] === $session['user_id']; ?>
    <li>
      <div class="person-cell"><?= staff_avatar_for_user($p['user_id'], $p['name'], 'small') ?><div><strong><?= staff_e($p['name']) ?></strong><?php if ($showMark && $p['comment']): ?><p class="small"><?= nl2br(staff_e($p['comment'])) ?></p><?php endif; ?></div></div>
      <span><?= $p['score'] === null ? '<span class="muted small">Not marked</span>' : ($showMark ? '<strong>' . staff_e(number_format((float) $p['score'], 1)) . '</strong>' : '<span class="muted small">Marked</span>') ?></span>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php if (!$recruiter && $mine && $mine['score'] === null): ?><p class="muted small">You’ll see the others’ marks after you give yours.</p><?php endif; ?>
</section>

<?php if ($canWrite && $i['status'] === 'booked'): ?>
<section class="panel narrow">
  <h3>How did it go?</h3>
  <form method="post" action="/recruitment/interviews/<?= staff_e($i['id']) ?>/status" class="form"><?= staff_csrf_field($session) ?>
    <div class="choice-row">
      <?php foreach (['done' => 'It happened', 'missed' => 'They didn’t come', 'cancelled' => 'Cancelled'] as $k => $v): if ($k === 'done' && !$started) { continue; } ?><label class="check"><input type="radio" name="status" value="<?= $k ?>" required> <?= $v ?></label><?php endforeach; ?>
    </div>
    <label>Note <span class="muted small">(optional)</span><input name="note" maxlength="500"></label>
    <div class="row-buttons"><button class="button secondary" type="submit">Save</button></div>
  </form>
  <p class="muted small">Marking it as happened reminds anyone on the panel who hasn’t given a mark.</p>
</section>
<?php endif; ?>

<?php if ($recruiter && count($others) > 1): ?>
<section class="panel flush">
  <div class="panel-head pad"><h3>All of <?= staff_e(staff_rec_first_name($a)) ?>’s interviews</h3></div>
  <?php $ivList = $others; require __DIR__ . '/part-rec-interview-table.php'; ?>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
