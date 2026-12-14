<?php
/**
 * Messages: one-to-one and group chats between staff. Text and documents only (PDF, Word,
 * Excel, PowerPoint, CSV, plain text; up to 2 MB). No photos or videos.
 *
 * Privacy: only members read a chat. The CEO may open a chat during a formal investigation:
 * a reason is required, it's logged, and the chat is told.
 */

declare(strict_types=1);

const STAFF_CHAT_FILE_TYPES = ['pdf', 'docx', 'xlsx', 'pptx', 'csv', 'txt'];
const STAFF_MESSAGE_MAX = 4000;
const STAFF_GROUP_MAX = 60;
const STAFF_INVESTIGATION_HOURS = 24;

/** People who can be messaged: active staff (not school contacts). */
function staff_messageable_users(string $exceptUserId): array
{
    $out = [];
    foreach (staff_all('SELECT id, name, role, extra_roles, display_username FROM users WHERE active = 1 AND id <> ? ORDER BY name', [$exceptUserId]) as $u) {
        if (staff_can(staff_roles($u['role'], $u['extra_roles']), 'messages.use')) {
            $out[] = $u;
        }
    }
    return $out;
}

function staff_can_message(string $userId): bool
{
    $u = staff_one('SELECT role, extra_roles, active FROM users WHERE id = ?', [$userId]);
    return $u && (int) $u['active'] === 1 && staff_can(staff_roles($u['role'], $u['extra_roles']), 'messages.use');
}

/** The membership row if this person is currently in the chat. */
function staff_membership(string $conversationId, string $userId): ?array
{
    return staff_one('SELECT * FROM conversation_members WHERE conversation_id = ? AND user_id = ? AND left_at IS NULL', [$conversationId, $userId]);
}

/** Highest message id so far (new group members see messages after this). */
function staff_last_message_id(string $conversationId): int
{
    return (int) staff_value('SELECT MAX(id) FROM messages WHERE conversation_id = ?', [$conversationId]);
}

/** The one chat between two people, made the first time. */
function staff_direct_conversation(string $me, string $other): ?string
{
    if ($me === $other || !staff_can_message($other)) {
        return null;
    }
    $pair = implode(':', [min($me, $other), max($me, $other)]);
    $existing = staff_value('SELECT id FROM conversations WHERE direct_pair = ?', [$pair]);
    if ($existing) {
        return (string) $existing;
    }
    $id = staff_uuid();
    try {
        staff_insert('conversations', ['id' => $id, 'kind' => 'direct', 'name' => null, 'direct_pair' => $pair, 'created_by' => $me, 'created_at' => staff_now(), 'last_message_at' => null]);
    } catch (PDOException $e) {
        // Both people started the chat at the same moment: use the one that won.
        return (string) staff_value('SELECT id FROM conversations WHERE direct_pair = ?', [$pair]);
    }
    foreach ([$me, $other] as $userId) {
        staff_insert('conversation_members', ['conversation_id' => $id, 'user_id' => $userId, 'is_admin' => 0, 'joined_at' => staff_now(), 'first_visible_id' => 0, 'last_read_id' => 0, 'left_at' => null]);
    }
    return $id;
}

/** Returns the new group's id, or ['error' => …]. */
function staff_create_group(string $me, string $name, array $memberIds)
{
    $name = trim($name);
    if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
        return ['error' => 'Give the group a name.'];
    }
    $memberIds = array_values(array_unique(array_filter($memberIds, fn ($id) => is_string($id) && $id !== $me && staff_can_message($id))));
    if (!$memberIds) {
        return ['error' => 'Choose at least one person to add.'];
    }
    if (count($memberIds) + 1 > STAFF_GROUP_MAX) {
        return ['error' => 'A group can have up to ' . STAFF_GROUP_MAX . ' people.'];
    }
    $id = staff_uuid();
    staff_insert('conversations', ['id' => $id, 'kind' => 'group', 'name' => $name, 'direct_pair' => null, 'created_by' => $me, 'created_at' => staff_now(), 'last_message_at' => null]);
    foreach (array_merge([$me], $memberIds) as $userId) {
        staff_insert('conversation_members', ['conversation_id' => $id, 'user_id' => $userId, 'is_admin' => $userId === $me ? 1 : 0, 'joined_at' => staff_now(), 'first_visible_id' => 0, 'last_read_id' => 0, 'left_at' => null]);
    }
    staff_system_message($id, staff_user_name($me) . ' made the group “' . $name . '”.');
    staff_audit('chat.group_created', $me, 'conversation', $id, ['members' => count($memberIds) + 1]);
    return $id;
}

function staff_user_name(string $userId): string
{
    return (string) (staff_value('SELECT name FROM users WHERE id = ?', [$userId]) ?? 'Someone');
}

/** A notice written by the app into a chat. */
function staff_system_message(string $conversationId, string $text): void
{
    staff_insert('messages', ['conversation_id' => $conversationId, 'sender_id' => null, 'body' => $text, 'created_at' => staff_now(), 'deleted_at' => null]);
    staff_run('UPDATE conversations SET last_message_at = ? WHERE id = ?', [staff_now(), $conversationId]);
}

/** Group admins add people. They see messages from now on, not the history. */
function staff_add_group_members(array $conversation, string $me, array $memberIds): ?string
{
    $membership = staff_membership($conversation['id'], $me);
    if ($conversation['kind'] !== 'group' || !$membership || !(int) $membership['is_admin']) {
        return 'Only the group’s admin can add people.';
    }
    $current = (int) staff_value('SELECT COUNT(*) FROM conversation_members WHERE conversation_id = ? AND left_at IS NULL', [$conversation['id']]);
    $added = [];
    foreach (array_unique($memberIds) as $userId) {
        if (!is_string($userId) || !staff_can_message($userId) || staff_membership($conversation['id'], $userId)) {
            continue;
        }
        if ($current + count($added) + 1 > STAFF_GROUP_MAX) {
            break;
        }
        $from = staff_last_message_id($conversation['id']);
        staff_run('DELETE FROM conversation_members WHERE conversation_id = ? AND user_id = ?', [$conversation['id'], $userId]);
        staff_insert('conversation_members', ['conversation_id' => $conversation['id'], 'user_id' => $userId, 'is_admin' => 0, 'joined_at' => staff_now(), 'first_visible_id' => $from, 'last_read_id' => $from, 'left_at' => null]);
        $added[] = staff_user_name($userId);
    }
    if (!$added) {
        return 'Choose someone who isn’t already in the group.';
    }
    staff_system_message($conversation['id'], staff_user_name($me) . ' added ' . implode(', ', $added) . '.');
    return null;
}

function staff_leave_group(array $conversation, string $me): ?string
{
    if ($conversation['kind'] !== 'group' || !staff_membership($conversation['id'], $me)) {
        return 'You aren’t in this group.';
    }
    staff_run('UPDATE conversation_members SET left_at = ?, is_admin = 0 WHERE conversation_id = ? AND user_id = ?', [staff_now(), $conversation['id'], $me]);
    // A group always keeps an admin: the longest-standing member takes over.
    if (!staff_value('SELECT 1 FROM conversation_members WHERE conversation_id = ? AND left_at IS NULL AND is_admin = 1', [$conversation['id']])) {
        $next = staff_value('SELECT user_id FROM conversation_members WHERE conversation_id = ? AND left_at IS NULL ORDER BY joined_at LIMIT 1', [$conversation['id']]);
        if ($next) {
            staff_run('UPDATE conversation_members SET is_admin = 1 WHERE conversation_id = ? AND user_id = ?', [$conversation['id'], $next]);
        }
    }
    staff_system_message($conversation['id'], staff_user_name($me) . ' left the group.');
    return null;
}

/** Send a message (text, a document, or both). Returns the new message id or ['error' => …]. */
function staff_send_message(string $conversationId, string $me, string $text, ?array $file, int $replyTo = 0)
{
    if (!staff_membership($conversationId, $me)) {
        return ['error' => 'You aren’t in this chat.'];
    }
    $text = trim(str_replace("\r\n", "\n", $text));
    $hasFile = $file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if ($text === '' && !$hasFile) {
        return ['error' => 'Write a message or attach a document.'];
    }
    if (mb_strlen($text) > STAFF_MESSAGE_MAX) {
        return ['error' => 'Messages can be up to ' . number_format(STAFF_MESSAGE_MAX) . ' characters.'];
    }
    if (!staff_rate_limit('chat-send|' . $me, 60, 60)) {
        return ['error' => 'You’re sending messages very fast. Wait a moment.'];
    }
    if ($replyTo > 0) {
        // Only a message in this chat that this person can see.
        $first = (int) staff_membership($conversationId, $me)['first_visible_id'];
        $ok = staff_value('SELECT 1 FROM messages WHERE id = ? AND conversation_id = ? AND id > ? AND sender_id IS NOT NULL', [$replyTo, $conversationId, $first]);
        if (!$ok) {
            $replyTo = 0;
        }
    }
    $stored = null;
    if ($hasFile) {
        $stored = staff_store_upload($file, STAFF_CHAT_FILE_TYPES, STAFF_CHAT_FILE_MAX_BYTES);
        if (isset($stored['error'])) {
            return $stored;
        }
    }
    staff_insert('messages', ['conversation_id' => $conversationId, 'sender_id' => $me, 'body' => $text !== '' ? $text : null, 'created_at' => staff_now(), 'deleted_at' => null, 'reply_to_id' => $replyTo ?: null, 'forwarded' => 0]);
    $id = (int) staff_db()->lastInsertId();
    if ($stored) {
        staff_insert('message_files', [
            'id' => staff_uuid(), 'message_id' => $id, 'original_name' => $stored['original_name'], 'stored_name' => $stored['stored_name'],
            'content_type' => $stored['mime'], 'size_bytes' => $stored['size'], 'sha256' => $stored['sha256'],
        ]);
    }
    staff_run('UPDATE conversations SET last_message_at = ? WHERE id = ?', [staff_now(), $conversationId]);
    staff_run('UPDATE conversation_members SET last_read_id = ?, last_delivered_id = ? WHERE conversation_id = ? AND user_id = ?', [$id, $id, $conversationId, $me]);
    return $id;
}

/**
 * Forward messages this person can see into other chats they're in, and to people (their direct
 * chat is made if needed). Files are copied, so deleting the original doesn't remove the copy.
 * Returns the number of chats it went to, or ['error' => …].
 */
function staff_forward_messages(array $messageIds, string $me, array $conversationIds, array $userIds)
{
    $messageIds = array_slice(array_values(array_unique(array_map('intval', $messageIds))), 0, 20);
    sort($messageIds);
    $sources = [];
    foreach ($messageIds as $mid) {
        $m = staff_one('SELECT * FROM messages WHERE id = ? AND deleted_at IS NULL AND sender_id IS NOT NULL', [$mid]);
        $membership = $m ? staff_membership($m['conversation_id'], $me) : null;
        if ($m && $membership && (int) $m['id'] > (int) $membership['first_visible_id']) {
            $sources[] = $m;
        }
    }
    if (!$sources) {
        return ['error' => 'Choose messages to forward.'];
    }
    $targets = [];
    foreach (array_unique($conversationIds) as $cid) {
        if (is_string($cid) && staff_membership($cid, $me)) {
            $targets[$cid] = true;
        }
    }
    foreach (array_unique($userIds) as $uid) {
        $cid = is_string($uid) ? staff_direct_conversation($me, $uid) : null;
        if ($cid) {
            $targets[$cid] = true;
        }
    }
    if (!$targets) {
        return ['error' => 'Choose who to forward to.'];
    }
    if (count($targets) > 10) {
        return ['error' => 'Forward to up to 10 chats at a time.'];
    }
    if (!staff_rate_limit('chat-forward|' . $me, 30, 60)) {
        return ['error' => 'You’re forwarding very fast. Wait a moment.'];
    }
    foreach (array_keys($targets) as $cid) {
        $last = 0;
        foreach ($sources as $m) {
            staff_insert('messages', ['conversation_id' => $cid, 'sender_id' => $me, 'body' => $m['body'], 'created_at' => staff_now(), 'deleted_at' => null, 'reply_to_id' => null, 'forwarded' => 1]);
            $last = (int) staff_db()->lastInsertId();
            foreach (staff_all('SELECT * FROM message_files WHERE message_id = ?', [$m['id']]) as $f) {
                $copy = bin2hex(random_bytes(16)) . '.bin';
                if (@copy(staff_files_dir() . '/' . $f['stored_name'], staff_files_dir() . '/' . $copy)) {
                    staff_insert('message_files', ['id' => staff_uuid(), 'message_id' => $last, 'original_name' => $f['original_name'], 'stored_name' => $copy, 'content_type' => $f['content_type'], 'size_bytes' => $f['size_bytes'], 'sha256' => $f['sha256']]);
                }
            }
        }
        staff_run('UPDATE conversations SET last_message_at = ? WHERE id = ?', [staff_now(), $cid]);
        staff_run('UPDATE conversation_members SET last_read_id = ?, last_delivered_id = ? WHERE conversation_id = ? AND user_id = ?', [$last, $last, $cid, $me]);
    }
    return count($targets);
}

/**
 * Everything this person's app has fetched counts as delivered: called on every page and
 * every background check, so senders see two ticks once it has reached the phone.
 */
function staff_mark_delivered(string $me): void
{
    staff_run('UPDATE conversation_members SET last_delivered_id = COALESCE((SELECT MAX(m.id) FROM messages m WHERE m.conversation_id = conversation_members.conversation_id), 0)
        WHERE user_id = ? AND left_at IS NULL', [$me]);
}

/**
 * How far the other people in a chat have got: [delivered up to id, read up to id]. In a group
 * a message counts as delivered/read once everyone has it.
 */
function staff_receipt_marks(string $conversationId, string $me): array
{
    $row = staff_one('SELECT MIN(last_delivered_id) AS d, MIN(last_read_id) AS r, COUNT(*) AS n FROM conversation_members WHERE conversation_id = ? AND user_id <> ? AND left_at IS NULL', [$conversationId, $me]);
    if (!$row || (int) $row['n'] === 0) {
        return [0, 0];
    }
    $read = (int) $row['r'];
    return [max((int) $row['d'], $read), $read];
}

/** Delete several of your own messages. Returns how many were deleted. */
function staff_delete_messages(array $ids, string $me): int
{
    $n = 0;
    foreach (array_slice(array_unique(array_map('intval', $ids)), 0, 50) as $id) {
        if (staff_delete_message($id, $me) === null) {
            $n++;
        }
    }
    return $n;
}

/** The sender deletes their own message (the file goes too). */
function staff_delete_message(int $messageId, string $me): ?string
{
    $m = staff_one('SELECT * FROM messages WHERE id = ? AND deleted_at IS NULL', [$messageId]);
    if (!$m || $m['sender_id'] !== $me) {
        return 'You can only delete your own messages.';
    }
    staff_run('UPDATE messages SET body = NULL, deleted_at = ? WHERE id = ?', [staff_now(), $messageId]);
    foreach (staff_all('SELECT stored_name FROM message_files WHERE message_id = ?', [$messageId]) as $f) {
        staff_delete_file($f['stored_name']);
    }
    staff_run('DELETE FROM message_files WHERE message_id = ?', [$messageId]);
    return null;
}

/**
 * Messages a member (or an investigating CEO) may see, oldest first. $after for polling,
 * $before for older pages.
 */
function staff_conversation_messages(string $conversationId, int $firstVisibleId, int $after = 0, int $limit = 60, int $before = 0): array
{
    $params = [$conversationId, max($firstVisibleId, $after)];
    $sql = 'SELECT m.*, u.name AS sender_name FROM messages m LEFT JOIN users u ON u.id = m.sender_id WHERE m.conversation_id = ? AND m.id > ?';
    if ($before > 0) {
        $sql .= ' AND m.id < ?';
        $params[] = $before;
    }
    $sql .= ' ORDER BY m.id DESC LIMIT ' . (int) $limit;
    $rows = array_reverse(staff_all($sql, $params));
    if ($rows) {
        $ids = array_column($rows, 'id');
        $files = [];
        foreach (staff_all('SELECT * FROM message_files WHERE message_id IN (' . implode(',', array_map('intval', $ids)) . ')') as $f) {
            $files[(int) $f['message_id']][] = $f;
        }
        $replyIds = array_filter(array_map('intval', array_column($rows, 'reply_to_id')));
        $replies = [];
        if ($replyIds) {
            foreach (staff_all('SELECT m.id, m.body, m.deleted_at, m.sender_id, u.name AS sender_name, (SELECT COUNT(*) FROM message_files f WHERE f.message_id = m.id) AS file_count
                FROM messages m LEFT JOIN users u ON u.id = m.sender_id WHERE m.id IN (' . implode(',', $replyIds) . ')') as $r) {
                $replies[(int) $r['id']] = $r;
            }
        }
        foreach ($rows as &$row) {
            $row['files'] = $files[(int) $row['id']] ?? [];
            $row['reply'] = $row['reply_to_id'] ? ($replies[(int) $row['reply_to_id']] ?? null) : null;
        }
    }
    return $rows;
}

function staff_mark_read(string $conversationId, string $me): void
{
    $last = staff_last_message_id($conversationId);
    staff_run('UPDATE conversation_members SET last_read_id = ?, last_delivered_id = ? WHERE conversation_id = ? AND user_id = ? AND last_read_id < ?', [$last, $last, $conversationId, $me, $last]);
}

/** My chats, newest first, with a title, last message and unread count. */
function staff_my_conversations(string $me, int $limit = 100): array
{
    $rows = staff_all('SELECT c.*, cm.last_read_id, cm.first_visible_id FROM conversations c
        JOIN conversation_members cm ON cm.conversation_id = c.id AND cm.user_id = ? AND cm.left_at IS NULL
        ORDER BY COALESCE(c.last_message_at, c.created_at) DESC LIMIT ' . (int) $limit, [$me]);
    foreach ($rows as &$c) {
        $c['unread'] = (int) staff_value('SELECT COUNT(*) FROM messages WHERE conversation_id = ? AND id > ? AND id > ? AND deleted_at IS NULL AND (sender_id IS NULL OR sender_id <> ?)', [$c['id'], $c['last_read_id'], $c['first_visible_id'], $me]);
        $last = staff_one('SELECT m.body, m.sender_id, m.deleted_at, u.name AS sender_name, (SELECT COUNT(*) FROM message_files f WHERE f.message_id = m.id) AS file_count
            FROM messages m LEFT JOIN users u ON u.id = m.sender_id WHERE m.conversation_id = ? AND m.id > ? ORDER BY m.id DESC LIMIT 1', [$c['id'], $c['first_visible_id']]);
        $c['preview'] = $last ? staff_message_preview($last, $me) : 'No messages yet';
        $c['title'] = staff_conversation_title($c, $me);
        $c['other_id'] = $c['kind'] === 'direct' ? staff_direct_other_id($c['id'], $me) : null;
    }
    return $rows;
}

function staff_direct_other_id(string $conversationId, string $me): ?string
{
    $id = staff_value('SELECT user_id FROM conversation_members WHERE conversation_id = ? AND user_id <> ? LIMIT 1', [$conversationId, $me]);
    return $id === null ? null : (string) $id;
}

/** The picture for a chat in lists: the other person's photo, or a group mark. */
function staff_chat_avatar(array $c, string $class = ''): string
{
    if ($c['kind'] === 'group') {
        return '<span class="avatar group' . ($class !== '' ? ' ' . $class : '') . '" aria-hidden="true">#</span>';
    }
    return staff_avatar_for_user($c['other_id'] ?? null, (string) $c['title'], $class);
}

function staff_message_preview(array $m, string $me): string
{
    if ($m['deleted_at']) {
        $text = 'Message deleted';
    } elseif ($m['body'] !== null && $m['body'] !== '') {
        $text = preg_replace('/\s+/', ' ', $m['body']);
    } else {
        $text = (int) ($m['file_count'] ?? 0) > 0 ? 'Sent a document' : '';
    }
    $who = $m['sender_id'] === null ? '' : ($m['sender_id'] === $me ? 'You: ' : '');
    return $who . mb_strimwidth((string) $text, 0, 90, '…');
}

function staff_conversation_title(array $c, string $me): string
{
    if ($c['kind'] === 'group') {
        return (string) $c['name'];
    }
    $other = staff_value('SELECT u.name FROM conversation_members cm JOIN users u ON u.id = cm.user_id WHERE cm.conversation_id = ? AND cm.user_id <> ? LIMIT 1', [$c['id'], $me]);
    return (string) ($other ?? 'Chat');
}

function staff_conversation_members(string $conversationId): array
{
    return staff_all('SELECT u.id, u.name, cm.is_admin FROM conversation_members cm JOIN users u ON u.id = cm.user_id WHERE cm.conversation_id = ? AND cm.left_at IS NULL ORDER BY u.name', [$conversationId]);
}

function staff_unread_total(string $me): int
{
    return (int) staff_value('SELECT COUNT(*) FROM messages m JOIN conversation_members cm ON cm.conversation_id = m.conversation_id AND cm.user_id = ? AND cm.left_at IS NULL
        WHERE m.id > cm.last_read_id AND m.id > cm.first_visible_id AND m.deleted_at IS NULL AND (m.sender_id IS NULL OR m.sender_id <> ?)', [$me, $me]);
}

// ---- Formal investigation (CEO) -----------------------------------------------------------------

/** All chats, without their content, for the CEO to choose from. */
function staff_all_conversations_for_investigation(): array
{
    $rows = staff_all('SELECT c.*, (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id) AS message_count FROM conversations c ORDER BY COALESCE(c.last_message_at, c.created_at) DESC LIMIT 300');
    foreach ($rows as &$c) {
        $c['member_names'] = array_column(staff_conversation_members($c['id']), 'name');
        $c['title'] = $c['kind'] === 'group' ? $c['name'] : implode(' and ', $c['member_names']);
    }
    return $rows;
}

function staff_open_investigation(string $conversationId, array $session, string $reason): ?string
{
    if (!staff_can($session['roles'], 'messages.investigate')) {
        return 'Only the CEO can open a chat for an investigation.';
    }
    $reason = trim($reason);
    if (mb_strlen($reason) < 15) {
        return 'Write the reason for the investigation (at least a sentence).';
    }
    if (!staff_one('SELECT id FROM conversations WHERE id = ?', [$conversationId])) {
        return 'Chat not found.';
    }
    staff_insert('investigation_access', [
        'conversation_id' => $conversationId,
        'user_id' => $session['user_id'],
        'reason' => mb_substr($reason, 0, 500),
        'opened_at' => staff_now(),
        'expires_at' => staff_now(STAFF_INVESTIGATION_HOURS * 3600),
    ]);
    staff_system_message($conversationId, $session['user']['name'] . ' (CEO) opened this chat for a formal investigation, as allowed by the staff handbook.');
    staff_audit('chat.investigation_opened', $session['user_id'], 'conversation', $conversationId, ['reason' => mb_substr($reason, 0, 500)]);
    return null;
}

function staff_has_investigation_access(string $conversationId, string $userId): bool
{
    return (bool) staff_value('SELECT 1 FROM investigation_access WHERE conversation_id = ? AND user_id = ? AND expires_at > ?', [$conversationId, $userId, staff_now()]);
}

/** May this person download this chat file? Members who can see the message, or an open investigation. */
function staff_can_open_chat_file(array $file, string $userId): bool
{
    $m = staff_one('SELECT conversation_id, id FROM messages WHERE id = ? AND deleted_at IS NULL', [$file['message_id']]);
    if (!$m) {
        return false;
    }
    $membership = staff_membership($m['conversation_id'], $userId);
    if ($membership && (int) $m['id'] > (int) $membership['first_visible_id']) {
        return true;
    }
    return staff_has_investigation_access($m['conversation_id'], $userId);
}
