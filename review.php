<?php
/*
 * Leave a review from an order.
 *
 * Reviews are written from a PAID order (the product page only shows them).
 * The wigs of an order can be reviewed once the order has been delivered or collected.
 * URL: review.php?order=ORDER_ID  (customers can only open their own orders).
 */

require_once "includes/shop.php";
require_once "includes/auth.php";
require_once "includes/orders.php";

$userId = customer_id();
$orderId = (int) ($_GET["order"] ?? $_POST["order"] ?? 0);

$stmt = $pdo->prepare(
    "SELECT o.order_id, o.status, o.order_date, p.payment_status
     FROM orders o LEFT JOIN payments p ON p.order_id = o.order_id
     WHERE o.order_id = ? AND o.user_id = ?"
);
$stmt->execute([$orderId, $userId]);
$order = $stmt->fetch();

if (!$order) {
    flash("error", "We couldn't find that order.");
    redirect("account.php");
}

$paid = $order["payment_status"] === "Paid" && $order["status"] !== "Cancelled";
$delivered = $paid && order_is_complete($order["status"]); // Delivered or Collected

// The wigs in this order (custom wigs have no shop page, so they are not listed).
$stmt = $pdo->prepare(
    "SELECT DISTINCT pr.product_id, pr.name, pr.image_url, pr.category_id
     FROM order_items oi
     JOIN product_variants v ON v.variant_id = oi.variant_id
     JOIN products pr ON pr.product_id = v.product_id
     WHERE oi.order_id = ? AND oi.custom_request_id IS NULL AND pr.name <> 'Custom wig (made to order)'"
);
$stmt->execute([$orderId]);
$products = $stmt->fetchAll();
$allowedIds = array_map(fn($p) => (int) $p["product_id"], $products);

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();

    $productId = (int) ($_POST["product_id"] ?? 0);
    $rating = (int) ($_POST["rating"] ?? 0);
    $comment = trim($_POST["comment"] ?? "");

    if (!$paid) {
        flash("error", "Only paid orders can be reviewed.");
    } elseif (!$delivered) {
        flash("error", "You can review your wig once the order has been delivered or collected.");
    } elseif (!in_array($productId, $allowedIds, true)) {
        flash("error", "That wig is not part of this order.");
    } elseif ($rating < 1 || $rating > 5) {
        flash("error", "Please choose a rating from 1 to 5 stars.");
    } elseif (mb_strlen($comment) > 1000) {
        flash("error", "Please keep your comment under 1000 characters.");
    } else {
        // One review per customer per wig: a second submit updates the first one.
        $had = $pdo->prepare("SELECT COUNT(*) FROM reviews WHERE user_id = ? AND product_id = ?");
        $had->execute([$userId, $productId]);
        $isUpdate = (int) $had->fetchColumn() > 0;

        $pdo->prepare(
            "INSERT INTO reviews (user_id, product_id, rating, comment, verified, order_id) VALUES (?, ?, ?, ?, 1, ?)
             ON DUPLICATE KEY UPDATE rating = VALUES(rating), comment = VALUES(comment), review_date = NOW(), order_id = VALUES(order_id)"
        )->execute([$userId, $productId, $rating, $comment ?: null, $orderId]);

        // Thank them and show the review where everyone sees it: on the wig's page.
        flash("success", $isUpdate ? "Thank you! Your review was updated." : "Thank you for your review! It is now on the wig's page.");
        redirect("product-details.php?id=" . $productId . "#reviews");
    }

    redirect("review.php?order=" . $orderId);
}

$mine = [];
$stmt = $pdo->prepare("SELECT product_id, rating, comment FROM reviews WHERE user_id = ?");
$stmt->execute([$userId]);
foreach ($stmt->fetchAll() as $r) {
    $mine[(int) $r["product_id"]] = $r;
}

$pageTitle = "Review order #" . $orderId;
include "includes/header.php";
?>

<main class="cart-page">

    <p class="breadcrumb"><a href="<?= e(url("account.php")) ?>">My account</a> / <a href="<?= e(url("track-order.php?order=" . $orderId)) ?>">Order #<?= (int) $orderId ?></a> / Review</p>

    <h1 class="shop-title cart-title">Review order #<?= (int) $orderId ?></h1>

    <?php if (!$paid): ?>
        <p class="form-alert form-alert-error">Reviews can only be left for paid orders. This order has not been paid.</p>
    <?php elseif (!$delivered): ?>
        <p class="prompt-box">You paid for this order, thank you! You can review your wig once it has been delivered or collected (it is <strong><?= e(strtolower($order["status"])) ?></strong> now).</p>
    <?php endif; ?>

    <?php if (!$products): ?>
        <p class="prompt-box">This order only has a custom wig. Custom wigs are made just for you, so they can't be reviewed on the shop. We'd still love to hear from you through a <a href="<?= e(url("contact.php")) ?>">website enquiry</a>.</p>
    <?php endif; ?>

    <?php foreach ($products as $p): $pid = (int) $p["product_id"]; $my = $mine[$pid] ?? null; ?>
        <section class="request-card">
            <h2 style="margin-top:0"><a href="<?= e(url("product-details.php?id=" . $pid)) ?>"><?= e($p["name"]) ?></a></h2>

            <?php if ($delivered && $my): ?>
                <div class="my-review">
                    <p class="my-review-head"><span class="stars"><?= e(str_repeat("★", (int) $my["rating"]) . str_repeat("☆", 5 - (int) $my["rating"])) ?></span> <strong>You reviewed this wig.</strong> Thank you!</p>
                    <?php if ($my["comment"]): ?><p class="muted">"<?= e($my["comment"]) ?>"</p><?php endif; ?>
                    <p><a href="<?= e(url("product-details.php?id=" . $pid . "#reviews")) ?>" style="text-decoration:underline">See it on the wig's page</a></p>
                </div>
                <details class="edit-review">
                    <summary>Edit your review</summary>
            <?php endif; ?>
            <?php if ($delivered): ?>
                <form method="POST" action="<?= e(url("review.php?order=" . $orderId)) ?>" class="review-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="order" value="<?= (int) $orderId ?>">
                    <input type="hidden" name="product_id" value="<?= $pid ?>">
                    <h3><?= $my ? "Update your review" : "Write a review" ?></h3>
                    <div class="rating-input" role="radiogroup" aria-label="Rating for <?= e($p["name"]) ?>">
                        <?php for ($n = 5; $n >= 1; $n--): ?>
                            <input type="radio" id="star<?= $pid ?>-<?= $n ?>" name="rating" value="<?= $n ?>" <?= (int) ($my["rating"] ?? 0) === $n ? "checked" : "" ?> required>
                            <label for="star<?= $pid ?>-<?= $n ?>" title="<?= $n ?> star<?= $n > 1 ? "s" : "" ?>">★</label>
                        <?php endfor; ?>
                    </div>
                    <div class="form-field" style="margin-top:12px">
                        <label for="comment<?= $pid ?>">Your comment (optional)</label>
                        <textarea id="comment<?= $pid ?>" name="comment" rows="3" maxlength="1000"><?= e($my["comment"] ?? "") ?></textarea>
                    </div>
                    <button type="submit" class="form-button"><?= $my ? "UPDATE REVIEW" : "SUBMIT REVIEW" ?></button>
                </form>
                <?php if ($my): ?></details><?php endif; ?>
            <?php elseif ($my): ?>
                <p class="muted">You reviewed this wig: <?= e(str_repeat("★", (int) $my["rating"])) ?></p>
            <?php else: ?>
                <p class="muted">Available once the order is delivered or collected.</p>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>

</main>

<?php include "includes/footer.php"; ?>
