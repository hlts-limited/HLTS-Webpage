<?php
/** Head teachers' monthly yes/no. Expects $period, $choices, $rows. */
ob_start();
require __DIR__ . '/part-kpi-tabs.php';
?>
<div class="toolbar">
  <form method="get" action="/kpi/schools" class="form inline wrap filters">
    <label>Month <select name="period" data-autosubmit><?php foreach ($choices as $p): ?><option value="<?= $p ?>"<?= $p === $period ? ' selected' : '' ?>><?= staff_e(staff_kpi_period_label($p)) ?></option><?php endforeach; ?></select></label>
    <noscript><button class="button secondary small-btn" type="submit">Show</button></noscript>
  </form>
</div>
<p class="muted small">Make a link for each school and send it to the head teacher (WhatsApp or email). They answer one question, with no sign-in. Links work until the end of the next month.</p>
<section class="panel flush">
  <?php if (!$rows): ?><p class="muted pad">No schools have daily records yet.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>School</th><th>Contact</th><th>Answer</th><th>Link</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td class="c-main c-top" data-label="School"><?= staff_e($r['name']) ?></td>
        <td class="<?= $r['contact'] ? '' : 'c-hide' ?>" data-label="Contact"><?= staff_e((string) $r['contact']) ?><?= $r['phone'] ? ' <span class="muted small">' . staff_e($r['phone']) . '</span>' : '' ?></td>
        <td class="c-pill" data-label="Answer"><?php if ($r['answer']): ?><span class="chip<?= $r['answer'] === 'no' ? ' bad' : '' ?>"><?= $r['answer'] === 'yes' ? 'Yes' : 'No' ?></span> <span class="small muted"><?= staff_e((string) $r['answered_name']) ?><?= $r['comment'] ? ': ' . staff_e($r['comment']) : '' ?></span><?php elseif ($r['conf_id']): ?><span class="chip warn">Waiting</span><?php else: ?><span class="muted small">No link yet</span><?php endif; ?></td>
        <td class="c-block" data-label="Link"><?php if ($r['token']): ?><input class="copy-link" readonly value="<?= staff_e(staff_conf_url($r['token'])) ?>" aria-label="Link for <?= staff_e($r['name']) ?>"><?php else: ?>
          <form method="post" action="/kpi/schools/<?= staff_e($r['id']) ?>/link" class="inline"><?= staff_csrf_field($session) ?><input type="hidden" name="period" value="<?= staff_e($period) ?>"><button class="button secondary small-btn" type="submit">Make link</button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
