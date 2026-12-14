<?php
/** @var array $session @var array $conversations */
ob_start();
?>
<div class="toolbar">
  <p class="muted grow">Chats with other staff. You can send text and documents (PDF, Word, Excel, PowerPoint, CSV, text), up to 2 MB.</p>
  <a class="button secondary" href="/messages/new?group=1" data-dialog="dlg-group">New group</a>
  <a class="button" href="/messages/new" data-dialog="dlg-new">New message</a>
</div>
<section class="panel flush">
  <?php if (!$conversations): ?>
    <p class="muted pad">No chats yet. Start one with “New message”.</p>
  <?php else: ?>
  <ul class="chats">
    <?php foreach ($conversations as $c): ?>
    <li>
      <a href="/messages/<?= staff_e($c['id']) ?>"<?= $c['unread'] ? ' class="unread"' : '' ?>>
        <?= staff_chat_avatar($c) ?>
        <span class="chat-main">
          <span class="chat-title"><?= staff_e($c['title']) ?></span>
          <span class="chat-preview"><?= staff_e($c['preview']) ?></span>
        </span>
        <span class="chat-meta">
          <span class="small muted"><?= staff_e(staff_when_short($c['last_message_at'] ?? $c['created_at'])) ?></span>
          <?php if ($c['unread']): ?><b class="badge"><?= $c['unread'] > 99 ? '99+' : $c['unread'] ?><span class="visually-hidden"> unread</span></b><?php endif; ?>
        </span>
      </a>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php if (staff_can($session['roles'], 'messages.investigate')): ?>
<p class="small"><a href="/messages/investigate">Formal investigation</a> <span class="muted">· opening another person’s chat is logged and the chat is told</span></p>
<?php endif; ?>
<?php $people = staff_messageable_users($session['user_id']); ?>
<dialog class="modal" id="dlg-new" aria-labelledby="dlg-new-title">
  <div class="modal-head"><h2 id="dlg-new-title">New message</h2><button class="icon-btn" type="button" data-close aria-label="Close">×</button></div>
  <?php $group = false; $listId = 'new-list'; require __DIR__ . '/part-new-chat.php'; ?>
</dialog>
<dialog class="modal" id="dlg-group" aria-labelledby="dlg-group-title">
  <div class="modal-head"><h2 id="dlg-group-title">New group</h2><button class="icon-btn" type="button" data-close aria-label="Close">×</button></div>
  <?php $group = true; $listId = 'group-list'; require __DIR__ . '/part-new-chat.php'; ?>
</dialog>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
