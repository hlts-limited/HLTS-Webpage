<?php
/** Add or edit an account. */
$type = (string) ($input['type'] ?? 'expense');
ob_start();
require __DIR__ . '/part-acct-tabs.php';
?>
<section class="panel narrow">
  <h2><?= $account ? 'Edit account' : 'New account' ?></h2>
  <form method="post" action="<?= $account ? '/accounts/chart/' . staff_e($account['id']) : '/accounts/chart/new' ?>" class="form">
    <?= staff_csrf_field($session) ?>
    <div class="form-row">
      <label>Code <input name="code" required pattern="\d{3,8}" inputmode="numeric" value="<?= staff_e((string) ($input['code'] ?? '')) ?>"></label>
      <label class="grow">Name <input name="name" required maxlength="120" value="<?= staff_e((string) ($input['name'] ?? '')) ?>"></label>
    </div>
    <label>Kind of account
      <select name="subtype_full" required data-subtype>
        <?php foreach (STAFF_ACCT_SUBTYPES as $t => $subs): ?><optgroup label="<?= staff_e(STAFF_ACCT_TYPES[$t]) ?>">
          <?php foreach ($subs as $k => $v): ?><option value="<?= $t ?>|<?= $k ?>"<?= $t === $type && $k === ($input['subtype'] ?? '') ? ' selected' : '' ?><?= $used && $account && $t !== $account['type'] ? ' disabled' : '' ?>><?= staff_e(STAFF_ACCT_TYPES[$t] . ': ' . $v) ?></option><?php endforeach; ?>
        </optgroup><?php endforeach; ?>
      </select></label>
    <label>Notes <input name="description" maxlength="300" value="<?= staff_e((string) ($input['description'] ?? '')) ?>"></label>
    <?php if ($account): ?><label class="check"><input type="checkbox" name="active" value="1"<?= !empty($input['active']) ? ' checked' : '' ?>> In use</label><?php else: ?><input type="hidden" name="active" value="1"><?php endif; ?>
    <?php if ($account && $account['system_key']): ?><p class="muted small">The app posts to this account automatically, so it can be renamed or renumbered but not switched off.</p><?php endif; ?>
    <div class="row-buttons"><button class="button" type="submit">Save</button><a href="/accounts/chart">Cancel</a></div>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
