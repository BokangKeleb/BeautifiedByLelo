<?php

/* PayFast's cancel return shows order information. Unpaid orders expire automatically. */

require_once "includes/shop.php";
require_once "includes/auth.php";
require_once "includes/orders.php";

$orderId = (int) ($_GET["order"] ?? 0);

$stmt = $pdo->prepare("SELECT order_id FROM orders WHERE order_id = ? AND user_id = ?");
$stmt->execute([$orderId, customer_id()]);
if (!$stmt->fetchColumn()) {
    redirect("account.php");
}

$state = order_payment_state($pdo, $orderId);
$error = "";
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    csrf_require();
    http_response_code(409);
    $error = $state["notice"] ?: "Unpaid orders are cancelled automatically. Please place a new order to try again.";
}

$cancelled = $state["status"] === "Cancelled";
$pageTitle = $cancelled ? "Order cancelled" : "Order payment status";
include "includes/header.php";
?>

<main class="auth-page">
    <section class="auth-card">
        <h1 class="auth-title"><?= $cancelled ? "Order cancelled" : "Order #" . $orderId ?></h1>

        <?php if ($error !== ""): ?>
            <p class="form-alert form-alert-error" role="alert"><?= e($error) ?></p>
        <?php endif; ?>

        <?php if (!empty($state["notice"])): ?>
            <p class="form-alert form-alert-error"><?= e($state["notice"]) ?></p>
        <?php endif; ?>
        <?php if (!empty($state["unpaid_notice"])): ?>
            <p class="auth-subtitle"><?= e($state["unpaid_notice"]) ?></p>
        <?php endif; ?>

        <?php if ($cancelled): ?>
            <p class="auth-subtitle">This order is cancelled.</p>
            <p><strong>Reason:</strong> <?= nl2br(e($state["cancellation_reason"] ?: "Reason not recorded")) ?></p>
            <p><strong>Cancelled at:</strong> <?= e($state["cancelled_at"] ?: "Time not recorded") ?></p>
            <p><strong>Cancelled by:</strong> <?= e(["customer" => "Customer", "admin" => "Admin", "system" => "System"][$state["cancelled_by_role"] ?? ""] ?? "Not recorded") ?></p>
        <?php elseif (empty($state["notice"]) && empty($state["unpaid_notice"])): ?>
            <p class="auth-subtitle">Please use the website messaging system for assistance with this order.</p>
        <?php endif; ?>

        <p><a href="<?= e(url("track-order.php?order=" . $orderId)) ?>">View order</a></p>
        <p><a href="<?= e(url("contact.php?context=order&id=" . $orderId)) ?>">Message Lelo about this order</a></p>
        <?php if ($cancelled && !empty($state["unpaid_notice"])): ?><p><a href="<?= e(url("products.php")) ?>">Place a new order</a></p><?php endif; ?>
    </section>
</main>

<?php include "includes/footer.php"; ?>
