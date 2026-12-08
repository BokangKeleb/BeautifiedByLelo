<?php

/*
 * About us
 */

require_once "includes/shop.php";

$pageTitle = "About us";
include "includes/header.php";
?>

<main>

    <section class="page-hero">
        <h1>About Beautified by Lelo</h1>
        <p>Beautiful, natural-looking wigs and a personal service to match.</p>
    </section>

    <section class="about-split">
        <div>
            <h2>Who we are</h2>
            <p>
                Beautified by Lelo is a wig studio and online shop. We believe a great wig should look natural,
                feel comfortable and be easy to buy, so we bring the whole experience together on one website:
                choosing your wig, talking to us about it, paying securely and following your order until it arrives.
            </p>
            <p>
                Whether you already know exactly what you want or you would like a hand choosing, we're here to help
                you find a look you feel confident in.
            </p>
        </div>
        <div class="about-panel">
            <img src="<?= e(url("images/bbl_logo_loader.png")) ?>" alt="Beautified by Lelo logo" <?= image_size_attributes('images/bbl_logo_loader.png') ?> class="about-logo">
            <span class="hero-panel-line">Wigs &middot; Custom &middot; Styling</span>
        </div>
    </section>

    <section class="category-section">
        <h2 class="category-title">What we offer</h2>
        <div class="service-cards">
            <a class="service-card" href="<?= e(url("products.php")) ?>">
                <strong>Ready-to-wear wigs</strong>
                <span>A collection of lace fronts, closures and new arrivals, each available in different lengths.</span>
                <em>Browse the shop &rarr;</em>
            </a>
            <a class="service-card" href="<?= e(url("customise.php")) ?>">
                <strong>Custom wigs</strong>
                <span>Describe the style, colour and length you want, add an inspiration photo, and receive a quotation before you decide.</span>
                <em>Request a custom wig &rarr;</em>
            </a>
            <a class="service-card" href="<?= e(url("appointments.php")) ?>">
                <strong>Consultations, fittings &amp; installation</strong>
                <span>Book a time that suits you. We'll confirm it on the website and notify you by email.</span>
                <em>Book an appointment &rarr;</em>
            </a>
        </div>
    </section>

    <section class="category-section">
        <h2 class="category-title">How we work</h2>
        <ol class="steps-grid">
            <li><span class="step-num">&#10003;</span><strong>Clear pricing</strong><p>The price you see is the price you pay. Custom wigs are quoted before you commit.</p></li>
            <li><span class="step-num">&#10003;</span><strong>Personal service</strong><p>Questions? <a href="<?= e(url('contact.php')) ?>">Send a website enquiry</a> and continue the conversation in My account.</p></li>
            <li><span class="step-num">&#10003;</span><strong>Safe to buy</strong><p>Payments go through PayFast, and your card details never touch our website.</p></li>
            <li><span class="step-num">&#10003;</span><strong>Always in the loop</strong><p>Track orders and appointment updates on the website. Email notifications link you back to the details.</p></li>
        </ol>
    </section>

    <section class="category-section policy-section" id="exchange-policy">
        <?php $policy = require __DIR__ . "/includes/exchange_policy.php"; ?>
        <h2 class="category-title">Exchange policy</h2>
        <p class="policy-intro">We want you to love your wig. If something is not right, this is how exchanges work.</p>

        <div class="policy-cards">
            <?php foreach ($policy["cards"] as $card): ?>
                <article class="policy-card policy-<?= e($card["type"]) ?>">
                    <span class="policy-icon" aria-hidden="true">
                        <?php if ($card["type"] === "yes"): ?>
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
                        <?php elseif ($card["type"] === "no"): ?>
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 6l12 12M18 6L6 18"/></svg>
                        <?php else: ?>
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
                        <?php endif; ?>
                    </span>
                    <h3><?= e($card["title"]) ?></h3>
                    <ul>
                        <?php foreach ($card["items"] as $item): ?><li><?= e($item) ?></li><?php endforeach; ?>
                    </ul>
                </article>
            <?php endforeach; ?>
        </div>

        <h3 class="policy-subtitle">How an exchange works</h3>
        <ol class="policy-steps">
            <?php foreach ($policy["steps"] as $i => $step): ?>
                <li>
                    <span class="policy-step-no"><?= $i + 1 ?></span>
                    <strong><?= e($step[0]) ?></strong>
                    <span><?= e($step[1]) ?></span>
                </li>
            <?php endforeach; ?>
        </ol>

        <p class="policy-cta"><a href="<?= e(url("exchange.php")) ?>" class="hero-button hero-button-primary">REQUEST AN EXCHANGE</a></p>
    </section>

    <section class="cta-band">
        <div>
            <h2>Let's find your look</h2>
            <p>Browse the collection, or get in touch and we'll help you choose.</p>
        </div>
        <div class="cta-actions">
            <a href="<?= e(url("products.php")) ?>" class="hero-button hero-button-primary cta-primary">SHOP WIGS</a>
            <a href="<?= e(url("contact.php")) ?>" class="hero-button cta-secondary">CONTACT US</a>
        </div>
    </section>

</main>

<?php include "includes/footer.php"; ?>
