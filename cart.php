<?php

/*
 * Shopping cart
 *
 * POST actions (all CSRF-protected):
 *   add    - put a product variant in the cart (checks stock)
 *   update - change quantities
 *   remove - delete a line
 *
 * GET shows the cart. The cart belongs to the logged-in customer
 * and is stored in the `carts` and `cart_items` tables.
 */

require_once "includes/shop.php";
require_once "includes/promotions.php";
require_once "includes/delivery.php";

/* ---------- Find (or create) the logged-in customer's cart ---------- */
function get_cart_id(PDO $pdo, int $userId): int
{
    $stmt = $pdo->prepare("SELECT cart_id FROM carts WHERE user_id = ? ORDER BY cart_id LIMIT 1");
    $stmt->execute([$userId]);
    $id = $stmt->fetchColumn();

    if ($id) {
        return (int) $id;
    }

    $pdo->prepare("INSERT INTO carts (user_id) VALUES (?)")->execute([$userId]);
    return (int) $pdo->lastInsertId();
}

/* ======================================================================
   POST: add / update / remove
   ====================================================================== */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();

    $action = $_POST["action"] ?? "";

    // A visitor who is not logged in must log in first, then come back.
    if (customer_id() === null) {
        flash("info", "Please log in to add wigs to your cart.");
        redirect("login.php?next=" . urlencode(safe_next($_POST["return"] ?? "", "products.php")));
    }

    $userId = customer_id();
    $cartId = get_cart_id($pdo, $userId);

    // ---------- ADD ----------
    if ($action === "add") {

        $variantId = (int) ($_POST["variant_id"] ?? 0);
        $qty = max(1, (int) ($_POST["quantity"] ?? 1));
        $back = safe_next($_POST["return"] ?? "", "products.php");

        $stmt = $pdo->prepare(
            "SELECT v.variant_id, v.length, v.additional_price, p.product_id, p.category_id, p.name, p.base_price,
                    COALESCE(i.quantity, 0) AS stock
             FROM product_variants v
             JOIN products p ON p.product_id = v.product_id
             LEFT JOIN inventory i ON i.variant_id = v.variant_id
             WHERE v.variant_id = ? AND p.is_active = 1"
        );
        $stmt->execute([$variantId]);
        $variant = $stmt->fetch();

        if (!$variant) {

            flash("error", "That wig is no longer available.");
            redirect($back);
        }

        $stmt = $pdo->prepare("SELECT cart_item_id, quantity FROM cart_items WHERE cart_id = ? AND variant_id = ?");
        $stmt->execute([$cartId, $variantId]);
        $existing = $stmt->fetch();

        $newQty = $qty + (int) ($existing["quantity"] ?? 0);
        [$price] = price_with_promo($pdo, (float) $variant["base_price"] + (float) $variant["additional_price"], (int) $variant["product_id"], (int) $variant["category_id"]);

        if ($variant["stock"] < 1) {

            flash("error", $variant["name"] . " (" . $variant["length"] . ") is sold out.");
            redirect($back);
        }

        if ($newQty > (int) $variant["stock"]) {

            flash("error", "Only " . (int) $variant["stock"] . " of " . $variant["name"] . " (" . $variant["length"] . ") "
                . "available" . ($existing ? " – you already have " . (int) $existing["quantity"] . " in your cart." : "."));
            redirect($back);
        }

        if ($existing) {

            $pdo->prepare("UPDATE cart_items SET quantity = ?, unit_price = ? WHERE cart_item_id = ?")
                ->execute([$newQty, $price, $existing["cart_item_id"]]);

        } else {

            $pdo->prepare("INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?, ?, ?, ?)")
                ->execute([$cartId, $variantId, $qty, $price]);
        }

        flash("success", $variant["name"] . " (" . $variant["length"] . ") was added to your cart.");
        redirect("cart.php");
    }

    // ---------- UPDATE quantities ----------
    if ($action === "update") {

        foreach (($_POST["qty"] ?? []) as $itemId => $newQty) {

            $itemId = (int) $itemId;
            $newQty = (int) $newQty;

            // Only touch lines that belong to this customer's cart.
            $stmt = $pdo->prepare(
                "SELECT ci.cart_item_id, ci.custom_request_id, COALESCE(i.quantity, 0) AS stock
                 FROM cart_items ci
                 LEFT JOIN inventory i ON i.variant_id = ci.variant_id
                 WHERE ci.cart_item_id = ? AND ci.cart_id = ?"
            );
            $stmt->execute([$itemId, $cartId]);
            $line = $stmt->fetch();

            if (!$line) {
                continue;
            }

            if ($newQty <= 0) {

                $pdo->prepare("DELETE FROM cart_items WHERE cart_item_id = ?")->execute([$itemId]);

            } elseif ($line["custom_request_id"]) {

                // A custom wig is made once: the quantity stays at 1.
                $pdo->prepare("UPDATE cart_items SET quantity = 1 WHERE cart_item_id = ?")->execute([$itemId]);

            } else {

                if ($newQty > (int) $line["stock"]) {
                    $newQty = max(1, (int) $line["stock"]);
                    flash("info", "Quantity reduced to match the stock we have available.");
                }

                $pdo->prepare("UPDATE cart_items SET quantity = ? WHERE cart_item_id = ?")->execute([$newQty, $itemId]);
            }
        }

        flash("success", "Your cart was updated.");
        redirect("cart.php");
    }

    // ---------- REMOVE one line ----------
    if ($action === "remove") {

        $pdo->prepare("DELETE FROM cart_items WHERE cart_item_id = ? AND cart_id = ?")
            ->execute([(int) ($_POST["cart_item_id"] ?? 0), $cartId]);

        flash("success", "Item removed from your cart.");
        redirect("cart.php");
    }

    redirect("cart.php");
}

/* ======================================================================
   GET: show the cart (customers only)
   ====================================================================== */
require_once "includes/auth.php";

$cartId = get_cart_id($pdo, customer_id());

$stmt = $pdo->prepare(
    "SELECT ci.cart_item_id, ci.quantity, ci.unit_price, ci.custom_request_id,
            v.length, v.additional_price,
            p.product_id, p.category_id, p.name, p.base_price, p.image_url, p.is_active,
            COALESCE(i.quantity, 0) AS stock,
            r.quotation AS cr_quote, r.status AS cr_status, r.preferred_hairstyle AS cr_style, r.inspiration_image AS cr_image
     FROM cart_items ci
     JOIN product_variants v ON v.variant_id = ci.variant_id
     JOIN products p ON p.product_id = v.product_id
     LEFT JOIN inventory i ON i.variant_id = v.variant_id
     LEFT JOIN custom_wig_requests r ON r.request_id = ci.custom_request_id
     WHERE ci.cart_id = ?
     ORDER BY ci.cart_item_id"
);
$stmt->execute([$cartId]);
$items = $stmt->fetchAll();

$subtotal = 0.0;
$problems = 0;
$priceChanged = false;

foreach ($items as &$item) {

    // A custom wig: the price is the quotation the customer accepted. No promotions, no stock limits.
    if ($item["custom_request_id"]) {
        $item["regular"] = (float) $item["cr_quote"];
        $item["promo"] = null;
        $item["unit_price"] = $item["regular"];
        $item["unavailable"] = $item["cr_status"] !== "Accepted" || $item["regular"] <= 0;
        $item["short"] = false;
        $item["name"] = "Custom wig – request #" . (int) $item["custom_request_id"] . ($item["cr_style"] ? " (" . $item["cr_style"] . ")" : "");
        $item["is_custom"] = true;
        $item["stock"] = 1;
        if ($item["unavailable"]) { $problems++; } else { $subtotal += $item["regular"]; }
        continue;
    }

    // Always charge today's price, even if the price changed after adding.
    $regular = (float) $item["base_price"] + (float) $item["additional_price"];
    [$current, $promoUsed] = price_with_promo($pdo, $regular, (int) $item["product_id"], (int) $item["category_id"]);
    $item["regular"] = $regular;
    $item["promo"] = $promoUsed;

    if (abs($current - (float) $item["unit_price"]) > 0.001) {
        $pdo->prepare("UPDATE cart_items SET unit_price = ? WHERE cart_item_id = ?")->execute([$current, $item["cart_item_id"]]);
        $item["unit_price"] = $current;
        $priceChanged = true;
    }

    $item["unavailable"] = !$item["is_active"] || (int) $item["stock"] < 1;
    $item["short"] = !$item["unavailable"] && (int) $item["quantity"] > (int) $item["stock"];

    if ($item["unavailable"] || $item["short"]) {
        $problems++;
    } else {
        $subtotal += $current * (int) $item["quantity"];
    }
}
unset($item);

if ($priceChanged) {
    flash("info", "The price of an item in your cart changed. The cart shows today's price.");
}

$pageTitle = "Your cart";
$preparationNotice = delivery_preparation_notice(delivery_settings());
$courierQuote = delivery_courier_enabled() && $items;
if ($courierQuote) {
    $pageScripts = ["js/cart-quote.js"];
}

include "includes/header.php";
?>

<main class="cart-page">

    <h1 class="shop-title cart-title">Your cart</h1>
    <?php if ($preparationNotice !== ""): ?>
        <p class="muted"><?= e($preparationNotice) ?></p>
    <?php endif; ?>

    <?php foreach ($items as $ci): if (!empty($ci["is_custom"]) && !$ci["unavailable"]): ?>
        <div class="prompt-box">
            Your custom wig quotation of <strong><?= e(money($ci["unit_price"], 2)) ?></strong> (request #<?= (int) $ci["custom_request_id"] ?>) is ready.
            Please complete your order below so we can start making your wig.
        </div>
    <?php endif; endforeach; ?>

    <?php if (!$items): ?>

        <div class="empty-state">
            <h2>Your cart is empty</h2>
            <p>Find something you love in the shop.</p>
            <a href="<?= e(url("products.php")) ?>" class="hero-button hero-button-primary">SHOP WIGS</a>
        </div>

    <?php else: ?>

        <div class="cart-layout">

            <form method="POST" action="<?= e(url("cart.php")) ?>" class="cart-items">

                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update">

                <?php foreach ($items as $item): ?>

                    <article class="cart-item <?= $item["unavailable"] ? "is-unavailable" : "" ?>">

                        <?php if (!empty($item["is_custom"])): ?>
                        <a href="<?= e(url("account.php?tab=requests")) ?>" class="cart-item-image">
                            <?php if (product_photo($item["cr_image"])): ?><img src="<?= e(product_photo($item["cr_image"])) ?>" alt="Your custom wig inspiration" <?= image_size_attributes($item["cr_image"]) ?> loading="lazy"><?php endif; ?>
                        </a>
                        <?php else: ?>
                        <a href="<?= e(url("product-details.php?id=" . (int) $item["product_id"])) ?>" class="cart-item-image">
                            <?= product_image_html($item) ?>
                        </a>
                        <?php endif; ?>

                        <div class="cart-item-info">
                            <?php if (!empty($item["is_custom"])): ?>
                            <h2><a href="<?= e(url("account.php?tab=requests")) ?>"><?= e($item["name"]) ?></a></h2>
                            <p class="custom-line-note">Made to order from your accepted quotation.</p>
                            <?php else: ?>
                            <h2><a href="<?= e(url("product-details.php?id=" . (int) $item["product_id"])) ?>"><?= e($item["name"]) ?></a></h2>
                            <p class="muted">Length: <?= e($item["length"]) ?></p>
                            <?php endif; ?>
                            <p class="cart-unit"><?= e(money($item["unit_price"], 2)) ?><?= !empty($item["is_custom"]) ? " (quotation)" : " each" ?><?php if ($item["promo"]): ?> <s><?= e(money($item["regular"], 2)) ?></s> <em class="sale-badge"><?= e($item["promo"]["name"]) ?></em><?php endif; ?></p>

                            <?php if ($item["unavailable"] && !empty($item["is_custom"])): ?>
                                <p class="stock-note stock-out">This quotation is no longer open. Please remove it and check My account.</p>
                            <?php elseif ($item["unavailable"]): ?>
                                <p class="stock-note stock-out">No longer available – please remove it to check out.</p>
                            <?php elseif ($item["short"]): ?>
                                <p class="stock-note stock-out">Only <?= (int) $item["stock"] ?> left – lower the quantity.</p>
                            <?php endif; ?>
                        </div>

                        <div class="cart-item-qty">
                            <label for="qty-<?= (int) $item["cart_item_id"] ?>" class="visually-hidden">Quantity</label>
                            <input type="number" id="qty-<?= (int) $item["cart_item_id"] ?>"
                                   name="qty[<?= (int) $item["cart_item_id"] ?>]"
                                   value="<?= (int) $item["quantity"] ?>" min="0"
                                   max="<?= !empty($item["is_custom"]) ? 1 : max(1, (int) $item["stock"]) ?>">
                        </div>

                        <p class="cart-item-total"><?= e(money($item["unit_price"] * $item["quantity"], 2)) ?></p>

                        <button type="submit" form="remove-<?= (int) $item["cart_item_id"] ?>" class="cart-remove" aria-label="Remove <?= e($item["name"]) ?>">Remove</button>

                    </article>

                <?php endforeach; ?>

                <button type="submit" class="cart-update">UPDATE CART</button>

            </form>

            <aside class="cart-summary">

                <h2>Order summary</h2>

                <?php
                // Sale savings in this cart (shown so the discount is never in doubt)
                $saved = 0.0; $saleNames = [];
                foreach ($items as $si) {
                    if (!empty($si["promo"]) && empty($si["unavailable"])) {
                        $saved += ((float) $si["regular"] - (float) $si["unit_price"]) * (int) $si["quantity"];
                        $saleNames[$si["promo"]["name"]] = true;
                    }
                }
                ?>
                <?php if ($saved > 0): ?>
                    <p class="summary-row"><span>Regular price</span><span><?= e(money($subtotal + $saved, 2)) ?></span></p>
                    <p class="summary-row summary-saving"><span><?= e(implode(", ", array_keys($saleNames))) ?></span><strong>&minus;<?= e(money($saved, 2)) ?></strong></p>
                <?php endif; ?>
                <p class="summary-row"><span>Subtotal</span><strong><?= e(money($subtotal, 2)) ?></strong></p>
                <p class="summary-row muted"><span>Delivery</span><span>Chosen at checkout</span></p>
                <?php if ($saved > 0): ?>
                    <p class="promo-applied"><span class="promo-tag">Sale</span> You're saving <?= e(money($saved, 2)) ?>. The sale price is already applied, no code needed.</p>
                <?php endif; ?>

                <?php if ($courierQuote): ?>
                    <details class="quote-box" id="quote-box" data-endpoint="<?= e(url("api/courier-rates.php")) ?>" data-csrf="<?= e(csrf_token()) ?>">
                        <summary>Get a delivery quote</summary>
                        <p class="muted">Enter your address to see what The Courier Guy would charge for this cart. You confirm the final price at checkout.</p>
                        <div class="form-field"><label for="q_street">Street address</label><input type="text" id="q_street" maxlength="120" autocomplete="address-line1"></div>
                        <div class="form-row">
                            <div class="form-field"><label for="q_area">Suburb</label><input type="text" id="q_area" maxlength="120" autocomplete="address-level3"></div>
                            <div class="form-field"><label for="q_city">City / town</label><input type="text" id="q_city" maxlength="120" autocomplete="address-level2"></div>
                        </div>
                        <div class="form-row">
                            <div class="form-field"><label for="q_zone">Province</label>
                                <select id="q_zone"><option value="">Choose…</option>
                                    <?php foreach (DELIVERY_PROVINCES as $prov): ?><option><?= e($prov) ?></option><?php endforeach; ?>
                                </select></div>
                            <div class="form-field"><label for="q_code">Postal code</label><input type="text" id="q_code" inputmode="numeric" maxlength="4" pattern="\d{4}" autocomplete="postal-code"></div>
                        </div>
                        <button type="button" class="cart-update" id="quote-go">GET QUOTE</button>
                        <div id="quote-result" aria-live="polite"></div>
                    </details>
                <?php endif; ?>

                <?php if ($problems > 0): ?>
                    <p class="stock-note stock-out">Fix the highlighted items to continue.</p>
                    <span class="form-button is-disabled" aria-disabled="true">PROCEED TO CHECKOUT</span>
                <?php else: ?>
                    <a href="<?= e(url("checkout.php")) ?>" class="form-button">PROCEED TO CHECKOUT</a>
                <?php endif; ?>

                <a href="<?= e(url("products.php")) ?>" class="summary-link">← Continue shopping</a>

            
                <ul class="trust-note">
                    <li>Secure payment by PayFast. We never see your card details.</li>
                    <li>Delivery by The Courier Guy, or collect from us.</li>
                    <li><a href="<?= e(url("about.php#exchange-policy")) ?>">Our exchange policy</a></li>
                </ul>
            </aside>

        </div>

        <!-- One small form per line, so "Remove" is not nested inside the update form -->
        <?php foreach ($items as $item): ?>
            <form method="POST" action="<?= e(url("cart.php")) ?>" id="remove-<?= (int) $item["cart_item_id"] ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="remove">
                <input type="hidden" name="cart_item_id" value="<?= (int) $item["cart_item_id"] ?>">
            </form>
        <?php endforeach; ?>

    <?php endif; ?>

</main>

<?php include "includes/footer.php"; ?>
