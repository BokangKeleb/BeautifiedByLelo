<?php

/*
 * Hands the customer over to PayFast.
 *
 * The page builds a signed form with the order details and submits it
 * to PayFast automatically (a button is shown in case JavaScript is off).
 */

require_once "includes/shop.php";
require_once "includes/auth.php";
require_once "includes/orders.php";
require_once "includes/payfast.php";

$orderId = (int) ($_GET["order"] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM orders WHERE order_id = ? AND user_id = ?");
$stmt->execute([$orderId, customer_id()]);
$order = $stmt->fetch();

if (!$order) {
    flash("error", "We couldn't find that order.");
    redirect("account.php");
}

order_expire_unpaid($pdo, $orderId);
$state = order_payment_state($pdo, $orderId);
if (!$state['can_pay']) {
    if ($state['notice']) { flash('error', $state['notice']); }
    redirect('track-order.php?order=' . $orderId);
}
$handoff = $_SESSION['checkout_payment_handoffs'][$orderId] ?? null;
unset($_SESSION['checkout_payment_handoffs'][$orderId]);
if (!$handoff || (int)($handoff['user_id'] ?? 0) !== (int)customer_id()
    || (int)($handoff['created_at'] ?? 0) < time() - ORDER_HOLD_MINUTES * 60) {
    flash('error', 'This unpaid order cannot be resumed. Please place a new order to try again.');
    redirect('track-order.php?order=' . $orderId);
}
$stmt = $pdo->prepare("SELECT first_name, last_name, email FROM users WHERE user_id = ?");
$stmt->execute([customer_id()]);
$customer = $stmt->fetch();
// Build first, then commit a handoff marker before rendering the signed form.
$fields = payfast_checkout_fields($order, $customer);
try {
    $order = order_begin_payment($pdo, $orderId, (int)customer_id());
} catch (DomainException $e) {
    flash('error', $e->getMessage());
    redirect('track-order.php?order=' . $orderId);
}
$pageTitle = "Pay for your order";
$pageScripts = ["js/pay.js"];

include "includes/header.php";
?>

<main class="auth-page">
    <section class="auth-card" style="text-align:center">

        <h1 class="auth-title">Taking you to PayFast…</h1>
        <p class="auth-subtitle">
            Order #<?= (int) $orderId ?> – <strong>R <?= e(number_format((float) $order["total_amount"], 2)) ?></strong><br>
            Please don't close this page.
        </p>

        <form method="POST" action="<?= e(payfast_process_url()) ?>" id="payfast-form">
            <?php foreach ($fields as $name => $value): ?>
                <input type="hidden" name="<?= e($name) ?>" value="<?= e($value) ?>">
            <?php endforeach; ?>
            <button type="submit" class="form-button">PAY NOW WITH PAYFAST</button>
        </form>

        <p class="auth-switch">
            <a href="<?= e(url("contact.php?context=order&id=" . $orderId)) ?>">Message us about this order</a>
        </p>

        <?php if (payfast_config()["mode"] !== "live"): ?>
            <p class="muted" style="margin-top:12px;font-size:12px">Test mode: no real money is taken.</p>
        <?php endif; ?>

    </section>
</main>

<?php include "includes/footer.php"; ?>
