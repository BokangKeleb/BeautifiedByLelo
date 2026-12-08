<?php
/*
 * The "Actions" cell of one exchange in admin/exchanges.php: only the next steps that
 * make sense for its status. Each form posts "exchange_action" to admin/exchanges.php,
 * which runs exchange_admin_action() (includes/exchanges.php).
 * Expects $exchange (one row) and $exchangeFilter from admin/exchanges.php.
 */
if (!isset($exchange) || !is_array($exchange)) {
    http_response_code(404);
    exit;
}
$xid = (int) $exchange["exchange_id"];
$xs = $exchange["status"] ?? "Pending";
$xItem = trim(($exchange["replacement_name"] ?? "") . " – " . ($exchange["replacement_length"] ?? ""), " –");
$xCollectionOrder = ($exchange["delivery_method"] ?? "") === "Collection";
$hidden = function (string $action) use ($xid, $exchangeFilter): string {
    return csrf_field()
        . '<input type="hidden" name="exchange_id" value="' . $xid . '">'
        . '<input type="hidden" name="exchange_action" value="' . htmlspecialchars($action) . '">'
        . '<input type="hidden" name="filter" value="' . htmlspecialchars((string) $exchangeFilter) . '">';
};
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, "UTF-8");
?>
<div class="xa" data-exchange="<?= $xid ?>">

<?php if (in_array($xs, ["Approved", "Received", "Replacement Sent", "Ready for Collection", "Completed"], true) && $exchange["return_method"]): ?>
    <div class="xa-info">
        <strong>Return:</strong>
        <?php if ($exchange["return_method"] === "dropoff"): ?>
            drop-off at the studio (free)
        <?php else: ?>
            courier collection<?= $exchange["return_collection_date"] ? " on " . $h((new DateTimeImmutable($exchange["return_collection_date"]))->format("D j M")) : "" ?>
            · paid by <?= $exchange["return_paid_by"] === "customer" ? "customer" . ($exchange["return_fee"] !== null ? " (R " . $h(number_format((float) $exchange["return_fee"], 2)) . ")" : "") : "us" ?>
            <?php if ($exchange["return_waybill"]): ?><br>Waybill <code><?= $h($exchange["return_waybill"]) ?></code><?php endif; ?>
        <?php endif; ?>
        <?php if ($exchange["received_at"]): ?><br><strong>Received:</strong> <?= $h(sa_format($exchange["received_at"], "j M Y, H:i")) ?><?php endif; ?>
        <?php if ($exchange["replacement_sent_at"]): ?><br><strong>Replacement:</strong>
            <?= $exchange["replacement_method"] === "courier" ? "sent " . $h(sa_format($exchange["replacement_sent_at"], "j M")) . ", waybill <code>" . $h($exchange["replacement_waybill"]) . "</code>" : "ready to collect since " . $h(sa_format($exchange["replacement_sent_at"], "j M")) ?>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($xs === "Pending"): ?>

    <details>
        <summary>Approve…</summary>
        <form method="POST" data-exchange-approve>
            <?= $hidden("approve") ?>
            <fieldset>
                <legend>How does the wig come back?</legend>
                <label><input type="radio" name="return_method" value="dropoff" required> Drop-off at the studio (free)</label>
                <label><input type="radio" name="return_method" value="courier"> We arrange a courier collection</label>
            </fieldset>
            <div data-courier-only hidden>
                <fieldset>
                    <legend>Who pays the return courier?</legend>
                    <label><input type="radio" name="return_paid_by" value="us"> Us (damaged / our mistake)</label>
                    <label><input type="radio" name="return_paid_by" value="customer"> The customer (other reasons)</label>
                </fieldset>
                <label data-fee-only hidden><span class="xa-label">Return cost (R, optional)</span></label>
                <input data-fee-only hidden type="number" name="return_fee" min="0" max="5000" step="0.01" placeholder="e.g. 120">
                <span class="xa-label">Collection date (optional)</span>
                <input type="date" name="return_collection_date" min="<?= $h(sa_today()) ?>">
                <span class="xa-label">Collection waybill (optional, can be added later)</span>
                <input type="text" name="return_waybill" maxlength="40" placeholder="e.g. TCG123456" autocomplete="off">
            </div>
            <span class="xa-label">Message to the customer (optional)</span>
            <textarea name="admin_message" rows="2" maxlength="1000"></textarea>
            <button type="submit" class="approve-btn">Approve and send instructions</button>
        </form>
    </details>

<?php elseif ($xs === "Approved"): ?>

    <form method="POST" style="padding:0">
        <?= $hidden("received") ?>
        <button type="submit" class="approve-btn">Wig received</button>
    </form>
    <?php if ($exchange["return_method"] === "courier"): ?>
        <details>
            <summary>Collection details…</summary>
            <form method="POST">
                <?= $hidden("update_return") ?>
                <span class="xa-label">Collection date</span>
                <input type="date" name="return_collection_date" value="<?= $h($exchange["return_collection_date"]) ?>" min="<?= $h(sa_today()) ?>">
                <span class="xa-label">Collection waybill</span>
                <input type="text" name="return_waybill" maxlength="40" value="<?= $h($exchange["return_waybill"]) ?>" autocomplete="off">
                <button type="submit" class="approve-btn">Save and notify customer</button>
            </form>
        </details>
    <?php endif; ?>

<?php elseif ($xs === "Received"): ?>

    <?php if ((int) $exchange["replacement_stock"] < 1): ?>
        <p class="xa-warn"><strong><?= $h($xItem) ?> is out of stock.</strong> Restock it before sending the replacement, or message the customer.</p>
    <?php endif; ?>
    <details open>
        <summary>Send the replacement…</summary>
        <form method="POST" data-exchange-replacement
              data-exchange="<?= $xid ?>"
              data-customer="<?= $h($exchange["customer_name"] ?? "") ?>"
              data-address="<?= $h($exchange["shipping_address"] ?? "") ?>"
              data-item="<?= $h($xItem) ?>">
            <?= $hidden("send_replacement") ?>
            <fieldset>
                <legend>How does <?= $h($xItem) ?> reach the customer?</legend>
                <label><input type="radio" name="replacement_method" value="courier" required <?= $xCollectionOrder ? "" : "checked" ?>> Courier (enter the waybill)</label>
                <label><input type="radio" name="replacement_method" value="collection" <?= $xCollectionOrder ? "checked" : "" ?>> Customer collects at the studio</label>
            </fieldset>
            <div data-replacement-courier <?= $xCollectionOrder ? "hidden" : "" ?>>
                <span class="xa-label"><?= $h(order_courier_name()) ?> waybill no.</span>
                <input type="text" name="replacement_waybill" maxlength="40" placeholder="e.g. TCG123456" autocomplete="off">
            </div>
            <small style="color:#777">1 × <?= $h($xItem) ?> comes off stock (<?= (int) $exchange["replacement_stock"] ?> in stock).</small>
            <button type="submit" class="approve-btn" <?= (int) $exchange["replacement_stock"] < 1 ? "disabled" : "" ?>>Send replacement and notify customer</button>
        </form>
    </details>

<?php elseif (in_array($xs, ["Replacement Sent", "Ready for Collection"], true)): ?>

    <form method="POST" style="padding:0">
        <?= $hidden("complete") ?>
        <button type="submit" class="approve-btn"><?= $xs === "Ready for Collection" ? "Collected: complete exchange" : "Delivered: complete exchange" ?></button>
    </form>

<?php elseif ($xs === "Completed"): ?>

    <p class="xa-done">Completed <?= $h(sa_format($exchange["exchange_completed_at"], "j M Y")) ?></p>

<?php elseif ($xs === "Rejected"): ?>

    <p class="xa-done"><strong style="color:#842029">Declined.</strong> <?= $h($exchange["rejection_reason"] ?? "") ?></p>

<?php endif; ?>

<?php if (in_array($xs, ["Pending", "Approved", "Received"], true)): ?>
    <details>
        <summary><?= $xs === "Pending" ? "Decline…" : "Decline after inspection…" ?></summary>
        <form method="POST">
            <?= $hidden("reject") ?>
            <span class="xa-label">Reason (sent to the customer)</span>
            <textarea name="rejection_reason" rows="3" minlength="5" maxlength="1000" required placeholder="<?= $xs === "Pending" ? "e.g. The photos show the wig has been coloured, which the policy does not cover." : "e.g. The returned wig has been cut, so it cannot be exchanged." ?>"></textarea>
            <button type="submit" class="reject-btn">Decline and notify customer</button>
        </form>
    </details>
<?php endif; ?>

</div>
