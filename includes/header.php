<?php
/* Shared customer header: approved Figma layout with the existing PHP routes. */
require_once __DIR__ . "/shop.php";
require_once __DIR__ . "/search.php";
require_once __DIR__ . "/promo_ui.php";

$siteName = "Beautified by Lelo";
$headerLogoPath = brand_logo_path();
$fullTitle = isset($pageTitle) ? $pageTitle . " | " . $siteName : $siteName;
$isLoggedIn = customer_id() !== null;
$headerMessageUnread = 0;
if ($isLoggedIn) {
    require_once __DIR__ . '/messages.php';
    $headerMessageUnread = (int) message_unread_state($pdo, 'customer', (int) customer_id())['unread'];
}
$currentPage = basename($_SERVER["SCRIPT_NAME"] ?? "");
$headerSearch = product_search_query($_GET["q"] ?? "");
$headerCartCount = cart_count($pdo);
$accountUrl = $isLoggedIn ? "account.php" : "login.php?next=account.php";
$navLinks = [
    "index.php" => "Home",
    "products.php" => "Shop",
    "customise.php" => "Custom wig",
    "appointments.php" => "Book appointment",
    "gallery.php" => "Gallery",
    "about.php" => "About",
];
$isAdmin = function_exists("admin_id") && admin_id() !== null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($fullTitle) ?></title>
    <?php include __DIR__ . "/favicon.php"; ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(url("css/style.css") . "?v=" . (int) @filemtime(__DIR__ . "/../css/style.css")) ?>">
    <?php foreach (($pageStyles ?? []) as $style): ?>
        <link rel="stylesheet" href="<?= e(url($style) . "?v=" . (int) @filemtime(__DIR__ . "/../" . $style)) ?>">
    <?php endforeach; ?>
    <!-- Scoped rules keep the existing page designs unchanged. -->
    <link rel="stylesheet" href="<?= e(url("css/site-chrome.css")) ?>">
    <link rel="stylesheet" href="<?= e(url("css/faq-assistant.css") . "?v=" . (int) @filemtime(__DIR__ . "/../css/faq-assistant.css")) ?>">
    <script src="<?= e(url("js/site-chrome.js") . "?v=" . (int) @filemtime(__DIR__ . "/../js/site-chrome.js")) ?>" defer></script>
    <script src="<?= e(url("js/promos.js") . "?v=" . (int) @filemtime(__DIR__ . "/../js/promos.js")) ?>" defer></script>
    <?php if ($isLoggedIn): ?>
        <link rel="stylesheet" href="<?= e(url('css/message-unread.css') . '?v=' . (int) @filemtime(__DIR__ . '/../css/message-unread.css')) ?>">
        <script src="<?= e(url('js/message-unread.js') . '?v=' . (int) @filemtime(__DIR__ . '/../js/message-unread.js')) ?>" defer></script>
    <?php endif; ?>
</head>
<body class="bbl-shell" id="top">
    <?= $currentPage === "pay.php" ? "" : promo_announcement_bar($pdo) ?>
    <header class="bbl-header">
        <div class="bbl-header-main">
            <!-- Native details keeps the menu usable without JavaScript. -->
            <details class="bbl-mobile-menu" data-bbl-menu>
                <summary aria-label="Main menu"><span aria-hidden="true">☰</span></summary>
                <nav class="bbl-menu-panel" aria-label="Mobile navigation">
                    <?php foreach ($navLinks as $file => $text): ?>
                        <a href="<?= e(url($file)) ?>" <?= $currentPage === $file ? 'aria-current="page"' : "" ?>><?= e($text) ?></a>
                    <?php endforeach; ?>
                    <a href="<?= e(url("contact.php")) ?>" <?= $currentPage === "contact.php" ? 'aria-current="page"' : "" ?>>Contact</a>
                    <?php if ($isAdmin): ?><a href="<?= e(url("admin/dashboard.php")) ?>">Admin</a><?php endif; ?>
                </nav>
            </details>

            <a href="<?= e(url("index.php")) ?>" class="bbl-logo-link" aria-label="Beautified by Lelo home">
                <?php if ($headerLogoPath): ?>
                    <img src="<?= e(brand_logo_url()) ?>" alt="Beautified by Lelo" <?= image_size_attributes($headerLogoPath) ?> class="bbl-header-logo">
                <?php else: ?><span>Beautified by Lelo</span><?php endif; ?>
            </a>

            <form class="bbl-search" role="search" method="get" action="<?= e(url("products.php")) ?>">
                <label for="bbl-search-input" class="bbl-visually-hidden">Search wigs</label>
                <input id="bbl-search-input" name="q" type="search" maxlength="120" placeholder="Search wigs…" value="<?= e($headerSearch) ?>" enterkeyhint="search">
                <button type="submit" aria-label="Search wigs"><img src="<?= e(url("images/ui/search.svg")) ?>" width="24" height="24" alt=""></button>
            </form>

            <div class="bbl-header-actions">
                <?php if ($isLoggedIn): ?>
                    <details class="bbl-account-menu" data-bbl-menu data-message-endpoint="<?= e(url('api/message-unread.php?role=customer')) ?>" data-message-csrf="<?= e(csrf_token()) ?>">
                        <summary class="bbl-header-control bbl-account-unread-control" aria-label="Account menu<?= $headerMessageUnread > 0 ? ', ' . $headerMessageUnread . ' unread messages and updates' : '' ?>" data-message-account-label>
                            <img src="<?= e(url("images/ui/account.svg")) ?>" width="24" height="24" alt="">
                            <span class="bbl-control-label">Account</span>
                            <span class="message-unread-badge bbl-account-unread-badge" data-message-unread <?= $headerMessageUnread === 0 ? 'hidden' : '' ?>><?= $headerMessageUnread ?></span>
                        </summary>
                        <div class="bbl-account-panel">
                            <a href="<?= e(url("account.php")) ?>">My account</a>
                            <a href="<?= e(url('account.php?tab=messages')) ?>">Messages <span class="message-unread-badge" data-message-unread <?= $headerMessageUnread === 0 ? 'hidden' : '' ?>><?= $headerMessageUnread ?></span></a>
                            <a href="<?= e(url("logout.php")) ?>">Log out</a>
                        </div>
                    </details>
                <?php else: ?>
                    <a href="<?= e(url($accountUrl)) ?>" class="bbl-header-control" aria-label="Sign in to your account" <?= in_array($currentPage, ["login.php", "register.php"], true) ? 'aria-current="page"' : "" ?>>
                        <img src="<?= e(url("images/ui/account.svg")) ?>" width="24" height="24" alt="">
                        <span class="bbl-control-label">Account</span>
                    </a>
                <?php endif; ?>
                <a href="<?= e(url("cart.php")) ?>" class="bbl-header-control bbl-cart-control" aria-label="Cart, <?= $headerCartCount ?> <?= $headerCartCount === 1 ? "item" : "items" ?>" <?= $currentPage === "cart.php" ? 'aria-current="page"' : "" ?>>
                    <img src="<?= e(url("images/ui/bag.svg")) ?>" width="24" height="24" alt="">
                    <span class="bbl-control-label">Cart (<?= $headerCartCount ?>)</span>
                    <?php if ($headerCartCount > 0): ?><span class="bbl-cart-badge" aria-hidden="true"><?= $headerCartCount ?></span><?php endif; ?>
                </a>
                <span class="bbl-currency" title="Prices in South African rand">ZAR</span>
            </div>
        </div>
        <nav class="bbl-desktop-nav" aria-label="Main navigation">
            <?php foreach ($navLinks as $file => $text): ?>
                <a href="<?= e(url($file)) ?>" <?= $currentPage === $file ? 'aria-current="page"' : "" ?>><?= e($text) ?></a>
            <?php endforeach; ?>
            <a href="<?= e(url("contact.php")) ?>" <?= $currentPage === "contact.php" ? 'aria-current="page"' : "" ?>>Contact</a>
            <?php if ($isAdmin): ?><a href="<?= e(url("admin/dashboard.php")) ?>">Admin</a><?php endif; ?>
        </nav>
    </header>
    <?php foreach (flash_take() as $note): ?>
        <div class="flash flash-<?= e($note["type"]) ?>" role="status"><?= e($note["message"]) ?></div>
    <?php endforeach; ?>
