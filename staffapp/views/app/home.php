<?php
/** @var array $session */
$user = $session['user'];
$hour = (int) (new DateTimeImmutable('now', new DateTimeZone('Africa/Lagos')))->format('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$first = explode(' ', trim((string) $user['name']))[0] ?: 'there';
$modules = array_values(array_filter(staff_nav_for($session['roles']), fn ($i) => $i['path'] !== '/'));
$chats = staff_can($session['roles'], 'messages.use') ? array_slice(array_values(array_filter(staff_my_conversations($session['user_id'], 30), fn ($c) => $c['unread'] > 0)), 0, 5) : [];
$notes = staff_all('SELECT * FROM notifications WHERE user_id = ? AND read_at IS NULL ORDER BY id DESC LIMIT 8', [$session['user_id']]);
// Interviews this person sits on: coming up, and ones still waiting for their mark.
$panel = staff_rec_my_interviews($session['user_id']);
$panelRows = array_merge(array_map(fn ($i) => $i + ['to_mark' => true], $panel['to_mark']), array_slice($panel['upcoming'], 0, 4));
// Open tasks given to this person (and their own to-dos), soonest first.
$myTasks = staff_can($session['roles'], 'tasks.self') ? array_slice(staff_tasks($session, ['view' => 'mine', 'status' => 'open']), 0, 5) : [];
$taskCounts = $myTasks ? staff_task_counts($session) : null;
// Clock in from Home: the first thing most staff do each day.
$card = staff_can($session['roles'], 'attendance.self') ? staff_att_today($session) : null;
ob_start();
?>
<section class="hello">
  <h2><?= staff_e($greeting . ', ' . $first) ?></h2>
  <p class="muted">You're on the new staff app. Parts marked “coming soon” are still in the current app.</p>
  <p><a class="button secondary" href="https://hlts-hr.vercel.app">Open the current staff app</a></p>
</section>

<?php if ($card && !$card['weekend'] && !$card['holiday']): $back = '/'; ?>
<div class="grid-2 home-clock"><?php require __DIR__ . '/part-clock-card.php'; ?></div>
<?php endif; ?>

<div class="grid-2">
  <?php if (staff_can($session['roles'], 'messages.use')): ?>
  <section class="panel">
    <div class="panel-head"><h3>Messages</h3><a class="small" href="/messages">All chats</a></div>
    <?php if (!$chats): ?>
      <p class="muted">No unread messages.</p>
    <?php else: ?>
    <ul class="chats compact">
      <?php foreach ($chats as $c): ?>
      <li><a href="/messages/<?= staff_e($c['id']) ?>" class="unread">
        <?= staff_chat_avatar($c) ?>
        <span class="chat-main"><span class="chat-title"><?= staff_e($c['title']) ?></span><span class="chat-preview"><?= staff_e($c['preview']) ?></span></span>
        <span class="chat-meta"><b class="badge"><?= $c['unread'] ?><span class="visually-hidden"> unread</span></b></span>
      </a></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <section class="panel">
    <div class="panel-head"><h3>For you</h3>
      <?php if ($notes): ?><form method="post" action="/notifications/read"><?= staff_csrf_field($session) ?><button class="link small" type="submit">Mark all read</button></form><?php endif; ?>
    </div>
    <?php if (!$notes): ?>
      <p class="muted">Nothing new.</p>
    <?php else: ?>
    <ul class="notes">
      <?php foreach ($notes as $n): ?>
      <li><a href="/notifications/<?= (int) $n['id'] ?>"><strong><?= staff_e($n['title']) ?></strong><?php if ($n['body']): ?><br><span class="muted small"><?= staff_e($n['body']) ?></span><?php endif; ?></a><span class="muted small"><?= staff_e(staff_when_short($n['created_at'])) ?></span></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>
</div>

<?php if (staff_can($session['roles'], 'tasks.self')): ?>
<section class="panel">
  <div class="panel-head"><h3>My tasks<?php if ($taskCounts && $taskCounts['mine_overdue']): ?> <span class="chip warn"><?= (int) $taskCounts['mine_overdue'] ?> overdue</span><?php endif; ?></h3><a class="small" href="/tasks">All tasks</a></div>
  <?php if (!$myTasks): ?>
    <p class="muted">Nothing on your list. <a href="/tasks/new?for=me">Add a to-do</a></p>
  <?php else: ?>
  <ul class="task-list">
    <?php foreach ($myTasks as $t): ?>
    <li>
      <form method="post" action="/tasks/<?= staff_e($t['id']) ?>/done" class="inline-form"><?= staff_csrf_field($session) ?><input type="hidden" name="back" value="/">
        <button class="tick" type="submit" aria-label="Mark “<?= staff_e($t['title']) ?>” done"></button></form>
      <div><a href="/tasks/<?= staff_e($t['id']) ?>"><?= staff_e($t['title']) ?></a>
        <p class="small muted"><?= staff_e($t['from']) ?><?= $t['status'] === 'blocked' ? ' · stuck' : ($t['progress'] ? ' · ' . (int) $t['progress'] . '%' : '') ?></p></div>
      <?php require __DIR__ . '/part-task-due.php'; ?>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($panelRows): ?>
<section class="panel">
  <div class="panel-head"><h3>Interviews you’re on</h3><?php if (staff_can($session['roles'], 'recruitment.read')): ?><a class="small" href="/recruitment/interviews">All interviews</a><?php endif; ?></div>
  <ul class="agenda">
    <?php foreach ($panelRows as $i): ?>
    <li>
      <span class="agenda-time"><?= staff_e(staff_when($i['starts_at'], 'j M')) ?><br><?= staff_e(staff_when($i['starts_at'], 'H:i')) ?></span>
      <div><a href="/recruitment/interviews/<?= staff_e($i['id']) ?>"><?= staff_e($i['applicant_name']) ?></a>
        <p class="small muted"><?= staff_e(STAFF_REC_KINDS[$i['kind']]) ?> · <?= staff_e($i['role']) ?> · <?= staff_e($i['place']) ?></p></div>
      <?php if (!empty($i['to_mark'])): ?><span class="chip warn">Give your mark</span><?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<?php if ($modules): ?>
<section class="panel">
  <h3>Your areas</h3>
  <ul class="tiles">
    <?php foreach ($modules as $item): ?>
    <li><a href="<?= staff_e($item['path']) ?>"><span><?= staff_e($item['label']) ?></span><?php if ($item['stage'] > STAFF_BUILT_STAGE && empty($item['ready'])): ?><span class="muted small">Coming soon</span><?php endif; ?></a></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
