<?php

/*
 * Exchange requests
 *
 * A customer can ask to exchange a wig from a delivered or collected order.
 * - The exchange is always for the exact item bought: the same product and the
 *   same variant (length). The customer only chooses WHICH purchased item.
 * - Requests are accepted only within EXCHANGE_REQUEST_DAYS (7) calendar days of the
 *   order being marked Delivered/Collected (until 23:59 South African time on day 7).
 *   A request sent in time stays valid afterwards; the admin can still approve it.
 * The request is saved as "Pending"; the admin approves or rejects it
 * in the admin area. Customers can follow the outcome here.
 */

require_once "includes/shop.php";
require_once "includes/auth.php";
require_once "includes/orders.php";
require_once "includes/exchanges.php";

$userId = customer_id();
$errors = [];

// Wigs the customer received (delivered or collected, paid, not custom-made).
$stmt = $pdo->prepare(
    "SELECT oi.order_item_id, oi.order_id, oi.quantity, oi.variant_id, v.length, pr.product_id, pr.name, o.status AS order_status, o.completed_at,
            (SELECT COUNT(*) FROM exchange_requests x
              WHERE x.order_item_id = oi.order_item_id AND x.status <> 'Rejected') AS open_requests
     FROM order_items oi
     JOIN orders o ON o.order_id = oi.order_id
     JOIN product_variants v ON v.variant_id = oi.variant_id
     JOIN products pr ON pr.product_id = v.product_id
     WHERE o.user_id = ? AND o.status IN ('Delivered', 'Collected') AND oi.custom_request_id IS NULL
       AND EXISTS (SELECT 1 FROM payments pay WHERE pay.order_id = o.order_id
                   AND LOWER(pay.payment_status) IN ('paid', 'complete', 'completed', 'success', 'successful'))
     ORDER BY oi.order_id DESC, oi.order_item_id"
);
$stmt->execute([$userId]);
$received = array_filter($stmt->fetchAll(), fn($r) => (int) $r["open_requests"] === 0);
// Only items still inside the 7-day request window can be chosen.
$eligible = array_values(array_filter($received, fn($r) => exchange_window_open($r["completed_at"])));
$closed = array_values(array_filter($received, fn($r) => !exchange_window_open($r["completed_at"])));

/* "Body Wave Lace Front – 20\"": the exact item the customer will get again. */
function exchange_item_label(array $r): string
{
    return $r["name"] . " – " . $r["length"];
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();

    $itemId = (int) ($_POST["order_item_id"] ?? 0);
    $reason = trim($_POST["reason"] ?? "");
    $condition = trim($_POST["condition_status"] ?? "");
    $item = null;

    foreach ($eligible as $r) {
        if ((int) $r["order_item_id"] === $itemId) {
            $item = $r;
        }
    }

    if (!$item) {
        $late = array_filter($closed, fn($r) => (int) $r["order_item_id"] === $itemId);
        $errors[] = $late
            ? "Exchange requests for that wig closed " . EXCHANGE_REQUEST_DAYS . " days after it was " . (reset($late)["order_status"] === "Collected" ? "collected" : "delivered") . "."
            : "Please choose a wig from your delivered or collected orders.";
    }
    if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000) {
        $errors[] = "Please tell us why you'd like to exchange it (10 to 1000 characters).";
    }

    if (!in_array($condition, ["Unopened", "Opened unused", "Tried on", "Damaged", "Incorrect item", "Other"], true)) {
        $errors[] = "Please select the product condition.";
    }

    if (($_POST["accept_terms"] ?? "") !== "1") {
        $errors[] = "Please tick the box to confirm that you have read and accept the exchange conditions.";
    }

    $uploaded = [];
    $uploadDir = __DIR__ . "/uploads/exchanges";
    if (!$errors && !is_dir($uploadDir) && !mkdir($uploadDir, 0750, true)) {
        $errors[] = "Could not prepare image uploads. Please try again later.";
    }
    if (!$errors) {
        foreach (["photo_1", "photo_2"] as $field) {
            if (empty($_FILES[$field]) || $_FILES[$field]["error"] === UPLOAD_ERR_NO_FILE) continue;
            $file = $_FILES[$field];
            if ($file["error"] !== UPLOAD_ERR_OK || $file["size"] > 5 * 1024 * 1024) {
                $errors[] = "Each photo must be no larger than 5 MB.";
                break;
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file["tmp_name"]);
            $exts = ["image/jpeg" => "jpg", "image/png" => "png", "image/webp" => "webp"];
            if (!isset($exts[$mime]) || @getimagesize($file["tmp_name"]) === false) {
                $errors[] = "Photos must be JPG, PNG, or WEBP images.";
                break;
            }
            $name = bin2hex(random_bytes(16)) . "." . $exts[$mime];
            if (!move_uploaded_file($file["tmp_name"], $uploadDir . "/" . $name)) {
                $errors[] = "A photo could not be uploaded. Please try again.";
                break;
            }
            $uploaded[] = "uploads/exchanges/" . $name;
        }
    }

    if (!$errors && count($uploaded) < 1) {
        $errors[] = "Please upload at least one photo showing the condition of the item.";
    }

    if (!$errors) {
        $photo1 = $uploaded[0] ?? null;
        $photo2 = $uploaded[1] ?? null;
        $pdo->beginTransaction();
        try {
        // Always the exact item bought: the same product and the same variant (length).
        $desired = "Same item: " . exchange_item_label($item);
        $pdo->prepare(
            "INSERT INTO exchange_requests (customer_user_id, order_id, order_item_id, replacement_variant_id, reason, condition_status, desired_exchange, image_1, image_2, status, terms_accepted_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', NOW())"
        )->execute([$userId, $item["order_id"], $itemId, (int) $item["variant_id"], $reason, $condition, $desired, $photo1, $photo2]);

        $exchangeId = (int) $pdo->lastInsertId();
        order_notify($pdo, $userId, "Exchange", "Exchange request received for order #" . $item["order_id"] . ". We'll review it soon.",
            "exchange-requested:$exchangeId", "exchange.php#exchange-$exchangeId");
        $who = $pdo->prepare("SELECT first_name, email FROM users WHERE user_id = ?");
        $who->execute([$userId]);
        $customer = $who->fetch();
        $cfg = require __DIR__ . "/includes/config.php";
        notification_email_queue($pdo, "exchange-requested-owner:$exchangeId", $cfg["contact_email"], "New exchange request #$exchangeId",
            ($customer["first_name"] ?? "Customer") . " (" . ($customer["email"] ?? "") . ") requested an exchange for order #" . $item["order_id"]
            . "\n\nReason: " . $reason . "\nCondition: " . $condition . "\nReplacement: " . $desired,
            "admin/exchanges.php#exchange-$exchangeId");
        $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
        flash("success", "Exchange request sent. We'll review it and get back to you.");
        redirect("exchange.php");
    }
}

$stmt = $pdo->prepare(
    "SELECT x.*, v.length, pr.name, o.completed_at AS order_completed_at, o.delivery_method
     FROM exchange_requests x
     JOIN order_items oi ON oi.order_item_id = x.order_item_id
     JOIN product_variants v ON v.variant_id = oi.variant_id
     JOIN products pr ON pr.product_id = v.product_id
     JOIN orders o ON o.order_id = x.order_id
     WHERE x.customer_user_id = ? ORDER BY x.exchange_id DESC"
);
$stmt->execute([$userId]);
$mine = $stmt->fetchAll();

$pageTitle = "Exchanges";
include "includes/header.php";
?>

<main class="cart-page">

    <h1 class="shop-title cart-title">Exchanges</h1>

    <?php foreach ($errors as $err): ?>
        <p class="form-alert form-alert-error"><?= e($err) ?></p>
    <?php endforeach; ?>

    <div class="cart-layout">

        <section class="checkout-form">

            <h2>Request an exchange</h2>

            <p class="muted">Exchange requests can be sent within <?= EXCHANGE_REQUEST_DAYS ?> days of your order being delivered or collected. You'll receive the same wig in the same length you bought.</p>

            <?php if (!$eligible): ?>
                <p class="muted">Nothing is available to exchange right now.</p>
                <?php if ($closed): ?>
                    <ul class="exchange-closed">
                        <?php foreach (array_slice($closed, 0, 5) as $r): $deadline = exchange_deadline($r["completed_at"]); ?>
                            <li>Order #<?= (int) $r["order_id"] ?> – <?= e(exchange_item_label($r)) ?>: requests closed<?= $deadline ? " on " . e($deadline->format("j M Y")) : "" ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php else: ?>
                <form method="POST" enctype="multipart/form-data" action="<?= e(url("exchange.php")) ?>">
                    <?= csrf_field() ?>
                    <fieldset class="form-field exchange-items">
                        <legend>Which wig would you like to exchange?</legend>
                        <?php foreach ($eligible as $i => $r): $deadline = exchange_deadline($r["completed_at"]); $checked = (int) ($_POST["order_item_id"] ?? ($i === 0 ? $r["order_item_id"] : 0)) === (int) $r["order_item_id"]; ?>
                            <label class="exchange-item">
                                <input type="radio" name="order_item_id" value="<?= (int) $r["order_item_id"] ?>" required <?= $checked ? "checked" : "" ?>>
                                <span>
                                    <strong><?= e(exchange_item_label($r)) ?></strong>
                                    <small>Order #<?= (int) $r["order_id"] ?> · <?= e(strtolower($r["order_status"])) ?> · request by <?= e($deadline->format("D j M, H:i")) ?></small>
                                    <small class="exchange-same">You'll receive: the same <?= e($r["name"]) ?> in <?= e($r["length"]) ?></small>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <div class="form-field">
                        <label for="condition_status">Condition of the item</label>
                        <select id="condition_status" name="condition_status" required>
                            <option value="">Choose condition…</option>
                            <?php foreach (["Unopened", "Opened unused", "Tried on", "Damaged", "Incorrect item", "Other"] as $conditionOption): ?>
                                <option value="<?= e($conditionOption) ?>" <?= ($_POST["condition_status"] ?? "") === $conditionOption ? "selected" : "" ?>><?= e($conditionOption) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="reason">Why would you like to exchange it?</label>
                        <textarea id="reason" name="reason" rows="4" maxlength="1000" required><?= e($_POST["reason"] ?? "") ?></textarea>
                    </div>
                    <div class="form-field">
                        <label for="photo_1">Product photos (1–2 photos required; JPG, PNG or WEBP, max 5 MB each)</label>
                        <input id="photo_1" name="photo_1" type="file" accept="image/jpeg,image/png,image/webp">
                        <input aria-label="Second product photo" name="photo_2" type="file" accept="image/jpeg,image/png,image/webp">
                    </div>
                    <div class="address-confirm exchange-terms">
                        <p><strong>Exchange conditions</strong></p>
                        <ul>
                            <?php foreach ((require __DIR__ . "/includes/exchange_policy.php")["rules"] as $rule): ?>
                                <li><?= e($rule) ?></li>
                            <?php endforeach; ?>
                        </ul>
                        <label class="address-confirm-label">
                            <input type="checkbox" name="accept_terms" value="1" required <?= ($_POST["accept_terms"] ?? "") === "1" ? "checked" : "" ?>>
                            <span>I have read and accept the exchange conditions, and I confirm that the information and photos I am sending are true.</span>
                        </label>
                    </div>
                    <button type="submit" class="form-button">SEND REQUEST</button>
                </form>
            <?php endif; ?>

        </section>

        <aside class="cart-summary">

            <h2>My exchange requests</h2>

            <?php if (!$mine): ?><p class="muted">No requests yet.</p><?php endif; ?>

            <?php foreach ($mine as $x): [$xSteps, $xAt] = exchange_steps($x); ?>
                <div class="appt exchange-card" id="exchange-<?= (int) $x["exchange_id"] ?>">
                    <p class="summary-row"><strong><?= e($x["name"]) ?> (<?= e($x["length"]) ?>)</strong><span class="pill <?= e(exchange_status_class($x["status"])) ?>"><?= e(exchange_status_label($x["status"])) ?></span></p>
                    <p class="muted">Exchange #<?= (int) $x["exchange_id"] ?> · order #<?= (int) $x["order_id"] ?> · requested <?= e(sa_format($x["request_date"], "j M Y")) ?></p>

                    <?php if ($x["status"] !== "Rejected"): ?>
                        <ol class="exchange-steps" aria-label="Exchange progress">
                            <?php foreach ($xSteps as $i => $stepLabel): ?>
                                <li class="<?= $i < $xAt || $x["status"] === "Completed" ? "is-done" : ($i === $xAt ? "is-current" : "") ?>"><?= e($stepLabel) ?></li>
                            <?php endforeach; ?>
                        </ol>
                    <?php endif; ?>

                    <?php if ($x["status"] === "Pending"): ?>
                        <p class="muted">Lelo is reviewing your request. You'll get an email when she has decided.</p>
                    <?php elseif ($x["status"] === "Approved"): ?>
                        <div class="exchange-next">
                            <strong>Next: return the wig</strong>
                            <p><?= e(exchange_return_instructions($x)) ?></p>
                            <?php if ($x["return_method"] === "dropoff"): ?>
                                <p><a class="acc-link" href="<?= e(url("appointments.php")) ?>">Book a drop-off time</a></p>
                            <?php endif; ?>
                        </div>
                    <?php elseif ($x["status"] === "Received"): ?>
                        <p class="exchange-next">We've received your wig and are checking it. Your replacement will be sent next.</p>
                    <?php elseif ($x["status"] === "Replacement Sent"): ?>
                        <div class="exchange-next">
                            <strong>Your replacement is on its way with <?= e(order_courier_name()) ?></strong>
                            <p>Waybill <strong class="exchange-waybill"><?= e($x["replacement_waybill"]) ?></strong></p>
                            <p><a class="acc-link" href="<?= e(order_tracking_url($x["replacement_waybill"])) ?>" target="_blank" rel="noopener noreferrer">Track with <?= e(order_courier_name()) ?> ↗</a></p>
                        </div>
                    <?php elseif ($x["status"] === "Ready for Collection"): ?>
                        <p class="exchange-next"><strong>Your replacement is ready to collect</strong><br><?= e(order_collection_address()) ?>. Collections are by appointment.</p>
                    <?php elseif ($x["status"] === "Completed"): ?>
                        <p class="muted">Completed <?= e(sa_format($x["completed_at"], "j M Y")) ?>.</p>
                    <?php elseif ($x["status"] === "Rejected"): ?>
                        <p class="exchange-next exchange-declined"><strong>Declined.</strong> <?= e($x["rejection_reason"] ?: "Please message Lelo for details.") ?></p>
                    <?php endif; ?>

                    <?php if (!empty($x["admin_message"]) && $x["status"] !== "Rejected"): ?>
                        <p class="muted">Message from Lelo: <?= e($x["admin_message"]) ?></p>
                    <?php endif; ?>

                    <details class="exchange-details">
                        <summary>Your request</summary>
                        <p><?= e($x["reason"]) ?></p>
                        <p class="muted">Condition: <?= e($x["condition_status"] ?? "Not provided") ?> · Replacement: the same <?= e($x["name"]) ?> in <?= e($x["length"]) ?></p>
                        <?php foreach (["image_1", "image_2"] as $photo): $photoUrl = local_image_url($x[$photo] ?? null); if ($photoUrl): ?>
                            <a href="<?= e($photoUrl) ?>" target="_blank" rel="noopener"><img src="<?= e($photoUrl) ?>" alt="Exchange request product photo" <?= image_size_attributes($x[$photo]) ?> loading="lazy" style="width:110px;height:110px;object-fit:cover;display:inline-block;margin:8px 8px 0 0"></a>
                        <?php endif; endforeach; ?>
                    </details>
                    <p><a class="acc-link" href="<?= e(url('contact.php?context=exchange&id=' . (int) $x['exchange_id'])) ?>">Message Lelo about this exchange</a></p>
                </div>
            <?php endforeach; ?>

        </aside>

    </div>

</main>

<?php include "includes/footer.php"; ?>
