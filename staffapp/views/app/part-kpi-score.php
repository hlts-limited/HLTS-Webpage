<?php
/** One person's score with its parts. Expects $k (kind, score, parts, fine_kobo, bonus, closed), $settings. */
$labels = $k['kind'] === 'supervisor' ? STAFF_KPI_SUPERVISOR_PARTS : STAFF_KPI_TEACHER_PARTS;
$weights = $settings[$k['kind']];
$pct = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.') . '%';
$state = $k['score'] < $settings['fine_below'] ? ' bad' : ($k['score'] < $settings['fine_below'] + 5 ? ' warn' : '');
?>
<div class="kpi-head">
  <div class="kpi-score<?= $state ?>"><?= $pct($k['score']) ?></div>
  <div>
    <p><?= $k['kind'] === 'supervisor' ? 'Supervisor' : 'Teacher' ?> score<?= $k['closed'] ? ', final' : ' so far' ?>.</p>
    <p class="small muted">Fined below <?= (int) $settings['fine_below'] ?>% · bonus-eligible above <?= (int) $settings['bonus_above'] ?>%</p>
    <p><?php if (!empty($k['fine_kobo'])): ?><span class="chip bad">Fine ₦<?= number_format($k['fine_kobo'] / 100) ?></span><?php elseif ($k['score'] < $settings['fine_below']): ?><span class="chip warn">Below the line</span><?php endif; ?>
      <?php if (!empty($k['bonus'])): ?><span class="chip">Bonus-eligible</span><?php endif; ?></p>
  </div>
</div>
<table class="table dense cards">
  <thead><tr><th>Part</th><th class="num">Weight</th><th class="num">Score</th><th>Counted</th></tr></thead>
  <tbody>
  <?php foreach ($labels as $key => $label): [$got, $of] = $k['parts'][$key] ?? [0, 0]; ?>
    <tr<?= $of ? '' : ' class="dim"' ?>>
      <td class="c-main c-top" data-label="Part"><?= staff_e($label) ?></td>
      <td class="num" data-label="Weight"><?= (int) $weights[$key] ?></td>
      <td class="num" data-label="Score"><?= $of ? $pct($got * 100 / $of) : '—' ?></td>
      <td data-label="Counted"><span class="small muted"><?= !$of ? 'Nothing to count yet: left out' : ($key === 'teachers' ? 'Average of ' . (int) $of . ' teacher' . ((int) $of === 1 ? '' : 's') : staff_e(rtrim(rtrim(number_format((float) $got, 1), '0'), '.') . ' of ' . (int) $of)) ?></span></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
