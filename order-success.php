<?php

/*
 * Where PayFast sends the customer after paying.
 *
 * This page NEVER marks an order as paid, because anyone could type
 * this address. It only shows what our database says; the real
 * confirmation arrives from PayFast in payfast_notify.php. While we
 * wait for it, the page refreshes itself a few times.
 */

require_once "includes/shop.php";
require_once "includes/auth.php";
require_once "includes/orders.php";

$orderId = (int) ($_GET["order"] ?? 0);

$stmt = $pdo->prepare(
    "SELECT o.*, p.payment_status
     FROM orders o LEFT JOIN payments p ON p.order_id = o.order_id
     WHERE o.order_id = ? AND o.user_id = ?"
);
$stmt->execute([$orderId, customer_id()]);
$order = $stmt->fetch();

if (!$order) {
    flash("error", "We couldn't find that order.");
    redirect("account.php");
}

// Browser returns are not proof of receipt. pay.php already committed the handoff marker.
$state = order_payment_state($pdo, $orderId);
$paid = $state['fully_paid'];
$waiting = !$paid && $order['status'] === 'Pending';$tries = min(12, (int) ($_GET["t"] ?? 0));

$pageTitle = $paid ? "Thank you" : "Order received";
$refresh = ($waiting && $tries < 12) ? '<meta http-equiv="refresh" content="5;url=' . e(url("order-success.php?order=" . $orderId . "&t=" . ($tries + 1))) . '">' : "";

include "includes/header.php";
echo $refresh;
?>

<main class="auth-page">
    <section class="auth-card" style="text-align:center">

        <?php if ($paid): ?>

            <h1 class="auth-title">Payment approved ✓</h1>
            <p class="auth-subtitle">
                Thank you! Your payment for order #<?= (int) $orderId ?> was approved.
                We'll start preparing your wig and keep you updated.
            </p>
            <?php if ($order["delivery_method"] === "Collection"): ?>
                <p class="collection-address" style="text-align:left"><strong>Collect from</strong><br><?= e(order_collection_address()) ?><br><span class="muted">Collections are by appointment. We'll message you when your order is ready.</span></p>
            <?php endif; ?>

        <?php elseif ($waiting): ?>

            <h1 class="auth-title">Confirming your payment…</h1>
            <p class="auth-subtitle">
                Order #<?= (int) $orderId ?> is saved. We're waiting for PayFast to confirm your payment. <strong>Please don't pay again.</strong>
                <?= $tries < 12 ? "– this page will update by itself." : "– this is taking longer than usual. You can check back on your account page; we only confirm orders once PayFast tells us the payment went through." ?>
            </p>

        <?php else: ?>

            <h1 class="auth-title">Order #<?= (int) $orderId ?></h1>
            <p class="auth-subtitle">This order is <strong><?= e(strtolower($order["status"])) ?></strong>.</p>

        <?php endif; ?>

        <a href="<?= e(url("track-order.php?order=" . $orderId)) ?>" class="form-button" style="display:flex;align-items:center;justify-content:center">VIEW ORDER</a>
        <p class="auth-switch"><a href="<?= e(url("products.php")) ?>">Continue shopping</a></p>

    </section>
</main>

<?php include "includes/footer.php"; ?>
