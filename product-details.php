<?php

/*
 * Product Details Page
 *
 * Shows one product from the database: photo, price, the length
 * options (product variants) with live stock, customer reviews and
 * related wigs. "Add to cart" posts to cart.php.
 *
 * URL: product-details.php?id=PRODUCT_ID
 */

require_once "includes/shop.php";
require_once "includes/promotions.php";

$productId = (int) ($_GET["id"] ?? 0);

/* Has this customer bought (and paid for) this wig? Only they may review it. */
function has_bought(PDO $pdo, ?int $userId, int $productId): bool
{
    if ($userId === null) {
        return false;
    }
    $stmt = $pdo->prepare(
        "SELECT 1 FROM orders o
         JOIN order_items oi ON oi.order_id = o.order_id
         JOIN product_variants v ON v.variant_id = oi.variant_id
         WHERE o.user_id = ? AND v.product_id = ? AND o.status NOT IN ('Pending', 'Cancelled')
         LIMIT 1"
    );
    $stmt->execute([$userId, $productId]);
    return (bool) $stmt->fetchColumn();
}

// ---------- The product ----------
$stmt = $pdo->prepare(
    "SELECT p.*, c.name AS category_name
     FROM products p
     JOIN categories c ON c.category_id = p.category_id
     WHERE p.product_id = ? AND p.is_active = 1"
);
$stmt->execute([$productId]);
$product = $stmt->fetch();

if (!$product) {

    http_response_code(404);
    $pageTitle = "Wig not found";
    include "includes/header.php";
    ?>
    <main class="auth-page">
        <section class="auth-card" style="text-align:center">
            <h1 class="auth-title">We couldn't find that wig</h1>
            <p class="auth-subtitle">It may have been removed or is no longer available.</p>
            <a href="<?= e(url("products.php")) ?>" class="form-button" style="display:flex;align-items:center;justify-content:center">BROWSE ALL WIGS</a>
        </section>
    </main>
    <?php
    include "includes/footer.php";
    exit;
}

// ---------- Variants (lengths) with how many are in stock ----------
$stmt = $pdo->prepare(
    "SELECT v.variant_id, v.length, v.style, v.additional_price, v.sku,
            COALESCE(i.quantity, 0) AS quantity
     FROM product_variants v
     LEFT JOIN inventory i ON i.variant_id = v.variant_id
     WHERE v.product_id = ?
     ORDER BY CAST(v.length AS UNSIGNED), v.length"
);
$stmt->execute([$productId]);
$variants = $stmt->fetchAll();

$defaultVariant = null;
foreach ($variants as $v) {
    if ((int) $v["quantity"] > 0) {
        $defaultVariant = $v;
        break;
    }
}
$inStock = $defaultVariant !== null;

// ---------- Extra photos (worn, other angles) ----------
$stmt = $pdo->prepare("SELECT filename, caption FROM product_images WHERE product_id = ? ORDER BY sort_order, image_id");
$stmt->execute([$productId]);
$extraPhotos = array_values(array_filter($stmt->fetchAll(), fn($p) => product_photo($p["filename"])));

// ---------- Reviews ----------
$stmt = $pdo->prepare(
    "SELECT r.rating, r.comment, r.review_date, r.verified, u.first_name, u.last_name
     FROM reviews r
     JOIN users u ON u.user_id = r.user_id
     WHERE r.product_id = ?
     ORDER BY r.review_date DESC
     LIMIT 5"
);
$stmt->execute([$productId]);
$reviews = $stmt->fetchAll();

$stmt = $pdo->prepare("SELECT COUNT(*), COALESCE(AVG(rating), 0) FROM reviews WHERE product_id = ?");
$stmt->execute([$productId]);
[$reviewCount, $reviewAverage] = $stmt->fetch(PDO::FETCH_NUM);

$canReview = has_bought($pdo, customer_id(), $productId);
$myReview = null;
if (customer_id() !== null) {
    $stmt = $pdo->prepare("SELECT rating, comment FROM reviews WHERE user_id = ? AND product_id = ?");
    $stmt->execute([customer_id(), $productId]);
    $myReview = $stmt->fetch() ?: null;
}

// ---------- Related wigs ----------
$stmt = $pdo->prepare(
    "SELECT p.product_id, p.category_id, p.name, p.base_price, p.image_url,
            COALESCE(MIN(v.additional_price), 0) AS min_add,
            COALESCE(MAX(v.additional_price), 0) AS max_add
     FROM products p
     LEFT JOIN product_variants v ON v.product_id = p.product_id
     WHERE p.is_active = 1 AND p.category_id = ? AND p.product_id <> ?
     GROUP BY p.product_id
     ORDER BY p.created_at DESC
     LIMIT 3"
);
$stmt->execute([$product["category_id"], $productId]);
$related = $stmt->fetchAll();

$pageTitle = $product["name"];
$pageScripts = ["js/shop.js"];

include "includes/header.php";
?>

<main>

    <p class="breadcrumb">
        <a href="<?= e(url("products.php")) ?>">Shop</a> /
        <a href="<?= e(url("products.php?category=" . (int) $product["category_id"])) ?>"><?= e($product["category_name"]) ?></a> /
        <?= e($product["name"]) ?>
    </p>

    <section class="product-details">

        <!-- LEFT SIDE: PRODUCT PHOTOS (one photo at a time; arrows, dots or swipe to change) -->
        <?php
        $slides = [];
        if (product_photo($product["image_url"])) {
            $slides[] = ["path" => $product["image_url"], "caption" => ""];
        }
        foreach ($extraPhotos as $ph) {
            $slides[] = ["path" => $ph["filename"], "caption" => (string) ($ph["caption"] ?? "")];
        }
        $slideCount = count($slides);
        ?>
        <div class="product-gallery<?= $slideCount > 1 ? " product-slider" : "" ?>"<?= $slideCount > 1 ? ' id="product-slider" role="region" aria-roledescription="carousel" aria-label="Product photos"' : "" ?>>
            <?php if (!$slides): ?>
                <span class="product-gallery-label"><?= e($product["name"]) ?></span>
            <?php elseif ($slideCount === 1): ?>
                <?= product_image_html($product) ?>
            <?php else: ?>
                <div class="slider-track" tabindex="0" aria-live="polite">
                    <?php foreach ($slides as $i => $slide): ?>
                        <figure class="slider-slide" role="group" aria-roledescription="slide" aria-label="Photo <?= $i + 1 ?> of <?= $slideCount ?>">
                            <img src="<?= e(product_photo($slide["path"])) ?>" alt="<?= e($slide["caption"] !== "" ? $slide["caption"] : $product["name"] . ", photo " . ($i + 1)) ?>" <?= image_size_attributes($slide["path"]) ?> <?= $i === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?> decoding="async" draggable="false">
                            <?php if ($slide["caption"] !== ""): ?><figcaption><?= e($slide["caption"]) ?></figcaption><?php endif; ?>
                        </figure>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="slider-arrow slider-prev" aria-label="Previous photo">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
                </button>
                <button type="button" class="slider-arrow slider-next" aria-label="Next photo">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg>
                </button>
                <span class="slider-count" aria-hidden="true"><span data-slider-current>1</span> / <?= $slideCount ?></span>
                <div class="slider-dots">
                    <?php for ($i = 0; $i < $slideCount; $i++): ?>
                        <button type="button" class="<?= $i === 0 ? "on" : "" ?>" data-slide="<?= $i ?>" aria-label="Show photo <?= $i + 1 ?>"<?= $i === 0 ? ' aria-current="true"' : "" ?>></button>
                    <?php endfor; ?>
                </div>
                <script>
                (function () {
                    var root = document.getElementById("product-slider");
                    var track = root.querySelector(".slider-track");
                    var slides = track.children;
                    var dots = root.querySelectorAll(".slider-dots button");
                    var current = root.querySelector("[data-slider-current]");
                    var index = 0;
                    var busyUntil = 0;   // ignore scroll events while an arrow/dot animation runs

                    function go(i) {
                        var n = slides.length;
                        i = (i + n) % n;                       // wrap around at the ends
                        busyUntil = Date.now() + 900;
                        track.scrollTo({ left: i * track.clientWidth, behavior: "smooth" });
                        mark(i);
                    }
                    function mark(i) {
                        index = i;
                        current.textContent = i + 1;
                        dots.forEach(function (d, k) {
                            d.classList.toggle("on", k === i);
                            if (k === i) { d.setAttribute("aria-current", "true"); } else { d.removeAttribute("aria-current"); }
                        });
                    }

                    root.querySelector(".slider-prev").addEventListener("click", function () { go(index - 1); });
                    root.querySelector(".slider-next").addEventListener("click", function () { go(index + 1); });
                    dots.forEach(function (d) {
                        d.addEventListener("click", function () { go(+d.getAttribute("data-slide")); });
                    });
                    track.addEventListener("keydown", function (ev) {
                        if (ev.key === "ArrowLeft") { ev.preventDefault(); go(index - 1); }
                        if (ev.key === "ArrowRight") { ev.preventDefault(); go(index + 1); }
                    });
                    // Swiping on a phone scrolls the track: keep the dots and counter in step.
                    var timer;
                    track.addEventListener("scroll", function () {
                        clearTimeout(timer);
                        timer = setTimeout(function () {
                            if (Date.now() < busyUntil) { return; }
                            var i = Math.round(track.scrollLeft / Math.max(1, track.clientWidth));
                            if (i !== index) { mark(Math.min(slides.length - 1, Math.max(0, i))); }
                        }, 60);
                    }, { passive: true });
                    window.addEventListener("resize", function () {
                        track.scrollTo({ left: index * track.clientWidth });
                    });
                })();
                </script>
            <?php endif; ?>
        </div>


        <!-- RIGHT SIDE: PRODUCT INFORMATION -->
        <div class="product-information">

            <h1 class="product-details-title"><?= e($product["name"]) ?></h1>

            <?php
            $regularNow = (float) $product["base_price"] + (float) ($defaultVariant["additional_price"] ?? 0);
            [$saleNow, $pagePromo] = price_with_promo($pdo, $regularNow, (int) $product["product_id"], (int) $product["category_id"]);
            ?>
            <p class="product-details-price" id="product-price"
               data-base="<?= e($product["base_price"]) ?>"
               <?php if ($pagePromo): ?>data-promo-type="<?= e($pagePromo["discount_type"]) ?>" data-promo-value="<?= e($pagePromo["discount_value"]) ?>"<?php endif; ?>>
                <?= e(money($saleNow)) ?>
                <?php if ($pagePromo): ?><s id="product-old-price"><?= e(money($regularNow)) ?></s> <em class="sale-badge"><?= e(promo_badge($pagePromo)) ?></em><?php endif; ?>
            </p>
            <?php if ($pagePromo): ?>
                <p class="sale-note">
                    <span class="sale-note-save" id="product-save">You save <?= e(money($regularNow - $saleNow)) ?></span>
                    <span><strong><?= e($pagePromo["name"]) ?></strong> &middot; <?= promo_countdown_html($pagePromo) ?></span>
                </p>
            <?php endif; ?>

            <?php if ($reviewCount > 0): ?>
                <p class="product-rating" aria-label="Rated <?= e(round($reviewAverage, 1)) ?> out of 5">
                    <span class="stars"><?= stars((float) $reviewAverage) ?></span>
                    <?= e(number_format($reviewAverage, 1)) ?> (<?= (int) $reviewCount ?> <?= $reviewCount == 1 ? "review" : "reviews" ?>)
                </p>
            <?php endif; ?>

            <p class="product-details-description"><?= e($product["description"]) ?></p>

            <dl class="product-facts">
                <?php if ($product["hair_type"]): ?><div><dt>Hair type</dt><dd><?= e($product["hair_type"]) ?></dd></div><?php endif; ?>
                <?php if ($product["texture"]): ?><div><dt>Texture</dt><dd><?= e($product["texture"]) ?></dd></div><?php endif; ?>
                <?php if ($product["colour"]): ?><div><dt>Colour</dt><dd><?= e($product["colour"]) ?></dd></div><?php endif; ?>
            </dl>

            <?php if (!$variants || !$inStock): ?>

                <p class="stock-note stock-out">
                    <?= $variants ? "This wig is currently sold out." : "This wig is not available to order yet." ?>
                </p>

                <div class="product-actions">
                    <a href="<?= e(url("customise.php")) ?>" class="product-custom-request">CUSTOM WIG REQUEST</a>
                </div>

            <?php else: ?>

                <form method="POST" action="<?= e(url("cart.php")) ?>" id="add-to-cart-form">

                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add">
                    <input type="hidden" name="return" value="product-details.php?id=<?= (int) $productId ?>">

                    <div class="product-options">

                        <div class="product-option">
                            <label for="product-length">LENGTH</label>
                            <select id="product-length" name="variant_id" required>
                                <?php foreach ($variants as $v): ?>
                                    <option value="<?= (int) $v["variant_id"] ?>"
                                            data-add="<?= e($v["additional_price"]) ?>"
                                            data-stock="<?= (int) $v["quantity"] ?>"
                                            <?= (int) $v["quantity"] === 0 ? "disabled" : "" ?>
                                            <?= $v["variant_id"] === $defaultVariant["variant_id"] ? "selected" : "" ?>>
                                        <?= e($v["length"]) ?><?= (float) $v["additional_price"] > 0 ? " (+" . e(money($v["additional_price"])) . ")" : "" ?><?= (int) $v["quantity"] === 0 ? " – sold out" : "" ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="product-option">
                            <label for="product-qty">QUANTITY</label>
                            <input type="number" id="product-qty" name="quantity" value="1" min="1"
                                   max="<?= (int) $defaultVariant["quantity"] ?>" required>
                        </div>

                    </div>

                    <p class="stock-note" id="stock-note" aria-live="polite"></p>

                    <div class="product-actions">

                        <button type="submit" class="product-add-cart">ADD TO CART</button>

                        <a href="<?= e(url("customise.php")) ?>" class="product-custom-request">CUSTOM WIG REQUEST</a>

                    </div>

                </form>

            <?php endif; ?>

            <!-- REVIEWS -->
            <section class="product-reviews" id="reviews">

                <h2>Customer Reviews</h2>

                <?php if (!$reviews): ?>
                    <p class="muted">No reviews yet.</p>
                <?php endif; ?>

                <?php foreach ($reviews as $r): ?>
                    <article class="review">
                        <p class="review-head">
                            <span class="stars"><?= stars((float) $r["rating"]) ?></span>
                            <strong><?= e($r["first_name"] . " " . mb_substr($r["last_name"], 0, 1) . ".") ?></strong>
                            <?php if ($r["verified"]): ?><em class="badge-verified">Verified purchase</em><?php endif; ?>
                        </p>
                        <?php if ($r["comment"]): ?><p>“<?= e($r["comment"]) ?>”</p><?php endif; ?>
                    </article>
                <?php endforeach; ?>


                <p class="muted" style="margin-top:12px">
                    Reviews come from customers who have bought and received this wig.
                    <?php if (customer_id() !== null && $canReview): ?>
                        Bought it? <a href="<?= e(url("account.php?tab=reviews")) ?>" style="text-decoration:underline">Open your order in My account</a> to leave your review.
                    <?php endif; ?>
                </p>

            </section>

        </div>

    </section>

    <?php if ($related): ?>
        <section class="related-section">

            <h2 class="category-title">You may also like</h2>

            <div class="product-grid">
                <?php foreach ($related as $p): ?>
                    <article class="product-card">
                        <a href="<?= e(url("product-details.php?id=" . (int) $p["product_id"])) ?>" class="product-image" aria-label="<?= e($p["name"]) ?>">
                            <?= product_image_html($p) ?>
                        </a>
                        <div class="product-info">
                            <h2><a href="<?= e(url("product-details.php?id=" . (int) $p["product_id"])) ?>"><?= e($p["name"]) ?></a></h2>
                            <?= product_price_html($pdo, $p) ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

        </section>
    <?php endif; ?>

</main>

<?php include "includes/footer.php"; ?>
