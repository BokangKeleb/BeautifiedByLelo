<?php
/* Enquiry context and non-destructive closure. Order/payment state is never changed here. */
function message_lifecycle_inactivity_days(): int
{
    $config = require __DIR__ . '/config.php';
    $days = (int) ($config['conversation_inactivity_days'] ?? 30);
    return $days >= 1 && $days <= 365 ? $days : 30;
}

function message_lifecycle_schema(PDO $pdo): void
{
    $columns = [
        'context_type' => "varchar(20) NOT NULL DEFAULT 'general'", 'context_id' => 'int(11) DEFAULT NULL',
        'lifecycle_status' => "varchar(12) NOT NULL DEFAULT 'open'", 'last_activity_at' => 'datetime DEFAULT NULL',
        'closed_at' => 'datetime DEFAULT NULL', 'closed_by_user_id' => 'int(11) DEFAULT NULL',
        'closed_by_role' => 'varchar(10) DEFAULT NULL', 'lifecycle_version' => 'int unsigned NOT NULL DEFAULT 0',
    ];
    foreach ($columns as $column => $definition) {
        if (!column_exists($pdo, 'contact_messages', $column)) {
            $pdo->exec("ALTER TABLE contact_messages ADD COLUMN $column $definition");
        }
    }
    if (!index_exists($pdo, 'contact_messages', 'contact_context_owner')) {
        // NULL context IDs allow multiple general enquiries, including guest messages.
        $pdo->exec('ALTER TABLE contact_messages ADD UNIQUE KEY contact_context_owner (user_id, context_type, context_id)');
    }
    if (!index_exists($pdo, 'contact_messages', 'contact_inactivity')) {
        $pdo->exec('ALTER TABLE contact_messages ADD KEY contact_inactivity (lifecycle_status, context_type, last_activity_at)');
    }
    message_lifecycle_backfill_activity($pdo);
}

function message_lifecycle_backfill_activity(PDO $pdo, ?int $onlyThreadId = null): void
{
    $scope = $onlyThreadId === null ? '' : ' AND m.id = ?';
    $stmt = $pdo->prepare('UPDATE contact_messages m SET last_activity_at = GREATEST(m.created_at,
        COALESCE(m.replied_at, m.created_at),
        COALESCE((SELECT MAX(r.created_at) FROM contact_message_replies r WHERE r.message_id = m.id), m.created_at))
        WHERE m.last_activity_at IS NULL' . $scope);
    $stmt->execute($onlyThreadId === null ? [] : [$onlyThreadId]);
}

/* The atomic UPDATE rechecks activity after a concurrent reply releases its row lock. */
function message_lifecycle_expire_due(PDO $pdo, ?int $onlyThreadId = null): int
{
    if ($pdo->inTransaction()) { throw new LogicException('Run enquiry maintenance outside a business transaction.'); }
    message_lifecycle_backfill_activity($pdo, $onlyThreadId);
    $days = message_lifecycle_inactivity_days();
    $scope = $onlyThreadId === null ? '' : ' AND id = ?';
    $stmt = $pdo->prepare("UPDATE contact_messages SET lifecycle_status = 'expired', closed_at = NOW(),
        closed_by_user_id = NULL, closed_by_role = 'system', lifecycle_version = lifecycle_version + 1
        WHERE lifecycle_status = 'open' AND context_type = 'general'
        AND last_activity_at <= DATE_SUB(NOW(), INTERVAL $days DAY)$scope");
    $stmt->execute($onlyThreadId === null ? [] : [$onlyThreadId]);
    return $stmt->rowCount();
}

function message_context_resolve(PDO $pdo, string $type, int $id, ?int $customerId, bool $lock = false): ?array
{
    if ($type === 'general') {
        return $id === 0 ? ['type' => 'general', 'id' => null, 'label' => 'General enquiry',
            'customer_path' => 'account.php?tab=messages', 'admin_path' => 'admin/messages.php'] : null;
    }
    if ($customerId === null || $id <= 0 || !message_read_recipient_valid($pdo, 'customer', $customerId)) { return null; }
    $types = [
        'order' => ['orders', 'order_id', 'user_id', 'Order', "track-order.php?order=$id", "admin/orders.php?view=$id"],
        'custom' => ['custom_wig_requests', 'request_id', 'user_id', 'Custom wig request', "account.php?tab=requests#req-$id", "admin/custom-requests.php#request-$id"],
        'exchange' => ['exchange_requests', 'exchange_id', 'customer_user_id', 'Exchange request', "exchange.php#exchange-$id", "admin/exchanges.php#exchange-$id"],
        'appointment' => ['appointments', 'appointment_id', 'user_id', 'Appointment', "account.php?tab=appointments#appointment-$id", "admin/appointments.php#appointment-$id"],
    ];
    if (!isset($types[$type])) { return null; }
    [$table, $key, $owner, $label, $customerPath, $adminPath] = $types[$type];
    $stmt = $pdo->prepare("SELECT $key FROM $table WHERE $key = ? AND $owner = ?" . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$id, $customerId]);
    if (!$stmt->fetchColumn()) { return null; }
    return ['type' => $type, 'id' => $id, 'label' => "$label #$id", 'customer_path' => $customerPath, 'admin_path' => $adminPath];
}

function message_context_existing(PDO $pdo, string $type, int $id, int $customerId, bool $lock = false): ?array
{
    if ($type === 'general' || !message_context_resolve($pdo, $type, $id, $customerId)) { return null; }
    $stmt = $pdo->prepare('SELECT * FROM contact_messages WHERE user_id = ? AND context_type = ? AND context_id = ? ORDER BY id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$customerId, $type, $id]);
    return $stmt->fetch() ?: null;
}

function message_lifecycle_change(PDO $pdo, int $messageId, int $actorId, string $role, string $action, int $expectedVersion): array
{
    if (!in_array($action, ['resolve', 'reopen'], true) || $expectedVersion < 0) {
        throw new InvalidArgumentException('Please reload the conversation and try again.');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM contact_messages WHERE id = ? FOR UPDATE');
        $stmt->execute([$messageId]);
        $thread = $stmt->fetch();
        if (!$thread || !message_read_allowed($pdo, $thread, $role, $actorId)) {
            throw new OutOfBoundsException('That conversation is not available.');
        }
        $target = $action === 'resolve' ? 'resolved' : 'open';
        if ($thread['lifecycle_status'] === $target) {
            $pdo->commit();
            return $thread;
        }
        if ((int) $thread['lifecycle_version'] !== $expectedVersion) {
            throw new DomainException('This conversation has changed. Refresh it before changing its status.');
        }
        if ($action === 'resolve') {
            $pdo->prepare("UPDATE contact_messages SET lifecycle_status = 'resolved', closed_at = NOW(),
                closed_by_user_id = ?, closed_by_role = ?, lifecycle_version = lifecycle_version + 1 WHERE id = ?")
                ->execute([$actorId, $role, $messageId]);
        } else {
            // Explicit reopening is activity; viewing an archive never extends its lifetime.
            $pdo->prepare("UPDATE contact_messages SET lifecycle_status = 'open', closed_at = NULL,
                closed_by_user_id = NULL, closed_by_role = NULL, last_activity_at = NOW(), lifecycle_version = lifecycle_version + 1 WHERE id = ?")
                ->execute([$messageId]);
        }
        $stmt->execute([$messageId]);
        $updated = $stmt->fetch();
        $pdo->commit();
        return $updated;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $ex;
    }
}
