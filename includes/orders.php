<?php
/*
 * Order helpers: stock handling and the payment outcomes.
 *
 * Order statuses used by the shop:
 *   Pending    - created, waiting for the PayFast payment
 *   Confirmed  - paid
 *   then the admin moves it one step at a time:
 *     Delivery orders:   Processing -> Ready for Delivery -> Shipped -> Delivered
 *     Collection orders: Processing -> Ready for Collection -> Collected
 *   Cancelled  - cancelled or never paid (stock is returned)
 *
 * "Delivered" and "Collected" are the two finished states (see order_is_complete()).
 * When an order reaches one of them, orders.completed_at records the moment; the
 * seven-day exchange window starts from that time.
 */

require_once __DIR__ . "/db.php";
require_once __DIR__ . "/email_notifications.php";

require_once __DIR__ . "/order_payments.php";

function order_notify(PDO $pdo, int $userId, string $type, string $message, ?string $eventKey = null, ?string $relativePath = null): void
{
    notification_customer_message($pdo, $userId, $type, $message, $eventKey, $relativePath);
}

/*
 * Cancel an UNPAID order and put its stock back. Safe to call twice.
 * Returns true if this call did the cancelling.
 */
function order_cancel_unpaid(PDO $pdo, int $orderId, string $paymentStatus = "Cancelled", ?string $reason = null): bool
{
    $reason = $reason ?? ($paymentStatus === 'Expired'
        ? 'The unpaid stock reservation expired after 60 minutes.'
        : 'A newer checkout replaced this unpaid stock reservation.');
    $pdo->beginTransaction();
    try {
        $state = order_payment_state($pdo, $orderId, true);
        if (!$state || !$state['can_auto_cancel'] || ($paymentStatus === 'Expired' && !$state['payment_hold_expired'])) { $pdo->rollBack(); return false; }
        $changed = order_cancel_locked($pdo, $state, order_cancellation_reason($reason), null, 'system', false, $paymentStatus);
        $pdo->commit(); return $changed;
    } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
}
/* Add the quantities of an order back into the inventory. */
function order_restock(PDO $pdo, int $orderId): void
{
    $pdo->prepare(
        "UPDATE inventory i
         JOIN (SELECT variant_id, SUM(quantity) AS quantity FROM order_items WHERE order_id = ? GROUP BY variant_id) oi
           ON oi.variant_id = i.variant_id
         SET i.quantity = i.quantity + oi.quantity"
    )->execute([$orderId]);
}

/* Cancel unpaid orders that have been waiting too long (frees the held stock). */
function order_expire_unpaid(PDO $pdo, ?int $onlyOrderId = null): void
{
    $stmt = $pdo->prepare(
        "SELECT order_id FROM orders
         WHERE status = 'Pending' AND order_date < (NOW() - INTERVAL " . (int) ORDER_HOLD_MINUTES . " MINUTE)
           AND (payment_started_at IS NULL AND payment_submitted_at IS NULL OR payment_resolved_at IS NOT NULL)"
           . ($onlyOrderId === null ? '' : ' AND order_id=?')
    );
    $stmt->execute($onlyOrderId === null ? [] : [$onlyOrderId]);

    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        order_cancel_unpaid($pdo, (int) $id, "Expired");
    }
}

/*
 * Payment received. Safe to call more than once: only the first call
 * changes anything. Returns true if this call confirmed the order.
 */
function order_mark_paid(PDO $pdo, int $orderId, string $reference, string $method = "PayFast"): bool
{
    $pdo->beginTransaction();
    try {
        $state = order_payment_state($pdo, $orderId, true);
        if (!$state) { $pdo->rollBack(); return false; }
        // Repeat confirmation never regresses fulfilment or creates another receipt.
        if ($state['receipt_amount'] + 0.001 >= (float)$state['total_amount']
            || strtoupper((string)$state['payment_status']) === 'PAID') {
            $pdo->rollBack(); return false;
        }
        $remaining = round((float)$state['total_amount'] - (float)$state['receipt_amount'], 2);
        $changed = order_receive_payment_locked($pdo, $state, $remaining, $reference, $method);
        $pdo->commit(); return $changed;
    } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
}
/* Remove everything from the customer's cart. */
function cart_clear(PDO $pdo, int $userId): void
{
    $pdo->prepare(
        "DELETE ci FROM cart_items ci JOIN carts c ON c.cart_id = ci.cart_id WHERE c.user_id = ?"
    )->execute([$userId]);
}

/* The two finished states: the customer has the wig. */
const ORDER_COMPLETE_STATUSES = ['Delivered', 'Collected'];

/* Collection address, shown at checkout, in emails and on the order page (collection orders only). */
const ORDER_COLLECTION_ADDRESS = '34 Alsatian Road, Glen Austin AH, Midrand, 1685';

function order_collection_address(): string
{
    $cfg = require __DIR__ . '/config.php';
    $address = trim((string) ($cfg['collection_address'] ?? ''));
    return $address !== '' ? $address : ORDER_COLLECTION_ADDRESS;
}

function order_is_complete(?string $status): bool
{
    return in_array((string) $status, ORDER_COMPLETE_STATUSES, true);
}

/* "Ready for Collection" or "Ready for Delivery", depending on how the customer gets the order. */
function order_ready_status(string $deliveryMethod): string
{
    return $deliveryMethod === 'Collection' ? 'Ready for Collection' : 'Ready for Delivery';
}

/* The full journey of an order, in order, for its delivery method. */
function order_flow(string $deliveryMethod): array
{
    return $deliveryMethod === 'Collection'
        ? ['Pending', 'Confirmed', 'Processing', 'Ready for Collection', 'Collected']
        : ['Pending', 'Confirmed', 'Processing', 'Ready for Delivery', 'Shipped', 'Delivered'];
}

/* Every status the shop uses (for filters and badges). */
function order_all_statuses(): array
{
    return ['Pending', 'Confirmed', 'Processing', 'Ready for Delivery', 'Ready for Collection', 'Shipped', 'Delivered', 'Collected', 'Cancelled'];
}

/*
 * Which statuses may the admin move an order to next?
 * Orders move forward one step at a time and only once paid. An unpaid order can
 * only expire automatically (it becomes Confirmed when payment is confirmed).
 * Delivery orders: Processing -> Ready for Delivery -> Shipped -> Delivered.
 * Collection orders: Processing -> Ready for Collection -> Collected.
 * Delivered, Collected and Cancelled orders are final.
 */
function order_allowed_next(string $status, ?string $paymentStatus, string $deliveryMethod): array
{
    $paid = $paymentStatus === 'Paid';
    if (!$paid) { return []; }
    $collection = $deliveryMethod === 'Collection';
    return match ($status) {
        'Confirmed' => ['Processing'],
        'Processing' => [order_ready_status($deliveryMethod)],
        'Ready for Collection' => $collection ? ['Collected'] : [],
        'Ready for Delivery' => $collection ? ['Ready for Collection'] : ['Shipped'],
        'Shipped' => $collection ? [] : ['Delivered'],
        default => [],
    };
}
/* ---------- Courier tracking (The Courier Guy) ----------
 * Lelo books the courier herself on The Courier Guy's portal and gets a waybill number.
 * When she marks the order Shipped she types that number in; the customer is then told
 * the courier and waybill, and can track the parcel on the courier's website.
 * Optional config.local.php keys:
 *   "courier_name"         => "The Courier Guy"
 *   "courier_tracking_url" => "https://...{waybill}..."   ({waybill} is replaced; without it the page is just linked)
 */
const ORDER_DEFAULT_COURIER = 'The Courier Guy';
const ORDER_DEFAULT_TRACKING_URL = 'https://thecourierguy.co.za/';

function order_courier_name(): string
{
    global $config;
    $name = trim((string) ($config['courier_name'] ?? ''));
    return $name !== '' ? $name : ORDER_DEFAULT_COURIER;
}

/* Waybill numbers: letters, digits and dashes only (4 to 40). Returns null if invalid. */
function order_clean_waybill(?string $value): ?string
{
    $value = strtoupper(preg_replace('/\s+/', '', (string) $value));
    return preg_match('/^[A-Z0-9][A-Z0-9-]{3,39}$/', $value) ? $value : null;
}

/* Another order that already uses this waybill (null if none). Used to catch a pasted previous number. */
function order_waybill_owner(PDO $pdo, string $waybill, int $exceptOrderId): ?int
{
    $stmt = $pdo->prepare("SELECT order_id FROM orders WHERE tracking_number = ? AND order_id <> ? ORDER BY order_id DESC LIMIT 1");
    $stmt->execute([$waybill, $exceptOrderId]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int) $id;
}

/* Link to the courier's tracking page (with the waybill filled in when the URL supports it). */
function order_tracking_url(?string $waybill): string
{
    global $config;
    $url = trim((string) ($config['courier_tracking_url'] ?? ''));
    if (!preg_match('~^https://~i', $url)) {
        $url = ORDER_DEFAULT_TRACKING_URL;
    }
    return str_replace('{waybill}', rawurlencode((string) $waybill), $url);
}

/* True when the tracking link opens the parcel directly (otherwise the customer pastes the waybill). */
function order_tracking_url_is_direct(): bool
{
    global $config;
    return str_contains((string) ($config['courier_tracking_url'] ?? ''), '{waybill}');
}

/* Message the customer sees (and is emailed) when the admin moves their order along.
 * $waybill/$courier are given when the order is marked Shipped. */
function order_status_message(int $orderId, string $status, string $deliveryMethod, ?string $waybill = null, ?string $courier = null): string
{
    if ($status === 'Shipped' && $waybill) {
        $courier = $courier ?: order_courier_name();
        return "Order #$orderId is on its way with $courier. Waybill number: $waybill. "
            . "Track your parcel at " . order_tracking_url($waybill)
            . (order_tracking_url_is_direct() ? "" : " (enter the waybill number)")
            . " to see live updates, including when it's out for delivery.";
    }

    return match ($status) {
        "Processing"           => "Order #$orderId is now being prepared.",
        "Ready for Collection" => "Order #$orderId is ready for collection at " . order_collection_address() . ". Collections are by appointment, so please message us to arrange a time.",
        "Ready for Delivery"   => "Order #$orderId is packed and ready for the courier.",
        "Shipped"              => "Order #$orderId is on its way to you.",
        "Delivered"            => "Order #$orderId was delivered. We would love a review. If something is wrong, you can request an exchange from your account within " . EXCHANGE_REQUEST_DAYS . " days.",
        "Collected"            => "Order #$orderId was collected. Thank you! We would love a review. If something is wrong, you can request an exchange from your account within " . EXCHANGE_REQUEST_DAYS . " days.",
        "Cancelled"            => "Order #$orderId was cancelled. Contact us if you have questions.",
        default                => "Order #$orderId is now $status.",
    };
}

/* ---------- Exchange window ---------- */

/* Customers may ASK for an exchange up to this many calendar days after Delivered/Collected. */
const EXCHANGE_REQUEST_DAYS = 7;

/*
 * Last moment an exchange may be requested: the end of the 7th calendar day
 * (23:59:59 South African time) after the day the order was marked Delivered/Collected.
 * Returns null when the order has no completion time.
 */
function exchange_deadline(?string $completedAt): ?DateTimeImmutable
{
    $done = sa_from_db($completedAt);
    return $done ? $done->setTime(23, 59, 59)->modify('+' . EXCHANGE_REQUEST_DAYS . ' days') : null;
}

function exchange_window_open(?string $completedAt): bool
{
    $deadline = exchange_deadline($completedAt);
    return $deadline !== null && sa_now() <= $deadline;
}

/* Payment badge text for an order. */
function payment_label(?string $paymentStatus, string $orderStatus): string
{
    if ($orderStatus === "Cancelled" && $paymentStatus !== "Paid") {
        return "Not paid – cancelled";
    }
    return match ($paymentStatus) {
        "Paid"    => "Payment approved",
        "Pending" => "Not paid",
        "Failed"  => "Payment failed",
        default   => $paymentStatus ?: "Awaiting payment",
    };
}


/*
 * Does this order contain shop wigs that can be reviewed?
 * Custom wigs are made for one person and have no shop page, so they can't be reviewed.
 */
function order_reviewable(PDO $pdo, int $orderId): bool
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM order_items WHERE order_id = ? AND custom_request_id IS NULL");
    $stmt->execute([$orderId]);
    return (int) $stmt->fetchColumn() > 0;
}
