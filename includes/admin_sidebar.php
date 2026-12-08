<?php
/* Shared navigation and presentation assets for the admin portal. */
$currentPage = basename($_SERVER['PHP_SELF']);
$activeAdminPage = $currentPage === 'product-photos.php' ? 'products.php' : $currentPage;
require_once __DIR__ . '/messages.php';
require_once __DIR__ . '/images.php';
require_once __DIR__ . '/admin_alerts.php';
// New activity becomes an unread notification until the admin acknowledges it.
admin_alerts_sync($pdo);
$adminAlertCount = (int) admin_alert_counts($pdo)['all'];
$adminLogoPath = brand_logo_path();
$adminUnreadState = message_unread_state($pdo, 'admin', (int) admin_id());
$adminUnreadCount = (int) $adminUnreadState['unread'];
$adminDisplayName = trim((string) ($adminCheck['first_name'] ?? $_SESSION['admin_name'] ?? 'Admin')) ?: 'Admin';
$adminAssetUrl = static function (string $path): string {
    $file = __DIR__ . '/../' . $path;
    return url($path) . '?v=' . (is_file($file) ? (string) filemtime($file) : '1');
};
$adminMenuGroups = [
    'Overview' => ['dashboard.php' => ['Dashboard', 'dashboard'], 'notifications.php' => ['Notifications', 'alerts']],
    'Manage' => [
        'orders.php' => ['Orders', 'orders'],
        'messages.php' => ['Messages', 'messages'],
        'appointments.php' => ['Appointments', 'appointments'],
        'custom-requests.php' => ['Custom wigs', 'custom'],
        'exchanges.php' => ['Exchanges', 'exchanges'],
    ],
    'Shop' => [
        'products.php' => ['Products', 'products'],
        'categories.php' => ['Categories', 'categories'],
        'inventory.php' => ['Inventory', 'inventory'],
        'promotions.php' => ['Promotions', 'promotions'],
        'gallery.php' => ['Gallery', 'gallery'],
    ],
    'Business' => [
        'customers.php' => ['Customers', 'customers'],
        'reports.php' => ['Reports', 'reports'],
    ],
];
$adminNavIcons = [
    'alerts' => '<path d="M6 16V11a6 6 0 0 1 12 0v5l2 2H4zM10 20a2 2 0 0 0 4 0"/>',
    'dashboard' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
    'orders' => '<path d="M7 3h10l3 5v13H4V8zM4 8h16M9 12h6M9 16h6"/>',
    'messages' => '<path d="M21 15a3 3 0 0 1-3 3H8l-5 3V6a3 3 0 0 1 3-3h12a3 3 0 0 1 3 3zM7 8h10M7 12h7"/>',
    'appointments' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4M17 3v4M3 11h18M8 15h2M14 15h2"/>',
    'custom' => '<path d="m12 3 2.5 6.5L21 12l-6.5 2.5L12 21l-2.5-6.5L3 12l6.5-2.5z"/>',
    'exchanges' => '<path d="M4 7h15l-4-4M20 17H5l4 4M20 7v5M4 17v-5"/>',
    'products' => '<path d="m12 3 9 5-9 5-9-5zM3 8v10l9 4 9-4V8M12 13v9M7 5l9 5"/>',
    'categories' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 17.5h7M17.5 14v7"/>',
    'inventory' => '<path d="M4 3h16v18H4zM4 9h16M4 15h16M9 6h6M9 12h6M9 18h6"/>',
    'promotions' => '<path d="M3 3h8l10 10-8 8L3 11z"/><circle cx="7.5" cy="7.5" r="1"/>',
    'gallery' => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8" cy="8" r="1.5"/><path d="m3 17 5-5 4 4 4-7 5 8"/>',
    'customers' => '<circle cx="9" cy="7" r="4"/><path d="M2 21v-3a7 7 0 0 1 14 0v3M16 3a4 4 0 0 1 0 8M22 21v-3a7 7 0 0 0-4-6"/>',
    'reports' => '<path d="M3 3v18h18M8 16V9M13 16V5M18 16v-5"/>',
];
?>
<link rel="stylesheet" href="<?= e($adminAssetUrl('css/admin-portal.css')) ?>">
<link rel="stylesheet" href="<?= e($adminAssetUrl('css/admin-navigation.css')) ?>">
<link rel="stylesheet" href="<?= e($adminAssetUrl('css/message-unread.css')) ?>">
<link rel="stylesheet" href="<?= e($adminAssetUrl('css/admin-alerts.css')) ?>">
<script src="<?= e($adminAssetUrl('js/admin-portal.js')) ?>" defer></script>
<script src="<?= e($adminAssetUrl('js/message-unread.js')) ?>" defer></script>
<aside class="sidebar bbl-admin-sidebar" aria-label="Admin navigation" data-message-endpoint="<?= e(url('api/message-unread.php?role=admin')) ?>" data-message-csrf="<?= e(csrf_token()) ?>">
    <a class="admin-skip-link" href="<?= $currentPage === 'dashboard.php' ? '#admin-main' : '#admin-content' ?>">Skip to content</a>
    <a class="admin-brand" href="dashboard.php" aria-label="Beautified by Lelo admin dashboard">
        <?php if ($adminLogoPath): ?><img src="<?= e(brand_logo_url()) ?>" alt="Beautified by Lelo" <?= image_size_attributes($adminLogoPath) ?>><?php else: ?><span>Beautified by Lelo</span><?php endif; ?>
        <span>ADMIN PORTAL</span>
    </a>
    <details class="bbl-admin-menu" open>
        <summary><span>Menu</span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg></summary>
        <div class="admin-menu-content">
            <nav class="nav" aria-label="Admin sections">
                <?php foreach ($adminMenuGroups as $groupLabel => $items): ?>
                    <div class="admin-nav-group">
                        <p class="admin-nav-label"><?= e($groupLabel) ?></p>
                        <?php foreach ($items as $file => [$label, $icon]): ?>
                            <a href="<?= e($file) ?>" class="<?= $activeAdminPage === $file ? 'active' : '' ?>"<?= $activeAdminPage === $file ? ' aria-current="page"' : '' ?>>
                                <svg viewBox="0 0 24 24" aria-hidden="true"><?= $adminNavIcons[$icon] ?></svg><span><?= e($label) ?></span>
                                <?php if ($file === 'notifications.php' && $adminAlertCount): ?><span class="admin-alert-badge" aria-label="<?= $adminAlertCount ?> unread"><?= $adminAlertCount > 99 ? '99+' : $adminAlertCount ?></span><?php endif; ?>
                                <?php if ($file === 'messages.php'): ?><span class="message-unread-badge" data-message-unread<?= $adminUnreadCount ? '' : ' hidden' ?>><?= $adminUnreadCount ?></span><?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </nav>
            <div class="admin-nav-footer">
                <div class="admin-profile"><span class="admin-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($adminDisplayName, 0, 1))) ?></span><div><strong><?= e($adminDisplayName) ?></strong><span>Store administrator</span></div></div>
                <a href="account.php"<?= $activeAdminPage === 'account.php' ? ' class="active" aria-current="page"' : '' ?>>My login</a>
                <a href="<?= e(url('index.php')) ?>">View shop <span aria-hidden="true">↗</span></a>
                <a href="logout.php">Log out</a>
            </div>
        </div>
    </details>
</aside>
