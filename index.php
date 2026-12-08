<?php
/*
 * Beautified by Lelo
 * Homepage
 *
 * This page contains the main customer-facing homepage
 * including the hero section and product categories.
 */

require_once 'includes/shop.php';
require_once 'includes/promotions.php';
require_once 'includes/gallery.php';

// Categories with how many active wigs each one has.
$categories = $pdo->query(
    "SELECT c.category_id, c.name, c.image_filename, COUNT(p.product_id) AS total
     FROM categories c
     LEFT JOIN products p ON p.category_id = c.category_id AND p.is_active = 1
     GROUP BY c.category_id, c.name, c.image_filename
     ORDER BY c.category_id"
)->fetchAll();

// The four newest active wigs.
$newArrivals = $pdo->query(
    "SELECT p.product_id, p.category_id, p.name, p.base_price, p.image_url,
            COALESCE(MIN(v.additional_price), 0) AS min_add,
            COALESCE(MAX(v.additional_price), 0) AS max_add
     FROM products p
     LEFT JOIN product_variants v ON v.product_id = p.product_id
     WHERE p.is_active = 1
     GROUP BY p.product_id
     ORDER BY p.created_at DESC, p.product_id DESC
     LIMIT 4"
)->fetchAll();

// The picture the owner chose for the home page hero (Admin > Gallery), if any.
$campaignImage = null;
if (gallery_ready($pdo)) {
    $campaignImage = $pdo->query(
        "SELECT image_filename, caption FROM gallery_images
         WHERE display_location = 'homepage_campaign' AND is_active = 1
         ORDER BY display_order ASC, uploaded_at DESC LIMIT 1"
    )->fetch();
}
$campaignUrl = $campaignImage ? gallery_image_url((string) $campaignImage["image_filename"]) : "";

// Live promotions (shown as a banner) and a few real customer reviews.
$promos = active_promotions($pdo);

$reviews = $pdo->query(
    "SELECT r.rating, r.comment, u.first_name, u.last_name, p.name AS product
     FROM reviews r
     JOIN users u ON u.user_id = r.user_id
     JOIN products p ON p.product_id = r.product_id
     WHERE r.rating >= 4 AND r.comment IS NOT NULL AND r.comment <> ''
     ORDER BY r.review_date DESC
     LIMIT 3"
)->fetchAll();

// Average rating, shown under the hero buttons when there are reviews.
[$reviewCount, $reviewAvg] = $pdo->query("SELECT COUNT(*), COALESCE(AVG(rating), 0) FROM reviews")->fetch(PDO::FETCH_NUM);
$reviewCount = (int) $reviewCount;
$reviewAvg = (float) $reviewAvg;

$pageTitle = "Wigs, custom wigs and installation";
$pageStyles = ["css/home.css"];
$pageScripts = ["js/home.js"];

// Include the shared header/navigation.
include 'includes/header.php';
?>

<main class="home-page">

    <!-- =====================================================
         INTRO LOADER (first visit in a session only; skipped
         for people who prefer reduced motion)
         ===================================================== -->
    <div class="home-loader" id="home-loader" aria-hidden="true" hidden>
        <div class="home-loader-brand">
            <span class="home-loader-logo">
                <img src="<?= e(url("images/bbl_logo_loader.png")) ?>" alt="" width="300" height="132" class="home-loader-ghost">
                <img src="<?= e(url("images/bbl_logo_loader.png")) ?>" alt="" width="300" height="132" class="home-loader-ink" id="home-loader-ink">
            </span>
        </div>
        <div class="home-loader-progress">
            <div class="home-loader-track"><span id="home-loader-fill"></span></div>
            <div class="home-loader-row"><span>Loading your look</span><span id="home-loader-count">000</span></div>
        </div>
    </div>
    <script>
        /* Runs before the page paints: switch on the animations and (first visit only) the intro.
           If home.js fails to load, everything is shown again after 2.5 s. */
        (function () {
            if (window.matchMedia("(prefers-reduced-motion: reduce)").matches) { return; }
            var d = document.documentElement;
            d.classList.add("home-anim");
            try {
                if (!sessionStorage.getItem("bbl_intro")) { document.getElementById("home-loader").hidden = false; }
            } catch (e) {}
            setTimeout(function () { if (!window.__homeReady) { d.classList.remove("home-anim"); var l = document.getElementById("home-loader"); if (l) { l.hidden = true; } } }, 2500);
        })();
    </script>

    <!-- =====================================================
         HERO: text on the left, the campaign photo on the right
         (Admin > Gallery > Homepage Campaign)
         ===================================================== -->
    <section class="lux-hero" id="home">
        <div class="lux-hero-grid">
            <div class="lux-hero-left">
                <p class="lux-eyebrow" data-reveal data-delay="150"><span></span>Wigs &middot; Custom wigs &middot; Installation</p>
                <h1 class="lux-title" data-lines data-delay="200">
                    <span class="lux-line"><span>Beautiful wigs,</span></span>
                    <span class="lux-line"><span>made for you.</span></span>
                </h1>
                <p class="lux-lead" data-reveal data-delay="450">Shop ready-to-wear wigs, order a custom wig made to your picture, and book a consultation, fitting or installation online.</p>
                <div class="lux-ctas" data-reveal data-delay="550">
                    <a href="<?= e(url("products.php")) ?>" class="lux-pill lux-pill-dark">Shop now <span class="lux-pill-arrow" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></a>
                    <a href="<?= e(url("appointments.php")) ?>" class="lux-pill lux-pill-outline">Book an appointment</a>
                </div>
                <?php if ($reviewCount > 0): ?>
                    <p class="lux-rating" data-reveal data-delay="650">
                        <span class="lux-stars" aria-hidden="true"><?= stars($reviewAvg) ?></span>
                        <span><?= e(number_format($reviewAvg, 1)) ?> from <?= $reviewCount ?> verified review<?= $reviewCount === 1 ? "" : "s" ?></span>
                    </p>
                <?php endif; ?>
            </div>

            <div class="lux-hero-right">
                <figure class="lux-photo<?= $campaignUrl === "" ? " is-empty" : "" ?>" data-reveal="photo" data-delay="250">
                    <?php if ($campaignUrl !== ""): ?>
                        <img src="<?= e($campaignUrl) ?>" alt="<?= e($campaignImage["caption"] ?: "A wig by Beautified by Lelo") ?>" <?= image_size_attributes('uploads/gallery/' . $campaignImage['image_filename']) ?> loading="eager" fetchpriority="high" decoding="async">
                    <?php else: ?>
                        <div class="lux-photo-empty">
                            <img src="<?= e(url("images/bbl_logo_loader.png")) ?>" alt="Beautified by Lelo" width="300" height="132">
                            <span>Lace fronts &middot; Closures &middot; Custom wigs</span>
                        </div>
                    <?php endif; ?>
                </figure>

                <div class="lux-card" data-reveal="card" data-delay="600">
                    <div class="lux-card-panel">
                        <div class="lux-card-slot" aria-live="polite">
                            <a class="lux-card-item is-active" href="<?= e(url("products.php")) ?>"><small>Ready-to-wear</small><strong>Lace fronts and closures.</strong></a>
                            <a class="lux-card-item" href="<?= e(url("customise.php")) ?>"><small>Custom wigs</small><strong>Made to your picture.</strong></a>
                            <a class="lux-card-item" href="<?= e(url("appointments.php")) ?>"><small>Installation</small><strong>Booked online, done by Lelo.</strong></a>
                        </div>
                        <div class="lux-card-foot">
                            <span class="lux-dots"><i class="is-active"></i><i></i><i></i></span>
                            <span class="lux-card-btns">
                                <button type="button" data-step="-1" aria-label="Previous"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="transform:rotate(180deg)"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
                                <button type="button" data-step="1" aria-label="Next"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <?php if ($promos): ?>
        <!-- =====================================================
             LIVE PROMOTION (the one ending soonest, with a countdown)
             ===================================================== -->
        <div class="promo-hero-wrap" data-reveal="rise"><?= promo_hero_banner($pdo) ?></div>
    <?php endif; ?>

    <!-- =====================================================
         TRUST STRIP
         ===================================================== -->

    <section class="trust-strip" aria-label="Why shop with us" data-stagger>
        <div><strong>Secure checkout</strong><span>Pay safely with PayFast</span></div>
        <div><strong>Made for you</strong><span>Request a custom wig and get a quote</span></div>
        <div><strong>Easy exchanges</strong><span><a href="<?= e(url("about.php#exchange-policy")) ?>" style="text-decoration:underline">Read our exchange policy</a></span></div>
        <div><strong>Track your order</strong><span>From payment to delivery</span></div>
    </section>


    <!-- =====================================================
         WHAT THIS WEBSITE IS ABOUT
         ===================================================== -->

    <section class="intro-v2">
        <div class="intro-v2-head">
            <div class="intro-v2-left">
                <p class="intro-v2-eyebrow" data-reveal><span aria-hidden="true"></span>Welcome to Beautified by Lelo</p>
                <h2 class="intro-v2-title" data-lines data-delay="80">
                    <span class="lux-line"><span>A wig studio you can</span></span>
                    <span class="lux-line"><span>visit from your phone.</span></span>
                </h2>
            </div>
            <div class="intro-v2-right" data-reveal data-delay="200">
                <p>Browse ready-to-wear wigs, ask for a custom wig made to your style, and book a consultation, fitting or installation. Pay securely online and keep your orders, appointments and requests in one free account.</p>
                <?php if (!customer_id()): ?>
                    <a class="intro-v2-link" href="<?= e(url("register.php")) ?>">Create a free account <span aria-hidden="true">&rarr;</span></a>
                <?php else: ?>
                    <a class="intro-v2-link" href="<?= e(url("account.php")) ?>">Go to my account <span aria-hidden="true">&rarr;</span></a>
                <?php endif; ?>
            </div>
        </div>

        <div class="svc-grid" data-stagger>
            <a class="svc-card" href="<?= e(url("products.php")) ?>">
                <span class="svc-top"><span class="svc-icon"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 7h12l-1 13H7L6 7Z"/><path d="M9 7a3 3 0 0 1 6 0"/></svg></span><span class="svc-kicker">Shop</span></span>
                <strong class="svc-title">Ready-to-wear wigs</strong>
                <span class="svc-text">Lace fronts, closures and more, in the length that suits you.</span>
                <span class="svc-foot"><span class="svc-cta">Shop wigs</span><span class="svc-go" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></span>
            </a>
            <a class="svc-card" href="<?= e(url("customise.php")) ?>">
                <span class="svc-top"><span class="svc-icon"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8L12 3Z"/><path d="M18.5 15.5l.8 2 2 .8-2 .8-.8 2-.8-2-2-.8 2-.8.8-2Z"/></svg></span><span class="svc-kicker">Made to order</span></span>
                <strong class="svc-title">Custom wigs</strong>
                <span class="svc-text">Tell us the style, colour and length. Lelo sends you a quotation.</span>
                <span class="svc-foot"><span class="svc-cta">Request a custom wig</span><span class="svc-go" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></span>
            </a>
            <a class="svc-card" href="<?= e(url("appointments.php")) ?>">
                <span class="svc-top"><span class="svc-icon"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15" rx="2.5"/><path d="M3.5 10h17M8 3v4M16 3v4"/><path d="M8.5 14.5l2 2 4-4"/></svg></span><span class="svc-kicker">Book online</span></span>
                <strong class="svc-title">Appointments</strong>
                <span class="svc-text">Consultations, fittings and wig installation, booked by date and time.</span>
                <span class="svc-foot"><span class="svc-cta">Book now</span><span class="svc-go" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></span>
            </a>
        </div>
    </section>

    <!-- =====================================================
         SHOP BY CATEGORY
         ===================================================== -->

    <section class="category-section">

        <!-- Section heading -->
        <h2 class="category-title" data-reveal>
            Shop by category
        </h2>


        <!--
            The four categories currently match the categories
            stored in the project database.
        -->
        <div class="category-grid" data-stagger>

            <?php foreach ($categories as $cat): ?>
                <a href="<?= e(url("products.php?category=" . (int) $cat["category_id"])) ?>" class="category-card">
                    <?php $categoryPhoto = category_image_url($cat["image_filename"] ?? null); ?>
                    <?php if ($categoryPhoto): ?>
                        <img src="<?= e($categoryPhoto) ?>" alt="" class="category-image" <?= image_size_attributes('uploads/categories/' . $cat['image_filename']) ?> loading="lazy">
                    <?php endif; ?>
                    <span><?= e($cat["name"]) ?></span>
                    <small><?= (int) $cat["total"] ?> <?= (int) $cat["total"] === 1 ? "wig" : "wigs" ?></small>
                </a>
            <?php endforeach; ?>

        </div>

    </section>

    <!-- =====================================================
         NEW ARRIVALS (latest wigs from the database)
         ===================================================== -->

    <?php if ($newArrivals): ?>
        <section class="category-section new-arrivals">

            <h2 class="category-title" data-reveal>New arrivals</h2>

            <?php $ratings = product_ratings($pdo, array_column($newArrivals, "product_id")); ?>
            <div class="featured-grid" data-stagger>
                <?php foreach ($newArrivals as $p): ?>
                    <article class="product-card">
                        <a href="<?= e(url("product-details.php?id=" . (int) $p["product_id"])) ?>" class="product-image" aria-label="<?= e($p["name"]) ?>">
                            <?= product_image_html($p) ?>
                        </a>
                        <div class="product-info">
                            <h2><a href="<?= e(url("product-details.php?id=" . (int) $p["product_id"])) ?>"><?= e($p["name"]) ?></a></h2>
                            <?= rating_line_html($ratings, (int) $p["product_id"]) ?>
                            <?= product_price_html($pdo, $p) ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

        </section>
    <?php endif; ?>

    <!-- =====================================================
         HOW IT WORKS
         ===================================================== -->

    <section class="category-section how-section">
        <h2 class="category-title" data-reveal>How it works</h2>
        <ol class="steps-grid" data-stagger>
            <li><span class="step-num">1</span><strong>Choose your look</strong><p>Browse the shop, or send a custom wig request with a photo for inspiration.</p></li>
            <li><span class="step-num">2</span><strong>Talk to us</strong><p>Book a consultation or fitting online, or <a href="<?= e(url('contact.php')) ?>">send a website enquiry</a>.</p></li>
            <li><span class="step-num">3</span><strong>Pay securely</strong><p>Checkout with PayFast. We confirm your order as soon as payment clears.</p></li>
            <li><span class="step-num">4</span><strong>Receive &amp; enjoy</strong><p>Track your order, and request an exchange online if you need one.</p></li>
        </ol>
    </section>

    <?php if ($reviews): ?>
        <!-- =====================================================
             REAL CUSTOMER REVIEWS
             ===================================================== -->
        <section class="category-section">
            <h2 class="category-title" data-reveal>What customers say</h2>
            <div class="review-cards" data-stagger>
                <?php foreach ($reviews as $r): ?>
                    <figure class="review-card">
                        <span class="stars" aria-label="<?= (int) $r["rating"] ?> out of 5"><?= stars((float) $r["rating"]) ?></span>
                        <blockquote>&ldquo;<?= e($r["comment"]) ?>&rdquo;</blockquote>
                        <figcaption><?= e($r["first_name"] . " " . mb_substr($r["last_name"], 0, 1) . ".") ?> &middot; <?= e($r["product"]) ?></figcaption>
                    </figure>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <!-- =====================================================
         ABOUT TEASER + CALL TO ACTION
         ===================================================== -->

    <section class="cta-band" data-reveal="rise">
        <div>
            <h2>Not sure where to start?</h2>
            <p>Book a consultation and we'll help you choose the right wig, length and style for you.</p>
        </div>
        <div class="cta-actions">
            <a href="<?= e(url("appointments.php")) ?>" class="hero-button hero-button-primary cta-primary">BOOK A CONSULTATION</a>
            <a href="<?= e(url("about.php")) ?>" class="hero-button cta-secondary">ABOUT US</a>
        </div>
    </section>

</main>

<?php
// Include the shared footer.
include 'includes/footer.php';
?>
