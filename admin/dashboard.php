<?php
require_once '../includes/admin_auth.php';
require_once '../includes/reports.php';
require_once '../includes/admin_portal.php';
require_once '../includes/admin_alerts.php';

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function r0($v) { return 'R ' . number_format((float) $v, 0, '.', ','); }

$today = new DateTimeImmutable('today');
$todayStr = $today->format('Y-m-d');
$d30 = $today->modify('-29 days')->format('Y-m-d');
$monthStart = $today->modify('first day of this month')->format('Y-m-d');
$prevStart = $today->modify('first day of last month')->format('Y-m-d');
$prevEnd = $today->modify('last day of last month')->format('Y-m-d');
$queues = admin_work_queue_counts($pdo);
admin_alerts_sync($pdo);
$alertCount = (int) admin_alert_counts($pdo)['all'];
$latestAlerts = admin_alert_list($pdo, false, '', 5);
$alertLabels = admin_alert_categories();
$queueCards = [
    'payments' => ['Pending payments', 'Check orders awaiting payment confirmation.', 'Review payments', 'orders.php?payment=pending'],
    'messages' => ['Unread messages', 'Open customer conversations and send a reply.', 'Open inbox', 'messages.php?show=unread'],
    'custom' => ['Custom wig requests', 'Review new requests and prepare quotations.', 'Review requests', 'custom-requests.php?show=attention'],
    'exchanges' => ['Exchange requests', 'Review requests awaiting your decision.', 'Review exchanges', 'exchanges.php?status=Pending'],
];
$all = report_summary($pdo, '2000-01-01', $todayStr);
$thirty = report_summary($pdo, $d30, $todayStr);
$thisMonth = report_summary($pdo, $monthStart, $todayStr);
$lastMonth = report_summary($pdo, $prevStart, $prevEnd);
[$labels, $values] = report_series($pdo, $today->modify('-13 days')->format('Y-m-d'), $todayStr);
$attention = array_filter(report_attention($pdo), static fn(array $item): bool => in_array($item[2], ['orders.php', 'appointments.php'], true));
$recent = report_recent_orders($pdo, 8);
$top = report_top_products($pdo, $d30, $todayStr, 5);
$low = report_low_stock($pdo, 6);
$statusCounts = report_orders_by_status($pdo, '2000-01-01', $todayStr);
$upcoming = $pdo->prepare("SELECT a.appointment_id, a.appointment_type, a.appointment_date, TIME_FORMAT(a.start_time, '%H:%i') AS t,
    a.status, u.first_name, u.last_name FROM appointments a JOIN users u ON u.user_id = a.user_id
    WHERE a.appointment_date >= ? AND a.status IN ('Pending', 'Confirmed')
    ORDER BY a.appointment_date, a.start_time LIMIT 5");
$upcoming->execute([sa_today()]);   // South African date, not the database server's
$upcoming = $upcoming->fetchAll();
$totals = $pdo->query("SELECT
    (SELECT COUNT(*) FROM products WHERE name <> 'Custom wig (made to order)') AS products,
    (SELECT COUNT(*) FROM orders) AS orders,
    (SELECT COUNT(*) FROM appointments) AS appointments,
    (SELECT COUNT(*) FROM exchange_requests) AS exchanges,
    (SELECT COUNT(*) FROM customers) AS customers")->fetch();
$change = $lastMonth['revenue'] > 0
    ? round(100 * ($thisMonth['revenue'] - $lastMonth['revenue']) / $lastMonth['revenue']) : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Studio overview | Beautified By Lelo</title>
    <?php include __DIR__ . '/../includes/favicon.php'; ?>
</head>
<body class="bbl-admin">
<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>
<main class="main admin-dashboard" id="admin-main">
    <header class="admin-dashboard-heading">
        <div>
            <p class="admin-eyebrow">Beautified by Lelo / Admin</p>
            <h1>Studio overview</h1>
            <p>Welcome back, <?= h($_SESSION['admin_name'] ?? 'Lelo') ?>. Here is what needs your attention.</p>
        </div>
        <div class="admin-heading-meta">
            <time datetime="<?= h($todayStr) ?>"><?= h($today->format('l, j F Y')) ?></time>
            <a class="btn" href="reports.php">View reports <span aria-hidden="true">&#8599;</span></a>
        </div>
    </header>

    <section class="admin-alert-panel" aria-labelledby="alerts-heading">
        <div class="admin-section-heading"><h2 id="alerts-heading">New notifications<?= $alertCount ? ' (' . $alertCount . ')' : '' ?></h2><a href="notifications.php">View all <span aria-hidden="true">&#8594;</span></a></div>
        <?php if (!$latestAlerts): ?>
            <p class="empty">You are all caught up. New orders, payments, bookings, exchanges, custom requests and messages will appear here.</p>
        <?php else: ?>
            <ul class="admin-alert-list">
                <?php foreach ($latestAlerts as $a): ?>
                    <li class="admin-alert-item">
                        <div class="admin-alert-body">
                            <p class="admin-alert-meta"><span class="admin-alert-type"><?= h($alertLabels[$a['category']][1] ?? 'Update') ?></span><span><?= h(admin_alert_when($a['occurred_at'])) ?></span></p>
                            <strong class="admin-alert-title"><?= h($a['title']) ?></strong>
                            <?php if ($a['detail']): ?><p class="admin-alert-detail"><?= h($a['detail']) ?></p><?php endif; ?>
                        </div>
                        <div class="admin-alert-actions">
                            <form method="POST" action="notifications.php"><?= csrf_field() ?><input type="hidden" name="action" value="open"><input type="hidden" name="alert_id" value="<?= (int) $a['alert_id'] ?>"><button type="submit" class="btn">Open</button></form>
                            <form method="POST" action="notifications.php"><?= csrf_field() ?><input type="hidden" name="action" value="ack"><input type="hidden" name="return" value="dashboard"><input type="hidden" name="alert_id" value="<?= (int) $a['alert_id'] ?>"><button type="submit" class="btn btn-black">Acknowledge</button></form>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section aria-labelledby="work-queues-heading">
        <div class="admin-section-heading"><h2 id="work-queues-heading">Needs your attention</h2><p>Go straight to the work that matters.</p></div>
        <div class="admin-queue-grid">
            <?php foreach ($queueCards as $key => [$label, $description, $action, $href]): ?>
                <a class="admin-queue-card<?= $queues[$key] > 0 ? ' has-work' : '' ?>" href="<?= h($href) ?>" data-admin-queue="<?= h($key) ?>">
                    <span class="admin-queue-label"><?= h($label) ?></span>
                    <strong class="admin-queue-count" data-admin-queue-count="<?= h($key) ?>"<?= $key === 'messages' ? ' data-message-total' : '' ?>><?= $queues[$key] ?></strong>
                    <span class="admin-queue-description"><?= h($description) ?></span>
                    <span class="admin-queue-link"><?= h($action) ?> <span aria-hidden="true">&#8594;</span></span>
                </a>
            <?php endforeach; ?>
        </div>
    </section>

    <nav class="admin-quick-actions" aria-label="Quick actions">
        <span>Quick actions</span>
        <a class="btn btn-black" href="products.php#add-product">Add a product</a>
        <a class="btn" href="inventory.php">Update stock</a>
        <a class="btn" href="appointments.php">Manage appointments</a>
        <a class="btn" href="promotions.php">Manage promotions</a>
    </nav>

    <section aria-labelledby="sales-summary-heading">
        <div class="admin-section-heading"><h2 id="sales-summary-heading">Business at a glance</h2><a href="reports.php">Full reports <span aria-hidden="true">&#8594;</span></a></div>
        <div class="admin-metric-grid">
            <div class="admin-metric"><h3>Revenue this month</h3><strong><?= r0($thisMonth['revenue']) ?></strong>
                <p><?php if ($change === null): ?>No sales last month to compare<?php else: ?><span class="<?= $change >= 0 ? 'up' : 'down' ?>"><?= $change >= 0 ? '+' : '' ?><?= $change ?>%</span> vs last month (<?= r0($lastMonth['revenue']) ?>)<?php endif; ?></p></div>
            <div class="admin-metric"><h3>Revenue, last 30 days</h3><strong><?= r0($thirty['revenue']) ?></strong><p><?= (int) $thirty['paid_orders'] ?> paid orders &middot; average <?= r0($thirty['avg_order']) ?></p></div>
            <div class="admin-metric"><h3>Revenue, all time</h3><strong><?= r0($all['revenue']) ?></strong><p><?= (int) $all['paid_orders'] ?> paid orders &middot; <?= (int) $all['units'] ?> wigs sold</p></div>
            <a class="admin-metric" href="customers.php"><h3>Customers</h3><strong><?= (int) $totals['customers'] ?></strong><p><?= (int) $thirty['new_customers'] ?> new in the last 30 days</p></a>
        </div>
    </section>

    <div class="admin-dashboard-grid">
        <section class="panel admin-recent-orders">
            <div class="admin-section-heading"><h2>Recent orders</h2><a href="orders.php">View all</a></div>
            <?php if (!$recent): ?><p class="empty">No orders yet. New orders will appear here.</p><?php else: ?>
                <div class="table-wrap"><table><caption class="admin-visually-hidden">Eight most recent orders</caption><thead><tr><th scope="col">Order</th><th scope="col">Customer</th><th scope="col">Status</th><th scope="col">Payment</th><th scope="col" class="num">Total</th></tr></thead><tbody>
                <?php foreach ($recent as $o): ?>
                    <tr><td><a class="admin-detail-link" href="orders.php?view=<?= (int) $o['order_id'] ?>">#<?= (int) $o['order_id'] ?> <span aria-hidden="true">&#8599;</span></a></td><td><?= h($o['first_name'] . ' ' . $o['last_name']) ?></td><td><span class="status" data-status="<?= h($o['status']) ?>"><?= h($o['status']) ?></span></td><td><span class="status" data-status="<?= h($o['payment_status'] ?? 'Pending') ?>"><?= h($o['payment_status'] ?? 'Pending') ?></span></td><td class="num"><?= r0($o['total_amount']) ?></td></tr>
                <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </section>

        <section class="panel">
            <div class="admin-section-heading"><h2>Upcoming appointments</h2><a href="appointments.php">Manage</a></div>
            <?php if (!$upcoming): ?><p class="empty">No upcoming appointments.</p><?php else: ?>
                <ul class="admin-appointment-list">
                <?php foreach ($upcoming as $a): ?>
                    <li><time datetime="<?= h($a['appointment_date']) ?>"><?= h(date('d', strtotime($a['appointment_date']))) ?><span><?= h(date('M', strtotime($a['appointment_date']))) ?></span></time><div><a class="admin-detail-link" href="appointments.php#appointment-<?= (int) $a['appointment_id'] ?>"><?= h($a['first_name'] . ' ' . $a['last_name']) ?></a><p><?= h($a['appointment_type']) ?> &middot; <?= h($a['t']) ?></p><span class="status" data-status="<?= h($a['status']) ?>"><?= h($a['status']) ?></span></div></li>
                <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="panel admin-revenue-chart">
            <div class="admin-section-heading"><h2>Revenue over the last 14 days</h2><a href="reports.php">View reports</a></div>
            <?php if (array_sum($values) > 0): ?><?= report_bar_svg($labels, $values, 'Revenue, last 14 days') ?><?php else: ?><p class="empty">No paid orders in the last 14 days.</p><?php endif; ?>
        </section>

        <section class="panel">
            <div class="admin-section-heading"><h2>Order &amp; appointment tasks</h2></div>
            <ul class="todo">
                <?php foreach ($attention as [$name, $n, $page]): ?><li><a href="<?= h($page) ?>"><?= h($name) ?></a><span class="badge"><?= (int) $n ?></span></li><?php endforeach; ?>
            </ul>
        </section>

        <section class="panel">
            <div class="admin-section-heading"><h2>Low stock</h2><a href="inventory.php">Update stock</a></div>
            <?php if (!$low): ?><p class="empty">Everything is well stocked.</p><?php else: ?>
                <div class="table-wrap"><table><thead><tr><th scope="col">Wig</th><th scope="col">Length</th><th scope="col" class="num">In stock</th></tr></thead><tbody>
                <?php foreach ($low as $l): ?><tr><td><?= h($l['name']) ?></td><td><?= h($l['length']) ?></td><td class="num <?= (int) $l['quantity'] === 0 ? 'low' : '' ?>"><?= (int) $l['quantity'] ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </section>

        <section class="panel">
            <div class="admin-section-heading"><h2>Best sellers, last 30 days</h2></div>
            <?php if (!$top): ?><p class="empty">No sales in the last 30 days.</p><?php else: ?>
                <div class="table-wrap"><table><thead><tr><th scope="col">Wig</th><th scope="col" class="num">Units</th><th scope="col" class="num">Sales</th></tr></thead><tbody>
                <?php foreach ($top as $t): ?><tr><td><?= h($t['name']) ?></td><td class="num"><?= (int) $t['units'] ?></td><td class="num"><?= r0($t['revenue']) ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </section>

        <section class="panel">
            <div class="admin-section-heading"><h2>Orders by status</h2><a href="orders.php">Manage</a></div>
            <?php if (!$statusCounts): ?><p class="empty">No orders yet.</p><?php else: ?>
                <ul class="todo">
                <?php foreach ($statusCounts as $s): ?><li><a href="orders.php?status=<?= urlencode($s['status']) ?>"><?= h($s['status']) ?></a><span class="badge"><?= (int) $s['n'] ?></span></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>

    <section class="panel admin-store-totals" aria-labelledby="store-totals-heading">
        <div class="admin-section-heading"><h2 id="store-totals-heading">Store totals</h2></div>
        <dl>
            <?php foreach (['products' => ['Products', 'products.php'], 'orders' => ['Orders', 'orders.php'], 'appointments' => ['Appointments', 'appointments.php'], 'exchanges' => ['Exchange requests', 'exchanges.php']] as $key => [$label, $href]): ?><div><dt><a href="<?= h($href) ?>"><?= h($label) ?></a></dt><dd><?= (int) $totals[$key] ?></dd></div><?php endforeach; ?>
        </dl>
    </section>
</main>
</body>
</html>
