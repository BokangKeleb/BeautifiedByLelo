<?php
/*
 * Exchange workflow after a request is sent (customer side: exchange.php, admin side: admin/exchanges.php).
 *
 *   Pending ──approve──> Approved ──received──> Received ──send──> Replacement Sent ──complete──> Completed
 *      │                    │                      │        └────> Ready for Collection ─┘
 *      └──reject──> Rejected <──────reject──────────┘   (Lelo can still decline after inspecting the wig)
 *
 * Returning the wig (chosen by Lelo when she approves):
 *   - "dropoff": the customer brings it to the studio, by appointment (free);
 *   - "courier": Lelo books The Courier Guy to collect it from the customer.
 *     Who pays depends on the reason: Lelo (damaged / our mistake) or the customer.
 * The replacement is the exact item bought (same product and length). It is taken off stock only
 * when it is sent / set aside, never earlier, and cannot be sent if that wig is sold out.
 * The customer is notified (site + email) at every step.
 */
require_once __DIR__ . '/orders.php';
require_once __DIR__ . '/email_notifications.php';

const EXCHANGE_OPEN_STATUSES = ['Pending', 'Approved', 'Received', 'Replacement Sent', 'Ready for Collection'];

function exchange_schema(PDO $pdo): void
{
    $columns = [
        'admin_message'          => 'text DEFAULT NULL',
        'rejection_reason'       => 'text DEFAULT NULL',
        'return_method'          => 'varchar(20) DEFAULT NULL',
        'return_paid_by'         => 'varchar(20) DEFAULT NULL',
        'return_fee'             => 'decimal(10,2) DEFAULT NULL',
        'return_collection_date' => 'date DEFAULT NULL',
        'return_waybill'         => 'varchar(40) DEFAULT NULL',
        'received_at'            => 'datetime DEFAULT NULL',
        'replacement_method'     => 'varchar(20) DEFAULT NULL',
        'replacement_waybill'    => 'varchar(40) DEFAULT NULL',
        'replacement_sent_at'    => 'datetime DEFAULT NULL',
        'completed_at'           => 'datetime DEFAULT NULL',
    ];
    foreach ($columns as $column => $definition) {
        if (!column_exists($pdo, 'exchange_requests', $column)) {
            $pdo->exec("ALTER TABLE `exchange_requests` ADD COLUMN `$column` $definition");
        }
    }
}

/* What the customer sees for each status. */
function exchange_status_label(string $status): string
{
    return [
        'Pending'              => 'Under review',
        'Approved'             => 'Approved: return the wig',
        'Received'             => 'Wig received',
        'Replacement Sent'     => 'Replacement on its way',
        'Ready for Collection' => 'Replacement ready to collect',
        'Completed'            => 'Completed',
        'Rejected'             => 'Declined',
    ][$status] ?? $status;
}

/* CSS class for the status pill. */
function exchange_status_class(string $status): string
{
    return 'xs-' . strtolower(str_replace(' ', '-', $status));
}

/* The customer's progress steps (labels) and the index of the current one. */
function exchange_steps(array $x): array
{
    $last = ($x['replacement_method'] ?? '') === 'collection' || ($x['status'] ?? '') === 'Ready for Collection'
        ? 'Ready to collect' : 'Replacement sent';
    $steps = ['Request sent', 'Approved', 'Wig received', $last, 'Completed'];
    $index = [
        'Pending' => 0, 'Approved' => 1, 'Received' => 2,
        'Replacement Sent' => 3, 'Ready for Collection' => 3, 'Completed' => 4,
    ][$x['status'] ?? 'Pending'] ?? 0;
    return [$steps, $index];
}

/* Plain-text instructions for getting the wig back to Lelo (used on the page and in the email). */
function exchange_return_instructions(array $x): string
{
    if (($x['return_method'] ?? '') === 'dropoff') {
        return 'Please bring the wig, with its packaging, to our studio at ' . order_collection_address()
            . '. Drop-offs are by appointment, so book a time or message Lelo first. Dropping it off is free.';
    }
    if (($x['return_method'] ?? '') === 'courier') {
        $text = 'We will arrange for ' . order_courier_name() . ' to collect the wig from you';
        if (!empty($x['return_collection_date'])) {
            $text .= ' on ' . (new DateTimeImmutable($x['return_collection_date'], sa_zone()))->format('l j F');
        }
        $text .= '. Please pack it securely with its packaging and have it ready.';
        if (!empty($x['return_waybill'])) {
            $text .= ' Collection waybill: ' . $x['return_waybill'] . '.';
        }
        if (($x['return_paid_by'] ?? '') === 'customer') {
            $text .= ' Because of the reason for this exchange, the return courier is at your cost'
                . (($x['return_fee'] ?? null) !== null ? ' (' . money($x['return_fee'], 2) . ')' : '')
                . '. Lelo will send you the payment details.';
        } else {
            $text .= ' The return courier is on us.';
        }
        return $text;
    }
    return '';
}

/* Notify the customer (website + email) about a step. */
function exchange_notify(PDO $pdo, array $x, string $step, string $message): void
{
    notification_customer_message($pdo, (int) $x['customer_user_id'], 'Exchange', $message,
        'exchange:' . (int) $x['exchange_id'] . ':' . $step, 'exchange.php#exchange-' . (int) $x['exchange_id']);
}

/* A replacement/return waybill already used by an order or another exchange (for the warning). */
function exchange_waybill_owner(PDO $pdo, string $waybill, int $exceptExchangeId): ?string
{
    $stmt = $pdo->prepare("SELECT order_id FROM orders WHERE tracking_number = ? LIMIT 1");
    $stmt->execute([$waybill]);
    if (($id = $stmt->fetchColumn()) !== false) {
        return 'order #' . (int) $id;
    }
    $stmt = $pdo->prepare("SELECT exchange_id FROM exchange_requests
        WHERE (replacement_waybill = ? OR return_waybill = ?) AND exchange_id <> ? LIMIT 1");
    $stmt->execute([$waybill, $waybill, $exceptExchangeId]);
    return ($id = $stmt->fetchColumn()) !== false ? 'exchange #' . (int) $id : null;
}

/* Optional waybill from a form: '' means none; anything else must be valid. */
function exchange_optional_waybill(?string $value): ?string
{
    if (trim((string) $value) === '') {
        return null;
    }
    $waybill = order_clean_waybill($value);
    if (!$waybill) {
        throw new DomainException('Please enter a valid waybill number (letters, numbers and dashes), or leave it empty.');
    }
    return $waybill;
}

/* Optional collection date: today or later (SA time). */
function exchange_optional_date(?string $value): ?string
{
    $value = trim((string) $value);
    if ($value === '') {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, sa_zone());
    if (!$date || $date->format('Y-m-d') !== $value || $value < sa_today()) {
        throw new DomainException('Please choose a collection date from today onwards.');
    }
    return $value;
}

/*
 * One admin action on an exchange. Throws DomainException with a message for the admin
 * when something is not allowed. Returns the success message.
 */
function exchange_admin_action(PDO $pdo, int $exchangeId, string $action, array $in, int $adminId): string
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT x.*, oi.variant_id AS bought_variant_id, o.shipping_address, o.delivery_method,
                pr.name AS product_name, v.length
            FROM exchange_requests x
            JOIN order_items oi ON oi.order_item_id = x.order_item_id
            JOIN orders o ON o.order_id = x.order_id
            JOIN product_variants v ON v.variant_id = COALESCE(x.replacement_variant_id, oi.variant_id)
            JOIN products pr ON pr.product_id = v.product_id
            WHERE x.exchange_id = ? FOR UPDATE");
        $stmt->execute([$exchangeId]);
        $x = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$x) {
            throw new DomainException('That exchange request no longer exists.');
        }
        $status = $x['status'];
        $item = $x['product_name'] . ' (' . $x['length'] . ')';
        $ref = 'Exchange #' . $exchangeId . ' (order #' . (int) $x['order_id'] . ', ' . $item . ')';
        $mustBe = function (array $allowed) use ($status, $exchangeId): void {
            if (!in_array($status, $allowed, true)) {
                throw new DomainException("Exchange #$exchangeId is " . strtolower(exchange_status_label($status)) . ', so that step is not available.');
            }
        };

        switch ($action) {
            case 'approve':
                $mustBe(['Pending']);
                $method = $in['return_method'] ?? '';
                if (!in_array($method, ['dropoff', 'courier'], true)) {
                    throw new DomainException('Choose how the wig will come back: drop-off at the studio or a courier collection.');
                }
                $paidBy = null; $fee = null; $date = null; $waybill = null;
                if ($method === 'courier') {
                    $paidBy = $in['return_paid_by'] ?? '';
                    if (!in_array($paidBy, ['us', 'customer'], true)) {
                        throw new DomainException('Choose who pays for the return courier.');
                    }
                    if ($paidBy === 'customer' && trim((string) ($in['return_fee'] ?? '')) !== '') {
                        $fee = filter_var($in['return_fee'], FILTER_VALIDATE_FLOAT);
                        if ($fee === false || $fee < 0 || $fee > 5000) {
                            throw new DomainException('Please enter the return courier cost in rand (or leave it empty if you do not know it yet).');
                        }
                        $fee = round($fee, 2);
                    }
                    $date = exchange_optional_date($in['return_collection_date'] ?? '');
                    $waybill = exchange_optional_waybill($in['return_waybill'] ?? '');
                }
                $note = trim((string) ($in['admin_message'] ?? ''));
                if (mb_strlen($note) > 1000) {
                    throw new DomainException('The message to the customer can be at most 1000 characters.');
                }
                $pdo->prepare("UPDATE exchange_requests SET status = 'Approved', admin_user_id = ?, decision_date = NOW(),
                        return_method = ?, return_paid_by = ?, return_fee = ?, return_collection_date = ?, return_waybill = ?, admin_message = ?
                        WHERE exchange_id = ?")
                    ->execute([$adminId, $method, $paidBy, $fee, $date, $waybill, $note !== '' ? $note : null, $exchangeId]);
                $x = array_merge($x, ['return_method' => $method, 'return_paid_by' => $paidBy, 'return_fee' => $fee,
                    'return_collection_date' => $date, 'return_waybill' => $waybill]);
                exchange_notify($pdo, $x, 'approved', "Good news: your exchange request #$exchangeId for $item was approved. "
                    . exchange_return_instructions($x) . ($note !== '' ? "\n\nMessage from Lelo: $note" : '')
                    . "\n\nOnce we have received and checked the wig, we will send you the same wig in the same length.");
                $done = "$ref approved. The customer was sent the return instructions.";
                break;

            case 'update_return':
                $mustBe(['Approved']);
                if ($x['return_method'] !== 'courier') {
                    throw new DomainException('Collection details only apply to a courier collection.');
                }
                $date = exchange_optional_date($in['return_collection_date'] ?? '');
                $waybill = exchange_optional_waybill($in['return_waybill'] ?? '');
                if ($date === $x['return_collection_date'] && $waybill === $x['return_waybill']) {
                    $pdo->commit();
                    return 'Nothing changed.';
                }
                $pdo->prepare("UPDATE exchange_requests SET return_collection_date = ?, return_waybill = ? WHERE exchange_id = ?")
                    ->execute([$date, $waybill, $exchangeId]);
                $x = array_merge($x, ['return_collection_date' => $date, 'return_waybill' => $waybill]);
                exchange_notify($pdo, $x, 'return-update:' . ($date ?? '') . ':' . ($waybill ?? ''),
                    "Update on exchange #$exchangeId: " . exchange_return_instructions($x));
                $done = "$ref: collection details saved and sent to the customer.";
                break;

            case 'received':
                $mustBe(['Approved']);
                $pdo->prepare("UPDATE exchange_requests SET status = 'Received', received_at = NOW() WHERE exchange_id = ?")
                    ->execute([$exchangeId]);
                exchange_notify($pdo, $x, 'received', "We have received the wig for exchange #$exchangeId and are checking it. We will let you know when your replacement ($item) is on its way.");
                $done = "$ref marked as received.";
                break;

            case 'reject':
                $mustBe(['Pending', 'Approved', 'Received']);
                $reason = trim((string) ($in['rejection_reason'] ?? ''));
                if (mb_strlen($reason) < 5 || mb_strlen($reason) > 1000) {
                    throw new DomainException('Please give the customer a reason (5 to 1000 characters).');
                }
                $pdo->prepare("UPDATE exchange_requests SET status = 'Rejected', admin_user_id = ?, decision_date = NOW(), rejection_reason = ? WHERE exchange_id = ?")
                    ->execute([$adminId, $reason, $exchangeId]);
                $after = $status === 'Received'
                    ? ' Please message Lelo to arrange getting your wig back.'
                    : '';
                exchange_notify($pdo, $x, 'rejected', "Your exchange request #$exchangeId for $item was declined. Reason: $reason$after");
                $done = "$ref declined. The customer was sent the reason.";
                break;

            case 'send_replacement':
                $mustBe(['Received']);
                $method = $in['replacement_method'] ?? '';
                if (!in_array($method, ['courier', 'collection'], true)) {
                    throw new DomainException('Choose how the replacement reaches the customer.');
                }
                $waybill = null;
                if ($method === 'courier') {
                    $waybill = order_clean_waybill($in['replacement_waybill'] ?? '');
                    if (!$waybill) {
                        throw new DomainException('Please enter the waybill number of the replacement parcel.');
                    }
                    $usedBy = exchange_waybill_owner($pdo, $waybill, $exchangeId);
                    if ($usedBy && empty($in['allow_shared_waybill'])) {
                        throw new DomainException("Waybill $waybill is already on $usedBy. Check the number, or confirm that they were sent in the same parcel.");
                    }
                }
                // The replacement comes off stock now. Never send what is not in stock.
                $variantId = (int) ($x['replacement_variant_id'] ?: $x['bought_variant_id']);
                $inv = $pdo->prepare("SELECT quantity FROM inventory WHERE variant_id = ? FOR UPDATE");
                $inv->execute([$variantId]);
                $qty = $inv->fetchColumn();
                if ($qty === false || (int) $qty < 1) {
                    throw new DomainException("$item is out of stock, so the replacement cannot be sent. Restock it first, or message the customer about the options.");
                }
                $pdo->prepare("UPDATE inventory SET quantity = quantity - 1 WHERE variant_id = ?")->execute([$variantId]);
                $newStatus = $method === 'courier' ? 'Replacement Sent' : 'Ready for Collection';
                $pdo->prepare("UPDATE exchange_requests SET status = ?, replacement_method = ?, replacement_waybill = ?, replacement_sent_at = NOW() WHERE exchange_id = ?")
                    ->execute([$newStatus, $method, $waybill, $exchangeId]);
                exchange_notify($pdo, $x, 'replacement', $method === 'courier'
                    ? "Your replacement $item for exchange #$exchangeId is on its way with " . order_courier_name() . ". Waybill number: $waybill. "
                        . 'Track your parcel at ' . order_tracking_url($waybill) . (order_tracking_url_is_direct() ? '' : ' (enter the waybill number)') . '.'
                    : "Your replacement $item for exchange #$exchangeId is ready to collect at " . order_collection_address() . '. Collections are by appointment, so please message us to arrange a time.');
                $done = $method === 'courier'
                    ? "$ref: replacement sent with waybill $waybill (1 taken off stock)."
                    : "$ref: replacement set aside for collection (1 taken off stock).";
                break;

            case 'complete':
                $mustBe(['Replacement Sent', 'Ready for Collection']);
                $pdo->prepare("UPDATE exchange_requests SET status = 'Completed', completed_at = NOW() WHERE exchange_id = ?")
                    ->execute([$exchangeId]);
                exchange_notify($pdo, $x, 'completed', "Exchange #$exchangeId is complete. We hope you love your $item! If anything is still not right, message Lelo.");
                $done = "$ref completed.";
                break;

            default:
                throw new DomainException('Unknown action.');
        }
        $pdo->commit();
        return $done;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
