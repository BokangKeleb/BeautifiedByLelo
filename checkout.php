<?php

/*
 * Checkout
 *
 * 1. The customer chooses delivery or collection.
 * 2. We create the order and hold the stock for them.
 * 3. They are sent to pay.php, which hands them over to PayFast.
 *
 * The order stays "Pending" until PayFast tells us (payfast_notify.php)
 * that the payment went through.
 */

require_once "includes/shop.php";
require_once "includes/auth.php";
require_once "includes/orders.php";
require_once "includes/payfast.php";
require_once "includes/security.php";
require_once "includes/promotions.php";
require_once "includes/delivery.php";

$userId = customer_id();
$deliveryFee = payfast_config()["delivery_fee"];
$preparationNotice = delivery_preparation_notice(delivery_settings());

order_expire_unpaid($pdo);

// ---------- Cart lines with live stock ----------
$stmt = $pdo->prepare(
    "SELECT ci.variant_id, ci.quantity, ci.custom_request_id,
            v.length, v.additional_price,
            p.product_id, p.category_id, p.name, p.base_price, p.is_active,
            COALESCE(i.quantity, 0) AS stock,
            r.quotation AS cr_quote, r.status AS cr_status
     FROM carts c
     JOIN cart_items ci ON ci.cart_id = c.cart_id
     JOIN product_variants v ON v.variant_id = ci.variant_id
     JOIN products p ON p.product_id = v.product_id
     LEFT JOIN inventory i ON i.variant_id = v.variant_id
     LEFT JOIN custom_wig_requests r ON r.request_id = ci.custom_request_id
     WHERE c.user_id = ?
     ORDER BY ci.cart_item_id"
);
$stmt->execute([$userId]);
$items = $stmt->fetchAll();

if (!$items) {
    flash("info", "Your cart is empty.");
    redirect("cart.php");
}

$subtotal = 0.0;
$saleSaved = 0.0;
$saleNames = [];
foreach ($items as &$it) {

    // A custom wig is charged at the accepted quotation, once, with no promotion.
    if ($it["custom_request_id"]) {
        if ($it["cr_status"] !== "Accepted" || (float) $it["cr_quote"] <= 0) {
            flash("error", "Your custom wig quotation is no longer open. Please remove it from your cart and check My account.");
            redirect("cart.php");
        }
        $it["quantity"] = 1;
        $it["price"] = (float) $it["cr_quote"];
        $it["line"] = $it["price"];
        $it["name"] = "Custom wig – request #" . (int) $it["custom_request_id"];
        $subtotal += $it["line"];
        continue;
    }

    $it["regular"] = (float) $it["base_price"] + (float) $it["additional_price"];
    [$it["price"], $it["promo"]] = price_with_promo($pdo, $it["regular"], (int) $it["product_id"], (int) $it["category_id"]);
    $it["line"] = $it["price"] * (int) $it["quantity"];
    $saleSaved = ($saleSaved ?? 0) + ($it["regular"] - $it["price"]) * (int) $it["quantity"];
    if ($it["promo"]) { $saleNames[$it["promo"]["name"]] = true; }
    $subtotal += $it["line"];

    if (!$it["is_active"] || (int) $it["stock"] < (int) $it["quantity"]) {
        flash("error", "Please fix your cart first: " . $it["name"] . " (" . $it["length"] . ") is no longer available in that quantity.");
        redirect("cart.php");
    }
}
unset($it);

$stmt = $pdo->prepare("SELECT first_name, last_name, email, phone, address FROM users WHERE user_id = ?");
$stmt->execute([$userId]);
$me = $stmt->fetch();

$errors = [];
$method = $_POST["delivery_method"] ?? "Delivery";
$courierOn = delivery_courier_enabled();
$addr = [
    "street_address" => trim((string) ($_POST["street_address"] ?? "")),
    "local_area"     => trim((string) ($_POST["local_area"] ?? "")),
    "city"           => trim((string) ($_POST["city"] ?? "")),
    "zone"           => trim((string) ($_POST["zone"] ?? "")),
    "code"           => trim((string) ($_POST["code"] ?? "")),
];
$address = "";
$phone = trim($_POST["phone"] ?? ($me["phone"] ?? ""));

/* ======================================================================
   POST: create the order
   ====================================================================== */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();

    if (!in_array($method, ["Delivery", "Collection"], true)) {
        $errors[] = "Please choose delivery or collection.";
    }
    $courierRate = null;
    $fee = 0.0;
    $cleanAddr = [];

    if ($method === "Delivery") {

        [$cleanAddr, $addrErrors] = delivery_address_from_post($_POST);
        $errors = array_merge($errors, $addrErrors);

        // The customer must confirm the address (and accept responsibility for it).
        if (($_POST["address_confirm"] ?? "") !== "1") {
            $errors[] = "Please tick the box to confirm that your delivery address is correct.";
        }

        if (!$addrErrors) {
            $address = delivery_address_text($cleanAddr);
            $fee = $deliveryFee;   // the flat fee, unless a courier price is confirmed below

            if ($courierOn) {
                $service = trim((string) ($_POST["courier_service"] ?? ""));

                if ($service !== "" && $service !== "flat") {
                    $courierRate = delivery_confirm_rate($service, $cleanAddr, $items, $subtotal);
                    if ($courierRate) {
                        $fee = (float) $courierRate["charge"];
                    } else {
                        $errors[] = "That delivery option is no longer available. Please choose a delivery option again.";
                    }
                } else {
                    // "Flat" is only allowed when the courier really cannot give a price right now.
                    $check = delivery_get_rates($cleanAddr, $items, $subtotal);
                    if ($check["ok"]) {
                        $errors[] = "Please choose one of the delivery options for your address.";
                    } elseif (($check["reason"] ?? "") === "invalid_address") {
                        $errors[] = "The courier could not find that address. Please check it.";
                    } elseif (!delivery_flat_fallback_allowed($check)) {
                        $errors[] = "We couldn't confirm delivery for this order. Please contact us to arrange delivery or choose collection.";
                    }
                }
            }
        }
    }
    $phoneOk = normalise_phone($phone);
    if ($phoneOk === null) {
        $errors[] = "Please enter a valid South African phone number (e.g. 072 123 4567).";
    } else {
        $phone = $phoneOk;
    }

    if (!$errors) {

        try {
            $pdo->beginTransaction();

            // A customer only holds stock for one unpaid order at a time.
            $old = $pdo->prepare("SELECT order_id FROM orders WHERE user_id = ? AND status = 'Pending'");
            $old->execute([$userId]);
            foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $oldId) {
                $pdo->commit();
                order_cancel_unpaid($pdo, (int) $oldId, "Cancelled");
                $pdo->beginTransaction();
            }

            // Lock the stock rows, then check again that everything is still available.
            $total = 0.0;
            foreach ($items as $it) {
                $lock = $pdo->prepare(
                    "SELECT i.quantity FROM inventory i WHERE i.variant_id = ? FOR UPDATE"
                );
                $lock->execute([$it["variant_id"]]);
                $have = (int) $lock->fetchColumn();

                if ($have < (int) $it["quantity"]) {
                    throw new RuntimeException($it["name"] . " (" . $it["length"] . ") just sold out. Only " . $have . " left.");
                }
            }

            $total = $subtotal + $fee;

            $pdo->prepare(
                "INSERT INTO orders (user_id, status, total_amount, delivery_fee, delivery_method, order_source, shipping_address, address_confirmed_at)
                 VALUES (?, 'Pending', ?, ?, ?, 'Website', ?, ?)"
            )->execute([$userId, $total, $fee, $method, $method === "Delivery" ? $address : null, $method === "Delivery" ? date("Y-m-d H:i:s") : null]);
            $orderId = (int) $pdo->lastInsertId();

            if ($courierRate) {
                delivery_save_quote($pdo, $orderId, $courierRate, $cleanAddr);
            }

            foreach ($items as $it) {
                $pdo->prepare(
                    "INSERT INTO order_items (order_id, variant_id, quantity, unit_price, subtotal, custom_request_id) VALUES (?, ?, ?, ?, ?, ?)"
                )->execute([$orderId, $it["variant_id"], $it["quantity"], $it["price"], $it["line"], $it["custom_request_id"] ?: null]);

                $pdo->prepare("UPDATE inventory SET quantity = quantity - ? WHERE variant_id = ?")
                    ->execute([$it["quantity"], $it["variant_id"]]);
            }

            $pdo->prepare(
                "INSERT INTO payments (order_id, payment_method, payment_status, amount) VALUES (?, 'PayFast', 'Pending', ?)"
            )->execute([$orderId, $total]);

            cart_clear($pdo, $userId);

            // Remember the contact details for next time.
            $pdo->prepare("UPDATE users SET phone = ?, address = COALESCE(NULLIF(?, ''), address) WHERE user_id = ?")
                ->execute([$phone, $method === "Delivery" ? $address : "", $userId]);

            $pdo->commit();

            // Only this successful checkout may start the order's initial payment.
            $_SESSION['checkout_payment_handoffs'] = [$orderId => ['user_id' => $userId, 'created_at' => time()]];
            redirect("pay.php?order=" . $orderId);

        } catch (RuntimeException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash("error", $ex->getMessage());
            redirect("cart.php");
        }
    }
}

$pageTitle = "Checkout";
$pageScripts = ["js/checkout.js"];

include "includes/header.php";
?>

<main class="cart-page">

    <h1 class="shop-title cart-title">Checkout</h1>
    <?php if ($preparationNotice !== ""): ?>
        <p class="muted"><?= e($preparationNotice) ?></p>
    <?php endif; ?>

    <?php foreach ($errors as $err): ?>
        <p class="form-alert form-alert-error"><?= e($err) ?></p>
    <?php endforeach; ?>

    <div class="cart-layout">

        <form method="POST" action="<?= e(url("checkout.php")) ?>" class="checkout-form" id="checkout-form"
              data-fee="<?= e(number_format($deliveryFee, 2, ".", "")) ?>"
              data-subtotal="<?= e(number_format($subtotal, 2, ".", "")) ?>"
              data-courier="<?= $courierOn ? "1" : "0" ?>"
              data-endpoint="<?= e(url("api/courier-rates.php")) ?>"
              data-csrf="<?= e(csrf_token()) ?>">

            <?= csrf_field() ?>

            <h2>How would you like your wig?</h2>

            <div class="choice-group">
                <label class="choice">
                    <input type="radio" name="delivery_method" value="Delivery" <?= $method === "Delivery" ? "checked" : "" ?>>
                    <span><strong>Delivery</strong> – <?= $courierOn ? "The Courier Guy, price worked out from your address" : e(money($deliveryFee, 2)) . " flat fee" ?></span>
                </label>
                <label class="choice">
                    <input type="radio" name="delivery_method" value="Collection" <?= $method === "Collection" ? "checked" : "" ?>>
                    <span><strong>Collection</strong> – free, from our studio in Midrand</span>
                </label>
            </div>

            <div id="collection-field" class="collection-address" <?= $method === "Collection" ? "" : "hidden" ?>>
                <strong>Collection address</strong>
                <p><?= e(order_collection_address()) ?></p>
                <p class="muted">Collections are by appointment. We'll message you when your order is ready so you can arrange a time.</p>
            </div>

            <div id="address-field">
                <div class="form-field">
                    <label for="street_address">Street address</label>
                    <input type="text" id="street_address" name="street_address" value="<?= e($addr["street_address"]) ?>" maxlength="120" autocomplete="address-line1" placeholder="12 Main Road">
                </div>
                <div class="form-row">
                    <div class="form-field">
                        <label for="local_area">Suburb</label>
                        <input type="text" id="local_area" name="local_area" value="<?= e($addr["local_area"]) ?>" maxlength="120" autocomplete="address-level3">
                    </div>
                    <div class="form-field">
                        <label for="city">City / town</label>
                        <input type="text" id="city" name="city" value="<?= e($addr["city"]) ?>" maxlength="120" autocomplete="address-level2">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-field">
                        <label for="zone">Province</label>
                        <select id="zone" name="zone" autocomplete="address-level1">
                            <option value="">Choose…</option>
                            <?php foreach (DELIVERY_PROVINCES as $prov): ?>
                                <option <?= $addr["zone"] === $prov ? "selected" : "" ?>><?= e($prov) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="code">Postal code</label>
                        <input type="text" id="code" name="code" value="<?= e($addr["code"]) ?>" inputmode="numeric" maxlength="4" pattern="\d{4}" autocomplete="postal-code">
                    </div>
                </div>

                <?php if ($courierOn): ?>
                    <div id="courier-box" class="courier-box" aria-live="polite">
                        <p class="muted" id="courier-status">Enter your address to see delivery options.</p>
                        <div id="courier-options"></div>
                        <input type="hidden" name="courier_service" id="courier_service" value="<?= e($_POST["courier_service"] ?? "") ?>">
                    </div>
                <?php endif; ?>

                <div class="address-confirm" id="address-confirm-box">
                    <p><strong>Please check your delivery address</strong></p>
                    <p class="address-preview" id="address-preview" aria-live="polite">Your address will appear here.</p>
                    <label class="address-confirm-label">
                        <input type="checkbox" name="address_confirm" id="address_confirm" value="1" <?= ($_POST["address_confirm"] ?? "") === "1" ? "checked" : "" ?>>
                        <span>I confirm that the delivery address above is correct and complete. I understand that Beautified by Lelo is not responsible for an order that is delayed, lost or returned because of a wrong or incomplete address, and that I may have to pay again to have it re-delivered.</span>
                    </label>
                </div>
            </div>

            <div class="form-field">
                <label for="phone">Phone number</label>
                <input type="tel" id="phone" name="phone" value="<?= e($phone) ?>" required>
                <small>We use this only for your order.</small>
            </div>

            <p class="muted">You will pay securely on PayFast. Your card details never touch this website.</p>

            <button type="submit" class="form-button">CONTINUE TO PAYMENT</button>

        </form>

        <aside class="cart-summary">

            <h2>Your order</h2>

            <?php foreach ($items as $it): ?>
                <p class="summary-row">
                    <span><?= e($it["name"]) ?><?= $it["custom_request_id"] ? "" : " (" . e($it["length"]) . ")" ?> × <?= (int) $it["quantity"] ?></span>
                    <strong><?= e(money($it["line"], 2)) ?></strong>
                </p>
            <?php endforeach; ?>

            <?php if ($saleSaved > 0): ?>
                <p class="promo-applied"><span class="promo-tag">Sale</span> <?= e(implode(", ", array_keys($saleNames))) ?> applied: you save <?= e(money($saleSaved, 2)) ?> (already in the prices above).</p>
            <?php endif; ?>
            <p class="summary-row"><span>Subtotal</span><strong><?= e(money($subtotal, 2)) ?></strong></p>
            <p class="summary-row"><span>Delivery</span><strong id="sum-fee"><?= e($method !== "Delivery" ? "Free" : ($courierOn ? "Choose an option" : money($deliveryFee, 2))) ?></strong></p>
            <p class="summary-row summary-total"><span>Total</span><strong id="sum-total"><?= e(money($subtotal + ($method === "Delivery" && !$courierOn ? $deliveryFee : 0), 2)) ?></strong></p>

            <a href="<?= e(url("cart.php")) ?>" class="summary-link">← Back to cart</a>

        
                <ul class="trust-note">
                    <li>Secure payment by PayFast. We never see your card details.</li>
                    <li>Delivery by The Courier Guy, or collect from us.</li>
                    <li><a href="<?= e(url("about.php#exchange-policy")) ?>">Our exchange policy</a></li>
                </ul>
            </aside>

    </div>

</main>

<?php include "includes/footer.php"; ?>
