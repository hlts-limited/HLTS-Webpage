<?php
/** One owed day's record form. Expects $session, $f (from staff_teach_form), $old (posted input or null), $err (or null). */
$key = $f['client_id'] . '|' . $f['date'];
$val = fn (int $i, string $k, $default = '') => $old['lessons'][$i][$k] ?? $default;
$arr = fn (int $i, string $k) => (array) ($old['lessons'][$i][$k] ?? []);
$rows = $f['lessons'];
$rows[] = ['class_id' => '', 'class_name' => '', 'period' => null, 'plan' => [], 'extra' => true];
?>
<section class="panel record-form" id="rec-<?= staff_e(str_replace('|', '-', $key)) ?>">
  <div class="panel-head"><h3><?= staff_e(date('l j M', strtotime($f['date']))) ?> · <?= staff_e($f['client_name']) ?></h3>
    <span class="muted small"><?= $f['week'] ? 'Week ' . (int) $f['week'] : 'No term week set' ?><?= $f['last_day'] ? ' · last school day this week' : '' ?></span></div>
  <?php if (!empty($f['returned'])): ?><p class="alert">Sent back to you: <?= staff_e((string) $f['returned']['note']) ?> Make the changes and file it again.</p><?php endif; ?>
  <?php if ($err): ?><p class="alert" role="alert"><?= staff_e($err) ?></p><?php endif; ?>
  <?php if ($f['last_day']): ?><p class="muted small">It’s your last school day this week: for anything below still not done this week, say why.</p><?php endif; ?>
  <form method="post" action="/teaching/file" class="form"><?= staff_csrf_field($session) ?>
    <input type="hidden" name="client_id" value="<?= staff_e($f['client_id']) ?>"><input type="hidden" name="date" value="<?= staff_e($f['date']) ?>">
    <?php foreach ($rows as $i => $l): $extra = !empty($l['extra']); $cid = $extra ? (string) $val($i, 'class_id') : $l['class_id'];
      $plan = $extra ? [] : $l['plan']; $needs = $cid !== '' ? ($f['needs'][$cid] ?? ['assignment', 'notes']) : ['assignment', 'notes']; $before = $f['done_before'][$cid] ?? [];
      $taught = (string) $val($i, 'taught', '1'); ?>
    <fieldset class="lesson<?= $extra ? ' extra' : '' ?>">
      <?php if ($extra): ?>
        <legend>Extra lesson <span class="muted small">(optional: e.g. covering for someone)</span></legend>
        <input type="hidden" name="lessons[<?= $i ?>][scheduled]" value="0">
        <label>Class <select name="lessons[<?= $i ?>][class_id]"><option value="">None</option><?php foreach ($f['classes'] as $c): ?><option value="<?= staff_e($c['id']) ?>"<?= $cid === $c['id'] ? ' selected' : '' ?>><?= staff_e($c['name']) ?></option><?php endforeach; ?></select></label>
      <?php else: ?>
        <legend><?= staff_e($l['class_name']) ?><?= $l['period'] ? ' <span class="muted small">' . staff_e($l['period']) . '</span>' : '' ?></legend>
        <input type="hidden" name="lessons[<?= $i ?>][class_id]" value="<?= staff_e($cid) ?>"><input type="hidden" name="lessons[<?= $i ?>][scheduled]" value="1"><input type="hidden" name="lessons[<?= $i ?>][period]" value="<?= staff_e((string) $l['period']) ?>">
      <?php endif; ?>
      <div class="day-picks">
        <label class="check"><input type="radio" name="lessons[<?= $i ?>][taught]" value="1"<?= $taught === '1' ? ' checked' : '' ?>> Taught</label>
        <label class="check"><input type="radio" name="lessons[<?= $i ?>][taught]" value="0"<?= $taught === '0' ? ' checked' : '' ?>> Not taught</label>
      </div>
      <label>If not taught, why <input name="lessons[<?= $i ?>][reason]" maxlength="500" value="<?= staff_e((string) $val($i, 'reason')) ?>" placeholder="e.g. Class was writing exams"></label>
      <?php if ($plan): $picked = $arr($i, 'topics'); ?>
      <fieldset class="plain-fieldset"><legend class="small">This week’s plan: tick what you covered</legend>
        <?php foreach ($plan as $p): ?>
          <label class="check topic"><input type="checkbox" name="lessons[<?= $i ?>][topics][]" value="<?= staff_e($p['topic']) ?>"<?= in_array($p['topic'], $picked, true) ? ' checked' : '' ?>> <strong><?= staff_e($p['topic']) ?></strong></label>
          <?php foreach (staff_teach_subs($p['subtopics']) as $sub): $v = $p['topic'] . ': ' . $sub; ?>
          <label class="check topic sub"><input type="checkbox" name="lessons[<?= $i ?>][topics][]" value="<?= staff_e($v) ?>"<?= in_array($v, $picked, true) ? ' checked' : '' ?>> <?= staff_e($sub) ?></label>
          <?php endforeach; ?>
          <?php if ($p['practical'] || $p['project']): ?><p class="muted small"><?= $p['practical'] ? 'Practical: ' . staff_e($p['practical']) : '' ?><?= $p['practical'] && $p['project'] ? ' · ' : '' ?><?= $p['project'] ? 'Project: ' . staff_e($p['project']) : '' ?></p><?php endif; ?>
        <?php endforeach; ?>
      </fieldset>
      <?php endif; ?>
      <label><?= $plan ? 'Anything else you taught' : 'What you taught' ?> <span class="muted small">(one per line)</span><textarea name="lessons[<?= $i ?>][topic_other]" rows="2" maxlength="1000"><?= staff_e((string) $val($i, 'topic_other')) ?></textarea></label>
      <fieldset class="plain-fieldset"><legend class="small">Done in this lesson</legend>
        <div class="day-picks">
        <?php foreach (STAFF_TEACH_ITEMS as $k => $label): if (!in_array($k, $needs, true) && !in_array($k, $arr($i, 'done'), true)) { continue; } ?>
          <label class="check"><input type="checkbox" name="lessons[<?= $i ?>][done][]" value="<?= $k ?>"<?= in_array($k, $arr($i, 'done'), true) ? ' checked' : '' ?>> <?= staff_e($label) ?><?= in_array($k, $before, true) ? ' <span class="muted small">(done earlier this week)</span>' : '' ?></label>
        <?php endforeach; ?>
        </div>
      </fieldset>
      <?php if ($f['last_day'] && !$extra): foreach ($needs as $k): if (in_array($k, $before, true)) { continue; } ?>
        <label class="small">If “<?= staff_e(mb_strtolower(STAFF_TEACH_ITEMS[$k])) ?>” isn’t done this week, why <input name="lessons[<?= $i ?>][reasons][<?= $k ?>]" maxlength="500" value="<?= staff_e((string) ($old['lessons'][$i]['reasons'][$k] ?? '')) ?>"></label>
      <?php endforeach; endif; ?>
    </fieldset>
    <?php endforeach; ?>
    <label>Anything else for your supervisor <span class="muted small">(optional)</span><textarea name="note" rows="2" maxlength="1000"><?= staff_e((string) ($old['note'] ?? '')) ?></textarea></label>
    <div class="row-buttons"><button class="button" type="submit"><?= !empty($f['returned']) ? 'File again' : 'File record' ?></button></div>
  </form>
</section>
