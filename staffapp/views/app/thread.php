<?php
/**
 * @var array $session @var array $conversation @var string $access @var array $membership
 * @var array $messages @var int $olderFrom @var array $members @var array $people
 */
$me = $session['user_id'];
$isGroup = $conversation['kind'] === 'group';
$lastId = $messages ? (int) end($messages)['id'] : 0;
ob_start();
?>
<div class="thread-head">
  <a href="/messages" class="back-link">← Chats</a>
  <?php $chatForAvatar = $conversation + ['title' => $title, 'other_id' => $isGroup ? null : staff_direct_other_id($conversation['id'], $me)]; ?>
  <span class="thread-who"><?= staff_chat_avatar($chatForAvatar) ?><span class="strong"><?= staff_e($title) ?></span></span>
  <?php if ($isGroup): ?>
  <details class="members">
    <summary class="link"><?= count($members) ?> people</summary>
    <ul class="plain"><?php foreach ($members as $m): ?><li class="person-row"><?= staff_avatar_for_user($m['id'], $m['name'], 'small') ?><?= staff_e($m['name']) ?><?= (int) $m['is_admin'] ? ' <span class="muted small">admin</span>' : '' ?></li><?php endforeach; ?></ul>
    <?php if ($access === 'member' && (int) $membership['is_admin'] && $people): ?>
      <form method="post" action="/messages/<?= staff_e($conversation['id']) ?>/members" class="form">
        <?= staff_csrf_field($session) ?>
        <input type="search" placeholder="Filter names" aria-label="Filter names" data-filter="add-list">
        <div id="add-list" class="people-list short">
          <?php $in = array_column($members, 'id'); foreach ($people as $p): if (in_array($p['id'], $in, true)) { continue; } ?>
            <label class="check" data-name="<?= staff_e(mb_strtolower($p['name'])) ?>"><input type="checkbox" name="members[]" value="<?= staff_e($p['id']) ?>"> <?= staff_avatar_for_user($p['id'], $p['name'], 'small') ?><?= staff_e($p['name']) ?></label>
          <?php endforeach; ?>
        </div>
        <button class="button secondary" type="submit">Add to group</button>
        <p class="muted small">New people see messages from now on, not the earlier ones.</p>
      </form>
    <?php endif; ?>
    <?php if ($access === 'member'): ?>
      <form method="post" action="/messages/<?= staff_e($conversation['id']) ?>/leave" data-confirm="Leave this group?">
        <?= staff_csrf_field($session) ?><button class="link" type="submit">Leave group</button>
      </form>
    <?php endif; ?>
  </details>
  <?php endif; ?>
</div>

<?php if ($access === 'investigation'): ?>
<p class="alert">You’re reading this chat for a formal investigation. The chat has been told, and every visit is logged. You can’t send messages here.</p>
<?php endif; ?>

<div class="select-bar" id="select-bar" hidden>
  <button class="icon-btn" type="button" data-act="cancel" aria-label="Stop selecting">×</button>
  <span class="count"><span data-count>1</span><span class="not-phone"> selected</span></span>
  <span class="grow"></span>
  <?php if ($access === 'member'): ?>
  <button class="link" type="button" data-act="reply">Reply</button>
  <button class="link" type="button" data-act="forward">Forward</button>
  <button class="link" type="button" data-act="copy">Copy</button>
  <button class="link danger" type="button" data-act="delete">Delete</button>
  <?php endif; ?>
</div>

<section class="thread panel" id="thread" data-conversation="<?= staff_e($conversation['id']) ?>" data-last="<?= $lastId ?>" data-group="<?= $isGroup ? '1' : '0' ?>" data-member="<?= $access === 'member' ? '1' : '0' ?>" data-csrf="<?= staff_e(staff_csrf_token($session)) ?>" aria-live="polite">
  <?php if ($olderFrom): ?><p class="center small"><a href="/messages/<?= staff_e($conversation['id']) ?>?before=<?= $olderFrom ?>">Show earlier messages</a></p><?php endif; ?>
  <?php if (!$messages): ?><p class="muted center empty-note">No messages yet. Say hello.</p><?php endif; ?>
  <?php foreach ($messages as $m): $mine = $m['sender_id'] === $me; ?>
    <?php if ($m['sender_id'] === null): ?>
      <p class="sys" id="m<?= (int) $m['id'] ?>"><?= staff_e((string) $m['body']) ?></p>
    <?php else: ?>
      <div class="msg<?= $mine ? ' mine' : '' ?>" id="m<?= (int) $m['id'] ?>">
        <?php if ($isGroup && !$mine): ?><span class="who"><?= staff_e((string) $m['sender_name']) ?></span><?php endif; ?>
        <?php if ($m['deleted_at']): ?>
          <p class="muted"><em>Message deleted</em></p>
        <?php else: ?>
          <?php if ($m['body'] !== null && $m['body'] !== ''): ?><p class="text"><?= nl2br(staff_e($m['body'])) ?></p><?php endif; ?>
          <?php foreach ($m['files'] as $f): ?>
            <a class="file" href="/messages/file/<?= staff_e($f['id']) ?>" download><?= staff_e($f['original_name']) ?> <span class="muted small"><?= staff_e(staff_file_size((int) $f['size_bytes'])) ?></span></a>
          <?php endforeach; ?>
        <?php endif; ?>
        <span class="time"><?= staff_e(staff_when($m['created_at'], 'j M, H:i')) ?>
          <?php if ($mine && !$m['deleted_at'] && $access === 'member'): ?>
            <form method="post" action="/messages/delete/<?= (int) $m['id'] ?>" class="inline" data-confirm="Delete this message for everyone?"><?= staff_csrf_field($session) ?><button class="link small" type="submit">Delete</button></form>
          <?php endif; ?>
        </span>
      </div>
    <?php endif; ?>
  <?php endforeach; ?>
</section>

<?php if ($access === 'member'): ?>
<form method="post" action="/messages/<?= staff_e($conversation['id']) ?>" enctype="multipart/form-data" class="composer" id="composer">
  <?= staff_csrf_field($session) ?>
  <input type="hidden" name="reply_to" value="">
  <div class="reply-bar" id="reply-bar" hidden>
    <div class="quote"><span class="who" data-reply-who></span><span data-reply-text></span></div>
    <button class="icon-btn" type="button" data-reply-cancel aria-label="Cancel reply">×</button>
  </div>
  <label class="visually-hidden" for="body">Message</label>
  <textarea id="body" name="body" rows="2" maxlength="<?= STAFF_MESSAGE_MAX ?>" placeholder="Write a message"><?= staff_e($draft ?? '') ?></textarea>
  <div class="composer-row">
    <label class="attach"><input type="file" name="file" accept=".pdf,.docx,.xlsx,.pptx,.csv,.txt"> <span>Attach document</span></label>
    <span class="muted small" data-file-name></span>
    <button class="button" type="submit">Send</button>
  </div>
</form>
<dialog class="modal" id="dlg-forward" aria-labelledby="dlg-forward-title">
  <div class="modal-head"><h2 id="dlg-forward-title">Forward to…</h2><button class="icon-btn" type="button" data-close aria-label="Close">×</button></div>
  <form class="form" id="forward-form">
    <input type="search" placeholder="Filter" aria-label="Filter chats and people" data-filter="forward-list">
    <div id="forward-list" class="people-list">
      <?php $myChats = staff_my_conversations($me, 40); foreach ($myChats as $c): ?>
        <label class="check" data-name="<?= staff_e(mb_strtolower($c['title'])) ?>"><input type="checkbox" name="conversations[]" value="<?= staff_e($c['id']) ?>"> <?= staff_chat_avatar($c, 'small') ?><?= staff_e($c['title']) ?> <span class="muted small"><?= $c['kind'] === 'group' ? 'Group' : 'Chat' ?></span></label>
      <?php endforeach; ?>
      <?php $chatWith = []; foreach ($myChats as $c) { if ($c['kind'] === 'direct') { $chatWith[$c['title']] = true; } } ?>
      <?php foreach (staff_messageable_users($me) as $p): if (isset($chatWith[$p['name']])) { continue; } ?>
        <label class="check" data-name="<?= staff_e(mb_strtolower($p['name'])) ?>"><input type="checkbox" name="users[]" value="<?= staff_e($p['id']) ?>"> <?= staff_avatar_for_user($p['id'], $p['name'], 'small') ?><?= staff_e($p['name']) ?> <span class="muted small">New chat</span></label>
      <?php endforeach; ?>
    </div>
    <button class="button" type="submit">Forward</button>
  </form>
</dialog>
<?php endif; ?>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
