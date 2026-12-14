<?php
/**
 * Documents section, used on My profile and on an HR profile.
 * Expects $session, $employee, $documents; $uploadAction (form address), $back (return address),
 * $forHr (true on the HR profile), $canUpload.
 */
$forHr = $forHr ?? false;
$uploadAction = $uploadAction ?? '/me/documents';
$canUpload = $canUpload ?? true;
$back = $back ?? '/me';
$have = [];
foreach ($documents as $d) {
    if ($d['status'] !== 'rejected') {
        $have[$d['kind']] = true;
    }
}
$missing = array_filter(STAFF_REQUIRED_DOCS, fn ($k) => empty($have[$k]));
$canReview = staff_can($session['roles'], 'documents.review') && $employee['user_id'] !== $session['user_id'];
?>
<section class="panel" id="documents">
  <h3>Documents</h3>
  <?php if ($missing): ?>
    <p class="attention small">Still needed: <?= staff_e(implode(', ', array_map(fn ($k) => STAFF_DOC_KINDS[$k], $missing))) ?>.</p>
  <?php endif; ?>
  <?php if ($documents): ?>
  <table class="table">
    <thead><tr><th>Document</th><th class="opt">Added</th><th>Status</th><th class="opt"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($documents as $d): ?>
      <tr>
        <td data-label="Document"><a href="/documents/<?= staff_e($d['id']) ?>"><?= staff_e($d['title']) ?></a><br><span class="muted small"><?= staff_e(STAFF_DOC_KINDS[$d['kind']] ?? $d['kind']) ?> · <?= staff_e(staff_file_size((int) $d['size_bytes'])) ?><?= $d['expires_on'] ? ' · expires ' . staff_e(date('j M Y', strtotime($d['expires_on']))) : '' ?></span></td>
        <td data-label="Added"><?= staff_e(staff_when($d['created_at'])) ?></td>
        <td data-label="Status">
          <span class="chip<?= $d['status'] === 'pending' ? ' warn' : '' ?>"><?= staff_e(['pending' => 'Waiting for HR', 'approved' => 'Accepted', 'rejected' => 'Sent back'][$d['status']] ?? $d['status']) ?></span>
          <?php if ($d['status'] === 'rejected' && $d['review_note']): ?><br><span class="small attention"><?= staff_e($d['review_note']) ?></span><?php endif; ?>
        </td>
        <td data-label="Actions" class="actions">
          <?php if ($forHr && $canReview && $d['status'] === 'pending'): ?>
            <form method="post" action="/documents/<?= staff_e($d['id']) ?>/review" class="inline-form">
              <?= staff_csrf_field($session) ?><input type="hidden" name="back" value="<?= staff_e($back) ?>">
              <button class="button small-btn" name="decision" value="approve" type="submit">Accept</button>
              <input name="note" placeholder="Reason, if sending back" maxlength="300" aria-label="Reason">
              <button class="button secondary small-btn" name="decision" value="reject" type="submit">Send back</button>
            </form>
          <?php endif; ?>
          <?php if (($d['status'] === 'pending' && !$forHr) || ($forHr && staff_can($session['roles'], 'documents.review'))): ?>
            <form method="post" action="/documents/<?= staff_e($d['id']) ?>/remove" data-confirm="Remove this document? The file will be deleted.">
              <?= staff_csrf_field($session) ?><input type="hidden" name="back" value="<?= staff_e($back) ?>">
              <button class="link" type="submit">Remove</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php else: ?>
    <p class="muted">No documents yet.</p>
  <?php endif; ?>
  <?php if ($canUpload): ?>
  <details class="upload"<?= $missing && !$forHr ? ' open' : '' ?>>
    <summary class="link">Upload a document</summary>
    <form method="post" action="<?= staff_e($uploadAction) ?>" enctype="multipart/form-data" class="form">
      <?= staff_csrf_field($session) ?>
      <label>What is it?
        <select name="kind" required>
          <option value="">Choose…</option>
          <?php foreach (STAFF_DOC_KINDS as $k => $label): ?><option value="<?= staff_e($k) ?>"><?= staff_e($label) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label>Title (optional)
        <input name="title" maxlength="191">
      </label>
      <label>Expiry date (for IDs and certificates, optional)
        <input type="date" name="expires_on">
      </label>
      <label>File
        <input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" required>
        <span class="muted small">PDF or a photo (JPG, PNG, WebP), up to 4 MB.</span>
      </label>
      <button class="button" type="submit">Upload</button>
    </form>
  </details>
  <?php endif; ?>
</section>
