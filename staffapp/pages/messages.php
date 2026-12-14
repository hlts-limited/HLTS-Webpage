<?php
/**
 * Messages pages: chat list, a chat, new chat or group, documents, the CEO's investigation view.
 * New messages arrive by asking the server every few seconds (Hostinger has no live sockets).
 */

declare(strict_types=1);

/** The chat and what this person may do in it: 'member', 'investigation', or null. */
function staff_thread_access(array $session, string $id): array
{
    $conversation = staff_one('SELECT * FROM conversations WHERE id = ?', [$id]);
    if (!$conversation) {
        return [null, null, null];
    }
    $membership = staff_membership($id, $session['user_id']);
    if ($membership) {
        return [$conversation, 'member', $membership];
    }
    if (staff_can($session['roles'], 'messages.investigate') && staff_has_investigation_access($id, $session['user_id'])) {
        return [$conversation, 'investigation', ['first_visible_id' => 0, 'is_admin' => 0]];
    }
    return [$conversation, null, null];
}

function staff_page_messages(array $session): void
{
    staff_app_view($session, 'messages', [
        'title' => 'Messages',
        'current' => '/messages',
        'conversations' => staff_my_conversations($session['user_id']),
        'flash' => staff_take_flash($session),
    ]);
}

function staff_page_messages_new(array $session, array $vars = [], int $status = 200): void
{
    staff_app_view($session, 'messages-new', $vars + [
        'title' => ($_GET['group'] ?? '') === '1' || !empty($vars['group']) ? 'New group' : 'New message',
        'current' => '/messages',
        'people' => staff_messageable_users($session['user_id']),
        'group' => ($_GET['group'] ?? '') === '1' || !empty($vars['group']),
    ], $status);
}

function staff_post_messages_new(array $session): void
{
    if (($_POST['kind'] ?? '') === 'group') {
        $result = staff_create_group($session['user_id'], (string) ($_POST['name'] ?? ''), (array) ($_POST['members'] ?? []));
        if (is_array($result)) {
            staff_page_messages_new($session, ['error' => $result['error'], 'group' => true], 422);
            return;
        }
        staff_redirect('/messages/' . $result);
        return;
    }
    $id = staff_direct_conversation($session['user_id'], (string) ($_POST['user'] ?? ''));
    if (!$id) {
        staff_page_messages_new($session, ['error' => 'Choose someone to message.'], 422);
        return;
    }
    staff_redirect('/messages/' . $id);
}

function staff_page_thread(array $session, string $id, array $vars = [], int $status = 200): void
{
    [$conversation, $access, $membership] = staff_thread_access($session, $id);
    if (!$access) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    $before = max(0, (int) ($_GET['before'] ?? 0));
    $messages = staff_conversation_messages($id, (int) $membership['first_visible_id'], 0, 60, $before);
    if ($access === 'member') {
        staff_mark_read($id, $session['user_id']);
    } else {
        staff_audit('chat.investigation_viewed', $session['user_id'], 'conversation', $id);
    }
    staff_app_view($session, 'thread', $vars + [
        'title' => staff_conversation_title($conversation, $session['user_id']),
        'current' => '/messages',
        'conversation' => $conversation,
        'access' => $access,
        'membership' => $membership,
        'messages' => $messages,
        'olderFrom' => count($messages) === 60 ? (int) $messages[0]['id'] : 0,
        'members' => staff_conversation_members($id),
        'people' => $conversation['kind'] === 'group' && (int) $membership['is_admin'] ? staff_messageable_users($session['user_id']) : [],
        'flash' => staff_take_flash($session),
    ], $status);
}

function staff_post_thread(array $session, string $id): void
{
    [, $access] = staff_thread_access($session, $id);
    if ($access !== 'member') {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    $result = staff_send_message($id, $session['user_id'], (string) ($_POST['body'] ?? ''), $_FILES['file'] ?? null, (int) ($_POST['reply_to'] ?? 0));
    $wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    if (is_array($result)) {
        if ($wantsJson) {
            staff_json(['error' => $result['error']], 422);
            return;
        }
        staff_page_thread($session, $id, ['error' => $result['error'], 'draft' => (string) ($_POST['body'] ?? '')], 422);
        return;
    }
    if ($wantsJson) {
        staff_json(['ok' => true, 'id' => $result]);
        return;
    }
    staff_redirect('/messages/' . $id . '#m' . $result);
}

/**
 * Messages as data for the page: new ones (?after=), or a page of older ones (?before=), plus
 * how far the others have got, for the ticks.
 */
function staff_api_thread_poll(array $session, string $id): void
{
    [, $access, $membership] = staff_thread_access($session, $id);
    if (!$access) {
        staff_json(['error' => 'not found'], 404);
        return;
    }
    $after = max(0, (int) ($_GET['after'] ?? 0));
    $before = max(0, (int) ($_GET['before'] ?? 0));
    $rows = $before > 0 || isset($_GET['latest'])
        ? staff_conversation_messages($id, (int) $membership['first_visible_id'], 0, 60, $before)
        : staff_conversation_messages($id, (int) $membership['first_visible_id'], $after, 100);
    $out = array_map(fn ($m) => staff_message_json($m, $session['user_id']), $rows);
    if ($access === 'member') {
        staff_mark_read($id, $session['user_id']);
        staff_mark_delivered($session['user_id']);
    }
    [$delivered, $read] = staff_receipt_marks($id, $session['user_id']);
    staff_json(['messages' => $out, 'delivered' => $delivered, 'read' => $read, 'more' => count($rows) === 60]);
}

function staff_message_json(array $m, string $me): array
{
    return [
        'id' => (int) $m['id'],
        'mine' => $m['sender_id'] === $me,
        'system' => $m['sender_id'] === null,
        'sender' => $m['sender_name'],
        'body' => $m['deleted_at'] ? null : $m['body'],
        'deleted' => (bool) $m['deleted_at'],
        'time' => staff_when($m['created_at'], 'j M, H:i'),
        'files' => $m['deleted_at'] ? [] : array_map(fn ($f) => ['id' => $f['id'], 'name' => $f['original_name'], 'size' => (int) $f['size_bytes']], $m['files']),
        'forwarded' => !empty($m['forwarded']),
        'photo' => $m['sender_id'] ? staff_photo_url_for_user($m['sender_id']) : null,
        'reply' => !empty($m['reply']) ? [
            'id' => (int) $m['reply']['id'],
            'sender' => $m['reply']['sender_id'] === $me ? 'You' : $m['reply']['sender_name'],
            'text' => $m['reply']['deleted_at'] ? 'Message deleted' : ($m['reply']['body'] !== null && $m['reply']['body'] !== '' ? mb_strimwidth(preg_replace('/\s+/', ' ', $m['reply']['body']), 0, 120, '…') : ((int) $m['reply']['file_count'] > 0 ? 'Document' : '')),
        ] : null,
    ];
}

function staff_post_thread_members(array $session, string $id): void
{
    $conversation = staff_one('SELECT * FROM conversations WHERE id = ?', [$id]);
    $error = $conversation ? staff_add_group_members($conversation, $session['user_id'], (array) ($_POST['members'] ?? [])) : 'Chat not found.';
    staff_flash($session, $error ?? 'Added.');
    staff_redirect('/messages/' . $id);
}

function staff_post_thread_leave(array $session, string $id): void
{
    $conversation = staff_one('SELECT * FROM conversations WHERE id = ?', [$id]);
    $error = $conversation ? staff_leave_group($conversation, $session['user_id']) : 'Chat not found.';
    staff_flash($session, $error ?? 'You left the group.');
    staff_redirect($error ? '/messages/' . $id : '/messages');
}

function staff_post_message_delete(array $session, string $messageId): void
{
    $m = staff_one('SELECT conversation_id FROM messages WHERE id = ?', [(int) $messageId]);
    $error = staff_delete_message((int) $messageId, $session['user_id']);
    if ($error) {
        staff_flash($session, $error);
    }
    staff_redirect($m ? '/messages/' . $m['conversation_id'] : '/messages');
}

function staff_get_chat_file(array $session, string $id): void
{
    $file = staff_one('SELECT * FROM message_files WHERE id = ?', [$id]);
    if (!$file || !staff_can_open_chat_file($file, $session['user_id'])) {
        staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
        return;
    }
    staff_send_file($file['stored_name'], $file['original_name'], $file['content_type']);
}

function staff_api_unread(array $session): void
{
    staff_mark_delivered($session['user_id']);
    staff_json(['unread' => staff_unread_total($session['user_id'])]);
}

/** Forward selected messages (from the chat page). */
function staff_post_forward(array $session): void
{
    $result = staff_forward_messages((array) ($_POST['ids'] ?? []), $session['user_id'], (array) ($_POST['conversations'] ?? []), (array) ($_POST['users'] ?? []));
    if (is_array($result)) {
        staff_json(['error' => $result['error']], 422);
        return;
    }
    staff_json(['ok' => true, 'count' => $result]);
}

/** Delete several of your own messages (from the chat page). */
function staff_post_delete_many(array $session): void
{
    staff_json(['ok' => true, 'deleted' => staff_delete_messages((array) ($_POST['ids'] ?? []), $session['user_id'])]);
}

function staff_page_investigate(array $session, array $vars = [], int $status = 200): void
{
    staff_app_view($session, 'investigate', $vars + [
        'title' => 'Formal investigation',
        'current' => '/messages',
        'conversations' => staff_all_conversations_for_investigation(),
    ], $status);
}

function staff_post_investigate(array $session, string $id): void
{
    if (!staff_require_recent($session, 15, '/messages/investigate')) {
        return;
    }
    if (staff_membership($id, $session['user_id'])) {
        staff_redirect('/messages/' . $id);
        return;
    }
    $error = staff_open_investigation($id, $session, (string) ($_POST['reason'] ?? ''));
    if ($error) {
        staff_page_investigate($session, ['error' => $error, 'chosen' => $id], 422);
        return;
    }
    staff_redirect('/messages/' . $id);
}
