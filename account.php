<?php

/*
 * My account: a customer dashboard.
 *
 * Tabs (account.php?tab=...): overview, orders, requests (custom wigs), appointments,
 * reviews, messages, profile. Every tab is rendered by PHP (no JavaScript needed);
 * old links such as account.php#requests are forwarded to the right tab by a tiny script.
 */

require_once "includes/shop.php";
require_once "includes/auth.php";
require_once "includes/orders.php";
require_once "includes/security.php";
require_once "includes/messages.php";

order_expire_unpaid($pdo);

$userId = customer_id();
$errors = [];
require_once __DIR__ . "/includes/custom_wigs.php";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();

    if (($_POST["action"] ?? "") === "read_notification") {
        message_notification_mark_read($pdo, (int) ($_POST["notification_id"] ?? 0), (int) $userId);
        redirect("account.php?tab=messages#notification-" . (int) ($_POST["notification_id"] ?? 0));
    }

    // Accept or decline a quotation for a custom wig request.
    if (($_POST["action"] ?? "") === "quote") {
        $requestId = (int) ($_POST["request_id"] ?? 0);
        $accept = ($_POST["answer"] ?? "") === "accept";
        $answer = $accept ? "Accepted" : "Declined";

        $pdo->beginTransaction();
        try {
        $quoteRedirect = "account.php?tab=requests";
        $done = $pdo->prepare("UPDATE custom_wig_requests SET status = ? WHERE request_id = ? AND user_id = ? AND status = 'Quoted'");
        $done->execute([$answer, $requestId, $userId]);

        if ($done->rowCount() === 0) {
            flash("error", "That quotation is no longer open.");
        } elseif ($accept) {
            $problem = custom_request_add_to_cart($pdo, $userId, $requestId);
            if ($problem === "") {
                custom_request_tell_customer($pdo, $requestId,
                    "Thank you for accepting the quotation for custom wig request #$requestId. It is now in your cart: please complete your order and payment so we can start making your wig.",
                    "custom-quote-accepted:$requestId");
                flash("success", "Quotation accepted! Your custom wig is in your cart. Complete your order to start the wig.");
                $quoteRedirect = "cart.php";
            }
            if ($problem !== "") { flash("error", $problem); }
        } else {
            flash("success", "No problem. The request was marked as declined.");
        }
        if ($done->rowCount() > 0) {
            $cfg = require __DIR__ . "/includes/config.php";
            notification_email_queue($pdo, "custom-quote-answer-owner:$requestId:$answer", $cfg["contact_email"], "Custom wig quotation " . strtolower($answer) . " (#$requestId)",
                "The customer " . strtolower($answer) . " the quotation for custom wig request #$requestId. Sign in to view the request.",
                "admin/custom-requests.php#request-$requestId");
        }
        $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
        redirect($quoteRedirect);
    }

    // Put an accepted custom wig back in the cart (for example after an unpaid order expired).
    if (($_POST["action"] ?? "") === "cart_custom") {
        $problem = custom_request_add_to_cart($pdo, $userId, (int) ($_POST["request_id"] ?? 0));
        if ($problem === "") {
            flash("success", "Your custom wig is in your cart.");
            redirect("cart.php");
        }
        flash("error", $problem);
        redirect("account.php?tab=requests");
    }

    // Change password (needs the current password).
    if (($_POST["action"] ?? "") === "password") {

        $stmt = $pdo->prepare("SELECT password_hash, email, first_name, last_name FROM users WHERE user_id = ?");
        $stmt->execute([$userId]);
        $u = $stmt->fetch();

        $new = $_POST["new_password"] ?? "";

        if (($wait = throttle_wait($pdo, "customer", $u["email"])) > 0) {
            $errors[] = wait_text($wait);
        } elseif (!password_verify($_POST["current_password"] ?? "", $u["password_hash"])) {
            throttle_fail($pdo, "customer", $u["email"]);
            $errors[] = "Your current password is not correct.";
        } else {
            $problem = password_problem_text(password_problems($new, $u["email"], $u["first_name"], $u["last_name"]));
            if ($problem !== "") { $errors[] = $problem; }
            if ($new !== ($_POST["confirm_password"] ?? "")) { $errors[] = "The two new passwords do not match."; }
        }

        if (!$errors) {
            $pdo->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?")->execute([password_hash($new, PASSWORD_DEFAULT), $userId]);
            session_regenerate_id(true);
            flash("success", "Your password was changed.");
            redirect("account.php?tab=profile");
        }

    } else {

    $first = trim($_POST["first_name"] ?? "");
    $last = trim($_POST["last_name"] ?? "");
    $phone = trim($_POST["phone"] ?? "");
    $address = trim($_POST["address"] ?? "");

    if ($first === "" || $last === "") {
        $errors[] = "Please enter your first and last name.";
    }
    if ($phone !== "") {
        $normal = normalise_phone($phone);
        if ($normal === null) {
            $errors[] = "That doesn't look like a South African phone number (e.g. 072 123 4567).";
        } else {
            $phone = $normal;
        }
    }

    if (!$errors) {
        $pdo->prepare("UPDATE users SET first_name = ?, last_name = ?, phone = ?, address = ? WHERE user_id = ?")
            ->execute([$first, $last, $phone ?: null, $address ?: null, $userId]);
        $_SESSION["first_name"] = $first;
        flash("success", "Your details were saved.");
        redirect("account.php?tab=profile");
    }

    }
}

/* ======================================================================
 * DATA FOR THE DASHBOARD
 * ====================================================================== */

$tabs = [
    "overview"     => "Overview",
    "orders"       => "Orders",
    "requests"     => "Custom wigs",
    "appointments" => "Appointments",
    "reviews"      => "Reviews",
    "messages"     => "Messages",
    "profile"      => "Profile & security",
];
$tab = $_GET["tab"] ?? "overview";
if (!isset($tabs[$tab])) {
    $tab = "overview";
}
if ($errors) {
    $tab = "profile"; // the forms with errors live on the profile tab
}

$stmt = $pdo->prepare("SELECT first_name, last_name, email, phone, address, created_at FROM users WHERE user_id = ?");
$stmt->execute([$userId]);
$me = $stmt->fetch();
$initials = strtoupper(mb_substr($me["first_name"], 0, 1) . mb_substr($me["last_name"], 0, 1));

// Orders, newest first.
$stmt = $pdo->prepare(
    "SELECT o.order_id, o.order_date, o.completed_at, o.tracking_number, o.courier_name, o.status, o.total_amount, o.delivery_method, o.payment_submitted_at, p.payment_status
     FROM orders o LEFT JOIN payments p ON p.order_id = o.order_id
     WHERE o.user_id = ?
     ORDER BY o.order_id DESC"
);
$stmt->execute([$userId]);
$orders = $stmt->fetchAll();
$paymentStates = [];
foreach ($orders as &$order) {
    $state = order_payment_state($pdo, (int) $order["order_id"]);
    $paymentStates[(int) $order["order_id"]] = $state;
    $order = array_replace($order, $state);
}
unset($order);

// The items of all those orders, in one query (for thumbnails and names).
$itemsByOrder = [];
$stmt = $pdo->prepare(
    "SELECT oi.order_id, oi.quantity, oi.custom_request_id, pr.product_id, pr.name, pr.image_url, v.length
     FROM order_items oi
     JOIN orders o ON o.order_id = oi.order_id
     JOIN product_variants v ON v.variant_id = oi.variant_id
     JOIN products pr ON pr.product_id = v.product_id
     WHERE o.user_id = ?
     ORDER BY oi.order_item_id"
);
$stmt->execute([$userId]);
foreach ($stmt->fetchAll() as $it) {
    $itemsByOrder[(int) $it["order_id"]][] = $it;
}

$stmt = $pdo->prepare("SELECT * FROM custom_wig_requests WHERE user_id = ? ORDER BY request_id DESC");
$stmt->execute([$userId]);
$requests = $stmt->fetchAll();

$stmt = $pdo->prepare(
    "SELECT appointment_id, appointment_type, appointment_date, TIME_FORMAT(start_time, '%H:%i') AS t, status, notes, admin_note
     FROM appointments WHERE user_id = ? ORDER BY appointment_date DESC, start_time DESC"
);
$stmt->execute([$userId]);
$appointments = $stmt->fetchAll();
$upcoming = array_reverse(array_values(array_filter($appointments,
    fn($a) => $a["appointment_date"] >= sa_today() && in_array($a["status"], ["Pending", "Confirmed"], true))));
$pastAppointments = array_values(array_filter($appointments, fn($a) => !in_array($a, $upcoming, true)));

$notes = message_customer_updates($pdo, (int) $userId, $tab === 'messages' ? 0 : 40);
$conversationThreads = in_array($tab, ['overview', 'messages'], true) ? message_customer_threads($pdo, (int) $userId) : [];
$selectedConversation = $tab === 'messages' ? (int) ($_GET['conversation'] ?? 0) : 0;
foreach ($conversationThreads as $thread) {
    if ((int) $thread['id'] === $selectedConversation) {
        message_mark_read($pdo, $selectedConversation, 'customer', (int) $userId, message_read_snapshot($thread, $thread['replies']));
        break;
    }
}
$messageUnread = message_unread_state($pdo, 'customer', (int) $userId);
$unread = (int) $messageUnread['unread'];

// My reviews, and the delivered shop wigs I have not reviewed yet.
$stmt = $pdo->prepare(
    "SELECT r.product_id, r.rating, r.comment, r.review_date, r.order_id, pr.name, pr.image_url
     FROM reviews r JOIN products pr ON pr.product_id = r.product_id
     WHERE r.user_id = ? ORDER BY r.review_date DESC"
);
$stmt->execute([$userId]);
$myReviews = $stmt->fetchAll();
$reviewedIds = array_map(fn($r) => (int) $r["product_id"], $myReviews);

$toReview = [];
foreach ($orders as $o) {
    if (!order_is_complete($o["status"]) || $o["payment_status"] !== "Paid") {
        continue;
    }
    foreach ($itemsByOrder[(int) $o["order_id"]] ?? [] as $it) {
        $pid = (int) $it["product_id"];
        if ($it["custom_request_id"] === null && !in_array($pid, $reviewedIds, true) && !isset($toReview[$pid])) {
            $toReview[$pid] = $it + ["order_id" => $o["order_id"]];
        }
    }
}

$stmt = $pdo->prepare("SELECT COUNT(*) FROM exchange_requests WHERE customer_user_id = ? AND status NOT IN ('Rejected', 'Completed', 'Declined')");   // still in progress
$stmt->execute([$userId]);
$openExchanges = (int) $stmt->fetchColumn();

/* ---------- helpers for the view ---------- */

function acc_status_class(string $status): string
{
    return "st-" . strtolower(preg_replace("/[^a-z]+/i", "-", $status));
}

/* Customer-friendly status name for an order. */
function acc_status_text(array $o): string
{
    if ($o["status"] === "Pending") {
        return !empty($o["uncertain"]) ? "Confirming payment" : (!empty($o["paid"]) ? "Payment received" : "Not paid");
    }
    return match ($o["status"]) {
        "Ready for Collection" => "Ready to collect",
        "Ready for Delivery"   => "Ready to ship",
        default                => $o["status"],
    };
}

/* How far along an order is, 0-100 (for the little progress bar). */
function acc_progress(array $o): int
{
    $steps = order_flow($o["delivery_method"]);
    $i = array_search($o["status"], $steps, true);
    return $i === false ? 0 : (int) round($i / (count($steps) - 1) * 100);
}

$activeStatuses = ["Confirmed", "Processing", "Ready for Delivery", "Ready for Collection", "Shipped"];
$inProgress = array_filter($orders, fn($o) => in_array($o["status"], $activeStatuses, true));

// "Things that need you" for the overview.
$todo = [];
foreach ($requests as $r) {
    if ($r["status"] === "Quoted") {
        $todo[] = ["Your custom wig quotation is ready", "Request #" . $r["request_id"] . " · " . money($r["quotation"]), "account.php?tab=requests#req-" . $r["request_id"], "View quote"];
    } elseif ($r["status"] === "Accepted" && custom_request_place($pdo, (int) $r["request_id"]) === "cart") {
        $todo[] = ["Your custom wig is in your cart", "Complete your order so we can start making it", "checkout.php", "Checkout"];
    }
}
foreach ($orders as $o) {
    if (!empty($paymentStates[(int) $o["order_id"]]["unpaid_notice"]) && $o["status"] === "Pending") {
        $todo[] = ["Order #" . $o["order_id"] . " has not been paid for", "It will be automatically cancelled after 60 minutes. Place a new order to try again.", "track-order.php?order=" . $o["order_id"], "View order"];
    }
}
if ($toReview) {
    $first = reset($toReview);
    $todo[] = ["How is your " . $first["name"] . "?", "Share a quick review to help other customers", "review.php?order=" . $first["order_id"], "Write a review"];
}
if ($unread > 0) {
    $todo[] = ["New messages and updates", "Open a conversation to read and reply", "account.php?tab=messages", "Read"];
}

$orderFilter = $_GET["show"] ?? "all";
$shownOrders = match ($orderFilter) {
    "active"    => array_filter($orders, fn($o) => in_array($o["status"], $activeStatuses, true) || $o["status"] === "Pending"),
    "delivered" => array_filter($orders, fn($o) => order_is_complete($o["status"])),
    "cancelled" => array_filter($orders, fn($o) => $o["status"] === "Cancelled"),
    default     => $orders,
};

$pageTitle = "My account";
$pageStyles = ['css/conversations.css'];
include "includes/header.php";

/* One order card (used on the overview and the orders tab). */
$orderCard = function (array $o) use ($pdo, $itemsByOrder, $paymentStates) {
    $id = (int) $o["order_id"];
    $paymentState = $paymentStates[$id];
    $items = $itemsByOrder[$id] ?? [];
    $count = array_sum(array_map(fn($i) => (int) $i["quantity"], $items));
    $canReview = order_is_complete($o["status"]) && $o["payment_status"] === "Paid"
        && array_filter($items, fn($i) => $i["custom_request_id"] === null);
    ?>
    <article class="acc-order">
        <header class="acc-order-head">
            <div><span class="acc-label">Order</span><strong>#<?= $id ?></strong></div>
            <div><span class="acc-label">Placed</span><?= e(sa_format($o["order_date"], "j M Y")) ?></div>
            <div><span class="acc-label">Total</span><?= e(money($o["total_amount"], 2)) ?></div>
            <div><span class="acc-label"><?= e($o["delivery_method"] === "Collection" ? "Collection" : "Delivery") ?></span><?= e(order_payment_label($paymentState)) ?></div>
            <span class="acc-status <?= e(acc_status_class($o["status"])) ?>"><?= e(acc_status_text($o)) ?></span>
        </header>
        <div class="acc-order-body">
            <div class="acc-thumbs">
                <?php foreach (array_slice($items, 0, 3) as $it): ?>
                    <?php $photo = $it["custom_request_id"] ? null : product_photo($it["image_url"]); ?>
                    <span class="acc-thumb"><?php if ($photo): ?><img src="<?= e($photo) ?>" alt="" <?= image_size_attributes($it["image_url"]) ?> loading="lazy"><?php else: ?><?= e(mb_substr($it["custom_request_id"] ? "Custom" : $it["name"], 0, 1)) ?><?php endif; ?></span>
                <?php endforeach; ?>
                <?php if (count($items) > 3): ?><span class="acc-thumb acc-thumb-more">+<?= count($items) - 3 ?></span><?php endif; ?>
            </div>
            <div class="acc-order-names">
                <p><?= e(implode(", ", array_map(fn($i) => $i["custom_request_id"] ? "Custom wig (request #" . $i["custom_request_id"] . ")" : $i["name"] . " · " . $i["length"], $items)) ?: "Order") ?></p>
                <p class="muted"><?= $count ?> item<?= $count === 1 ? "" : "s" ?></p>
                <?php if ($o["status"] === "Shipped" && !empty($o["tracking_number"])): ?>
                    <p class="acc-waybill">With <?= e($o["courier_name"] ?: order_courier_name()) ?> · waybill <strong><?= e($o["tracking_number"]) ?></strong></p>
                <?php endif; ?>
                <?php if (!in_array($o["status"], ["Cancelled"], true)): ?>
                    <div class="acc-progress" role="progressbar" aria-valuenow="<?= acc_progress($o) ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Order progress"><span style="width:<?= max(4, acc_progress($o)) ?>%"></span></div>
                <?php endif; ?>
            </div>
            <div class="acc-order-actions">
                <a class="acc-btn acc-btn-dark" href="<?= e(url("track-order.php?order=" . $id)) ?>"><?= order_is_complete($o["status"]) || $o["status"] === "Cancelled" ? "View order" : "Track order" ?></a>
                <a class="acc-btn" href="<?= e(url('contact.php?context=order&id=' . $id)) ?>">Message Lelo</a>
                <?php if ($o["status"] === "Cancelled" && !empty($paymentState["unpaid_notice"])): ?>
                    <a class="acc-btn" href="<?= e(url("products.php")) ?>">Place a new order</a>
                <?php endif; ?>
                <?php if ($canReview): ?>
                    <a class="acc-btn" href="<?= e(url("review.php?order=" . $id)) ?>">Review</a>
                <?php endif; ?>
                <?php if ($canReview && exchange_window_open($o["completed_at"] ?? null)): ?>
                    <a class="acc-btn acc-btn-link" href="<?= e(url("exchange.php")) ?>">Exchange</a>
                <?php endif; ?>
            </div>
        </div>
        <?php if (!empty($paymentState["notice"])): ?>
            <p class="muted" style="padding:0 20px 16px"><?= e($paymentState["notice"]) ?></p>
        <?php endif; ?>
        <?php if (!empty($paymentState["unpaid_notice"])): ?>
            <p class="muted" style="padding:0 20px 16px"><?= e($paymentState["unpaid_notice"]) ?></p>
        <?php endif; ?>
        <?php if ($o["status"] === "Cancelled"): ?>
            <div style="padding:0 20px 16px">
                <p><strong>Cancellation reason:</strong> <?= nl2br(e($o["cancellation_reason"] ?: "Reason not recorded")) ?></p>
                <p class="muted">Cancelled at: <?= e(sa_format($o["cancelled_at"], "j M Y, H:i", "Time not recorded")) ?>. Cancelled by: <?= e(["customer" => "Customer", "admin" => "Admin", "system" => "System"][$o["cancelled_by_role"] ?? ""] ?? "Not recorded") ?>.</p>
            </div>
        <?php endif; ?>
    </article>
    <?php
};
?>

<main class="acc-page">

    <!-- Welcome header -->
    <section class="acc-hero">
        <div class="acc-avatar" aria-hidden="true"><?= e($initials) ?></div>
        <div class="acc-hello">
            <p class="acc-kicker">My account</p>
            <h1>Hi, <?= e($me["first_name"]) ?></h1>
            <p class="muted"><?= e($me["email"]) ?><?php if (!empty($me["created_at"])): ?> · Member since <?= e(date("F Y", strtotime($me["created_at"]))) ?><?php endif; ?></p>
        </div>
        <div class="acc-hero-actions">
            <a class="acc-btn acc-btn-dark" href="<?= e(url("products.php")) ?>">Shop wigs</a>
            <a class="acc-btn" href="<?= e(url("appointments.php")) ?>">Book appointment</a>
        </div>
    </section>

    <div class="acc-layout">

        <!-- Navigation: a sidebar on laptops, a scrollable tab bar on phones -->
        <nav class="acc-nav" aria-label="My account">
            <?php foreach ($tabs as $key => $label): ?>
                <a href="<?= e(url("account.php?tab=" . $key)) ?>" class="<?= $tab === $key ? "is-active" : "" ?>" <?= $tab === $key ? 'aria-current="page"' : "" ?>>
                    <?= e($label) ?>
                    <?php if ($key === "messages"): ?><span class="acc-badge" data-message-unread <?= $unread === 0 ? 'hidden' : '' ?>><?= $unread ?></span><?php endif; ?>
                    <?php if ($key === "reviews" && $toReview): ?><span class="acc-badge acc-badge-soft"><?= count($toReview) ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
            <a href="<?= e(url("exchange.php")) ?>">Exchanges<?php if ($openExchanges): ?><span class="acc-badge acc-badge-soft"><?= $openExchanges ?></span><?php endif; ?></a>
            <a href="<?= e(url("logout.php")) ?>" class="acc-nav-out">Log out</a>
        </nav>

        <div class="acc-main">

        <?php if ($tab === "overview"): ?>

            <div class="acc-stats">
                <a href="<?= e(url("account.php?tab=orders")) ?>" class="acc-stat"><strong><?= count($orders) ?></strong><span>Orders</span></a>
                <a href="<?= e(url("account.php?tab=orders&show=active")) ?>" class="acc-stat"><strong><?= count($inProgress) ?></strong><span>In progress</span></a>
                <a href="<?= e(url("account.php?tab=appointments")) ?>" class="acc-stat"><strong><?= count($upcoming) ?></strong><span>Upcoming appointments</span></a>
                <a href="<?= e(url("account.php?tab=messages")) ?>" class="acc-stat"><strong data-message-total><?= $unread ?></strong><span>Unread messages and updates</span></a>
            </div>

            <?php if ($todo): ?>
                <section class="acc-card">
                    <h2 class="acc-h2">Needs your attention</h2>
                    <ul class="acc-todo">
                        <?php foreach ($todo as [$title, $sub, $link, $cta]): ?>
                            <li <?= $link === 'account.php?tab=messages' ? 'data-message-unread' : '' ?>>
                                <span class="acc-dot" aria-hidden="true"></span>
                                <div><strong><?= e($title) ?></strong><p class="muted"><?= e($sub) ?></p></div>
                                <a class="acc-btn acc-btn-dark" href="<?= e(url($link)) ?>"><?= e($cta) ?></a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>

            <section class="acc-section">
                <div class="acc-section-head"><h2 class="acc-h2">Latest order</h2><?php if ($orders): ?><a href="<?= e(url("account.php?tab=orders")) ?>">All orders →</a><?php endif; ?></div>
                <?php if ($orders): ?>
                    <?php $orderCard($orders[0]); ?>
                <?php else: ?>
                    <div class="acc-empty"><strong>No orders yet</strong><p class="muted">When you buy a wig it will show up here, with live tracking.</p><a class="acc-btn acc-btn-dark" href="<?= e(url("products.php")) ?>">Start shopping</a></div>
                <?php endif; ?>
            </section>

            <div class="acc-grid-2">
                <section class="acc-card">
                    <div class="acc-section-head"><h2 class="acc-h2">Next appointment</h2><a href="<?= e(url("account.php?tab=appointments")) ?>">All →</a></div>
                    <?php if ($upcoming): $a = $upcoming[0]; ?>
                        <div class="acc-appt">
                            <div class="acc-date"><span><?= e(date("M", strtotime($a["appointment_date"]))) ?></span><strong><?= e(date("j", strtotime($a["appointment_date"]))) ?></strong></div>
                            <div><strong><?= e($a["appointment_type"]) ?></strong><p class="muted"><?= e(date("l", strtotime($a["appointment_date"]))) ?> at <?= e($a["t"]) ?> · <?= e($a["status"]) ?></p></div>
                        </div>
                    <?php else: ?>
                        <p class="muted">Nothing booked. <a href="<?= e(url("appointments.php")) ?>" class="acc-link">Book a consultation or fitting</a></p>
                    <?php endif; ?>
                </section>
                <section class="acc-card">
                    <div class="acc-section-head"><h2 class="acc-h2">Recent updates</h2><a href="<?= e(url("account.php?tab=messages")) ?>">All →</a></div>
                    <?php if ($notes): ?>
                        <ul class="acc-mini-msgs">
                            <?php foreach (array_slice($notes, 0, 3) as $n): ?>
                                <li class="<?= $n["status"] === "Unread" ? "is-unread" : "" ?>"><span class="muted"><?= e(date("j M", strtotime($n["sent_date"]))) ?></span> <?= e(mb_strimwidth($n["message"], 0, 90, "…")) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p class="muted">No updates yet. Order and appointment updates will appear here.</p>
                    <?php endif; ?>
                </section>
            </div>

            <?php if ($conversationThreads): ?>
                <section class="acc-card">
                    <div class="acc-section-head"><h2 class="acc-h2">Your conversations</h2><a href="<?= e(url('account.php?tab=messages')) ?>">View all</a></div>
                    <?php foreach (array_slice($conversationThreads, 0, 3) as $conversationPreview):
                        $previewContext = ($conversationPreview['context_type'] ?? 'general') !== 'general'
                            ? message_context_resolve($pdo, $conversationPreview['context_type'], (int) ($conversationPreview['context_id'] ?? 0), (int) $userId) : null;
                    ?>
                        <a class="conversation-recent" href="<?= e(url('account.php?tab=messages&conversation=' . (int) $conversationPreview['id'] . '#conversation-' . (int) $conversationPreview['id'])) ?>"><strong><?= e($conversationPreview['subject']) ?></strong> <small class="message-unread-badge" data-message-thread-unread="<?= (int) $conversationPreview['id'] ?>" <?= empty($messageUnread['conversations'][(int) $conversationPreview['id']]) ? 'hidden' : '' ?>><?= (int) ($messageUnread['conversations'][(int) $conversationPreview['id']] ?? 0) ?> new</small><?php if ($previewContext): ?><span class="conversation-context-label">About <?= e($previewContext['label']) ?></span><?php endif; ?><span><?= ($conversationPreview['lifecycle_status'] ?? 'open') === 'open' ? 'View history and reply' : 'View saved history' ?></span></a>
                    <?php endforeach; ?>
                </section>
            <?php endif; ?>
            <section class="acc-quick">
                <a href="<?= e(url("customise.php")) ?>"><strong>Custom wig</strong><span>Send a picture, get a quote</span></a>
                <a href="<?= e(url("appointments.php")) ?>"><strong>Appointments</strong><span>Consultation, fitting, install</span></a>
                <a href="<?= e(url("exchange.php")) ?>"><strong>Exchanges</strong><span>Something not right?</span></a>
                <a href="<?= e(url("contact.php")) ?>"><strong>Help</strong><span>Send a website enquiry</span></a>
            </section>

        <?php elseif ($tab === "orders"): ?>

            <div class="acc-section-head"><h2 class="acc-h2" id="orders">My orders</h2></div>
            <div class="acc-chips">
                <?php foreach (["all" => "All", "active" => "In progress", "delivered" => "Delivered / collected", "cancelled" => "Cancelled"] as $k => $label): ?>
                    <a href="<?= e(url("account.php?tab=orders&show=" . $k)) ?>" class="<?= $orderFilter === $k ? "is-active" : "" ?>"><?= e($label) ?></a>
                <?php endforeach; ?>
            </div>
            <?php if (!$shownOrders): ?>
                <div class="acc-empty"><strong><?= $orders ? "No orders here" : "No orders yet" ?></strong><p class="muted"><?= $orders ? "Try another filter." : "Your orders will show up here." ?></p><a class="acc-btn acc-btn-dark" href="<?= e(url("products.php")) ?>">Shop wigs</a></div>
            <?php endif; ?>
            <?php foreach ($shownOrders as $o) { $orderCard($o); } ?>

        <?php elseif ($tab === "requests"): ?>

            <div class="acc-section-head"><h2 class="acc-h2" id="requests">My custom wig requests</h2><a href="<?= e(url("customise.php")) ?>">New request →</a></div>

            <?php if (!$requests): ?>
                <div class="acc-empty"><strong>No custom requests yet</strong><p class="muted">Send us a picture of the look you want and Lelo will send you a quote.</p><a class="acc-btn acc-btn-dark" href="<?= e(url("customise.php")) ?>">Request a custom wig</a></div>
            <?php endif; ?>

            <?php foreach ($requests as $r): ?>
                <?php
                $flow = ["Pending" => 0, "Reviewing" => 1, "Quoted" => 2, "Accepted" => 3, "Ordered" => 4, "Completed" => 5];
                $at = $flow[$r["status"]] ?? -1;
                ?>
                <div class="request-card acc-request" id="req-<?= (int) $r["request_id"] ?>">
                    <div class="acc-request-top">
                        <div>
                            <strong>Request #<?= (int) $r["request_id"] ?><?= $r["preferred_hairstyle"] ? " – " . e($r["preferred_hairstyle"]) : "" ?></strong>
                            <p class="muted"><?= e(implode(" · ", array_filter([$r["hair_type"], $r["colour"], custom_wig_length_label($r["length"])]))) ?> · sent <?= e(date("j M Y", strtotime($r["request_date"]))) ?></p>
                        </div>
                        <span class="pill pill-<?= e(strtolower($r["status"])) ?>"><?= e($r["status"]) ?></span>
                    </div>

                    <?php if ($at >= 0): ?>
                        <ol class="acc-flow">
                            <?php foreach (["Sent", "Reviewed", "Quoted", "Accepted", "Paid", "Ready"] as $i => $label): ?>
                                <li class="<?= $i < $at ? "is-done" : ($i === $at ? "is-current" : "") ?>"><?= e($label) ?></li>
                            <?php endforeach; ?>
                        </ol>
                    <?php endif; ?>

                    <?php if ($r["quotation"] !== null): ?>
                        <p class="quote-box">Our quotation: <strong>R <?= e(number_format((float) $r["quotation"], 2)) ?></strong></p>
                    <?php endif; ?>
                    <?php if ($r["admin_message"]): ?>
                        <p class="request-message"><strong>Message from Lelo:</strong><br><?= nl2br(e($r["admin_message"])) ?></p>
                    <?php endif; ?>
                    <p><a class="acc-link" href="<?= e(url('contact.php?context=custom&id=' . (int) $r['request_id'])) ?>">Message Lelo about this request</a></p>

                    <?php if ($r["status"] === "Quoted"): ?>
                        <form method="POST" action="<?= e(url("account.php")) ?>" style="display:flex;gap:12px;flex-wrap:wrap">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="quote">
                            <input type="hidden" name="request_id" value="<?= (int) $r["request_id"] ?>">
                            <button name="answer" value="accept" class="form-button" style="width:auto;padding:0 20px">ACCEPT QUOTE</button>
                            <button name="answer" value="decline" class="link-button">Decline</button>
                        </form>
                    <?php elseif ($r["status"] === "Accepted"): ?>
                        <?php $place = custom_request_place($pdo, (int) $r["request_id"]); ?>
                        <?php if ($place === "cart"): ?>
                            <p class="prompt-box">Your custom wig is in your cart. <a href="<?= e(url("cart.php")) ?>">Complete your order</a> to start making it.</p>
                        <?php elseif ($place === "ordered"): ?>
                            <p class="prompt-box">This custom wig is already part of an order that is waiting for payment. <a href="<?= e(url("account.php?tab=orders")) ?>">View your orders</a>.</p>
                        <?php else: ?>
                            <form method="POST" action="<?= e(url("account.php")) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="cart_custom">
                                <input type="hidden" name="request_id" value="<?= (int) $r["request_id"] ?>">
                                <button class="form-button" style="width:auto;padding:0 20px">ADD TO CART &amp; PAY</button>
                            </form>
                        <?php endif; ?>
                    <?php elseif ($r["status"] === "Ordered"): ?>
                        <p class="muted">Paid. We are making your wig and will message you here and by email.</p>
                    <?php endif; ?>

                    <?php $imgs = custom_request_images($pdo, $r); ?>
                    <?php if ($imgs): ?>
                        <div class="request-photos">
                            <?php foreach ($imgs as $img): if (product_photo($img)): ?>
                                <img src="<?= e(product_photo($img)) ?>" alt="Your inspiration photo" <?= image_size_attributes($img) ?> loading="lazy">
                            <?php endif; endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

        <?php elseif ($tab === "appointments"): ?>

            <div class="acc-section-head"><h2 class="acc-h2">My appointments</h2><a href="<?= e(url("appointments.php")) ?>">Book or cancel →</a></div>

            <p class="muted">Pending requests are awaiting Lelo's approval and do not reserve a time. Only confirmed appointments are approved.</p>
            <h3 class="acc-h3">Upcoming and pending</h3>
            <?php if (!$upcoming): ?>
                <div class="acc-empty"><strong>Nothing booked</strong><p class="muted">Book a consultation, fitting or wig installation.</p><a class="acc-btn acc-btn-dark" href="<?= e(url("appointments.php")) ?>">Book an appointment</a></div>
            <?php endif; ?>
            <?php foreach ($upcoming as $a): ?>
                <div class="acc-card acc-appt" id="appointment-<?= (int) $a['appointment_id'] ?>">
                    <div class="acc-date"><span><?= e(date("M", strtotime($a["appointment_date"]))) ?></span><strong><?= e(date("j", strtotime($a["appointment_date"]))) ?></strong></div>
                    <div style="flex:1"><strong><?= e($a["appointment_type"]) ?></strong><p class="muted"><?= e(date("l j F Y", strtotime($a["appointment_date"]))) ?> at <?= e($a["t"]) ?></p>
                        <?php if ($a["admin_note"]): ?><p class="request-message" style="margin-top:8px"><strong>From Lelo:</strong> <?= e($a["admin_note"]) ?></p><?php endif; ?><p><a class="acc-link" href="<?= e(url('contact.php?context=appointment&id=' . (int) $a['appointment_id'])) ?>">Message Lelo</a></p></div>
                    <span class="pill pill-<?= e(strtolower($a["status"])) ?>"><?= e(appointment_status_label($a["status"])) ?></span>
                </div>
            <?php endforeach; ?>

            <?php if ($pastAppointments): ?>
                <h3 class="acc-h3">Past, declined and cancelled</h3>
                <ul class="acc-list">
                    <?php foreach ($pastAppointments as $a): ?>
                        <li id="appointment-<?= (int) $a['appointment_id'] ?>"><span><?= e(date("j M Y", strtotime($a["appointment_date"]))) ?> · <?= e($a["t"]) ?> · <?= e($a["appointment_type"]) ?> <a class="acc-link" href="<?= e(url('contact.php?context=appointment&id=' . (int) $a['appointment_id'])) ?>">Message Lelo</a><?php if ($a["admin_note"]): ?><br><small>From Lelo: <?= e($a["admin_note"]) ?></small><?php endif; ?></span><span class="pill pill-<?= e(strtolower($a["status"])) ?>"><?= e(appointment_status_label($a["status"])) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

        <?php elseif ($tab === "reviews"): ?>

            <div class="acc-section-head"><h2 class="acc-h2">My reviews</h2></div>

            <?php if ($toReview): ?>
                <h3 class="acc-h3">Waiting for your review</h3>
                <div class="acc-review-grid">
                    <?php foreach ($toReview as $pid => $it): ?>
                        <div class="acc-card acc-review-item">
                            <span class="acc-thumb"><?php if (product_photo($it["image_url"])): ?><img src="<?= e(product_photo($it["image_url"])) ?>" alt="" <?= image_size_attributes($it["image_url"]) ?> loading="lazy"><?php else: ?><?= e(mb_substr($it["name"], 0, 1)) ?><?php endif; ?></span>
                            <div><strong><?= e($it["name"]) ?></strong><p class="muted">From order #<?= (int) $it["order_id"] ?></p></div>
                            <a class="acc-btn acc-btn-dark" href="<?= e(url("review.php?order=" . (int) $it["order_id"])) ?>">Write a review</a>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <h3 class="acc-h3">Reviews you wrote</h3>
            <?php if (!$myReviews): ?>
                <div class="acc-empty"><strong>No reviews yet</strong><p class="muted">You can review a wig once its order has been delivered or collected. Custom wigs are made just for you, so they are not reviewed on the shop.</p></div>
            <?php endif; ?>
            <?php foreach ($myReviews as $rv): ?>
                <div class="acc-card acc-my-review">
                    <div class="acc-section-head">
                        <strong><a href="<?= e(url("product-details.php?id=" . (int) $rv["product_id"] . "#reviews")) ?>"><?= e($rv["name"]) ?></a></strong>
                        <span class="muted"><?= e(date("j M Y", strtotime($rv["review_date"]))) ?></span>
                    </div>
                    <p class="stars" aria-label="<?= (int) $rv["rating"] ?> out of 5"><?= e(str_repeat("★", (int) $rv["rating"]) . str_repeat("☆", 5 - (int) $rv["rating"])) ?></p>
                    <?php if ($rv["comment"]): ?><p>"<?= e($rv["comment"]) ?>"</p><?php endif; ?>
                    <?php if ($rv["order_id"]): ?><a class="acc-link" href="<?= e(url("review.php?order=" . (int) $rv["order_id"])) ?>">Edit review</a><?php endif; ?>
                </div>
            <?php endforeach; ?>

        <?php elseif ($tab === "messages"): ?>

            <span id="notifications"></span>
            <div class="acc-section-head"><h2 class="acc-h2" id="messages">Messages</h2></div>
            <p class="muted">Resolved and closed enquiries stay here with their history. General enquiries close after <?= message_lifecycle_inactivity_days() ?> days without a new message; reopen one whenever you need more help.</p>
            <p class="muted">Your conversations include what you sent and every reply from Lelo. Reply below to continue the same conversation.</p>
            <p class="muted">New messages update the badge automatically. Refresh to load new replies.</p>
            <?php if (!$conversationThreads): ?>
                <div class="acc-empty"><strong>No conversations yet</strong><p class="muted">Messages you send from Contact will appear here, including those awaiting a reply.</p><a class="acc-link" href="<?= e(url('contact.php')) ?>">Start a conversation</a></div>
            <?php endif; ?>
            <?php foreach ($conversationThreads as $conversationThread):
                $conversationId = (int) $conversationThread['id'];
                $summaryContext = ($conversationThread['context_type'] ?? 'general') !== 'general'
                    ? message_context_resolve($pdo, $conversationThread['context_type'], (int) ($conversationThread['context_id'] ?? 0), (int) $userId) : null;
            ?>
                <details class="conversation-card" id="conversation-<?= $conversationId ?>" data-conversation-id="<?= $conversationId ?>" data-message-id="<?= $conversationId ?>" data-message-through="<?= message_read_snapshot($conversationThread, $conversationThread['replies']) ?>" <?= $selectedConversation === $conversationId ? 'open' : '' ?>>
                    <summary class="conversation-summary">
                        <span class="conversation-summary-meta"><strong><?= e($conversationThread['subject']) ?> <span class="message-unread-badge" data-message-thread-unread="<?= $conversationId ?>" <?= empty($messageUnread['conversations'][$conversationId]) ? 'hidden' : '' ?>><?= (int) ($messageUnread['conversations'][$conversationId] ?? 0) ?> new</span></strong><time datetime="<?= e(date('c', strtotime($conversationThread['conversation_updated_at']))) ?>"><?= e(date('j M Y, H:i', strtotime($conversationThread['conversation_updated_at']))) ?></time></span>
                        <?php if ($summaryContext): ?><span class="conversation-context-label">About <?= e($summaryContext['label']) ?></span><?php endif; ?>
                        <span class="conversation-preview">You: <?= e(mb_strimwidth($conversationThread['message'], 0, 120, '...')) ?></span>
                        <?php if (($conversationThread['lifecycle_status'] ?? 'open') !== 'open'): ?><span class="conversation-state"><?= $conversationThread['lifecycle_status'] === 'resolved' ? 'Resolved' : 'Closed after inactivity' ?> &middot; history kept</span><?php endif; ?>
                        <span class="conversation-summary-action">View history and replies</span>
                    </summary>
                    <div class="conversation-content">
                        <a class="conversation-open-link" href="<?= e(url('message.php?id=' . $conversationId)) ?>">View conversation and reply</a>
                        <?php
                        $conversationReplies = $conversationThread['replies'];
                        $conversationErrors = [];
                        $conversationReplyValue = '';
                        if (isset($_SESSION['message_reply_draft']) && (int) ($_SESSION['message_reply_draft']['user_id'] ?? 0) === (int) $userId
                            && (int) ($_SESSION['message_reply_draft']['message_id'] ?? 0) === $conversationId) {
                            $conversationReplyValue = (string) ($_SESSION['message_reply_draft']['body'] ?? '');
                            unset($_SESSION['message_reply_draft']);
                        }
                        $conversationRequestToken = bin2hex(random_bytes(32));
                        $conversationReplySource = 'account';
                        include __DIR__ . '/includes/conversation.php';
                        ?>
                    </div>
                </details>
            <?php endforeach; ?>
            <h3 class="acc-h3 conversation-updates-heading">Order and account updates</h3>
            <?php if (!$notes): ?>
                <div class="acc-empty"><strong>No updates yet</strong><p class="muted">Order, quotation and appointment updates will appear here.</p></div>
            <?php else: ?>
                <ul class="acc-messages">
                    <?php foreach ($notes as $n): ?>
                        <li id="notification-<?= (int) $n["notification_id"] ?>" data-message-notification-row="<?= (int) $n['notification_id'] ?>" class="<?= $n["status"] === "Unread" ? "is-unread" : "" ?>">
                            <div class="acc-msg-meta"><span class="acc-msg-type"><?= e($n["type"] ?: "Update") ?></span><span class="muted"><?= e(date("j M Y, H:i", strtotime($n["sent_date"]))) ?></span><span class="acc-new" data-message-notification-unread="<?= (int) $n['notification_id'] ?>" <?= $n['status'] !== 'Unread' ? 'hidden' : '' ?>>New</span></div>
                            <p><?= nl2br(e($n["message"])) ?></p>
                            <div class="message-update-actions">
                                <?php if (!empty($n['path'])): ?><a class="acc-link" href="<?= e(url($n['path'])) ?>">View update</a><?php endif; ?>
                                <form method="POST" action="<?= e(url('account.php?tab=messages')) ?>" data-message-notification-form="<?= (int) $n['notification_id'] ?>" data-message-notification-unread="<?= (int) $n['notification_id'] ?>" <?= $n['status'] !== 'Unread' ? 'hidden' : '' ?>>
                                    <?= csrf_field() ?><input type="hidden" name="action" value="read_notification"><input type="hidden" name="notification_id" value="<?= (int) $n['notification_id'] ?>"><button class="link-button" type="submit">Mark as read</button>
                                </form>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

        <?php elseif ($tab === "profile"): ?>

            <div class="acc-section-head"><h2 class="acc-h2">Profile &amp; security</h2></div>

            <?php foreach ($errors as $err): ?>
                <p class="form-alert form-alert-error"><?= e($err) ?></p>
            <?php endforeach; ?>

            <div class="acc-grid-2">
                <section class="acc-card">
                    <h3 class="acc-h3" style="margin-top:0">My details</h3>
                    <form method="POST" action="<?= e(url("account.php?tab=profile")) ?>">
                        <?= csrf_field() ?>
                        <div class="form-row">
                            <div class="form-field"><label for="first_name">First name</label>
                                <input id="first_name" name="first_name" value="<?= e($_POST["first_name"] ?? $me["first_name"]) ?>" required autocomplete="given-name"></div>
                            <div class="form-field"><label for="last_name">Last name</label>
                                <input id="last_name" name="last_name" value="<?= e($_POST["last_name"] ?? $me["last_name"]) ?>" required autocomplete="family-name"></div>
                        </div>
                        <div class="form-field"><label for="acc-email">Email</label>
                            <input id="acc-email" value="<?= e($me["email"]) ?>" disabled>
                            <small>To request an email change, <a href="<?= e(url('contact.php')) ?>">send us a website enquiry</a>.</small></div>
                        <div class="form-field"><label for="phone">Phone</label>
                            <input id="phone" name="phone" type="tel" value="<?= e($_POST["phone"] ?? $me["phone"]) ?>" autocomplete="tel"></div>
                        <div class="form-field"><label for="address">Delivery address</label>
                            <textarea id="address" name="address" rows="3" autocomplete="street-address"><?= e($_POST["address"] ?? $me["address"]) ?></textarea></div>
                        <button type="submit" class="form-button">SAVE DETAILS</button>
                    </form>
                </section>

                <section class="acc-card">
                    <h3 class="acc-h3" style="margin-top:0">Change password</h3>
                    <form method="POST" action="<?= e(url("account.php?tab=profile")) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="password">
                        <div class="form-field"><label for="current_password">Current password</label>
                            <input id="current_password" name="current_password" type="password" autocomplete="current-password" required></div>
                        <div class="form-field"><label for="new_password">New password</label>
                            <input id="new_password" name="new_password" type="password" autocomplete="new-password" required>
                            <small>At least 8 characters with upper-case, lower-case and a number.</small></div>
                        <div class="form-field"><label for="confirm_password">Confirm new password</label>
                            <input id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" required></div>
                        <button type="submit" class="form-button">CHANGE PASSWORD</button>
                    </form>
                    <p class="muted acc-secure-note">Your password is stored securely, and we will never ask for it by email or WhatsApp.</p>
                </section>
            </div>

        <?php endif; ?>

        </div>
    </div>

</main>

<script>
/* Old links such as account.php#requests open the matching tab. */
(function () {
    var map = { "#orders": "orders", "#requests": "requests", "#messages": "messages", "#notifications": "messages", "#reviews": "reviews", "#appointments": "appointments" };
    if (!/[?&]tab=/.test(location.search) && map[location.hash]) {
        location.replace("account.php?tab=" + map[location.hash]);
    }
})();
</script>

<?php include "includes/footer.php"; ?>
