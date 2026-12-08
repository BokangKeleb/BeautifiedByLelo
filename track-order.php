<?php

/*
 * Track one order: progress, items, delivery and payment.
 * URL: track-order.php?order=ORDER_ID  (customers can only see their own).
 */

require_once "includes/shop.php";
require_once "includes/auth.php";
require_once "includes/orders.php";

order_expire_unpaid($pdo);

$orderId = (int) ($_GET["order"] ?? 0);

if ($orderId < 1) {
    redirect("account.php");
}

$stmt = $pdo->prepare(
    "SELECT o.*, p.payment_status, p.payment_method, p.payment_date, p.transaction_reference
     FROM orders o LEFT JOIN payments p ON p.order_id = o.order_id
     WHERE o.order_id = ? AND o.user_id = ?"
);
$stmt->execute([$orderId, customer_id()]);
$order = $stmt->fetch();

if (!$order) {
    http_response_code(404);
    flash("error", "We couldn't find that order.");
    redirect("account.php");
}

$paymentState = order_payment_state($pdo, $orderId);
$order = array_replace($order, $paymentState);

$stmt = $pdo->prepare(
    "SELECT oi.quantity, oi.unit_price, oi.subtotal, oi.custom_request_id, v.length, pr.name, pr.product_id
     FROM order_items oi
     JOIN product_variants v ON v.variant_id = oi.variant_id
     JOIN products pr ON pr.product_id = v.product_id
     WHERE oi.order_id = ?"
);
$stmt->execute([$orderId]);
$lines = $stmt->fetchAll();

// Progress steps. "Pending" means we are still waiting for the payment.
$pendingLabel = $paymentState["uncertain"] ? "Confirming payment" : ($paymentState["paid"] ? "Payment received" : "Not paid");
$stepLabels = ["Pending" => $pendingLabel, "Confirmed" => "Payment approved", "Processing" => "Being prepared",
          "Ready for Delivery" => "Ready for the courier", "Shipped" => "On its way", "Delivered" => "Delivered",
          "Ready for Collection" => "Ready to collect", "Collected" => "Collected"];
// Delivery: ... Ready for Delivery -> Shipped -> Delivered. Collection: ... Ready for Collection -> Collected.
$steps = [];
foreach (order_flow($order["delivery_method"]) as $flowStatus) {
    $steps[$flowStatus] = $stepLabels[$flowStatus];
}
$keys = array_keys($steps);
$current = array_search($order["status"], $keys, true);
$cancelled = $order["status"] === "Cancelled";

$pageTitle = "Order #" . $orderId;
include "includes/header.php";
?>

<main class="cart-page">

    <p class="breadcrumb"><a href="<?= e(url("account.php")) ?>">My account</a> / Order #<?= (int) $orderId ?></p>

    <h1 class="shop-title cart-title">Order #<?= (int) $orderId ?></h1>

    <?php if ($cancelled): ?>
        <div class="form-alert form-alert-error">
            <p>This order was cancelled.</p>
            <p><strong>Reason:</strong> <?= nl2br(e($order["cancellation_reason"] ?: "Reason not recorded")) ?></p>
            <p><strong>Cancelled at:</strong> <?= e(sa_format($order["cancelled_at"], "j M Y, H:i", "Time not recorded")) ?></p>
            <p><strong>Cancelled by:</strong> <?= e(["customer" => "Customer", "admin" => "Admin", "system" => "System"][$order["cancelled_by_role"] ?? ""] ?? "Not recorded") ?></p>
        </div>
    <?php else: ?>
        <?php if ($order["payment_status"] === "Paid"): ?>
            <p class="form-alert form-alert-success">Payment approved. Thank you!</p>
        <?php endif; ?>
        <ol class="order-steps">
            <?php foreach ($keys as $i => $key): ?>
                <li class="<?= $i < $current ? "is-done" : ($i === $current ? "is-current" : "") ?>"><?= e($steps[$key]) ?></li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>

    <?php if (!empty($paymentState["notice"])): ?>
        <p class="form-alert form-alert-error"><?= e($paymentState["notice"]) ?></p>
    <?php endif; ?>
    <?php if (!empty($paymentState["unpaid_notice"])): ?>
        <p class="form-alert"><?= e($paymentState["unpaid_notice"]) ?></p>
    <?php endif; ?>

    <?php if (!$cancelled && !empty($order["tracking_number"]) && in_array($order["status"], ["Shipped", "Delivered"], true)): ?>
        <?php $courierName = $order["courier_name"] ?: order_courier_name(); ?>
        <section class="tracking-card" aria-label="Courier tracking">
            <div class="tracking-card-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7h11v9H3zM14 10h4l3 3v3h-7"/><circle cx="7" cy="17.5" r="1.8"/><circle cx="17.5" cy="17.5" r="1.8"/></svg>
            </div>
            <div class="tracking-card-body">
                <p class="tracking-card-kicker"><?= $order["status"] === "Delivered" ? "Delivered by" : "On its way with" ?> <?= e($courierName) ?></p>
                <p class="tracking-card-waybill">
                    <span>Waybill</span>
                    <strong id="waybill-number"><?= e($order["tracking_number"]) ?></strong>
                    <button type="button" class="tracking-copy" data-copy="<?= e($order["tracking_number"]) ?>">Copy</button>
                </p>
                <p class="muted">
                    <?php if ($order["status"] === "Shipped"): ?>
                        Handed to the courier <?= e(sa_format($order["shipped_at"], "l j F, H:i")) ?>.
                        <?= order_tracking_url_is_direct() ? "The courier's page shows live updates, including when it's out for delivery." : "On the courier's website, enter this waybill number to see live updates, including when it's out for delivery." ?>
                    <?php else: ?>
                        You can still look up the delivery details on the courier's website with this waybill number.
                    <?php endif; ?>
                </p>
            </div>
            <a class="tracking-card-btn" href="<?= e(order_tracking_url($order["tracking_number"])) ?>" target="_blank" rel="noopener noreferrer">
                Track with <?= e($courierName) ?>
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 17 17 7M9 7h8v8"/></svg>
            </a>
        </section>
        <script>
        document.querySelectorAll(".tracking-copy").forEach(function (b) {
            b.addEventListener("click", function () {
                var text = b.getAttribute("data-copy");
                var done = function () { b.textContent = "Copied"; setTimeout(function () { b.textContent = "Copy"; }, 1800); };
                if (navigator.clipboard) { navigator.clipboard.writeText(text).then(done, function () {}); }
            });
        });
        </script>
    <?php endif; ?>

    <div class="cart-layout">

        <section class="cart-items">

            <?php foreach ($lines as $l): ?>
                <article class="cart-item">
                    <div class="cart-item-info">
                        <?php if ($l["custom_request_id"]): ?>
                        <h2><a href="<?= e(url("account.php?tab=requests")) ?>">Custom wig – request #<?= (int) $l["custom_request_id"] ?></a></h2>
                        <p class="muted"><?= e(money($l["unit_price"], 2)) ?> × 1 · made to order</p>
                        <?php else: ?>
                        <h2><a href="<?= e(url("product-details.php?id=" . (int) $l["product_id"])) ?>"><?= e($l["name"]) ?></a></h2>
                        <p class="muted">Length: <?= e($l["length"]) ?> · <?= e(money($l["unit_price"], 2)) ?> × <?= (int) $l["quantity"] ?></p>
                        <?php endif; ?>
                    </div>
                    <p class="cart-item-total"><?= e(money($l["subtotal"], 2)) ?></p>
                </article>
            <?php endforeach; ?>

            <?php $canReview = order_reviewable($pdo, $orderId); ?>
            <?php if (order_is_complete($order["status"]) && $order["payment_status"] === "Paid" && $canReview): ?>
                <?php $exchangeDeadline = exchange_deadline($order["completed_at"] ?? null); $exchangeOpen = exchange_window_open($order["completed_at"] ?? null); ?>
                <div class="prompt-box">
                    Your order was <?= $order["status"] === "Collected" ? "collected" : "delivered" ?>. How is it?
                    <a href="<?= e(url("review.php?order=" . $orderId)) ?>">Leave a review</a><?php if ($exchangeOpen): ?> or
                    <a href="<?= e(url("exchange.php")) ?>">request an exchange</a> by <?= e($exchangeDeadline->format("l j F")) ?><?php endif; ?>.
                    <?php if (!$exchangeOpen && $exchangeDeadline): ?><br><span class="muted">Exchange requests closed on <?= e($exchangeDeadline->format("j F Y")) ?> (<?= EXCHANGE_REQUEST_DAYS ?> days after <?= $order["status"] === "Collected" ? "collection" : "delivery" ?>).</span><?php endif; ?>
                </div>
            <?php elseif ($order["payment_status"] === "Paid" && $order["status"] !== "Cancelled" && $canReview): ?>
                <p class="muted"><a href="<?= e(url("review.php?order=" . $orderId)) ?>" style="text-decoration:underline">Review this order</a> (available once it is <?= $order["delivery_method"] === "Collection" ? "collected" : "delivered" ?>)</p>
            <?php endif; ?>

            <?php if ($cancelled && !empty($paymentState["unpaid_notice"])): ?>
                <p><a href="<?= e(url("products.php")) ?>" class="form-button" style="display:flex;align-items:center;justify-content:center;margin-top:16px">PLACE A NEW ORDER</a></p>
            <?php endif; ?>

        </section>

        <aside class="cart-summary">

            <h2>Details</h2>
            <p class="summary-row"><span>Placed</span><span><?= e(sa_format($order["order_date"], "j M Y, H:i")) ?></span></p>
            <p class="summary-row"><span>Status</span><strong><?= e($order["status"]) ?></strong></p>
            <p class="summary-row"><span>Payment</span><strong><?= e(order_payment_label($paymentState)) ?></strong></p>
            <?php if ($order["transaction_reference"]): ?>
                <p class="summary-row muted"><span>PayFast ref</span><span><?= e($order["transaction_reference"]) ?></span></p>
            <?php endif; ?>
            <p class="summary-row"><span><?= e($order["delivery_method"]) ?></span>
                <span><?= $order["delivery_method"] === "Delivery" ? e(money($order["delivery_fee"], 2)) : "Free" ?></span></p>
            <?php if ($order["delivery_method"] === "Delivery"): ?>
                <?php
                $dq = $pdo->prepare("SELECT carrier, service_name FROM order_delivery_quotes WHERE order_id = ?");
                $dq->execute([(int) $order["order_id"]]);
                $courier = $dq->fetch();
                ?>
                <?php if ($courier): ?>
                    <p class="muted">Courier: <?= e($courier["carrier"]) ?> – <?= e($courier["service_name"]) ?></p>
                <?php endif; ?>
                <p class="muted"><?= nl2br(e($order["shipping_address"])) ?></p>
            <?php endif; ?>
            <?php if ($order["delivery_method"] === "Collection"): ?>
                <p class="collection-address"><strong>Collect from</strong><br><?= e(order_collection_address()) ?><br><span class="muted">Collections are by appointment. We'll message you when your order is ready.</span></p>
            <?php endif; ?>
            <p class="summary-row summary-total"><span>Total</span><strong>R <?= e(number_format((float) $order["total_amount"], 2)) ?></strong></p>
            <p><a class="form-button" href="<?= e(url('contact.php?context=order&id=' . $orderId)) ?>" style="display:flex;align-items:center;justify-content:center">MESSAGE LELO ABOUT THIS ORDER</a></p>

        </aside>

    </div>

</main>

<?php include "includes/footer.php"; ?>
