<?php
/** @var array $session @var array $rows */
ob_start();
?>
<p><a href="/hr">← Staff list</a></p>
<section class="panel flush">
  <?php if (!$rows): ?>
    <p class="muted pad">Nothing waiting. Every uploaded document has been reviewed.</p>
  <?php else: ?>
  <table class="table">
    <thead><tr><th>Person</th><th>Document</th><th class="opt">Sent</th><th class="opt"><span class="visually-hidden">Decision</span></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $d): ?>
      <tr>
        <td data-label="Person"><div class="person-cell"><?= staff_avatar_for_employee($d['employee_id'], $d['full_name']) ?><div><a href="/hr/<?= staff_e($d['employee_id']) ?>"><?= staff_e($d['full_name']) ?></a><br><span class="muted small"><?= staff_e($d['employee_code']) ?></span></div></div></td>
        <td data-label="Document"><a href="/documents/<?= staff_e($d['id']) ?>"><?= staff_e($d['title']) ?></a><br><span class="muted small"><?= staff_e(STAFF_DOC_KINDS[$d['kind']] ?? $d['kind']) ?></span></td>
        <td data-label="Sent"><?= staff_e(staff_when($d['created_at'])) ?></td>
        <td data-label="Decision" class="actions">
          <?php if ($d['employee_user_id'] === $session['user_id']): ?>
            <span class="muted small">Your own: someone else reviews it</span>
          <?php else: ?>
          <form method="post" action="/documents/<?= staff_e($d['id']) ?>/review" class="inline-form">
            <?= staff_csrf_field($session) ?><input type="hidden" name="back" value="/hr/documents">
            <button class="button small-btn" name="decision" value="approve" type="submit">Accept</button>
            <input name="note" placeholder="Reason, if sending back" maxlength="300" aria-label="Reason">
            <button class="button secondary small-btn" name="decision" value="reject" type="submit">Send back</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
