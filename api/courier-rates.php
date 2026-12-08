<?php
/*
 * Live Courier Guy prices for the checkout page.
 *
 * Called by js/checkout.js with the delivery address. Only a logged-in
 * customer can use it, it needs the CSRF token, and it is limited to 10
 * requests a minute per visitor. The prices are worked out on the server from
 * the customer's real cart; nothing the browser sends can change them.
 */

require_once __DIR__ . "/../includes/db.php";
require_once __DIR__ . "/../includes/helpers.php";
require_once __DIR__ . "/../includes/delivery.php";

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store");

function courier_json(array $body, int $status = 200): never
{
    $body["flat_allowed"] = ($body["flat_allowed"] ?? false) === true;
    http_response_code($status);
    echo json_encode($body);
    exit;
}

if (($_SERVER["REQUEST_METHOD"] ?? "") !== "POST") {
    courier_json(["ok" => false, "message" => "Use POST."], 405);
}
if (customer_id() === null) {
    courier_json(["ok" => false, "message" => "Please log in again."], 401);
}

$sent = $_SERVER["HTTP_X_CSRF_TOKEN"] ?? "";
if (!is_string($sent) || empty($_SESSION["csrf"]) || !hash_equals($_SESSION["csrf"], $sent)) {
    courier_json(["ok" => false, "message" => "Your session expired. Refresh the page."], 403);
}

$flat = delivery_flat_fee();

if (!delivery_courier_enabled()) {
    courier_json(["ok" => false, "reason" => "disabled", "flat_fee" => $flat,
        "flat_allowed" => delivery_flat_fallback_allowed(["ok" => false, "reason" => "disabled"]), "message" => "Standard delivery"]);
}

// 10 price requests a minute is plenty for a real customer.
$now = time();
$bucket = $_SESSION["courier_rate_limit"] ?? ["started" => $now, "count" => 0];
if ($now - (int) $bucket["started"] >= 60) {
    $bucket = ["started" => $now, "count" => 0];
}
if ((int) $bucket["count"] >= 10) {
    courier_json(["ok" => false, "reason" => "rate_limited", "flat_fee" => $flat, "message" => "Please wait a minute and try again."], 429);
}
$bucket["count"]++;
$_SESSION["courier_rate_limit"] = $bucket;

$raw = file_get_contents("php://input", false, null, 0, 8193);
if ($raw === false || strlen($raw) > 8192) {
    courier_json(["ok" => false, "message" => "Request too large."], 413);
}
$input = json_decode($raw, true);
if (!is_array($input)) {
    courier_json(["ok" => false, "message" => "Invalid request."], 400);
}

[$address, $errors] = delivery_address_from_post($input);
if ($errors) {
    courier_json(["ok" => false, "reason" => "invalid_address", "message" => $errors[0]], 422);
}

$items = delivery_cart_items($pdo, (int) customer_id());
if (!$items) {
    courier_json(["ok" => false, "message" => "Your cart is empty."], 409);
}

$result = delivery_get_rates($address, $items, delivery_items_total($items));

if (!$result["ok"]) {
    courier_json([
        "ok" => false,
        "reason" => $result["reason"],
        "flat_fee" => $flat,
        "flat_allowed" => delivery_flat_fallback_allowed($result),
        "message" => $result["message"],
    ]);
}

$rates = [];
foreach ($result["rates"] as $r) {
    $rates[] = [
        "code" => $r["code"],
        "name" => $r["name"],
        "charge" => $r["charge"],
        "eta" => delivery_window_text($r),
    ];
}

courier_json(["ok" => true, "rates" => $rates]);
