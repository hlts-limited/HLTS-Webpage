<?php
/** @var array $session @var array $conversations */
ob_start();
?>
<section class="panel narrow">
  <h2>Formal investigation</h2>
  <p>Staff chats are private. As the staff handbook allows, the CEO may read a chat during a formal investigation. When you open one:</p>
  <ul>
    <li>your reason is saved in the activity log;</li>
    <li>a notice is posted in the chat, so its members know;</li>
    <li>you can read it for 24 hours, but not send messages.</li>
  </ul>
</section>
<section class="panel flush">
  <table class="table">
    <thead><tr><th>Chat</th><th class="opt">People</th><th class="opt">Messages</th><th class="opt"><span class="visually-hidden">Open</span></th></tr></thead>
    <tbody>
    <?php foreach ($conversations as $c): ?>
      <tr>
        <td data-label="Chat"><?= staff_e((string) $c['title']) ?><br><span class="muted small"><?= $c['kind'] === 'group' ? 'Group' : 'One-to-one' ?> · last active <?= staff_e(staff_when($c['last_message_at'] ?? $c['created_at'])) ?></span></td>
        <td data-label="People"><?= staff_e(implode(', ', array_slice($c['member_names'], 0, 6))) ?><?= count($c['member_names']) > 6 ? ' +' . (count($c['member_names']) - 6) : '' ?></td>
        <td data-label="Messages"><?= (int) $c['message_count'] ?></td>
        <td data-label="Open" class="actions">
          <details<?= ($chosen ?? '') === $c['id'] ? ' open' : '' ?>>
            <summary class="link">Open…</summary>
            <form method="post" action="/messages/investigate/<?= staff_e($c['id']) ?>" class="form">
              <?= staff_csrf_field($session) ?>
              <label>Reason for the investigation <textarea name="reason" rows="3" minlength="15" maxlength="500" required></textarea></label>
              <button class="button" type="submit">Open chat and notify members</button>
            </form>
          </details>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php
$body = ob_get_clean();
require __DIR__ . '/frame.php';
