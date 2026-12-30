<?php
/** Master schemes of work. Expects $templates, $input, optional $error. */
ob_start();
require __DIR__ . '/part-teach-tabs.php';
?>
<section class="panel flush">
  <?php if (!$templates): ?><p class="muted pad">No schemes yet.</p><?php else: ?>
  <table class="table dense cards">
    <thead><tr><th>Scheme</th><th>Level</th><th>Subject</th><th class="num">Weeks</th><th class="num">Topics</th></tr></thead>
    <tbody>
    <?php foreach ($templates as $t): ?>
      <tr><td class="c-main c-top" data-label="Scheme"><a href="/teaching/plans/<?= staff_e($t['id']) ?>"><?= staff_e($t['title']) ?></a></td>
        <td data-label="Level"><?= staff_e($t['level']) ?></td><td data-label="Subject"><?= staff_e($t['subject']) ?></td>
        <td class="num" data-label="Weeks"><?= (int) $t['weeks'] ?></td><td class="num" data-label="Topics"><?= (int) $t['items'] ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<section class="panel narrow">
  <h3>New scheme of work</h3>
  <?php if (!empty($error)): ?><p class="alert" role="alert"><?= staff_e($error) ?></p><?php endif; ?>
  <form method="post" action="/teaching/plans/new" class="form"><?= staff_csrf_field($session) ?>
    <label>Name <input name="title" maxlength="120" required value="<?= staff_e($input['title'] ?? '') ?>" placeholder="e.g. JSS1 ICT"></label>
    <div class="form-row">
      <label>Class level <input name="level" maxlength="40" required value="<?= staff_e($input['level'] ?? '') ?>" placeholder="e.g. JSS1"></label>
      <label>Subject <input name="subject" maxlength="60" value="<?= staff_e($input['subject'] ?? 'ICT') ?>"></label>
    </div>
    <div class="row-buttons"><button class="button" type="submit">Create</button></div>
  </form>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
