<?php

require_once "../includes/admin_auth.php";
require_once __DIR__ . "/../includes/images.php";

/*
 * Custom wig requests: the admin reads each request, sets a quotation
 * and a status. The customer sees the quotation under My account and
 * can accept or decline it.
 */

require_once "../includes/custom_wigs.php";

/* What the admin may set. Accepted / Declined come from the customer, Ordered happens when the customer pays. */
$adminStatuses = ["Reviewing", "Quoted", "Completed", "Cancelled"];

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["save_request"])) {

    $id = (int) ($_POST["request_id"] ?? 0);
    $status = $_POST["status"] ?? "";
    $quote = trim($_POST["quotation"] ?? "");
    $message = trim(str_replace("\r\n", "\n", $_POST["admin_message"] ?? ""));
    $pdo->beginTransaction();
    try {
    // Match the payment writer's lock order: orders, payment evidence, then request.
    // A request label can be reset, so cancellation must inspect its linked orders.
    $linked = $pdo->prepare("SELECT DISTINCT order_id FROM order_items WHERE custom_request_id = ? ORDER BY order_id");
    $linked->execute([$id]);
    $hasPaidOrder = false;
    $hasUncertainPayment = false;
    foreach ($linked->fetchAll(PDO::FETCH_COLUMN) as $linkedOrderId) {
        $paymentState = order_payment_state($pdo, (int) $linkedOrderId, true);
        $hasPaidOrder = $hasPaidOrder || !empty($paymentState["paid"]);
        $hasUncertainPayment = $hasUncertainPayment || !empty($paymentState["uncertain"]);
    }
    $lock = $pdo->prepare("SELECT * FROM custom_wig_requests WHERE request_id = ? FOR UPDATE");
    $lock->execute([$id]);
    $req = $lock->fetch(PDO::FETCH_ASSOC) ?: null;
    $problem = "";
    // These terminal request labels are also historical evidence on older records.
    $hasPaidOrder = $hasPaidOrder || ($req && in_array($req["status"], ["Ordered", "Completed"], true));
    $protectedNotice = $hasPaidOrder ? ORDER_PAID_CANCELLATION_NOTICE
        : ($hasUncertainPayment ? ORDER_PAYMENT_PENDING_NOTICE : "");
    $protectedChange = $req && $protectedNotice !== "" && (
        ($status !== $req["status"] && !($hasPaidOrder && !$hasUncertainPayment
            && $req["status"] === "Ordered" && $status === "Completed"))
        || ($quote !== "" && is_numeric($quote)
            && ($req["quotation"] === null || abs((float) $quote - (float) $req["quotation"]) > 0.001))
    );

    if (!$req) {
        $problem = "That request no longer exists.";
    } elseif ($protectedChange) {
        $problem = $protectedNotice;
    } elseif (mb_strlen($message) > 1000) {
        $problem = "The message can be at most 1000 characters.";
    } elseif ($quote !== "" && (!is_numeric($quote) || $quote <= 0 || $quote >= 1000000)) {
        $problem = "Enter the quotation as an amount in rand, more than R0.";
    } elseif (!in_array($status, array_merge($adminStatuses, [$req["status"]]), true)) {
        $problem = "That status can't be set by hand.";
    } elseif (in_array($req["status"], ["Accepted", "Ordered", "Completed", "Declined", "Cancelled"], true) && $quote !== "" && abs((float) $quote - (float) $req["quotation"]) > 0.001) {
        $problem = "The price can't be changed once the customer has accepted, declined or the request is closed.";
    } elseif ($status === "Quoted" && $quote === "" && $req["quotation"] === null) {
        $problem = "Enter a quotation before marking the request as quoted.";
    } elseif ($status === "Completed" && $req["status"] !== "Ordered" && $req["status"] !== "Completed") {
        $problem = "A request can only be completed after the customer has paid for it.";
    } elseif ($status === "Cancelled" && in_array($req["status"], ["Ordered", "Completed"], true)) {
        $problem = ORDER_PAID_CANCELLATION_NOTICE;
    } elseif ($status === "Declined" || ($status === "Accepted" && $req["status"] !== "Accepted") || ($status === "Ordered" && $req["status"] !== "Ordered")) {
        $problem = "That status can't be set by hand.";
    }

    if ($problem !== "") {
        flash("error", $problem);
    } else {
        $newQuote = $quote === "" ? $req["quotation"] : round((float) $quote, 2);
        $priceChanged = $newQuote !== null && ($req["quotation"] === null || abs((float) $newQuote - (float) $req["quotation"]) > 0.001);

        // Entering a quotation on a new request means it is quoted.
        if ($quote !== "" && in_array($req["status"], ["Pending", "Reviewing"], true) && $status === $req["status"]) {
            $status = "Quoted";
        }
        $messageChanged = $message !== "" && $message !== (string) $req["admin_message"];

        $pdo->prepare("UPDATE custom_wig_requests SET status = ?, quotation = ?, admin_message = ?, quoted_at = IF(? = 1, NOW(), quoted_at) WHERE request_id = ?")
            ->execute([$status, $newQuote, $message !== "" ? $message : null, ($status === "Quoted" && ($priceChanged || $req["status"] !== "Quoted")) ? 1 : 0, $id]);

        if ($status === "Cancelled" && $req["status"] !== "Cancelled") {
            $pdo->prepare("DELETE FROM cart_items WHERE custom_request_id = ?")->execute([$id]);
        }

        // Tell the customer (an in-site message and an email).
        $note = "";
        if ($status === "Quoted" && ($priceChanged || $req["status"] !== "Quoted")) {
            $note = "Good news! Your custom wig request #$id has a quotation: R " . number_format((float) $newQuote, 2) . "."
                  . ($message !== "" ? "\n\nMessage from Lelo: $message" : "")
                  . "\n\nLog in, open My account and choose Accept to put it in your cart, or Decline.";
        } elseif ($status === "Completed" && $req["status"] !== "Completed") {
            $note = "Your custom wig #$id is finished!" . ($message !== "" ? "\n\nMessage from Lelo: $message" : "");
        } elseif ($status === "Cancelled" && $req["status"] !== "Cancelled") {
            $note = "Your custom wig request #$id was cancelled." . ($message !== "" ? "\n\nMessage from Lelo: $message" : "");
        } elseif ($messageChanged) {
            $note = "Lelo sent you a message about custom wig request #$id:\n\n$message";
        }
        if ($note !== "") {
            custom_request_tell_customer($pdo, $id, $note);
        }

        flash("success", "Request #$id saved" . ($note !== "" ? " and the customer was told." : "."));
    }

    $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    header("Location: custom-requests.php");
    exit;
}

$flash = flash_take();
$needsAttention = ($_GET['show'] ?? '') === 'attention';
$requestWhere = $needsAttention ? "WHERE r.status IN ('Pending', 'Reviewing')" : '';

$result = $conn->query(
    "SELECT r.*, u.first_name, u.last_name, u.email, u.phone
     FROM custom_wig_requests r
     JOIN users u ON u.user_id = r.user_id
     $requestWhere
     ORDER BY CASE WHEN r.status IN ('Pending', 'Reviewing') THEN 0 WHEN r.status IN ('Quoted', 'Accepted', 'Ordered') THEN 1 ELSE 2 END, r.request_id DESC"
);

if (!$result) {
    die("Could not load requests.");
}

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, "UTF-8"); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Custom Requests | Beautified By Lelo</title>
    <?php include __DIR__ . "/../includes/favicon.php"; ?>
    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f7f7f7;
            color: #222;
        }

        /* SIDEBAR */

        .sidebar {
            position: fixed;
            left: 0;
            top: 0;
            width: 250px;
            height: 100vh;
            background: #111;
            color: white;
            padding-top: 25px;
        }

        .logo {
            font-size: 25px;
            font-weight: bold;
            padding: 0 25px 35px;
        }

        .sidebar a {
            display: block;
            padding: 18px 25px;
            color: white;
            text-decoration: none;
            font-size: 17px;
        }

        .sidebar a:hover {
            background: #2b2b2b;
        }

        .sidebar a.active {
            background: #2b2b2b;
        }

        /* MAIN */

        .main {
            margin-left: 250px;
            padding: 40px;
        }

        .page-header {
            margin-bottom: 30px;
        }

        .page-header h1 {
            margin: 0 0 8px;
            font-size: 32px;
        }

        .page-header p {
            margin: 0;
            color: #666;
        }

        /* CARD */

        .card {
            background: white;
            border-radius: 18px;
            padding: 30px;
            box-shadow: 0 3px 15px rgba(0,0,0,0.06);
        }

        .card h2 {
            margin-top: 0;
            margin-bottom: 25px;
        }

        /* TABLE */

        .table-container {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1000px;
        }

        th {
            background: #f2f2f2;
            text-align: left;
            padding: 16px;
            font-size: 15px;
        }

        td {
            padding: 16px;
            border-bottom: 1px solid #e5e5e5;
            vertical-align: middle;
        }

        tr:hover {
            background: #fafafa;
        }

        /* STATUS */

        .status {
            display: inline-block;
            padding: 7px 13px;
            border-radius: 20px;
            font-size: 13px;
            font-weight: bold;
        }

        .pending {
            background: #fff3cd;
            color: #856404;
        }

        .confirmed {
            background: #d9f2df;
            color: #1f6b32;
        }

        .completed {
            background: #d9eaf7;
            color: #1d5276;
        }

        .cancelled {
            background: #f8d7da;
            color: #842029;
        }

        /* ACTIONS */

        .actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }

        button {
            border: none;
            border-radius: 8px;
            padding: 9px 13px;
            cursor: pointer;
            font-size: 13px;
        }

        .confirm-btn {
            background: #111;
            color: white;
        }

        .complete-btn {
            background: #d9eaf7;
            color: #1d5276;
        }

        .cancel-btn {
            background: #f1f1f1;
            color: #842029;
        }

        button:hover {
            opacity: 0.85;
        }

        .notes {
            max-width: 250px;
            line-height: 1.5;
            color: #555;
        }

        .no-appointments {
            text-align: center;
            padding: 50px;
            color: #777;
        }

        /* MOBILE */

        @media (max-width: 900px) {

            .sidebar {
                width: 200px;
            }

            .main {
                margin-left: 200px;
                padding: 25px;
            }

        }

    
        .btn { border: none; border-radius: 8px; padding: 10px 16px; cursor: pointer; }
        .btn-black { background: #111; color: #fff; }
        .req-img { max-width: 90px; border: 1px solid #ddd; display: block; margin-top: 6px; }
        .quote-input { width: 110px; padding: 8px; }
        .req-form { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
        .req-form select { padding: 8px; }
    </style>
</head>
<body class="bbl-admin">

<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>

<div class="main">

    <?php foreach ($flash as $m): ?><div class="alert <?= $m["type"] === "error" ? "error" : "" ?>" style="padding:12px 16px;border-radius:10px;margin-bottom:16px;background:<?= $m["type"] === "error" ? "#f8d7da" : "#d9f2df" ?>;color:<?= $m["type"] === "error" ? "#8a1f26" : "#1f6b32" ?>"><?= h($m["message"]) ?></div><?php endforeach; ?>

    <div class="page-header">
        <h1>Custom Wig Requests</h1>
        <p>Review what customers want, then send a quotation.</p>
    </div>

    <div class="card">
        <nav class="filters" aria-label="Custom wig request filters">
            <a href="custom-requests.php?show=attention" class="<?= $needsAttention ? 'on' : '' ?>" <?= $needsAttention ? 'aria-current="page"' : '' ?>>Needs review</a>
            <a href="custom-requests.php" class="<?= !$needsAttention ? 'on' : '' ?>" <?= !$needsAttention ? 'aria-current="page"' : '' ?>>All requests</a>
        </nav>
        <h2><?= $needsAttention ? 'Requests needing review' : 'All requests' ?></h2>
        <div class="table-container">
        <?php if ($result->num_rows > 0): ?>
            <table>
                <thead>
                    <tr><th>ID</th><th>Customer</th><th>Request</th><th>Status</th><th>Quotation &amp; status</th></tr>
                </thead>
                <tbody>
                <?php while ($r = $result->fetch_assoc()): ?>
                    <tr id="request-<?= (int) $r["request_id"] ?>">
                        <td>#<?= (int) $r["request_id"] ?><br><small><?= h(date("j M Y", strtotime($r["request_date"]))) ?></small></td>
                        <td><?= h($r["first_name"] . " " . $r["last_name"]) ?><br><small><?= h($r["email"]) ?><br><?= h($r["phone"]) ?></small></td>
                        <td>
                            <strong><?= h($r["preferred_hairstyle"] ?: "-") ?></strong><br>
                            <small>Hair: <?= h($r["hair_type"] ?: "-") ?> · Colour: <?= h($r["colour"] ?: "-") ?> · Length: <?= h(custom_wig_length_label($r["length"]) ?: "-") ?></small>
                            <?php if ($r["additional_requirements"]): ?><br><?= nl2br(h($r["additional_requirements"])) ?><?php endif; ?>
                            <?php foreach (custom_request_images($pdo, $r) as $img): ?>
                                <a href="../<?= h($img) ?>" target="_blank"><img class="req-img" src="../<?= h($img) ?>" alt="Inspiration" <?= image_size_attributes($img) ?> loading="lazy"></a>
                            <?php endforeach; ?>
                            <?php if ($r["admin_message"]): ?><br><small><strong>Your last message:</strong> <?= nl2br(h($r["admin_message"])) ?></small><?php endif; ?>
                        </td>
                        <td><span class="status <?= h(strtolower($r["status"])) ?>"><?= h($r["status"]) ?></span></td>
                        <td>
                            <form method="POST" action="custom-requests.php" class="req-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="request_id" value="<?= (int) $r["request_id"] ?>">
                                <?php $locked = in_array($r["status"], ["Accepted", "Ordered", "Completed", "Declined", "Cancelled"], true); ?>
                                <label class="admin-field-label" for="quote-<?= (int) $r['request_id'] ?>">Quotation (R)</label>
                                <input id="quote-<?= (int) $r['request_id'] ?>" class="quote-input" type="number" name="quotation" step="0.01" min="0" placeholder="Quote (R)" value="<?= h($r["quotation"]) ?>" <?= $locked ? "readonly title=\"The price is fixed once the customer has answered\"" : "" ?>>
                                <label class="admin-field-label" for="request-status-<?= (int) $r['request_id'] ?>">Request status</label>
                                <select id="request-status-<?= (int) $r['request_id'] ?>" name="status">
                                    <?php $opts = array_values(array_unique(array_merge([$r["status"]], $adminStatuses))); ?>
                                    <?php foreach ($opts as $st): ?>
                                        <option <?= $st === $r["status"] ? "selected" : "" ?>><?= h($st) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <label class="admin-field-label" for="request-message-<?= (int) $r['request_id'] ?>">Message to customer (optional)</label>
                                <textarea id="request-message-<?= (int) $r['request_id'] ?>" name="admin_message" rows="3" maxlength="1000" placeholder="Message to the customer (optional). She gets it by email and under My account." style="width:100%;margin-top:8px"></textarea>
                                <button type="submit" name="save_request" value="1" class="btn btn-black">Save</button>
                            </form>
                        </td>
                    </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p>No custom requests yet.</p>
        <?php endif; ?>
        </div>
    </div>

</div>
</body>
</html>
