<?php

require_once "../includes/admin_auth.php";
require_once "../includes/admin_portal.php";
require_once "../includes/orders.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/*
|--------------------------------------------------------------------------
| DATABASE CONNECTION
|--------------------------------------------------------------------------
| db.php creates a MySQLi connection called $conn.
|--------------------------------------------------------------------------
*/

if (!isset($conn) || !($conn instanceof mysqli)) {
    die("Database connection not found.");
}


/*
|--------------------------------------------------------------------------
| UPDATE ORDER STATUS
|--------------------------------------------------------------------------
*/

/* Correct the waybill number of a shipped order (e.g. a typo); the customer is sent the new number. */
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["update_waybill"])) {
    require_once "../includes/orders.php";
    $order_id = (int) ($_POST["order_id"] ?? 0);
    $waybill = order_clean_waybill($_POST["tracking_number"] ?? "");
    $stmt = $pdo->prepare("SELECT user_id, status, delivery_method, tracking_number FROM orders WHERE order_id = ?");
    $stmt->execute([$order_id]);
    $row = $stmt->fetch();
    if (!$row || $row["status"] !== "Shipped") {
        flash("error", "The waybill can only be changed while the order is Shipped.");
    } elseif (!$waybill) {
        flash("error", "Please enter a valid waybill number (letters, numbers and dashes).");
    } elseif (($usedBy = order_waybill_owner($pdo, $waybill, $order_id)) && empty($_POST["allow_shared_waybill"])) {
        flash("error", "Waybill $waybill is already on order #$usedBy. Check the number, or confirm that both orders were sent in the same parcel.");
    } elseif ($waybill === $row["tracking_number"]) {
        flash("success", "The waybill number is unchanged.");
    } else {
        $pdo->prepare("UPDATE orders SET tracking_number = ?, courier_name = ? WHERE order_id = ?")->execute([$waybill, order_courier_name(), $order_id]);
        order_notify($pdo, (int) $row["user_id"], "Order",
            "Correction: " . order_status_message($order_id, "Shipped", $row["delivery_method"], $waybill),
            "order-waybill:$order_id:$waybill", "track-order.php?order=$order_id");
        flash("success", "Waybill updated to $waybill and the customer was sent the new number.");
    }
    header("Location: orders.php?view=" . $order_id);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["update_status"])) {

    require_once "../includes/orders.php";

    $order_id = (int) ($_POST["order_id"] ?? 0);
    $status = trim($_POST["status"] ?? "");
    $back = "orders.php" . (!empty($_POST["return_view"]) ? "?view=" . $order_id : "");

    try {
        if ($status === 'Cancelled') {
            order_cancel($pdo, $order_id, (string)($_POST['cancellation_reason'] ?? ''), (int)admin_id(), 'admin');
            flash('success', "Order #$order_id is now Cancelled.");
        } else {
            $pdo->beginTransaction();
            $row = order_payment_state($pdo, $order_id, true);
            if (!$row) { throw new DomainException('That order no longer exists.'); }
            $effectivePayment = $row['fully_paid'] ? 'Paid' : null;
            if (!in_array($status, order_allowed_next($row['status'], $effectivePayment, $row['delivery_method']), true)) {
                throw new DomainException("Order #$order_id is " . $row['status'] . ', so it cannot be moved to ' . ($status ?: 'that status') . '.');
            }
            // Delivered / Collected: remember when, because the 7-day exchange window starts then.
            $pdo->prepare('UPDATE orders SET status=?, completed_at=IF(?, NOW(), completed_at) WHERE order_id=?')
                ->execute([$status, order_is_complete($status) ? 1 : 0, $order_id]);
            // Shipped: the waybill number from The Courier Guy booking is required.
            $waybill = null;
            if ($status === 'Shipped') {
                $waybill = order_clean_waybill($_POST['tracking_number'] ?? '');
                if (!$waybill) {
                    throw new DomainException('Please enter the waybill number from your courier booking (letters, numbers and dashes).');
                }
                $usedBy = order_waybill_owner($pdo, $waybill, $order_id);
                if ($usedBy && empty($_POST['allow_shared_waybill'])) {
                    throw new DomainException("Waybill $waybill is already on order #$usedBy. Check the number, or confirm that both orders were sent in the same parcel.");
                }
                $pdo->prepare('UPDATE orders SET courier_name=?, tracking_number=?, shipped_at=NOW() WHERE order_id=?')
                    ->execute([order_courier_name(), $waybill, $order_id]);
            }
            order_notify($pdo,(int)$row['user_id'],'Order',order_status_message($order_id,$status,$row['delivery_method'],$waybill),
                "order-status:$order_id:$status","track-order.php?order=$order_id");
            $pdo->commit();
            flash('success', "Order #$order_id is now $status.");
        }
    } catch (DomainException | InvalidArgumentException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        flash('error', $e->getMessage());
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    header("Location: " . $back);
    exit;
}


/*
|--------------------------------------------------------------------------
| MARK AS PAID (manual) - e.g. paid by EFT, or PayFast's notification
| did not reach the site. Offered only for unpaid orders.
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["mark_paid"])) {

    require_once "../includes/orders.php";

    $order_id = (int) ($_POST["order_id"] ?? 0);

    if ($order_id > 0) {
        order_mark_paid($pdo, $order_id, "MANUAL-" . date("Ymd") . "-A" . (int) admin_id(), "Manual (admin)");
    }

    header("Location: orders.php?view=" . $order_id);
    exit;
}


/*
|--------------------------------------------------------------------------
| VIEW SINGLE ORDER
|--------------------------------------------------------------------------
*/

$view_order = null;
$view_customer = null;
$view_items = [];
$view_payment = null;

if (isset($_GET["view"])) {

    $view_id = (int) $_GET["view"];

    /*
    | Get order
    */

    $stmt = $conn->prepare("
        SELECT *
        FROM orders
        WHERE order_id = ?
    ");

    if ($stmt) {

        $stmt->bind_param("i", $view_id);
        $stmt->execute();

        $result = $stmt->get_result();

        if ($result) {
            $view_order = $result->fetch_assoc();
        }

        $stmt->close();
    }


    /*
    | Get order items
    */

    if ($view_order) {

        $cs = $conn->prepare("SELECT first_name, last_name, email, phone FROM users WHERE user_id = ?");
        $cs->bind_param("i", $view_order["user_id"]);
        $cs->execute();
        $view_customer = $cs->get_result()->fetch_assoc();
        $cs->close();

        $stmt = $conn->prepare("
            SELECT
                oi.order_item_id,
                oi.order_id,
                oi.variant_id,
                oi.quantity,
                oi.unit_price,
                oi.subtotal,
                oi.custom_request_id,

                p.product_id,
                p.name AS product_name,

                pv.length,
                pv.style,
                pv.sku

            FROM order_items oi

            LEFT JOIN product_variants pv
                ON oi.variant_id = pv.variant_id

            LEFT JOIN products p
                ON pv.product_id = p.product_id

            WHERE oi.order_id = ?

            ORDER BY oi.order_item_id ASC
        ");

        if ($stmt) {

            $stmt->bind_param("i", $view_id);
            $stmt->execute();

            $result = $stmt->get_result();

            if ($result) {

                while ($item = $result->fetch_assoc()) {
                    $view_items[] = $item;
                }
            }

            $stmt->close();
        }


        /*
        | Get payment
        */

        $stmt = $conn->prepare("
            SELECT *
            FROM payments
            WHERE order_id = ?
            LIMIT 1
        ");

        if ($stmt) {

            $stmt->bind_param("i", $view_id);
            $stmt->execute();

            $result = $stmt->get_result();

            if ($result) {
                $view_payment = $result->fetch_assoc();
            }

            $stmt->close();
        }
    }
}


/*
|--------------------------------------------------------------------------
| GET ALL ORDERS
|--------------------------------------------------------------------------
*/

$orders = [];

$orderQuery = $conn->query("
    SELECT
        o.order_id,
        o.user_id,
        o.order_date,
        o.delivery_method,
        o.order_source,
        o.shipping_address,
        o.status,
        o.total_amount,

        u.first_name,
        u.last_name,
        u.email AS customer_email,

        p.payment_status,
        p.payment_method,
        p.transaction_reference

    FROM orders o

    LEFT JOIN users u
        ON u.user_id = o.user_id

    LEFT JOIN payments p
        ON o.order_id = p.order_id

    ORDER BY o.order_date DESC
");

if ($orderQuery) {

    while ($order = $orderQuery->fetch_assoc()) {
        $orders[] = $order;
    }
}

$flash = flash_take();

// Status filter for the list.
$statusFilter = $_GET["status"] ?? "";
$paymentFilter = ($_GET['payment'] ?? '') === 'pending';
$pendingPaymentCount = count(array_filter($orders, 'admin_order_payment_pending'));
$statusCounts = [];
foreach ($orders as $o) { $k = $o["status"] ?? "Pending"; $statusCounts[$k] = ($statusCounts[$k] ?? 0) + 1; }
if ($statusFilter !== "" && isset($statusCounts[$statusFilter]) === false && $statusFilter !== "Unpaid") { $statusFilter = ""; }
if ($statusFilter !== "") {
    $orders = array_values(array_filter($orders, fn($o) => $statusFilter === "Unpaid" ? (($o["payment_status"] ?? "") !== "Paid" && ($o["status"] ?? "") !== "Cancelled") : ($o["status"] ?? "Pending") === $statusFilter));
}
if ($paymentFilter) {
    $orders = array_values(array_filter($orders, 'admin_order_payment_pending'));
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Orders - Beautified By Lelo</title>
    <?php include __DIR__ . "/../includes/favicon.php"; ?>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f5f5f5;
            color: #222;
        }

        .layout {
            display: flex;
            min-height: 100vh;
        }

        /* SIDEBAR */

        .sidebar {
            width: 300px;
            background: #111;
            color: white;
            min-height: 100vh;
            position: fixed;
            left: 0;
            top: 0;
            bottom: 0;
        }

        .brand {
            font-size: 27px;
            font-weight: bold;
            padding: 28px 20px;
        }

        .nav a {
            display: block;
            padding: 18px 20px;
            color: white;
            text-decoration: none;
            font-size: 18px;
        }

        .nav a:hover,
        .nav a.active {
            background: #292929;
        }

        /* MAIN */

        .main {
            margin-left: 300px;
            width: calc(100% - 300px);
            padding: 40px;
        }

        .page-title {
            margin-bottom: 30px;
        }

        .page-title h1 {
            margin: 0 0 8px;
            font-size: 36px;
        }

        .page-title p {
            color: #666;
            margin: 0;
            font-size: 16px;
        }

        .card {
            background: white;
            border-radius: 18px;
            padding: 30px;
            box-shadow: 0 3px 15px rgba(0,0,0,0.06);
            margin-bottom: 30px;
        }

        .card h2 {
            margin-top: 0;
            font-size: 26px;
        }

        /* TABLE */

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 900px;
        }

        th {
            background: #f4f4f4;
            text-align: left;
            padding: 16px;
            font-size: 15px;
        }

        td {
            padding: 16px;
            border-bottom: 1px solid #eee;
            vertical-align: middle;
        }

        tr:hover td {
            background: #fafafa;
        }

        /* STATUS */

        .status {
            display: inline-block;
            padding: 8px 12px;
            border-radius: 20px;
            font-size: 13px;
            font-weight: bold;
        }

        .alert { padding: 12px 16px; border-radius: 10px; margin-bottom: 20px; background: #d9f2df; color: #1f6b32; }
        .alert.error { background: #f8d7da; color: #8a1f26; }
        .filters { display: flex; flex-wrap: wrap; gap: 8px; margin: 0 0 18px; }
        .filters a { padding: 8px 14px; border-radius: 20px; background: #eee; color: #222; text-decoration: none; font-size: 13px; font-weight: bold; }
        .filters a.on { background: #111; color: #fff; }
        .cancelled-pill { background: #fee2e2; color: #991b1b; }
        .pending {
            background: #fff3cd;
            color: #856404;
        }

        .confirmed {
            background: #dbeafe;
            color: #1e40af;
        }

        .processing {
            background: #e0e7ff;
            color: #3730a3;
        }

        .ready {
            background: #fef3c7;
            color: #92400e;
        }

        .shipped {
            background: #ede9fe;
            color: #6d28d9;
        }

        .delivered {
            background: #dcfce7;
            color: #166534;
        }

        .cancelled {
            background: #fee2e2;
            color: #991b1b;
        }

        /* PAYMENT */

        .paid {
            color: #166534;
            font-weight: bold;
        }

        .unpaid {
            color: #991b1b;
            font-weight: bold;
        }

        /* BUTTONS */

        .btn {
            display: inline-block;
            border: none;
            border-radius: 8px;
            padding: 10px 15px;
            text-decoration: none;
            cursor: pointer;
            font-size: 14px;
            font-weight: bold;
        }

        .btn-black {
            background: #111;
            color: white;
        }

        .btn-black:hover {
            background: #333;
        }

        .btn-light {
            background: #eee;
            color: #222;
        }

        .btn-light:hover {
            background: #ddd;
        }

        /* STATUS FORM */

        .status-form {
            display: flex;
            gap: 8px;
            align-items: center;
        }

        .status-form { flex-wrap: wrap; }
        .status-form input[type=text] {
            padding: 9px;
            border: 1px solid #ddd;
            border-radius: 7px;
            min-width: 170px;
            font-family: ui-monospace, Menlo, Consolas, monospace;
            text-transform: uppercase;
        }
        .waybill-field { display: inline-flex; align-items: center; gap: 8px; }
        .waybill-field[hidden] { display: none; }
        .waybill-field label { font-size: 13px; color: #555; }
        .waybill-dialog { border: 0; border-radius: 16px; padding: 0; width: min(460px, calc(100vw - 32px)); box-shadow: 0 24px 60px rgba(0,0,0,.25); }
        .waybill-dialog::backdrop { background: rgba(17,17,17,.45); }
        .waybill-dialog form { padding: 24px; }
        .waybill-dialog h2 { margin: 0 0 6px; font-size: 20px; }
        .waybill-dialog-lead { margin: 0 0 16px; color: #666; font-size: 14px; }
        .waybill-dialog-number { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 26px; letter-spacing: .06em; font-weight: 700; padding: 14px; text-align: center; background: #f7f3ee; border-radius: 10px; margin-bottom: 16px; }
        .waybill-dialog-details { display: grid; grid-template-columns: 110px 1fr; gap: 8px 12px; margin: 0 0 16px; font-size: 14px; }
        .waybill-dialog-details dt { color: #777; }
        .waybill-dialog-details dd { margin: 0; white-space: pre-line; font-weight: 600; }
        .waybill-dialog-warning { background: #fff4e5; border: 1px solid #f0c27a; color: #6b4300; border-radius: 10px; padding: 12px 14px; font-size: 14px; margin-bottom: 16px; }
        .waybill-dialog-warning strong { display: block; margin-bottom: 4px; }
        .waybill-dialog-warning label { display: flex; gap: 8px; align-items: center; margin-top: 10px; font-weight: 600; cursor: pointer; }
        .waybill-dialog-actions { display: flex; gap: 10px; justify-content: flex-end; flex-wrap: wrap; }
        .waybill-dialog-actions button[disabled] { opacity: .45; cursor: not-allowed; }
        .waybill-box code { background: #fff; border: 1px solid #e3e3e3; padding: 2px 6px; border-radius: 5px; font-size: 14px; }

        .status-form select {
            padding: 9px;
            border: 1px solid #ddd;
            border-radius: 7px;
            background: white;
        }

        /* ORDER DETAILS */

        .details-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 20px;
            margin-bottom: 30px;
        }

        .detail-box {
            background: #f7f7f7;
            padding: 18px;
            border-radius: 10px;
        }

        .detail-box strong {
            display: block;
            margin-bottom: 7px;
            color: #555;
        }

        .total-box {
            background: #111;
            color: white;
            padding: 20px;
            border-radius: 10px;
            text-align: right;
            font-size: 24px;
            font-weight: bold;
        }

        .back-button {
            margin-bottom: 20px;
        }

        /* EMPTY */

        .empty {
            text-align: center;
            padding: 60px 20px;
            color: #777;
        }

        /* MOBILE */

        @media (max-width: 900px) {

            .sidebar {
                width: 220px;
            }

            .main {
                margin-left: 220px;
                width: calc(100% - 220px);
                padding: 20px;
            }

            .details-grid {
                grid-template-columns: 1fr;
            }
        }

    </style>

</head>

<body class="bbl-admin">

<div class="layout">

    <!-- SIDEBAR -->

    <?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>


    <!-- MAIN -->

    <main class="main">

        <?php foreach ($flash as $m): ?><div class="alert <?= $m["type"] === "error" ? "error" : "" ?>"><?= htmlspecialchars($m["message"]) ?></div><?php endforeach; ?>

        <?php if ($view_order): ?>

            <!-- SINGLE ORDER -->

            <div class="back-button">

                <a href="orders.php"
                   class="btn btn-light">

                    ← Back to Orders

                </a>

            </div>


            <div class="page-title">

                <h1>
                    Order #<?= htmlspecialchars($view_order["order_id"]) ?>
                </h1>

                <p>
                    Order details and payment information
                </p>

            </div>


            <!-- ORDER INFORMATION -->

            <div class="card">

                <h2>Order Information</h2>

                <div class="details-grid">

                    <div class="detail-box">

                        <strong>Customer</strong>

                        <?= htmlspecialchars(trim(($view_customer["first_name"] ?? "") . " " . ($view_customer["last_name"] ?? "")) ?: "Unknown customer") ?>
                        <br><small><?= htmlspecialchars($view_customer["email"] ?? "") ?><?= !empty($view_customer["phone"]) ? " · " . htmlspecialchars($view_customer["phone"]) : "" ?></small>

                    </div>


                    <div class="detail-box">

                        <strong>Order Date</strong>

                        <?= htmlspecialchars(sa_format($view_order["order_date"], "j M Y, H:i")) ?> <small style="color:#777">(SA time)</small>

                    </div>


                    <div class="detail-box">

                        <strong>Delivery Method</strong>

                        <?= htmlspecialchars(
                            $view_order["delivery_method"]
                        ) ?>

                    </div>


                    <div class="detail-box">

                        <strong>Order Source</strong>

                        <?= htmlspecialchars(
                            $view_order["order_source"] ?? "Website"
                        ) ?>

                    </div>


                    <?php
                    $dq = $pdo->prepare("SELECT carrier, service_name, quoted_amount, environment FROM order_delivery_quotes WHERE order_id = ?");
                    $dq->execute([(int) $view_order["order_id"]]);
                    $courierQuote = $dq->fetch();
                    ?>
                    <?php if ($courierQuote): ?>
                    <div class="detail-box">

                        <strong>Courier</strong>

                        <?= htmlspecialchars($courierQuote["carrier"] . " – " . $courierQuote["service_name"]) ?><br>
                        Quoted R <?= htmlspecialchars(number_format((float) $courierQuote["quoted_amount"], 2)) ?>
                        (<?= htmlspecialchars($courierQuote["environment"]) ?>)

                    </div>
                    <?php endif; ?>

                    <div class="detail-box">

                        <strong>Shipping Address</strong>

                        <?= nl2br(
                            htmlspecialchars(
                                $view_order["shipping_address"] ?? "Not provided"
                            )
                        ) ?>

                    </div>


                    <?php if (!empty($view_order["tracking_number"])): ?>
                    <div class="detail-box waybill-box">
                        <strong>Courier tracking</strong>
                        <?= htmlspecialchars($view_order["courier_name"] ?: order_courier_name()) ?><br>
                        Waybill: <code><?= htmlspecialchars($view_order["tracking_number"]) ?></code><br>
                        <small style="color:#777">Shipped <?= htmlspecialchars(sa_format($view_order["shipped_at"], "j M Y, H:i")) ?> (SA time)</small>
                        <?php if ($view_order["status"] === "Shipped"): ?>
                            <form method="POST" action="orders.php" class="status-form" style="margin-top:10px" data-confirm-waybill data-order="<?= (int) $view_order["order_id"] ?>" data-customer="<?= htmlspecialchars(trim(($view_customer["first_name"] ?? "") . " " . ($view_customer["last_name"] ?? ""))) ?>" data-address="<?= htmlspecialchars((string) ($view_order["shipping_address"] ?? "")) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="order_id" value="<?= (int) $view_order["order_id"] ?>">
                                <label for="waybill-fix-<?= (int) $view_order["order_id"] ?>">Correct waybill</label>
                                <input type="text" id="waybill-fix-<?= (int) $view_order["order_id"] ?>" name="tracking_number" maxlength="40" value="<?= htmlspecialchars($view_order["tracking_number"]) ?>" required>
                                <button type="submit" name="update_waybill" class="btn btn-light">Save &amp; notify customer</button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <div class="detail-box">

                        <strong>Order Status</strong>

                        <?php $vs = strtolower($view_order["status"] ?? "pending"); $vc = ["ready for delivery" => "ready"][$vs] ?? $vs; ?>
                        <span class="status <?= htmlspecialchars($vc) ?>"><?= htmlspecialchars($view_order["status"]) ?></span>
                        <?php
                        require_once "../includes/orders.php";
                        $viewState = order_payment_state($pdo, (int) $view_order["order_id"]);
                        $vNext = array_values(array_filter(order_allowed_next($viewState["status"], $viewState["fully_paid"] ? "Paid" : null, $view_order["delivery_method"]), fn($status) => $status !== "Cancelled"));
                        ?>
                        <?php if ($vNext): ?>
                            <form method="POST" action="orders.php" class="status-form" style="margin-top:10px" data-confirm-waybill data-order="<?= (int) $view_order["order_id"] ?>" data-customer="<?= htmlspecialchars(trim(($view_customer["first_name"] ?? "") . " " . ($view_customer["last_name"] ?? ""))) ?>" data-address="<?= htmlspecialchars((string) ($view_order["shipping_address"] ?? "")) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="order_id" value="<?= (int) $view_order["order_id"] ?>">
                                <input type="hidden" name="return_view" value="1">
                                <label for="order-status-<?= (int) $view_order['order_id'] ?>">Order status</label>
                                <select id="order-status-<?= (int) $view_order['order_id'] ?>" name="status" data-waybill-toggle>
                                    <?php foreach ($vNext as $opt): ?><option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option><?php endforeach; ?>
                                </select>
                                <?php if (in_array("Shipped", $vNext, true)): ?>
                                    <span class="waybill-field" data-waybill-field>
                                        <label for="waybill-<?= (int) $view_order['order_id'] ?>"><?= htmlspecialchars(order_courier_name()) ?> waybill no.</label>
                                        <input type="text" id="waybill-<?= (int) $view_order['order_id'] ?>" name="tracking_number" maxlength="40" placeholder="e.g. TCG123456" autocomplete="off" pattern="[A-Za-z0-9\- ]{4,40}" required>
                                    </span>
                                <?php endif; ?>
                                <button type="submit" name="update_status" class="btn btn-light">Update status</button>
                            </form>
                        <?php else: ?>
                            <br><small style="color:#777">No further status changes are available.</small>
                        <?php endif; ?>

                        <?php if (!empty($viewState["notice"])): ?>
                            <p style="margin-top:12px"><?= htmlspecialchars($viewState["notice"]) ?></p>
                        <?php endif; ?>
                        <?php if (!empty($viewState["unpaid_notice"])): ?>
                            <p style="margin-top:12px"><?= htmlspecialchars($viewState["unpaid_notice"]) ?></p>
                        <?php endif; ?>

                        <?php if ($viewState["status"] === "Cancelled"): ?>
                            <p><strong>Cancellation reason</strong><?= nl2br(htmlspecialchars($viewState["cancellation_reason"] ?: "Reason not recorded")) ?></p>
                            <p><strong>Cancelled at</strong><?= htmlspecialchars(sa_format($viewState["cancelled_at"], "j M Y, H:i", "Time not recorded")) ?></p>
                            <p><strong>Cancelled by</strong><?= htmlspecialchars(["customer" => "Customer", "admin" => "Admin", "system" => "System"][$viewState["cancelled_by_role"] ?? ""] ?? "Not recorded") ?><?php if (!empty($viewState["cancelled_by_user_id"])): ?> (user #<?= (int) $viewState["cancelled_by_user_id"] ?>)<?php endif; ?></p>
                        <?php endif; ?>

                    </div>

                </div>

            </div>


            <!-- PRODUCTS -->

            <div class="card">

                <h2>Products Ordered</h2>

                <?php if (count($view_items) > 0): ?>

                    <div class="table-wrapper">

                        <table>

                            <thead>

                                <tr>

                                    <th>Product</th>
                                    <th>Variant</th>
                                    <th>SKU</th>
                                    <th>Quantity</th>
                                    <th>Unit Price</th>
                                    <th>Subtotal</th>

                                </tr>

                            </thead>

                            <tbody>

                                <?php foreach ($view_items as $item): ?>

                                    <tr>

                                        <td>

                                            <?= !empty($item["custom_request_id"])
                                                ? 'Custom wig – <a href="custom-requests.php">request #' . (int) $item["custom_request_id"] . '</a>'
                                                : htmlspecialchars($item["product_name"] ?? "Product #" . $item["variant_id"]) ?>

                                        </td>


                                        <td>

                                            <?php

                                            $variant = [];

                                            if (!empty($item["length"])) {
                                                $variant[] = $item["length"];
                                            }

                                            if (!empty($item["style"])) {
                                                $variant[] = $item["style"];
                                            }

                                            echo htmlspecialchars(
                                                !empty($variant)
                                                    ? implode(" - ", $variant)
                                                    : "Standard"
                                            );

                                            ?>

                                        </td>


                                        <td>

                                            <?= htmlspecialchars(
                                                $item["sku"] ?? "-"
                                            ) ?>

                                        </td>


                                        <td>

                                            <?= htmlspecialchars(
                                                $item["quantity"]
                                            ) ?>

                                        </td>


                                        <td>

                                            R<?= number_format(
                                                (float) $item["unit_price"],
                                                2
                                            ) ?>

                                        </td>


                                        <td>

                                            R<?= number_format(
                                                (float) $item["subtotal"],
                                                2
                                            ) ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php else: ?>

                    <div class="empty">

                        No products were found for this order.

                    </div>

                <?php endif; ?>

            </div>


            <!-- PAYMENT -->

            <div class="card">

                <h2>Payment Information</h2>

                <?php if ($view_payment): ?>

                    <div class="details-grid">

                        <div class="detail-box">

                            <strong>Payment Status</strong>

                            <?= htmlspecialchars(order_payment_label($viewState)) ?>

                        </div>


                        <div class="detail-box">

                            <strong>Payment Method</strong>

                            <?= htmlspecialchars(
                                $view_payment["payment_method"] ?? "-"
                            ) ?>

                        </div>


                        <div class="detail-box">

                            <strong>Payment Date</strong>

                            <?= htmlspecialchars(
                                $view_payment["payment_date"] ?? "-"
                            ) ?>

                        </div>


                        <div class="detail-box">

                            <strong>Transaction Reference</strong>

                            <?= htmlspecialchars(
                                $view_payment["transaction_reference"] ?? "-"
                            ) ?>

                        </div>

                    </div>

                    <?php if (!$viewState["paid"] && ($view_order["status"] ?? "") !== "Cancelled"): ?>
                        <?php if (!empty($view_order["payment_submitted_at"])): ?>
                            <p style="margin-top:14px;padding:12px 14px;border-radius:10px;background:#fbf0d3;color:#6b4e00">
                                The customer returned from PayFast at <?= htmlspecialchars($view_order["payment_submitted_at"]) ?> but PayFast has not confirmed the payment.
                                Check your PayFast dashboard; if the payment is there, use "Mark as paid".
                            </p>
                        <?php endif; ?>
                        <form method="POST" action="orders.php" style="margin-top:14px"
                              onsubmit="return confirm('Mark this order as paid? Only do this if you have seen the money.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="order_id" value="<?= (int) $view_order["order_id"] ?>">
                            <button type="submit" name="mark_paid" value="1" class="btn btn-black">Mark as paid (manual)</button>
                        </form>
                    <?php endif; ?>

                <?php else: ?>

                    <p>
                        No payment record found for this order.
                    </p>

                <?php endif; ?>


                <div class="total-box">

                    Total:

                    R<?= number_format(
                        (float) $view_order["total_amount"],
                        2
                    ) ?>

                </div>

            </div>


        <?php else: ?>

            <!-- ALL ORDERS -->

            <div class="page-title">

                <h1>Orders</h1>

                <p>
                    View and manage customer orders
                </p>

            </div>


            <div class="filters">
                <a href="orders.php" class="<?= $statusFilter === "" && !$paymentFilter ? "on" : "" ?>">All (<?= array_sum($statusCounts) ?>)</a>
                <a href="orders.php?payment=pending" class="<?= $paymentFilter ? 'on' : '' ?>" <?= $paymentFilter ? 'aria-current="page"' : '' ?>>Pending payments (<?= $pendingPaymentCount ?>)</a>
                <?php foreach (order_all_statuses() as $st): ?>
                    <a href="orders.php?status=<?= urlencode($st) ?>" class="<?= $statusFilter === $st ? "on" : "" ?>"><?= htmlspecialchars($st) ?> (<?= (int) ($statusCounts[$st] ?? 0) ?>)</a>
                <?php endforeach; ?>
            </div>

            <div class="card">

                <h2>All Orders</h2>

                <?php if (count($orders) > 0): ?>

                    <div class="table-wrapper">

                        <table>

                            <thead>

                                <tr>

                                    <th>Order</th>
                                    <th>Customer</th>
                                    <th>Date</th>
                                    <th>Total</th>
                                    <th>Payment</th>
                                    <th>Status</th>
                                    <th>Actions</th>

                                </tr>

                            </thead>


                            <tbody>

                                <?php foreach ($orders as $order): ?>

                                    <?php

                                    require_once "../includes/orders.php";
                                    $rowState = order_payment_state($pdo, (int) $order["order_id"]);

                                    $status = strtolower(
                                        trim($order["status"] ?? "Pending")
                                    );

                                    $status_class = "pending";

                                    if ($status === "confirmed") {

                                        $status_class = "confirmed";

                                    } elseif ($status === "processing") {

                                        $status_class = "processing";

                                    } elseif ($status === "ready for delivery" || $status === "ready for collection") {

                                        $status_class = "ready";

                                    } elseif ($status === "shipped") {

                                        $status_class = "shipped";

                                    } elseif ($status === "delivered" || $status === "collected") {

                                        $status_class = "delivered";

                                    } elseif ($status === "cancelled") {

                                        $status_class = "cancelled";
                                    }

                                    ?>


                                    <!-- ORDER ROW -->

                                    <tr>

                                        <td>

                                            <strong>

                                                #<?= htmlspecialchars(
                                                    $order["order_id"]
                                                ) ?>

                                            </strong>

                                        </td>


                                        <td>

                                            <?= htmlspecialchars(trim(($order["first_name"] ?? "") . " " . ($order["last_name"] ?? "")) ?: "Unknown customer") ?>
                                            <br><small style="color:#777"><?= htmlspecialchars($order["customer_email"] ?? "") ?></small>

                                        </td>


                                        <td>

                                            <?= htmlspecialchars(sa_format($order["order_date"], "j M Y, H:i")) ?>

                                        </td>


                                        <td>

                                            <strong>

                                                R<?= number_format(
                                                    (float) $order["total_amount"],
                                                    2
                                                ) ?>

                                            </strong>

                                        </td>


                                        <td>

                                            <?php

                                            $payment_status = order_payment_label($rowState);

                                            ?>

                                            <span class="<?= $rowState["fully_paid"]
                                                ? "paid"
                                                : "unpaid"
                                            ?>">

                                                <?= htmlspecialchars(
                                                    $payment_status
                                                ) ?>

                                            </span>

                                        </td>


                                        <td>

                                            <span class="status <?= $status_class ?>">

                                                <?= htmlspecialchars(
                                                    $order["status"] ?? "Pending"
                                                ) ?>

                                            </span>

                                        </td>


                                        <td>

                                            <a
                                                href="orders.php?view=<?= $order["order_id"] ?>"
                                                class="btn btn-black"
                                            >

                                                View

                                            </a>

                                        </td>

                                    </tr>


                                    <!-- STATUS UPDATE ROW -->
                                    <?php
                                    $statuses = array_values(array_filter(order_allowed_next($rowState["status"], $rowState["fully_paid"] ? "Paid" : null, $order["delivery_method"]), fn($status) => $status !== "Cancelled"));
                                    ?>
                                    <?php if ($statuses || !empty($rowState["notice"]) || !empty($rowState["unpaid_notice"]) || $rowState["status"] === "Cancelled"): ?>

                                    <tr>

                                        <td colspan="7">

                                            <?php if ($statuses): ?>
                                            <form
                                                method="POST"
                                                class="status-form"
                                                data-confirm-waybill
                                                data-order="<?= (int) $order["order_id"] ?>"
                                                data-customer="<?= htmlspecialchars(trim(($order["first_name"] ?? "") . " " . ($order["last_name"] ?? ""))) ?>"
                                                data-address="<?= htmlspecialchars((string) ($order["shipping_address"] ?? "")) ?>"
                                            >
<?= csrf_field() ?>

                                                <input
                                                    type="hidden"
                                                    name="order_id"
                                                    value="<?= $order["order_id"] ?>"
                                                >


                                                <label for="order-status-<?= (int) $order['order_id'] ?>">Order status</label>
                                                <select id="order-status-<?= (int) $order['order_id'] ?>" name="status" data-waybill-toggle>

                                                    <?php

                                                    foreach ($statuses as $option):

                                                    ?>

                                                        <option
                                                            value="<?= htmlspecialchars($option) ?>"
                                                            <?= ($order["status"] ?? "") === $option
                                                                ? "selected"
                                                                : ""
                                                            ?>
                                                        >

                                                            <?= htmlspecialchars(
                                                                $option
                                                            ) ?>

                                                        </option>

                                                    <?php endforeach; ?>

                                                </select>

                                                <?php if (in_array("Shipped", $statuses, true)): ?>
                                                    <span class="waybill-field" data-waybill-field>
                                                        <label for="waybill-<?= (int) $order['order_id'] ?>"><?= htmlspecialchars(order_courier_name()) ?> waybill no.</label>
                                                        <input type="text" id="waybill-<?= (int) $order['order_id'] ?>" name="tracking_number" maxlength="40" placeholder="e.g. TCG123456" autocomplete="off" pattern="[A-Za-z0-9\- ]{4,40}" required>
                                                    </span>
                                                <?php endif; ?>

                                                <button
                                                    type="submit"
                                                    name="update_status"
                                                    class="btn btn-light"
                                                >

                                                    Move to

                                                </button>

                                            </form>
                                            <?php endif; ?>

                                            <?php if (!empty($rowState["notice"])): ?>
                                                <p style="margin:12px 0"><?= htmlspecialchars($rowState["notice"]) ?></p>
                                            <?php endif; ?>
                                            <?php if (!empty($rowState["unpaid_notice"])): ?>
                                                <p style="margin:12px 0"><?= htmlspecialchars($rowState["unpaid_notice"]) ?></p>
                                            <?php endif; ?>

                                            <?php if ($rowState["status"] === "Cancelled"): ?>
                                                <p><strong>Cancellation reason:</strong> <?= nl2br(htmlspecialchars($rowState["cancellation_reason"] ?: "Reason not recorded")) ?></p>
                                                <p style="color:#777">Cancelled at: <?= htmlspecialchars(sa_format($rowState["cancelled_at"], "j M Y, H:i", "Time not recorded")) ?>. Cancelled by: <?= htmlspecialchars(["customer" => "Customer", "admin" => "Admin", "system" => "System"][$rowState["cancelled_by_role"] ?? ""] ?? "Not recorded") ?><?php if (!empty($rowState["cancelled_by_user_id"])): ?> (user #<?= (int) $rowState["cancelled_by_user_id"] ?>)<?php endif; ?>.</p>
                                            <?php endif; ?>

                                        </td>

                                    </tr>
                                    <?php endif; ?>


                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php else: ?>

                    <div class="empty">

                        <h3>No Orders Yet</h3>

                        <p>
                            Customer orders will appear here once they are placed.
                        </p>

                    </div>

                <?php endif; ?>

            </div>

        <?php endif; ?>

    </main>

</div>

<?php
// Waybills already in use (for the duplicate warning in the confirm box).
$waybillOrders = [];
foreach ($pdo->query("SELECT order_id, tracking_number FROM orders WHERE tracking_number IS NOT NULL AND tracking_number <> ''") as $w) {
    $waybillOrders[$w["tracking_number"]][] = (int) $w["order_id"];
}
?>
<dialog class="waybill-dialog" id="waybill-dialog" aria-labelledby="waybill-dialog-title">
    <form method="dialog">
        <h2 id="waybill-dialog-title">Check the waybill before sending</h2>
        <p class="waybill-dialog-lead">The customer will be emailed this number. Compare it with your booking on <?= htmlspecialchars(order_courier_name()) ?>.</p>
        <div class="waybill-dialog-number" data-wd="waybill"></div>
        <dl class="waybill-dialog-details">
            <dt>Order</dt><dd data-wd="order"></dd>
            <dt>Customer</dt><dd data-wd="customer"></dd>
            <dt>Deliver to</dt><dd data-wd="address"></dd>
        </dl>
        <div class="waybill-dialog-warning" data-wd="warning" hidden>
            <strong>This waybill is already on <span data-wd="others"></span>.</strong>
            You may have pasted the previous parcel's number.
            <label><input type="checkbox" data-wd="shared"> These orders were sent together in the same parcel</label>
        </div>
        <div class="waybill-dialog-actions">
            <button type="submit" value="cancel" class="btn btn-light">Go back and fix</button>
            <button type="submit" value="confirm" class="btn btn-black" data-wd="confirm">Confirm and notify customer</button>
        </div>
    </form>
</dialog>
<script id="waybill-orders" type="application/json"><?= json_encode($waybillOrders, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
/* Before a waybill is saved: show it next to the customer's name and address, and warn if
 * another order already uses it. The server repeats the duplicate check. */
(function () {
    var dialog = document.getElementById("waybill-dialog");
    if (!dialog || !dialog.showModal) { return; }
    var used = JSON.parse(document.getElementById("waybill-orders").textContent || "{}");
    var part = function (k) { return dialog.querySelector('[data-wd="' + k + '"]'); };
    var pending = null;

    document.querySelectorAll("form[data-confirm-waybill]").forEach(function (form) {
        form.addEventListener("submit", function (ev) {
            if (form.dataset.confirmed === "1") { return; }
            var select = form.querySelector("select[name=status]");
            var input = form.querySelector("input[name=tracking_number]");
            if (!input || input.disabled || (select && select.value !== "Shipped")) { return; }
            var waybill = input.value.replace(/\s+/g, "").toUpperCase();
            if (!/^[A-Z0-9][A-Z0-9-]{3,39}$/.test(waybill)) { return; }   // the browser/server shows the error
            ev.preventDefault();
            var orderId = +form.dataset.order;
            var others = (used[waybill] || []).filter(function (id) { return id !== orderId; });
            part("waybill").textContent = waybill;
            part("order").textContent = "#" + orderId;
            part("customer").textContent = form.dataset.customer || "—";
            part("address").textContent = form.dataset.address || "—";
            part("warning").hidden = others.length === 0;
            part("others").textContent = others.map(function (id) { return "order #" + id; }).join(", ");
            part("shared").checked = false;
            part("confirm").disabled = others.length > 0;
            pending = { form: form, submitter: ev.submitter, duplicate: others.length > 0 };
            dialog.returnValue = "";
            dialog.showModal();
        });
    });
    part("shared").addEventListener("change", function () { part("confirm").disabled = !this.checked; });
    dialog.addEventListener("close", function () {
        if (!pending || dialog.returnValue !== "confirm") { pending = null; return; }
        var form = pending.form;
        if (pending.duplicate) {
            var flag = document.createElement("input");
            flag.type = "hidden"; flag.name = "allow_shared_waybill"; flag.value = "1";
            form.appendChild(flag);
        }
        form.dataset.confirmed = "1";
        form.requestSubmit(pending.submitter || undefined);
        pending = null;
    });
})();
</script>
<script>
/* Show the waybill box only when "Shipped" is the chosen status. */
document.querySelectorAll("select[data-waybill-toggle]").forEach(function (select) {
    var field = select.form.querySelector("[data-waybill-field]");
    if (!field) { return; }
    var input = field.querySelector("input");
    function sync() {
        var on = select.value === "Shipped";
        field.hidden = !on;
        input.required = on;
        input.disabled = !on;
    }
    select.addEventListener("change", sync);
    sync();
});
</script>
</body>

</html>
