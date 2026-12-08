<?php
/*
 * Shared footer for the Beautified by Lelo website.
 *
 * Four columns (brand, shop, company, customer care) plus a bottom bar.
 * Contact details come from includes/config.php, so they only need
 * to be changed in one place.
 */

$site = require __DIR__ . "/config.php";
$footerLogoPath = brand_logo_path(true);

$footerCategories = [];
try {
    $footerCategories = $pdo->query("SELECT category_id, name FROM categories ORDER BY category_id")->fetchAll();
} catch (Throwable $e) {
    // The footer must never stop a page from loading.
}
?>

<!-- Website footer -->
<footer class="site-footer">

    <div class="footer-main">

        <div class="footer-col footer-about">
            <p class="footer-brand"><?php if ($footerLogoPath): ?><img src="<?= e(brand_logo_url(true)) ?>" alt="Beautified by Lelo" <?= image_size_attributes($footerLogoPath) ?> class="footer-logo" loading="lazy"><?php else: ?>Beautified by Lelo<?php endif; ?></p>
            <p class="footer-blurb">Wigs, custom pieces and styling services, all in one place. Shop online, book an appointment and track your order.</p>

            <p class="footer-blurb">Social updates and inspiration</p>
            <div class="footer-social" aria-label="Social channels for updates and inspiration">
                <a href="<?= e($site["contact_instagram"]) ?>" target="_blank" rel="noopener" aria-label="Instagram social updates">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.3" cy="6.7" r="1" fill="currentColor" stroke="none"/></svg>
                </a>
                <a href="https://wa.me/<?= e($site["contact_whatsapp"]) ?>" target="_blank" rel="noopener" aria-label="WhatsApp social channel">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3.5 20.5l1.3-4.2A8.5 8.5 0 1 1 8 19.3z"/><path d="M9 8.5c0 3.5 3 6.5 6.5 6.5l1.2-1.6-2-1-1 .7c-.9-.4-1.7-1.2-2.1-2.1l.7-1-1-2z" fill="currentColor" stroke="none"/></svg>
                </a>
            </div>
        </div>

        <nav class="footer-col" aria-label="Shop">
            <h2 class="footer-heading">Shop</h2>
            <ul>
                <li><a href="<?= e(url("products.php")) ?>">All wigs</a></li>
                <?php foreach ($footerCategories as $c): ?>
                    <li><a href="<?= e(url("products.php?category=" . (int) $c["category_id"])) ?>"><?= e($c["name"]) ?></a></li>
                <?php endforeach; ?>
                <li><a href="<?= e(url("products.php?sale=1")) ?>">On sale</a></li>
            </ul>
        </nav>

        <nav class="footer-col" aria-label="Company">
            <h2 class="footer-heading">Company</h2>
            <ul>
                <li><a href="<?= e(url("about.php")) ?>">About us</a></li>
                <li><a href="<?= e(url("gallery.php")) ?>">Gallery</a></li>
                <li><a href="<?= e(url("contact.php")) ?>">Contact us</a></li>
                <li><a href="<?= e(url("customise.php")) ?>">Custom wig request</a></li>
                <li><a href="<?= e(url("appointments.php")) ?>">Book an appointment</a></li>
            </ul>
        </nav>

        <nav class="footer-col" aria-label="Customer care">
            <h2 class="footer-heading">My account</h2>
            <ul>
                <li><a href="<?= e(url("account.php")) ?>">My orders</a></li>
                <li><a href="<?= e(url("exchange.php")) ?>">Exchanges</a></li>
                <li><a href="<?= e(url("about.php#exchange-policy")) ?>">Exchange policy</a></li>
                <li><a href="<?= e(url("cart.php")) ?>">Cart</a></li>
                <li><a href="<?= e(url(customer_id() === null ? "login.php" : "logout.php")) ?>"><?= customer_id() === null ? "Log in" : "Log out" ?></a></li>
            </ul>
        </nav>

        <div class="footer-col">
            <h2 class="footer-heading">Website support</h2>
            <ul class="footer-contact">
                <li><a href="<?= e(url('contact.php')) ?>">Send an enquiry</a></li>
                <li><a href="<?= e(url('account.php?tab=messages')) ?>">My conversations</a></li>
                <li><a href="<?= e(url('account.php?tab=orders')) ?>">My orders</a></li>
                <li class="footer-address"><?= e(($site["contact_address"] ?? "") !== "" ? $site["contact_address"] : "Fittings and collections by appointment") ?></li>
                <li class="footer-address"><?= e($site["contact_hours"] ?? "") ?></li>
            </ul>
            <p class="footer-secure">Secure payments by <strong>PayFast</strong></p>
        </div>

    </div>

    <div class="footer-bottom">
        <p>&copy; <?= date("Y") ?> Beautified by Lelo. All rights reserved.</p>
        <p><a href="#top">Back to top ↑</a></p>
    </div>

</footer>

<?php
// "Before you go" sale reminder: only on browsing pages, never during checkout or payment.
if (in_array(basename($_SERVER["SCRIPT_NAME"] ?? ""), ["index.php", "products.php", "product-details.php", "gallery.php", "about.php"], true)) {
    echo promo_exit_offer($pdo);
}
?>

<?php
// Help assistant (fixed FAQ answers, not AI or live chat). Not shown on the PayFast hand-off page.
if (basename($_SERVER["SCRIPT_NAME"] ?? "") !== "pay.php") {
    require_once __DIR__ . "/faq_assistant.php";
    echo faq_assistant_html($site);
    echo '<script src="' . e(url("js/faq-assistant.js") . "?v=" . (int) @filemtime(__DIR__ . "/../js/faq-assistant.js")) . '" defer></script>';
}
?>

<?php foreach (($pageScripts ?? []) as $script): ?>
<script src="<?= e(url($script) . "?v=" . (int) @filemtime(__DIR__ . "/../" . $script)) ?>"></script>
<?php endforeach; ?>

</body>

</html>
