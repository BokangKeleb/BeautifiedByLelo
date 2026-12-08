<?php
/*
 * Admin notifications: new orders, payments, appointment requests, exchange
 * requests, custom wig requests and customer messages. Each stays unread until
 * the admin acknowledges it here (or opens it with "Open", which acknowledges it).
 */
require_once '../includes/admin_auth.php';
require_once '../includes/admin_alerts.php';

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

$categories = admin_alert_categories();
$category = isset($categories[$_GET['type'] ?? '']) ? $_GET['type'] : '';
$history = ($_GET['view'] ?? '') === 'history';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {           // CSRF is checked by admin_auth.php
    $action = $_POST['action'] ?? '';
    $alertId = (int) ($_POST['alert_id'] ?? 0);
    $postedType = isset($categories[$_POST['type'] ?? '']) ? $_POST['type'] : '';
    $back = ($_POST['return'] ?? '') === 'dashboard'
        ? 'dashboard.php'
        : 'notifications.php' . ($postedType !== '' ? '?type=' . urlencode($postedType) : '');

    if ($action === 'open' && $alertId > 0) {
        $stmt = $pdo->prepare('SELECT link FROM admin_alerts WHERE alert_id = ?');
        $stmt->execute([$alertId]);
        $link = (string) $stmt->fetchColumn();
        admin_alert_acknowledge($pdo, $alertId, (int) admin_id());
        // Only ever redirect to one of our own admin pages.
        if (preg_match('/^[a-z-]+\.php(\?[A-Za-z0-9=&%_.\-]*)?(#[A-Za-z0-9_\-]*)?$/', $link)) {
            header('Location: ' . $link);
            exit;
        }
    } elseif ($action === 'ack' && $alertId > 0) {
        if (admin_alert_acknowledge($pdo, $alertId, (int) admin_id())) {
            flash('success', 'Notification acknowledged.');
        }
    } elseif ($action === 'ack_all') {
        $n = admin_alert_acknowledge_all($pdo, (int) admin_id(), $postedType);
        flash('success', $n === 1 ? '1 notification acknowledged.' : "$n notifications acknowledged.");
    }
    header('Location: ' . $back);
    exit;
}

admin_alerts_sync($pdo);
$counts = admin_alert_counts($pdo);
$alerts = admin_alert_list($pdo, $history, $category, $history ? 100 : 300);
$flashes = flash_take();

$icons = [
    'order'       => '<path d="M7 3h10l3 5v13H4V8zM4 8h16M9 12h6M9 16h6"/>',
    'payment'     => '<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h3"/>',
    'appointment' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4M17 3v4M3 11h18"/>',
    'exchange'    => '<path d="M4 7h15l-4-4M20 17H5l4 4"/>',
    'custom'      => '<path d="m12 3 2.5 6.5L21 12l-6.5 2.5L12 21l-2.5-6.5L3 12l6.5-2.5z"/>',
    'message'     => '<path d="M21 15a3 3 0 0 1-3 3H8l-5 3V6a3 3 0 0 1 3-3h12a3 3 0 0 1 3 3zM7 8h10M7 12h7"/>',
];
$filterUrl = static function (string $type) use ($history): string {
    $q = array_filter(['type' => $type, 'view' => $history ? 'history' : '']);
    return 'notifications.php' . ($q ? '?' . http_build_query($q) : '');
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications | Beautified By Lelo</title>
    <?php include __DIR__ . '/../includes/favicon.php'; ?>
</head>
<body class="bbl-admin">
<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>
<main class="main admin-alerts-page" id="admin-content">
    <header class="admin-dashboard-heading">
        <div>
            <p class="admin-eyebrow">Beautified by Lelo / Admin</p>
            <h1>Notifications</h1>
            <p>New activity stays here until you acknowledge it.</p>
        </div>
        <?php if (!$history && $counts[$category ?: 'all'] > 0): ?>
            <form method="POST" class="admin-heading-meta">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="ack_all">
                <input type="hidden" name="type" value="<?= h($category) ?>">
                <button type="submit" class="btn btn-black">Acknowledge all<?= $category ? ' ' . h(strtolower($categories[$category][0])) : '' ?></button>
            </form>
        <?php endif; ?>
    </header>

    <?php foreach ($flashes as $f): ?>
        <p class="admin-alert-flash admin-alert-flash-<?= h($f['type']) ?>"><?= h($f['message']) ?></p>
    <?php endforeach; ?>

    <nav class="admin-alert-tabs" aria-label="Notification views">
        <a href="notifications.php<?= $category ? '?type=' . h($category) : '' ?>" class="<?= $history ? '' : 'is-active' ?>">Unread <span><?= (int) $counts['all'] ?></span></a>
        <a href="notifications.php?view=history<?= $category ? '&amp;type=' . h($category) : '' ?>" class="<?= $history ? 'is-active' : '' ?>">Acknowledged</a>
    </nav>

    <nav class="admin-alert-chips" aria-label="Filter by type">
        <a href="<?= h($filterUrl('')) ?>" class="<?= $category === '' ? 'is-active' : '' ?>">All<?php if (!$history): ?> <span><?= (int) $counts['all'] ?></span><?php endif; ?></a>
        <?php foreach ($categories as $key => [$label]): ?>
            <a href="<?= h($filterUrl($key)) ?>" class="<?= $category === $key ? 'is-active' : '' ?>"><?= h($label) ?><?php if (!$history && $counts[$key]): ?> <span><?= (int) $counts[$key] ?></span><?php endif; ?></a>
        <?php endforeach; ?>
    </nav>

    <?php if (!$alerts): ?>
        <div class="admin-alert-empty">
            <strong><?= $history ? 'No acknowledged notifications yet' : 'You are all caught up' ?></strong>
            <p><?= $history ? 'Notifications you acknowledge are kept here.' : 'New orders, payments, bookings, exchanges, custom requests and messages will appear here.' ?></p>
        </div>
    <?php else: ?>
        <ul class="admin-alert-list">
            <?php foreach ($alerts as $a): ?>
                <li class="admin-alert-item<?= $history ? ' is-read' : '' ?>" data-alert-category="<?= h($a['category']) ?>">
                    <span class="admin-alert-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><?= $icons[$a['category']] ?? $icons['order'] ?></svg></span>
                    <div class="admin-alert-body">
                        <p class="admin-alert-meta"><span class="admin-alert-type"><?= h($categories[$a['category']][1] ?? 'Update') ?></span>
                            <time datetime="<?= h(sa_from_db($a['occurred_at'])?->format(DATE_ATOM) ?? '') ?>"><?= h(admin_alert_when($a['occurred_at'])) ?></time>
                            <?php if ($history): ?><span>· acknowledged <?= h(admin_alert_when($a['acknowledged_at'])) ?></span><?php endif; ?></p>
                        <strong class="admin-alert-title"><?= h($a['title']) ?></strong>
                        <?php if ($a['detail']): ?><p class="admin-alert-detail"><?= h($a['detail']) ?></p><?php endif; ?>
                    </div>
                    <div class="admin-alert-actions">
                        <form method="POST">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="open">
                            <input type="hidden" name="alert_id" value="<?= (int) $a['alert_id'] ?>">
                            <input type="hidden" name="type" value="<?= h($category) ?>">
                            <button type="submit" class="btn">Open</button>
                        </form>
                        <?php if (!$history): ?>
                            <form method="POST">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="ack">
                                <input type="hidden" name="alert_id" value="<?= (int) $a['alert_id'] ?>">
                                <input type="hidden" name="type" value="<?= h($category) ?>">
                                <button type="submit" class="btn btn-black">Acknowledge</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</main>
</body>
</html>
