<?php
/*
 * Admin alerts: new website activity the admin has not acknowledged yet.
 *
 * Kinds: new orders, payments received, appointment requests, exchange requests,
 * custom wig requests and customer messages. An alert stays "unread" until the
 * admin acknowledges it (one at a time, or all at once).
 *
 * How it works: on admin pages, admin_alerts_sync() looks for rows that are newer
 * than the last ones it has already seen (one "high-water mark" per kind) and adds
 * one alert per new row. Because it reads the business tables directly, it never
 * misses activity, no matter which page or code path created it, and nothing in
 * the customer checkout, payment or booking code had to change.
 * When the feature is first installed, the marks start at the newest existing rows,
 * so old history does not flood the admin with alerts.
 */

function admin_alerts_schema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_alerts (
        alert_id int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
        event_key varchar(120) NOT NULL,
        category varchar(20) NOT NULL,
        title varchar(200) NOT NULL,
        detail varchar(400) DEFAULT NULL,
        link varchar(255) NOT NULL,
        occurred_at datetime NOT NULL,
        acknowledged_at datetime DEFAULT NULL,
        acknowledged_by int(11) DEFAULT NULL,
        UNIQUE KEY admin_alert_event (event_key),
        KEY admin_alert_open (acknowledged_at, occurred_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_alert_marks (
        source varchar(30) NOT NULL PRIMARY KEY,
        last_id bigint(20) NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // First install: start after the newest existing rows (no flood of old history).
    foreach (admin_alert_sources() as $source => $def) {
        $pdo->prepare("INSERT IGNORE INTO admin_alert_marks (source, last_id) SELECT ?, COALESCE(MAX({$def['id']}), 0) FROM {$def['table']}")
            ->execute([$source]);
    }
}

/* Labels and icons for each kind of alert. */
function admin_alert_categories(): array
{
    return [
        'order'       => ['New orders', 'Order'],
        'payment'     => ['Payments', 'Payment'],
        'appointment' => ['Appointments', 'Appointment'],
        'exchange'    => ['Exchanges', 'Exchange'],
        'custom'      => ['Custom wigs', 'Custom wig'],
        'message'     => ['Messages', 'Message'],
    ];
}

/*
 * Where each kind of alert comes from. "select" must return: id, title, detail, link, occurred_at
 * for rows with an id above the mark (:after).
 */
function admin_alert_sources(): array
{
    $name = "TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')))";
    return [
        'order' => [
            'table' => 'orders', 'id' => 'order_id', 'category' => 'order',
            'select' => "SELECT o.order_id AS id,
                    CONCAT('New order #', o.order_id) AS title,
                    CONCAT($name, ' · R ', FORMAT(o.total_amount, 2), ' · ', o.delivery_method) AS detail,
                    CONCAT('orders.php?view=', o.order_id) AS link, o.order_date AS occurred_at
                FROM orders o LEFT JOIN users u ON u.user_id = o.user_id WHERE o.order_id > :after",
        ],
        'payment' => [
            'table' => 'order_payment_receipts', 'id' => 'id', 'category' => 'payment',
            'select' => "SELECT r.id AS id,
                    CONCAT('Payment received for order #', r.order_id) AS title,
                    CONCAT('R ', FORMAT(r.amount, 2), ' via ', r.payment_method, ' · ', $name) AS detail,
                    CONCAT('orders.php?view=', r.order_id) AS link, r.received_at AS occurred_at
                FROM order_payment_receipts r JOIN orders o ON o.order_id = r.order_id
                LEFT JOIN users u ON u.user_id = o.user_id WHERE r.id > :after",
        ],
        'appointment' => [
            'table' => 'appointments', 'id' => 'appointment_id', 'category' => 'appointment',
            'select' => "SELECT a.appointment_id AS id,
                    CONCAT('New appointment request: ', a.appointment_type) AS title,
                    CONCAT($name, ' · ', DATE_FORMAT(a.appointment_date, '%a %e %b %Y'), ' at ', TIME_FORMAT(a.start_time, '%H:%i')) AS detail,
                    CONCAT('appointments.php#appointment-', a.appointment_id) AS link, NOW() AS occurred_at
                FROM appointments a LEFT JOIN users u ON u.user_id = a.user_id WHERE a.appointment_id > :after",
        ],
        'exchange' => [
            'table' => 'exchange_requests', 'id' => 'exchange_id', 'category' => 'exchange',
            'select' => "SELECT x.exchange_id AS id,
                    CONCAT('New exchange request for order #', x.order_id) AS title,
                    CONCAT($name, ' · ', COALESCE(x.condition_status, '')) AS detail,
                    CONCAT('exchanges.php#exchange-', x.exchange_id) AS link, x.request_date AS occurred_at
                FROM exchange_requests x LEFT JOIN users u ON u.user_id = x.customer_user_id WHERE x.exchange_id > :after",
        ],
        'custom' => [
            'table' => 'custom_wig_requests', 'id' => 'request_id', 'category' => 'custom',
            'select' => "SELECT c.request_id AS id,
                    CONCAT('New custom wig request #', c.request_id) AS title,
                    CONCAT($name, ' · ', COALESCE(c.preferred_hairstyle, 'Custom wig')) AS detail,
                    'custom-requests.php?show=attention' AS link, c.request_date AS occurred_at
                FROM custom_wig_requests c LEFT JOIN users u ON u.user_id = c.user_id WHERE c.request_id > :after",
        ],
        'message' => [
            'table' => 'contact_messages', 'id' => 'id', 'category' => 'message',
            'select' => "SELECT m.id AS id,
                    CONCAT('New message: ', LEFT(COALESCE(NULLIF(m.subject, ''), 'Enquiry'), 120)) AS title,
                    CONCAT(m.name, ' · ', LEFT(m.message, 140)) AS detail,
                    CONCAT('messages.php?message=', m.id, '#message-', m.id) AS link, m.created_at AS occurred_at
                FROM contact_messages m WHERE m.id > :after",
        ],
        'message_reply' => [
            'table' => 'contact_message_replies', 'id' => 'id', 'category' => 'message',
            'select' => "SELECT r.id AS id,
                    CONCAT('Customer replied: ', LEFT(COALESCE(NULLIF(m.subject, ''), 'Enquiry'), 120)) AS title,
                    CONCAT(m.name, ' · ', LEFT(r.body, 140)) AS detail,
                    CONCAT('messages.php?message=', m.id, '#message-', m.id) AS link, r.created_at AS occurred_at
                FROM contact_message_replies r JOIN contact_messages m ON m.id = r.message_id
                WHERE r.id > :after AND r.sender_role = 'customer'",
        ],
    ];
}

/* Turn new activity into alerts. Cheap: one indexed query per kind, at most once per request. */
function admin_alerts_sync(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        foreach (admin_alert_sources() as $source => $def) {
            $pdo->beginTransaction();
            $mark = $pdo->prepare('SELECT last_id FROM admin_alert_marks WHERE source = ? FOR UPDATE');
            $mark->execute([$source]);
            $after = $mark->fetchColumn();
            if ($after === false) {
                $pdo->rollBack();
                continue;
            }
            $rows = $pdo->prepare($def['select'] . ' ORDER BY id LIMIT 200');
            $rows->execute(['after' => (int) $after]);
            $last = (int) $after;
            $insert = $pdo->prepare('INSERT IGNORE INTO admin_alerts (event_key, category, title, detail, link, occurred_at) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $insert->execute([
                    $source . ':' . $row['id'], $def['category'],
                    mb_substr((string) $row['title'], 0, 200), mb_substr(trim((string) $row['detail'], " ·"), 0, 400),
                    $row['link'], $row['occurred_at'] ?: date('Y-m-d H:i:s'),
                ]);
                $last = max($last, (int) $row['id']);
            }
            if ($last !== (int) $after) {
                $pdo->prepare('UPDATE admin_alert_marks SET last_id = ? WHERE source = ?')->execute([$last, $source]);
            }
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Admin alerts sync failed: ' . $e->getMessage());
    }
}

/* Unacknowledged alerts per category, plus "all". */
function admin_alert_counts(PDO $pdo): array
{
    $counts = array_fill_keys(array_keys(admin_alert_categories()), 0);
    try {
        foreach ($pdo->query('SELECT category, COUNT(*) AS n FROM admin_alerts WHERE acknowledged_at IS NULL GROUP BY category') as $row) {
            $counts[$row['category']] = (int) $row['n'];
        }
    } catch (Throwable $e) {
        // table not created yet
    }
    $counts['all'] = array_sum($counts);
    return $counts;
}

function admin_alert_list(PDO $pdo, bool $acknowledged = false, string $category = '', int $limit = 100): array
{
    $where = $acknowledged ? 'acknowledged_at IS NOT NULL' : 'acknowledged_at IS NULL';
    $params = [];
    if (isset(admin_alert_categories()[$category])) {
        $where .= ' AND category = ?';
        $params[] = $category;
    }
    $order = $acknowledged ? 'acknowledged_at DESC' : 'occurred_at DESC, alert_id DESC';
    $stmt = $pdo->prepare("SELECT * FROM admin_alerts WHERE $where ORDER BY $order LIMIT " . max(1, min(500, $limit)));
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function admin_alert_acknowledge(PDO $pdo, int $alertId, int $adminId): bool
{
    $stmt = $pdo->prepare('UPDATE admin_alerts SET acknowledged_at = NOW(), acknowledged_by = ? WHERE alert_id = ? AND acknowledged_at IS NULL');
    $stmt->execute([$adminId, $alertId]);
    return $stmt->rowCount() > 0;
}

function admin_alert_acknowledge_all(PDO $pdo, int $adminId, string $category = ''): int
{
    $sql = 'UPDATE admin_alerts SET acknowledged_at = NOW(), acknowledged_by = ? WHERE acknowledged_at IS NULL';
    $params = [$adminId];
    if (isset(admin_alert_categories()[$category])) {
        $sql .= ' AND category = ?';
        $params[] = $category;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}

/* "5 min ago", "Yesterday, 14:05", "3 Nov, 09:10" in South African time. */
function admin_alert_when(?string $dbTime): string
{
    $at = sa_from_db($dbTime);
    if (!$at) {
        return '';
    }
    $seconds = sa_now()->getTimestamp() - $at->getTimestamp();
    if ($seconds < 60) { return 'Just now'; }
    if ($seconds < 3600) { return intdiv($seconds, 60) . ' min ago'; }
    if ($at->format('Y-m-d') === sa_today()) { return 'Today, ' . $at->format('H:i'); }
    if ($at->format('Y-m-d') === sa_now()->modify('-1 day')->format('Y-m-d')) { return 'Yesterday, ' . $at->format('H:i'); }
    return $at->format('j M Y, H:i');
}
