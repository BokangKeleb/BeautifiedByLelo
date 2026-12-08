<?php
/* Read-only work queues used by the admin overview and its list filters. */
require_once __DIR__ . '/messages.php';

function admin_order_payment_pending(array $order): bool
{
    return ($order['status'] ?? '') !== 'Cancelled'
        && ($order['payment_status'] ?? 'Pending') === 'Pending';
}

function admin_work_queue_counts(PDO $pdo): array
{
    $row = $pdo->query("SELECT
        (SELECT COUNT(*) FROM orders o LEFT JOIN payments p ON p.order_id = o.order_id
            WHERE o.status <> 'Cancelled' AND (p.payment_status = 'Pending' OR p.payment_id IS NULL)) AS payments,
        (SELECT COUNT(*) FROM custom_wig_requests WHERE status IN ('Pending', 'Reviewing')) AS custom,
        (SELECT COUNT(*) FROM exchange_requests WHERE status = 'Pending') AS exchanges")->fetch();
    return [
        'payments' => (int) $row['payments'],
        'messages' => (int) message_unread_state($pdo, 'admin', (int) admin_id())['unread'],
        'custom' => (int) $row['custom'],
        'exchanges' => (int) $row['exchanges'],
    ];
}
