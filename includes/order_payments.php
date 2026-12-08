<?php
/* Payment evidence is separate from editable fulfilment/payment labels. */
const ORDER_PAID_CANCELLATION_NOTICE = 'This order has been paid for and cannot be cancelled. Please use the website messaging system for assistance.';
const ORDER_PAYMENT_PENDING_NOTICE = 'Payment verification is pending. This order cannot be cancelled or paid again until the payment outcome is confirmed. Please use the website messaging system for assistance.';
const ORDER_HOLD_MINUTES = 60;
const ORDER_AUTOMATIC_CANCELLATION_NOTICE = 'Unpaid orders are cancelled automatically. Please place a new order to try again.';

function order_payment_schema(PDO $pdo): void
{
    if ($pdo->inTransaction()) { throw new LogicException('Payment schema must run outside a transaction.'); }
    $columns = [
        'payment_received_amount' => 'decimal(12,2) NOT NULL DEFAULT 0.00',
        'payment_received_at' => 'datetime DEFAULT NULL',
        'payment_started_at' => 'datetime DEFAULT NULL',
        'payment_resolved_at' => 'datetime DEFAULT NULL',
        'payment_verification_status' => "varchar(30) NOT NULL DEFAULT 'not_started'",
        'cancellation_reason' => 'text DEFAULT NULL',
        'cancelled_at' => 'datetime DEFAULT NULL',
        'cancelled_by_user_id' => 'int DEFAULT NULL',
        'cancelled_by_role' => 'varchar(20) DEFAULT NULL',
    ];
    foreach ($columns as $name => $definition) {
        if (!column_exists($pdo, 'orders', $name)) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN `$name` $definition");
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS order_payment_receipts (
        id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        order_id int NOT NULL,
        payment_method varchar(50) NOT NULL,
        transaction_reference varchar(150) NOT NULL,
        amount decimal(12,2) NOT NULL,
        received_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY order_receipt (order_id, payment_method, transaction_reference),
        CONSTRAINT receipt_order FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");

    // Preserve existing confirmations, including labels reset after receipt. Never infer
    // money received from payments.amount: that column stores the invoice total.
    $pdo->exec("UPDATE orders o JOIN payments p ON p.order_id=o.order_id
        SET o.payment_received_at=COALESCE(o.payment_received_at,p.payment_date,NOW()),
            o.payment_received_amount=GREATEST(o.payment_received_amount,
                CASE WHEN UPPER(p.payment_status) IN ('PAID','COMPLETE','COMPLETED','SUCCESS','SUCCESSFUL') THEN o.total_amount ELSE 0 END)
        WHERE UPPER(p.payment_status) IN ('PAID','COMPLETE','COMPLETED','SUCCESS','SUCCESSFUL') OR p.payment_date IS NOT NULL");
    $pdo->exec("UPDATE orders o JOIN payment_notifications n ON n.order_id=o.order_id
        SET o.payment_received_at=COALESCE(o.payment_received_at,n.received_at),
            o.payment_received_amount=GREATEST(o.payment_received_amount,COALESCE(n.amount_gross,0))
        WHERE UPPER(n.payment_status)='COMPLETE' AND n.result LIKE 'accepted:%'");
    $pdo->exec("UPDATE orders o JOIN email_outbox e ON e.event_key=CONCAT('payment-approved:',o.order_id)
        SET o.payment_received_at=COALESCE(o.payment_received_at,e.created_at),
            o.payment_received_amount=GREATEST(o.payment_received_amount,o.total_amount)");
}

/* All money/cancellation writers lock order, payment, receipt, then stock/cart rows. */
function order_payment_state(PDO $pdo, int $orderId, bool $lock = false): array
{
    if ($lock && !$pdo->inTransaction()) { throw new LogicException('A transaction is required for a payment lock.'); }
    $suffix = $lock ? ' FOR UPDATE' : '';
    $stmt = $pdo->prepare('SELECT *, (order_date <= NOW() - INTERVAL ' . ORDER_HOLD_MINUTES . ' MINUTE) AS payment_hold_expired FROM orders WHERE order_id=?' . $suffix);
    $stmt->execute([$orderId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) { return []; }
    $stmt = $pdo->prepare('SELECT * FROM payments WHERE order_id=?' . $suffix);
    $stmt->execute([$orderId]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare('SELECT amount FROM order_payment_receipts WHERE order_id=?' . $suffix);
    $stmt->execute([$orderId]);
    $receiptAmount = array_sum(array_map('floatval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    $stmt = $pdo->prepare("SELECT EXISTS(SELECT 1 FROM payment_notifications WHERE order_id=? AND UPPER(payment_status)='COMPLETE' AND result LIKE 'accepted:%')");
    $stmt->execute([$orderId]);
    $accepted = (bool) $stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT EXISTS(SELECT 1 FROM email_outbox WHERE event_key=?)");
    $stmt->execute(['payment-approved:' . $orderId]);
    $approved = (bool) $stmt->fetchColumn();
    $status = strtoupper(trim((string) ($payment['payment_status'] ?? '')));
    $received = max((float) $order['payment_received_amount'], $receiptAmount);
    $paid = $received > 0 || !empty($order['payment_received_at']) || !empty($payment['payment_date'])
        || in_array($status, ['PAID', 'COMPLETE', 'COMPLETED', 'SUCCESS', 'SUCCESSFUL', 'PARTIAL', 'PARTIALLY PAID', 'DEPOSIT PAID'], true) || $accepted || $approved;
    $verification = (string) $order['payment_verification_status'];
    $fullyPaid = $verification !== 'partial' && ($received + 0.001 >= (float)$order['total_amount']
        || in_array($status,['PAID','COMPLETE','COMPLETED','SUCCESS','SUCCESSFUL'],true) || $approved);
    $uncertain = !$fullyPaid && (!$payment || !in_array($status, ['PENDING', 'UNPAID', 'FAILED', 'CANCELLED', 'EXPIRED', 'PAID'], true)
        || (!$paid && !empty($payment['transaction_reference']))
        || $verification === 'pending'
        || ((!empty($order['payment_started_at']) || !empty($order['payment_submitted_at'])) && empty($order['payment_resolved_at']))
        || (!$paid && !in_array($order['status'], ['Pending', 'Cancelled'], true)));
    $unpaid = !$paid && !$uncertain;
    $automatic = $order['status'] === 'Pending' && $unpaid;
    $unpaidNotice = '';
    if ($unpaid && $order['status'] === 'Pending') {
        $unpaidNotice = 'This order has not been paid for. It will be automatically cancelled after ' . ORDER_HOLD_MINUTES . ' minutes. To try again, place a new order.';
    } elseif ($unpaid && $order['status'] === 'Cancelled') {
        $unpaidNotice = 'This order was not paid for and is closed. Please place a new order to try again.';
    }
    return array_merge($order, [
        'payment_status' => $payment['payment_status'] ?? null,
        'payment_method' => $payment['payment_method'] ?? null,
        'transaction_reference' => $payment['transaction_reference'] ?? null,
        'receipt_amount' => $received,
        'paid' => $paid, 'fully_paid' => $fullyPaid, 'uncertain' => $uncertain,
        'can_cancel' => false,
        'can_auto_cancel' => $automatic,
        'can_pay' => $automatic && !$order['payment_hold_expired'],
        'unpaid_notice' => $unpaidNotice,
        'notice' => $paid ? ORDER_PAID_CANCELLATION_NOTICE : ($uncertain ? ORDER_PAYMENT_PENDING_NOTICE : ''),
    ]);
}

function order_cancellation_reason(string $reason): string
{
    $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
    $length = mb_strlen($reason, 'UTF-8');
    preg_match_all('/\p{L}+[\p{L}\p{N}\x{2019}\x{0027}-]*/u', $reason, $words);
    if ($length < 10 || $length > 1000 || count($words[0]) < 3
        || count(array_unique(array_map('mb_strtolower', $words[0]))) < 2
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $reason)) {
        throw new InvalidArgumentException('Please give a meaningful cancellation reason (10–1000 characters and at least three words).');
    }
    return $reason;
}

function order_payment_label(array $state): string
{
    if ($state['fully_paid']) { return 'Payment approved'; }
    if ($state['paid']) { return 'Payment received – review required'; }
    if ($state['uncertain']) { return 'Awaiting payment verification'; }
    return payment_label($state['payment_status'], $state['status']);
}

function order_restore_cart(PDO $pdo, array $order): void
{
    $stmt = $pdo->prepare('SELECT cart_id FROM carts WHERE user_id=? FOR UPDATE');
    $stmt->execute([$order['user_id']]);
    $cartId = $stmt->fetchColumn();
    if (!$cartId) {
        $pdo->prepare('INSERT INTO carts (user_id) VALUES (?)')->execute([$order['user_id']]);
        $cartId = $pdo->lastInsertId();
    }
    $stmt = $pdo->prepare('SELECT variant_id,quantity,unit_price,custom_request_id FROM order_items WHERE order_id=?');
    $stmt->execute([$order['order_id']]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $existing = $pdo->prepare('SELECT cart_item_id FROM cart_items WHERE cart_id=? AND variant_id=? AND custom_request_id <=> ? LIMIT 1 FOR UPDATE');
        $existing->execute([$cartId,$item['variant_id'],$item['custom_request_id']]);
        if (!$existing->fetchColumn()) {
            $pdo->prepare('INSERT INTO cart_items (cart_id,variant_id,quantity,unit_price,custom_request_id) VALUES (?,?,?,?,?)')
                ->execute([$cartId,$item['variant_id'],$item['quantity'],$item['unit_price'],$item['custom_request_id']]);
        }
    }
}

function order_cancel_locked(PDO $pdo, array $state, string $reason, ?int $actorId, string $actorRole, bool $restoreCart, string $paymentStatus = 'Cancelled'): bool
{
    if ($state['paid'] || $state['uncertain']) { throw new DomainException($state['notice']); }
    if ($actorRole !== 'system' || $actorId !== null || $restoreCart) { throw new DomainException(ORDER_AUTOMATIC_CANCELLATION_NOTICE); }
    if ($state['status'] === 'Cancelled') { return false; }
    if (!$state['can_auto_cancel']) { throw new DomainException('This order is not eligible for automatic cancellation. Please use the website messaging system for assistance.'); }
    $id = (int) $state['order_id'];
    order_restock($pdo, $id);
    $pdo->prepare("UPDATE orders SET status='Cancelled',cancellation_reason=?,cancelled_at=NOW(),cancelled_by_user_id=?,cancelled_by_role=? WHERE order_id=?")
        ->execute([$reason,$actorId,$actorRole,$id]);
    $pdo->prepare('UPDATE payments SET payment_status=? WHERE order_id=?')->execute([$paymentStatus,$id]);
    if ($restoreCart) { order_restore_cart($pdo,$state); }
    $who = match ($actorRole) { 'customer' => 'the customer', 'admin' => 'an administrator', default => 'the system' };
    order_notify($pdo,(int)$state['user_id'],'Order',"Order #$id was cancelled by $who. Reason: $reason",'order-cancelled:' . $id,'track-order.php?order=' . $id);
    return true;
}

function order_cancel(PDO $pdo, int $orderId, string $reason, ?int $actorId, string $actorRole, bool $restoreCart = false): bool
{
    $pdo->beginTransaction();
    try {
        $state = order_payment_state($pdo,$orderId,true);
        if (!$state) { throw new DomainException('That order could not be found.'); }
        if ($actorRole === 'customer') {
            if (!$actorId || (int)$state['user_id'] !== $actorId) { throw new DomainException('That order could not be found.'); }
        } elseif ($actorRole === 'admin') {
            $stmt=$pdo->prepare('SELECT user_id FROM admins WHERE user_id=?'); $stmt->execute([$actorId]);
            if (!$stmt->fetchColumn()) { throw new DomainException('Administrator access is required.'); }
        } elseif ($actorRole !== 'system' || $actorId !== null) { throw new DomainException('Invalid cancellation actor.'); }
        // Protected orders always give the same assistance message, even for a forged empty reason.
        if ($state['paid'] || $state['uncertain']) { throw new DomainException($state['notice']); }
        if ($actorRole !== 'system' || $restoreCart) { throw new DomainException(ORDER_AUTOMATIC_CANCELLATION_NOTICE); }
        $reason=order_cancellation_reason($reason);
        $changed=order_cancel_locked($pdo,$state,$reason,$actorId,$actorRole,$restoreCart);
        $pdo->commit(); return $changed;
    } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
}

/* Must commit before a signed form can leave this server for the provider. */
function order_begin_payment(PDO $pdo, int $orderId, int $userId): array
{
    $pdo->beginTransaction();
    try {
        $state=order_payment_state($pdo,$orderId,true);
        if (!$state || (int)$state['user_id'] !== $userId) { throw new DomainException('That order could not be found.'); }
        if ($state['payment_hold_expired'] && $state['can_auto_cancel']) {
            order_cancel_locked($pdo,$state,'The unpaid stock reservation expired after ' . ORDER_HOLD_MINUTES . ' minutes.',null,'system',false,'Expired');
            $pdo->commit();
            throw new DomainException('This unpaid order has expired. Please place a new order to try again.');
        }
        if (!$state['can_pay']) { throw new DomainException($state['notice'] ?: 'This order is not awaiting payment.'); }
        $pdo->prepare("UPDATE orders SET payment_started_at=NOW(),payment_resolved_at=NULL,payment_verification_status='pending' WHERE order_id=?")->execute([$orderId]);
        $pdo->commit(); return $state;
    } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
}

/* Called only after authenticated provider verification or the existing admin paid action. */
function order_receive_payment_locked(PDO $pdo, array $state, float $amount, string $reference, string $method, bool $allowConfirmation = true): bool
{
    $amount=round($amount,2);
    if (!is_finite($amount) || $amount < 0.01 || $amount > 9999999999.99 || trim($reference) === '') {
        throw new InvalidArgumentException('A positive received amount and payment reference are required.');
    }
    $id=(int)$state['order_id'];
    $method=mb_substr(trim($method),0,50);
    $reference=mb_substr(trim($reference),0,150);
    // Pre-ledger confirmations may be retried after the migration. Their
    // authenticated receipt is already represented by the backfilled evidence.
    $legacy=$pdo->prepare("SELECT 1 FROM payment_notifications WHERE order_id=? AND payfast_payment_id=? AND UPPER(payment_status)='COMPLETE' AND result LIKE 'accepted:%' LIMIT 1");
    $legacy->execute([$id,$reference]);
    if ($method==='PayFast' && $legacy->fetchColumn()) { return false; }
    if ($state['fully_paid'] && $reference===(string)$state['transaction_reference']) { return false; }
    $stmt=$pdo->prepare('INSERT IGNORE INTO order_payment_receipts (order_id,payment_method,transaction_reference,amount) VALUES (?,?,?,?)');
    $stmt->execute([$id,mb_substr($method,0,50),mb_substr(trim($reference),0,150),round($amount,2)]);
    if (!$stmt->rowCount()) { return false; }
    $received=round((float)$state['receipt_amount']+$amount,2);
    $full=$state['fully_paid'] || ($allowConfirmation && $received+0.001 >= (float)$state['total_amount']);
    $pdo->prepare('UPDATE orders SET payment_received_amount=GREATEST(payment_received_amount,?),payment_received_at=COALESCE(payment_received_at,NOW()),payment_resolved_at=NOW(),payment_verification_status=? WHERE order_id=?')
        ->execute([$received,$full?'paid':'partial',$id]);
    $pdo->prepare("INSERT INTO payments (order_id,payment_method,payment_status,amount,transaction_reference,payment_date) VALUES (?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE payment_method=VALUES(payment_method),payment_status=VALUES(payment_status),transaction_reference=VALUES(transaction_reference),payment_date=COALESCE(payment_date,NOW())")
        ->execute([$id,$method,$full?'Paid':'Partial',$state['total_amount'],$reference]);
    if (!$full) {
        order_notify($pdo,(int)$state['user_id'],'Order',"A payment was received for order #$id and needs review. Please use the website messaging system for assistance.","payment-partial:$id:$reference","track-order.php?order=$id");
        return true;
    }
    // Retain paid fulfilment progress. A verified late receipt must never be discarded.
    if ($state['status']==='Cancelled') {
        $items=$pdo->prepare('SELECT variant_id,quantity FROM order_items WHERE order_id=? ORDER BY variant_id'); $items->execute([$id]);
        foreach ($items->fetchAll() as $item) {
            $pdo->prepare('UPDATE inventory SET quantity=quantity-? WHERE variant_id=? AND quantity>=?')->execute([$item['quantity'],$item['variant_id'],$item['quantity']]);
        }
    }
    if (in_array($state['status'],['Pending','Cancelled'],true)) {
        $pdo->prepare("UPDATE orders SET status='Confirmed' WHERE order_id=?")->execute([$id]);
    }
    $receipt = "Payment approved for order #$id. Thank you! We will start preparing it now.";
    if (($state['delivery_method'] ?? '') === 'Collection') {
        // Collection orders: say where to collect (delivery orders never show this address).
        require_once __DIR__ . '/orders.php';
        $receipt .= "\n\nCollection address: " . order_collection_address()
            . "\nCollections are by appointment. We will message you when your order is ready so you can arrange a time.";
    }
    order_notify($pdo,(int)$state['user_id'],'Order',$receipt,"payment-approved:$id","track-order.php?order=$id");
    $custom=$pdo->prepare('SELECT DISTINCT custom_request_id FROM order_items WHERE order_id=? AND custom_request_id IS NOT NULL'); $custom->execute([$id]);
    foreach ($custom->fetchAll(PDO::FETCH_COLUMN) as $reqId) {
        $pdo->prepare("UPDATE custom_wig_requests SET status='Ordered' WHERE request_id=? AND status='Accepted'")->execute([$reqId]);
        order_notify($pdo,(int)$state['user_id'],'Custom wig',"Your custom wig request #$reqId is paid for (order #$id). We are now making it and will message you when it is ready.","custom-paid:$id:$reqId","account.php?tab=requests#req-$reqId");
    }
    return true;
}

function order_record_payment_receipt(PDO $pdo, int $orderId, float $amount, string $reference, string $method='PayFast', bool $allowConfirmation = true): bool
{
    $pdo->beginTransaction();
    try {
        $state=order_payment_state($pdo,$orderId,true);
        if (!$state) { $pdo->rollBack(); return false; }
        $changed=order_receive_payment_locked($pdo,$state,$amount,$reference,$method,$allowConfirmation);
        $pdo->commit(); return $changed;
    } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
}

/* Only a verified terminal provider result can release the in-flight protection. */
function order_provider_outcome(PDO $pdo, int $orderId, string $status, string $reference='', float $receivedAmount=0): bool
{
    $status=strtoupper($status);
    if ($receivedAmount>0) { return order_record_payment_receipt($pdo,$orderId,$receivedAmount,$reference,'PayFast',$status==='COMPLETE'); }
    $pdo->beginTransaction();
    try {
        $state=order_payment_state($pdo,$orderId,true);
        if (!$state) { $pdo->rollBack(); return false; }
        if ($state['paid']) { $pdo->commit(); return false; }
        if (in_array($status,['FAILED','CANCELLED'],true)) {
            // Never resolve inconsistent/missing records as definitely unpaid.
            if ($state['payment_status']===null) { $pdo->commit(); return false; }
            $pdo->prepare("UPDATE orders SET payment_resolved_at=NOW(),payment_verification_status='resolved' WHERE order_id=?")->execute([$orderId]);
            $pdo->prepare('UPDATE payments SET payment_status=? WHERE order_id=?')->execute([$status==='FAILED'?'Failed':'Cancelled',$orderId]);
            $state=order_payment_state($pdo,$orderId,true);
            $changed=order_cancel_locked($pdo,$state,'PayFast confirmed that the payment '.($status==='FAILED'?'failed.':'was cancelled.'),null,'system',false,$status==='FAILED'?'Failed':'Cancelled');
        } else {
            $pdo->prepare("UPDATE orders SET payment_started_at=COALESCE(payment_started_at,NOW()),payment_resolved_at=NULL,payment_verification_status='pending' WHERE order_id=?")->execute([$orderId]);
            $changed=true;
        }
        $pdo->commit(); return $changed;
    } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
}
