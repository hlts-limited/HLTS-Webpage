<?php
/** @var array $session @var array $rows @var string $search @var string $department @var string $status @var array $departments */
$canWrite = staff_can($session['roles'], 'employees.write');
ob_start();
?>
<div class="toolbar">
  <form method="get" action="/hr" class="filters" role="search">
    <label class="visually-hidden" for="q">Search staff</label>
    <input id="q" name="q" value="<?= staff_e($search) ?>" placeholder="Search name, code, email, position">
    <label class="visually-hidden" for="dept">Department</label>
    <select id="dept" name="department">
      <option value="">All departments</option>
      <?php foreach ($departments as $d): ?><option<?= $d === $department ? ' selected' : '' ?>><?= staff_e($d) ?></option><?php endforeach; ?>
    </select>
    <label class="visually-hidden" for="status">Status</label>
    <select id="status" name="status">
      <option value="active"<?= $status === 'active' ? ' selected' : '' ?>>Working here</option>
      <option value="left"<?= $status === 'left' ? ' selected' : '' ?>>Left</option>
      <option value="all"<?= $status === 'all' ? ' selected' : '' ?>>Everyone</option>
    </select>
    <button class="button secondary" type="submit">Show</button>
  </form>
  <?php if ($canWrite): ?><a class="button" href="/hr/new">Add staff</a><?php endif; ?>
</div>

<?php if ($pendingDocs || $pendingBank): ?>
<div class="tasks">
  <?php if ($pendingDocs): ?><a class="task" href="/hr/documents"><strong><?= $pendingDocs ?></strong> document<?= $pendingDocs === 1 ? '' : 's' ?> to review</a><?php endif; ?>
  <?php if ($pendingBank): ?><a class="task" href="/hr/bank"><strong><?= $pendingBank ?></strong> salary account<?= $pendingBank === 1 ? '' : 's' ?> to verify</a><?php endif; ?>
</div>
<?php endif; ?>

<section class="panel flush">
  <?php if (!$rows): ?>
    <p class="muted pad">No staff match.</p>
  <?php else: ?>
  <table class="table">
    <thead><tr><th>Name</th><th class="opt">Position</th><th class="opt">Role</th><th class="opt">Sign-in</th><th>Needs</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <?php
      $needs = [];
      $short = [];
      if ($r['missing_docs']) { $n = count($r['missing_docs']); $needs[] = $n . ' document' . ($n === 1 ? '' : 's'); $short[] = $n . ' doc' . ($n === 1 ? '' : 's'); }
      if (!$r['bank_verified_at']) { $needs[] = $r['bank_pending'] ? 'bank waiting' : 'bank details'; $short[] = 'bank'; }
      ?>
      <tr>
        <td data-label="Name"><div class="person-cell"><?= staff_avatar_for_employee($r['id'], $r['full_name']) ?><div><a href="/hr/<?= staff_e($r['id']) ?>" class="strong"><?= staff_e($r['full_name']) ?></a><br><span class="muted small"><?= staff_e($r['employee_code']) ?></span></div></div></td>
        <td data-label="Position"><?= staff_e($r['position'] ?? '—') ?><?php if ($r['department']): ?><br><span class="muted small"><?= staff_e($r['department']) ?></span><?php endif; ?></td>
        <td data-label="Role"><?= staff_e($r['account_role'] ? (STAFF_ROLE_LABELS[$r['account_role']] ?? $r['account_role']) : '—') ?></td>
        <td data-label="Sign-in"><?php if (!$r['user_id']): ?><span class="chip warn">None</span><?php elseif (!(int) $r['account_active']): ?><span class="chip">Off</span><?php else: ?><span class="muted small"><?= $r['last_login_at'] ? 'Last ' . staff_e(staff_when($r['last_login_at'])) : 'Never signed in' ?></span><?php endif; ?></td>
        <td data-label="Needs"><?= $needs ? '<span class="chip warn" title="' . staff_e(implode(', ', $needs)) . '"><span class="not-phone">' . staff_e(implode(', ', $needs)) . '</span><span class="phone-only">' . staff_e(implode(' · ', $short)) . '</span></span>' : '<span class="muted small">Nothing</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<p class="muted small"><?= count($rows) ?> shown.</p>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
