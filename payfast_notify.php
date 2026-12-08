<?php

/*
 * PayFast Instant Transaction Notification (ITN) handler.
 *
 * PayFast's servers call this page (not the customer's browser) every
 * time a payment changes. It is the ONLY place that marks an order as
 * paid. No login or CSRF token here: PayFast cannot have either, so
 * every request is proven genuine by the checks below:
 *
 *   1. the request comes from a PayFast server
 *   2. the signature matches
 *   3. the amount matches the order total in OUR database
 *   4. PayFast confirms the data when we ask it directly
 *
 * We always answer HTTP 200 so PayFast stops retrying; whether the
 * request was accepted is recorded in the payment_notifications table.
 */

require_once __DIR__ . "/includes/orders.php";
require_once __DIR__ . "/includes/payfast.php";

header("Content-Type: text/plain");
http_response_code(200);

function log_itn(PDO $pdo, ?int $orderId, array $post, string $result): void
{
    $pdo->prepare(
        "INSERT INTO payment_notifications (order_id, payfast_payment_id, payment_status, amount_gross, result)
         VALUES (?, ?, ?, ?, ?)"
    )->execute([
        $orderId,
        substr((string) ($post["pf_payment_id"] ?? ""), 0, 50),
        substr((string) ($post["payment_status"] ?? ""), 0, 30),
        is_numeric($post["amount_gross"] ?? null) ? $post["amount_gross"] : null,
        substr($result, 0, 60),
    ]);
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    exit("OK");
}

$post = $_POST;
$orderId = (int) ($post["m_payment_id"] ?? 0);

try {

    $stmt = $pdo->prepare("SELECT order_id, total_amount, status FROM orders WHERE order_id = ?");
    $stmt->execute([$orderId]);
    $order = $stmt->fetch();

    if (!$order) {
        log_itn($pdo, null, $post, "rejected: unknown order");
        exit("OK");
    }

    // Authenticate every notification before recording money or releasing protection.
    $problem = payfast_verify_itn_authenticity($post, $_SERVER['REMOTE_ADDR'] ?? '');
    if ($problem !== '') {
        log_itn($pdo,$orderId,$post,'rejected: ' . $problem);
        exit('OK');
    }
    $status = strtoupper((string)($post['payment_status'] ?? ''));
    $amount = round((float)$post['amount_gross'],2);
    $matches = abs($amount-(float)$order['total_amount']) <= 0.01;
    if ($status === 'COMPLETE' && $amount > 0) {
        // Authenticated deposits/mismatched receipts protect the order, but an
        // incorrect invoice amount never approves fulfilment automatically.
        $changed = order_record_payment_receipt($pdo,$orderId,$amount,(string)$post['pf_payment_id'],'PayFast',$matches);
        log_itn($pdo,$orderId,$post,$matches ? ($changed ? 'accepted: paid' : 'accepted: already processed') : 'accepted: receipt needs review');
    } elseif (!$matches) {
        // A mismatched terminal result is not enough to declare an invoice unpaid.
        order_provider_outcome($pdo,$orderId,'PENDING',(string)$post['pf_payment_id']);
        log_itn($pdo,$orderId,$post,'accepted: amount mismatch needs review');
    } else {
        order_provider_outcome($pdo,$orderId,$status,(string)$post['pf_payment_id']);
        log_itn($pdo,$orderId,$post,'accepted: ' . strtolower($status ?: 'pending'));
    }
} catch (Throwable $e) {
    error_log("ITN error: " . $e->getMessage());
}

exit("OK");
