<?php
/* Persist website conversations before their notification emails are dispatched. */
require_once __DIR__ . '/email_notifications.php';
require_once __DIR__ . '/message_reads.php';
require_once __DIR__ . '/message_lifecycle.php';

function message_email_schema(PDO $pdo): void
{
    if (!column_exists($pdo, 'contact_messages', 'user_id')) {
        $pdo->exec('ALTER TABLE contact_messages ADD COLUMN user_id int(11) DEFAULT NULL');
    }
    if (!column_exists($pdo, 'contact_messages', 'request_key')) {
        $pdo->exec('ALTER TABLE contact_messages ADD COLUMN request_key varchar(64) DEFAULT NULL, ADD UNIQUE KEY contact_message_request_key (request_key)');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS contact_message_replies (
        id int(11) NOT NULL AUTO_INCREMENT,
        message_id int(11) NOT NULL,
        sender_user_id int(11) NOT NULL,
        sender_role varchar(10) NOT NULL,
        body text NOT NULL,
        request_key varchar(64) NOT NULL,
        created_at datetime NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (id),
        UNIQUE KEY contact_reply_request_key (message_id, request_key),
        CONSTRAINT contact_reply_parent_fk FOREIGN KEY (message_id) REFERENCES contact_messages (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    message_reads_schema($pdo);
    message_lifecycle_schema($pdo);
}

function message_thread(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM contact_messages WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function message_thread_can_view(PDO $pdo, array $thread, int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }
    if ($thread['user_id'] !== null) {
        return (int) $thread['user_id'] === $userId;
    }
    $stmt = $pdo->prepare('SELECT u.email FROM users u JOIN customers c ON c.user_id = u.user_id WHERE u.user_id = ? AND u.email_verified_at IS NOT NULL');
    $stmt->execute([$userId]);
    $email = $stmt->fetchColumn();
    return $email !== false && strcasecmp(trim((string) $email), trim($thread['email'])) === 0;
}

function message_recipient_user_id(PDO $pdo, array $thread): ?int
{
    if ($thread['user_id'] !== null) {
        return (int) $thread['user_id'];
    }
    $stmt = $pdo->prepare('SELECT u.user_id FROM users u JOIN customers c ON c.user_id = u.user_id WHERE u.email = ? AND u.email_verified_at IS NOT NULL LIMIT 1');
    $stmt->execute([$thread['email']]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int) $id;
}

function message_replies(PDO $pdo, int $messageId): array
{
    $stmt = $pdo->prepare('SELECT * FROM contact_message_replies WHERE message_id = ? ORDER BY id ASC');
    $stmt->execute([$messageId]);
    return $stmt->fetchAll();
}

/* Include sent conversations even before an admin has replied. */
function message_customer_threads(PDO $pdo, int $userId): array
{
    if ($userId <= 0) { return []; }
    $stmt = $pdo->prepare(
        'SELECT m.*, GREATEST(m.created_at, COALESCE(activity.last_reply, m.created_at), COALESCE(m.replied_at, m.created_at)) AS conversation_updated_at
         FROM contact_messages m
         JOIN users u ON u.user_id = ?
         JOIN customers c ON c.user_id = u.user_id
         LEFT JOIN (SELECT message_id, MAX(created_at) AS last_reply FROM contact_message_replies GROUP BY message_id) activity ON activity.message_id = m.id
         WHERE m.user_id = u.user_id
            OR (m.user_id IS NULL AND u.email_verified_at IS NOT NULL AND LOWER(TRIM(m.email)) = LOWER(TRIM(u.email)))
         ORDER BY conversation_updated_at DESC, m.id DESC'
    );
    $stmt->execute([$userId]);
    $threads = $stmt->fetchAll();
    if (!$threads) { return []; }
    $ids = array_map(static fn(array $thread): int => (int) $thread['id'], $threads);
    $stmt = $pdo->prepare('SELECT * FROM contact_message_replies WHERE message_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id ASC');
    $stmt->execute($ids);
    $repliesByThread = [];
    foreach ($stmt->fetchAll() as $reply) {
        $repliesByThread[(int) $reply['message_id']][] = $reply;
    }
    foreach ($threads as &$thread) {
        $thread['replies'] = $repliesByThread[(int) $thread['id']] ?? [];
    }
    unset($thread);
    return $threads;
}

function message_contact_create(PDO $pdo, array $input, ?int $userId, string $requestKey): int
{
    if (!preg_match('/^[a-f0-9]{64}$/', $requestKey) || ($userId !== null && $userId <= 0)) {
        throw new InvalidArgumentException('Please reload the form and try again.');
    }
    $contextType = is_string($input['context_type'] ?? 'general') ? ($input['context_type'] ?? 'general') : '';
    $contextId = filter_var($input['context_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $context = $contextId === false ? null : message_context_resolve($pdo, $contextType, $contextId, $userId);
    if (!$context || ($userId !== null && !message_read_recipient_valid($pdo, 'customer', $userId))) {
        throw new OutOfBoundsException('That enquiry context is not available.');
    }
    $sameSubmission = static function (array $existing) use ($input, $userId, $contextType, $context): bool {
        return ($existing['user_id'] === null ? null : (int) $existing['user_id']) === $userId
            && $existing['name'] === $input['name'] && $existing['email'] === $input['email']
            && (string) $existing['phone'] === (string) $input['phone']
            && $existing['subject'] === $input['subject'] && $existing['message'] === $input['message']
            && $existing['context_type'] === $contextType
            && ($existing['context_id'] === null ? null : (int) $existing['context_id']) === $context['id'];
    };
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM contact_messages WHERE request_key = ?');
        $stmt->execute([$requestKey]);
        $existing = $stmt->fetch();
        if ($existing) {
            if (!$sameSubmission($existing)) {
                throw new RuntimeException('This submission has already been used. Please reload the form.');
            }
            $pdo->commit();
            return (int) $existing['id'];
        }
        if ($contextType !== 'general') {
            if (!message_context_resolve($pdo, $contextType, (int) $context['id'], $userId, true)) {
                throw new OutOfBoundsException('That enquiry context is not available.');
            }
            if (message_context_existing($pdo, $contextType, (int) $context['id'], (int) $userId, true)) {
                throw new DomainException('A conversation already exists for this item. Open it from Account > Messages to continue.');
            }
        }
        $pdo->prepare('INSERT INTO contact_messages (name, email, phone, subject, message, user_id, request_key, context_type, context_id, last_activity_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$input['name'], $input['email'], $input['phone'] ?: null, $input['subject'], $input['message'], $userId, $requestKey, $contextType, $context['id']]);
        $id = (int) $pdo->lastInsertId();
        $site = require __DIR__ . '/config.php';
        notification_email_queue($pdo, "contact:$id:owner", $site['contact_email'], 'New website message: ' . $input['subject'],
            $input['name'] . " sent a new website message. Sign in to the admin area to view and reply to the conversation.", "admin/messages.php?message=$id#message-$id");
        notification_email_queue($pdo, "contact:$id:acknowledgement", $input['email'], 'We received your website message',
            "Hi " . explode(' ', $input['name'])[0] . ",\n\nYour message has been saved. Sign in to the BBL website to view the conversation and any replies. If you do not have an account, register and verify the email address you used for this message.", "message.php?id=$id");
        $pdo->commit();
        return $id;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        // A simultaneous retry may have committed the same form token first.
        if ($ex instanceof PDOException && $ex->getCode() === '23000') {
            $stmt = $pdo->prepare('SELECT * FROM contact_messages WHERE request_key = ?');
            $stmt->execute([$requestKey]);
            $existing = $stmt->fetch();
            if ($existing && $sameSubmission($existing)) { return (int) $existing['id']; }
        }
        throw $ex;
    }
}

function message_reply_create(PDO $pdo, int $messageId, int $senderUserId, string $senderRole, string $body, string $requestKey): int
{
    if (!in_array($senderRole, ['customer', 'admin'], true) || !preg_match('/^[a-f0-9]{64}$/', $requestKey)) {
        throw new InvalidArgumentException('Please reload the conversation and try again.');
    }
    if (mb_strlen($body) < 5 || mb_strlen($body) > 2000) {
        throw new InvalidArgumentException('Your reply must be between 5 and 2000 characters.');
    }
    $candidate = message_thread($pdo, $messageId);
    if (!$candidate || !message_read_allowed($pdo, $candidate, $senderRole, $senderUserId)) {
        throw new RuntimeException('That conversation is not available.');
    }
    message_lifecycle_expire_due($pdo, $messageId);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM contact_messages WHERE id = ? FOR UPDATE');
        $stmt->execute([$messageId]);
        $thread = $stmt->fetch();
        if (!$thread || !message_read_allowed($pdo, $thread, $senderRole, $senderUserId)) {
            throw new RuntimeException('That conversation is not available.');
        }
        $stmt = $pdo->prepare('SELECT id, sender_user_id, sender_role, body FROM contact_message_replies WHERE message_id = ? AND request_key = ?');
        $stmt->execute([$messageId, $requestKey]);
        if ($existing = $stmt->fetch()) {
            if ((int) $existing['sender_user_id'] !== $senderUserId || $existing['sender_role'] !== $senderRole || $existing['body'] !== $body) {
                throw new RuntimeException('This submission has already been used. Please reload the conversation.');
            }
            $pdo->commit();
            return (int) $existing['id'];
        }
        if ($thread['lifecycle_status'] !== 'open') {
            throw new DomainException('This conversation is closed. Reopen it on the website before replying.');
        }
        // Keep the last historical admin reply when adopting the conversation history.
        $count = $pdo->prepare("SELECT COUNT(*) FROM contact_message_replies WHERE message_id = ? AND sender_role = 'admin'");
        $count->execute([$messageId]);
        if (!empty($thread['reply_text']) && (int) $count->fetchColumn() === 0) {
            $pdo->prepare("INSERT INTO contact_message_replies (message_id, sender_user_id, sender_role, body, request_key, created_at) VALUES (?, 0, 'admin', ?, ?, ?)")
                ->execute([$messageId, $thread['reply_text'], hash('sha256', 'legacy:' . $messageId), $thread['replied_at'] ?: $thread['created_at']]);
            $legacyReplyId = (int) $pdo->lastInsertId();
            // Adopting a legacy reply into history must not make an already viewed reply new again.
            $pdo->prepare("UPDATE contact_message_reads SET last_reply_id = GREATEST(last_reply_id, ?) WHERE message_id = ? AND recipient_role = 'customer' AND legacy_read = 1")
                ->execute([$legacyReplyId, $messageId]);
        }
        $pdo->prepare('INSERT INTO contact_message_replies (message_id, sender_user_id, sender_role, body, request_key) VALUES (?, ?, ?, ?, ?)')
            ->execute([$messageId, $senderUserId, $senderRole, $body, $requestKey]);
        $id = (int) $pdo->lastInsertId();
        $eventKey = "contact-reply:$id";
        $pdo->prepare('UPDATE contact_messages SET last_activity_at = NOW(), lifecycle_version = lifecycle_version + 1 WHERE id = ?')->execute([$messageId]);
        $site = require __DIR__ . '/config.php';
        if ($senderRole === 'admin') {
            $pdo->prepare('UPDATE contact_messages SET reply_text = ?, replied_at = NOW(), is_read = 1 WHERE id = ?')->execute([$body, $messageId]);
            $recipientId = message_recipient_user_id($pdo, $thread);
            if ($recipientId !== null) {
                notification_customer_message($pdo, $recipientId, 'Website message', $body, $eventKey, "message.php?id=$messageId#reply-$id");
            } else {
                notification_email_queue($pdo, $eventKey, $thread['email'], 'New reply to your website message',
                    "Lelo replied to your website message. Sign in with a verified account using the email address you used for this conversation to view and reply.", "message.php?id=$messageId#reply-$id");
            }
        } else {
            $pdo->prepare('UPDATE contact_messages SET is_read = 0 WHERE id = ?')->execute([$messageId]);
            notification_email_queue($pdo, $eventKey, $site['contact_email'], 'New customer reply: ' . $thread['subject'],
                $thread['name'] . ' replied to a website conversation. Sign in to view and reply.', "admin/messages.php?message=$messageId#reply-$id");
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $ex;
    }
}
