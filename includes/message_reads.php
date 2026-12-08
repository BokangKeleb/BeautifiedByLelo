<?php
/* Read positions belong to a recipient, never to the shared conversation. */
function message_reads_schema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS contact_message_reads (
        message_id int(11) NOT NULL,
        recipient_user_id int(11) NOT NULL,
        recipient_role varchar(10) NOT NULL,
        last_reply_id int(11) NOT NULL DEFAULT 0,
        original_read tinyint(1) NOT NULL DEFAULT 0,
        legacy_read tinyint(1) NOT NULL DEFAULT 0,
        updated_at datetime NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (message_id, recipient_user_id, recipient_role),
        KEY message_read_recipient (recipient_user_id, recipient_role),
        CONSTRAINT message_read_parent_fk FOREIGN KEY (message_id) REFERENCES contact_messages (id) ON DELETE CASCADE,
        CONSTRAINT message_read_user_fk FOREIGN KEY (recipient_user_id) REFERENCES users (user_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

function message_read_recipient_valid(PDO $pdo, string $role, int $userId): bool
{
    if ($userId <= 0 || !in_array($role, ['customer', 'admin'], true)) { return false; }
    $table = $role === 'admin' ? 'admins' : 'customers';
    $stmt = $pdo->prepare("SELECT 1 FROM $table r JOIN users u ON u.user_id = r.user_id WHERE r.user_id = ? AND u.is_active = 1");
    $stmt->execute([$userId]);
    return (bool) $stmt->fetchColumn();
}

function message_read_allowed(PDO $pdo, array $thread, string $role, int $userId): bool
{
    return message_read_recipient_valid($pdo, $role, $userId)
        && ($role === 'admin' || message_thread_can_view($pdo, $thread, $userId));
}

/* The cursor is taken from the transcript actually rendered, not from a later poll. */
function message_read_snapshot(array $thread, array $replies): int
{
    $lastId = 0;
    foreach ($replies as $reply) { $lastId = max($lastId, (int) $reply['id']); }
    return $lastId;
}

function message_mark_read(PDO $pdo, int $messageId, string $role, int $userId, int $throughReplyId): void
{
    $thread = message_thread($pdo, $messageId);
    if (!$thread || !message_read_allowed($pdo, $thread, $role, $userId)) {
        throw new OutOfBoundsException('That conversation is not available.');
    }
    $stmt = $pdo->prepare('SELECT COALESCE(MAX(id), 0) FROM contact_message_replies WHERE message_id = ?');
    $stmt->execute([$messageId]);
    $throughReplyId = min(max(0, $throughReplyId), (int) $stmt->fetchColumn());
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) { $pdo->beginTransaction(); }
    try {
        $pdo->prepare('INSERT INTO contact_message_reads (message_id, recipient_user_id, recipient_role, last_reply_id, original_read, legacy_read)
            VALUES (?, ?, ?, ?, 1, 1) ON DUPLICATE KEY UPDATE last_reply_id = GREATEST(last_reply_id, VALUES(last_reply_id)), original_read = 1, legacy_read = 1, updated_at = NOW()')
            ->execute([$messageId, $userId, $role, $throughReplyId]);
        if ($role === 'customer') {
            // Conversation replies have a notification too; acknowledge exactly the same observed replies.
            $pdo->prepare("UPDATE notifications n JOIN email_outbox o ON o.notification_id = n.notification_id
                JOIN contact_message_replies r ON o.event_key = CONCAT('contact-reply:', r.id)
                SET n.status = 'Read' WHERE n.user_id = ? AND r.message_id = ? AND r.sender_role = 'admin' AND r.id <= ?")
                ->execute([$userId, $messageId, $throughReplyId]);
        }
        if ($ownTransaction) { $pdo->commit(); }
    } catch (Throwable $ex) {
        if ($ownTransaction && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $ex;
    }
}

function message_mark_unread(PDO $pdo, int $messageId, string $role, int $userId): void
{
    $thread = message_thread($pdo, $messageId);
    if (!$thread || !message_read_allowed($pdo, $thread, $role, $userId)) {
        throw new OutOfBoundsException('That conversation is not available.');
    }
    $pdo->prepare('INSERT INTO contact_message_reads (message_id, recipient_user_id, recipient_role) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE last_reply_id = 0, original_read = 0, legacy_read = 0, updated_at = NOW()')
        ->execute([$messageId, $userId, $role]);
}

/* Website replies are shown in their conversation, rather than counted twice as updates. */
function message_update_filter(): string
{
    return "NOT EXISTS (SELECT 1 FROM email_outbox eo JOIN contact_message_replies er ON eo.event_key = CONCAT('contact-reply:', er.id)
        WHERE eo.notification_id = n.notification_id AND er.sender_role = 'admin')";
}

function message_customer_updates(PDO $pdo, int $userId, int $limit = 40): array
{
    $limitSql = $limit > 0 ? ' LIMIT ' . max(1, min(200, $limit)) : '';
    $stmt = $pdo->prepare('SELECT n.*, (SELECT MIN(o.path) FROM email_outbox o WHERE o.notification_id = n.notification_id) AS path
        FROM notifications n WHERE n.user_id = ? AND ' . message_update_filter() . ' ORDER BY n.notification_id DESC' . $limitSql);
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function message_notification_mark_read(PDO $pdo, int $notificationId, int $userId): bool
{
    if (!message_read_recipient_valid($pdo, 'customer', $userId)) { return false; }
    $stmt = $pdo->prepare('SELECT 1 FROM notifications n WHERE n.notification_id = ? AND n.user_id = ? AND ' . message_update_filter());
    $stmt->execute([$notificationId, $userId]);
    if (!$stmt->fetchColumn()) { return false; }
    $pdo->prepare("UPDATE notifications SET status = 'Read' WHERE notification_id = ? AND user_id = ?")
        ->execute([$notificationId, $userId]);
    return true;
}

function message_unread_state(PDO $pdo, string $role, int $userId): array
{
    $state = ['unread' => 0, 'conversations' => [], 'updates' => []];
    if (!message_read_recipient_valid($pdo, $role, $userId)) { return $state; }
    $incomingRole = $role === 'admin' ? 'customer' : 'admin';
    $extra = $role === 'admin' ? 'IF(COALESCE(receipt.original_read, 0) = 0, 1, 0)'
        : "IF(SUM(CASE WHEN reply.sender_role = 'admin' THEN 1 ELSE 0 END) = 0 AND COALESCE(m.reply_text, '') <> '' AND COALESCE(receipt.legacy_read, 0) = 0, 1, 0)";
    $ownership = $role === 'admin' ? '' : "JOIN users u ON u.user_id = ? JOIN customers c ON c.user_id = u.user_id";
    $where = "WHERE m.lifecycle_status = 'open'";
    if ($role === 'customer') {
        $where .= ' AND (m.user_id = u.user_id OR (m.user_id IS NULL AND u.email_verified_at IS NOT NULL AND LOWER(TRIM(m.email)) = LOWER(TRIM(u.email))))';
    }
    $sql = "SELECT m.id, $extra + SUM(CASE WHEN reply.sender_role = ? AND reply.id > COALESCE(receipt.last_reply_id, 0) THEN 1 ELSE 0 END) AS unread
        FROM contact_messages m $ownership
        LEFT JOIN contact_message_reads receipt ON receipt.message_id = m.id AND receipt.recipient_user_id = ? AND receipt.recipient_role = ?
        LEFT JOIN contact_message_replies reply ON reply.message_id = m.id
        $where GROUP BY m.id, m.reply_text, receipt.original_read, receipt.legacy_read, receipt.last_reply_id HAVING unread > 0";
    $params = [$incomingRole];
    if ($role === 'customer') { $params[] = $userId; }
    array_push($params, $userId, $role);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $row) {
        $state['conversations'][(int) $row['id']] = (int) $row['unread'];
        $state['unread'] += (int) $row['unread'];
    }
    if ($role === 'customer') {
        $stmt = $pdo->prepare("SELECT n.notification_id FROM notifications n WHERE n.user_id = ? AND n.status = 'Unread' AND " . message_update_filter());
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $state['updates'][(int) $id] = 1;
            ++$state['unread'];
        }
    }
    return $state;
}
