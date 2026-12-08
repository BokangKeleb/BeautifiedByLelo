<?php
/*
 * Delivery prices at checkout.
 *
 * - If The Courier Guy (ShipLogic) is switched on in config.local.php, the
 *   customer gets live prices for their address and picks one.
 * - The configured flat fee is allowed when quotations are switched off or
 *   the courier reports a temporary API failure. Invalid addresses, missing
 *   packing/settings and unavailable services require correction.
 *
 * The browser never decides the price. The server keeps the quotes it got
 * from ShipLogic in the session and, when the order is placed, charges the
 * price of the service the customer picked (looking it up again if the quote
 * has expired).
 */

require_once __DIR__ . "/shiplogic.php";
require_once __DIR__ . "/delivery_quote_context.php";

const DELIVERY_PROVINCES = [
    "Eastern Cape", "Free State", "Gauteng", "KwaZulu-Natal", "Limpopo",
    "Mpumalanga", "North West", "Northern Cape", "Western Cape",
];

function delivery_settings(): array
{
    $all = require __DIR__ . "/config.php";
    return $all["shiplogic"] ?? [];
}

function delivery_courier_enabled(): bool
{
    // A switched-on but incomplete integration is a setup error, not flat-fee mode.
    return !empty(delivery_settings()["enabled"]);
}

function delivery_flat_fee(): float
{
    $all = require __DIR__ . "/config.php";
    return (float) ($all["delivery_fee"] ?? 99);
}

/* Read the structured delivery address from a form. Returns [clean, errors]. */
function delivery_address_from_post(array $post): array
{
    $clean = [
        "street_address" => trim((string) ($post["street_address"] ?? "")),
        "local_area"     => trim((string) ($post["local_area"] ?? "")),
        "city"           => trim((string) ($post["city"] ?? "")),
        "zone"           => trim((string) ($post["zone"] ?? "")),
        "code"           => trim((string) ($post["code"] ?? "")),
        "country"        => "ZA",
        "type"           => "residential",
    ];
    $errors = [];

    foreach (["street_address" => "street address", "local_area" => "suburb", "city" => "city or town"] as $key => $label) {
        $len = mb_strlen($clean[$key]);
        if ($len < 2 || $len > 120 || preg_match('/[\x00-\x1F\x7F]/', $clean[$key])) {
            $errors[] = "Please enter your " . $label . ".";
        }
    }
    if (!in_array($clean["zone"], DELIVERY_PROVINCES, true)) {
        $errors[] = "Please choose your province.";
    }
    if (!preg_match('/^\d{4}$/', $clean["code"])) {
        $errors[] = "Please enter a 4-digit postal code.";
    }
    return [$clean, $errors];
}

/* One line of text for the order record and the courier label. */
function delivery_address_text(array $a): string
{
    return implode(", ", [$a["street_address"], $a["local_area"], $a["city"], $a["zone"], $a["code"]]);
}

/*
 * Build physical parcels from confirmed server-side packing settings.
 * The combined-packing mode never guesses missing weights or bag capacity.
 */
function delivery_parcels(array $items): array
{
    return delivery_build_physical_parcels($items, delivery_settings());
}

/* Pass through the courier price at currency precision without a delivery markup. */
function delivery_charge(float $quoted): float
{
    return round($quoted, 2);
}

/* Fingerprint of what was quoted, so a stale quote is never reused for a different address or cart. */
function delivery_fingerprint(array $address, array $parcels, float $declared, array $context = []): string
{
    return hash("sha256", json_encode([$address, $parcels, round($declared, 2), $context]));
}

/*
 * Ask ShipLogic for prices. Returns:
 *   ["ok" => true,  "rates" => [...], "environment" => "sandbox"]
 *   ["ok" => false, "reason" => "...", "message" => "..."]
 * Prices are remembered in the session for this exact address and cart.
 */
function delivery_get_rates(array $address, array $items, float $declared, ?callable $transport = null): array
{
    $settings = delivery_settings();
    $service = $transport
        ? new ShiplogicRatesService($settings, $transport)
        : new ShiplogicRatesService($settings);

    if (empty($settings["enabled"])) {
        unset($_SESSION["delivery_quote"]);
        return ["ok" => false, "reason" => "disabled", "message" => "Courier prices are not available.", "flat_allowed" => true];
    }
    if (!$service->isEnabled()) {
        unset($_SESSION["delivery_quote"]);
        error_log("ShipLogic quote failed: configuration_error");
        return ["ok" => false, "reason" => "configuration_error", "flat_allowed" => false,
            "message" => "Delivery cannot be quoted right now. Please contact the shop or choose collection."];
    }

    try {
        $context = delivery_build_quote_context($address, $items, $declared, $settings);
        $result = $service->quote([
            "delivery_address" => $address,
            "parcels"          => $context["parcels"],
            "declared_value"   => round($declared, 2),
            "collection_min_date" => $context["collection_min_date"],
        ]);
    } catch (ShiplogicQuoteException $ex) {
        unset($_SESSION["delivery_quote"]);
        error_log("ShipLogic quote failed: " . $ex->errorCode);
        $msg = match ($ex->errorCode) {
            "invalid_address" => "The courier could not find that address. Please check it.",
            "temporary_api_failure" => "Courier prices are temporarily unavailable.",
            "no_services" => "The courier has no delivery service for that address.",
            default => "Delivery cannot be quoted for this order right now. Please contact the shop or choose collection.",
        };
        $failure = ["ok" => false, "reason" => $ex->errorCode, "message" => $msg];
        $failure["flat_allowed"] = delivery_flat_fallback_allowed($failure);
        return $failure;
    }

    $rates = [];
    foreach ($result["rates"] as $r) {
        $window = $r["estimated_window"];
        $window["requested_dispatch_date"] = $context["collection_min_date"];
        $window["_quote_context"] = [
            "origin" => $context["origin"], "origin_id" => $context["origin_id"],
            "requested_dispatch_date" => $context["collection_min_date"],
            "configuration_hash" => $context["configuration_hash"], "preparation" => $context["preparation"],
        ];
        $rates[] = [
            "code"        => (string) $r["service_code"],
            "id"          => (string) $r["service_id"],
            "name"        => (string) $r["service_name"],
            "description" => $r["service_description"],
            "quoted"      => (float) $r["quoted_price"],
            "charge"      => delivery_charge((float) $r["quoted_price"]),
            "window"      => $window,
        ];
    }
    usort($rates, fn($a, $b) => $a["charge"] <=> $b["charge"]);

    if (!$rates) {
        unset($_SESSION["delivery_quote"]);
        return ["ok" => false, "reason" => "no_services", "message" => "The courier has no delivery service for that address.", "flat_allowed" => false];
    }

    $ttl = (int) (delivery_settings()["quote_ttl_seconds"] ?? 600);
    $_SESSION["delivery_quote"] = [
        "fingerprint" => $context["fingerprint"],
        "expires"     => time() + $ttl,
        "rates"       => $rates,
        "parcels"     => $context["parcels"],
        "declared"    => round($declared, 2),
        "address"     => $address,
        "environment" => $result["environment"],
        "requested_dispatch_date" => $context["collection_min_date"],
    ];

    return ["ok" => true, "rates" => $rates, "environment" => $result["environment"]];
}

/* Plain text for a delivery window, e.g. "Estimated delivery 17–19 Oct". */
function delivery_window_text(array $rate): string
{
    $w = $rate["window"] ?? [];
    if (!is_array($w)) { return ''; }
    $from = $w["delivery_min_date"] ?? null;
    $to = $w["delivery_max_date"] ?? null;
    $parse = static function ($value): ?DateTimeImmutable {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}(?:[T ](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,6})?)?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)?)?\z/', $value)) { return null; }
        $day = substr($value, 0, 10);
        $zone = new DateTimeZone('Africa/Johannesburg');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, $zone);
        if (!$date || $date->format('Y-m-d') !== $day) { return null; }
        if (strlen($value) === 10) { return $date; }
        try {
            $stamp = new DateTimeImmutable($value, $zone);
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) { return null; }
            return $stamp->setTimezone($zone)->setTime(0, 0);
        } catch (Throwable $error) { return null; }
    };
    $start = $parse($from); $end = $parse($to); $dispatch = $parse($w['requested_dispatch_date'] ?? null);
    if ((isset($w['requested_dispatch_date']) && $dispatch === null)
        || ($from !== null && $start === null) || ($to !== null && $end === null)
        || ($start && $end && $end < $start) || ($dispatch && (($start && $start < $dispatch) || ($end && $end < $dispatch)))) { return ''; }
    $a = $start?->format('j M'); $b = $end?->format('j M');
    if ($a && $b && $a !== $b) {
        return "Estimated delivery " . $a . " – " . $b;
    }
    if ($a || $b) {
        return "Estimated delivery " . ($a ?: $b);
    }
    return "";
}

/*
 * At order time: find the price of the service the customer picked.
 * Uses the remembered quote if it is still fresh and for this exact address
 * cart, origin, dispatch day and configuration; otherwise asks ShipLogic again.
 * Returns null when no price can be confirmed; checkout must reject that choice.
 */
function delivery_confirm_rate(string $serviceCode, array $address, array $items, float $declared, ?callable $transport = null): ?array
{
    try { $context = delivery_build_quote_context($address, $items, $declared, delivery_settings()); }
    catch (ShiplogicQuoteException $error) { unset($_SESSION["delivery_quote"]); return null; }
    $q = $_SESSION["delivery_quote"] ?? null;

    $fresh = $q && time() < (int) $q["expires"]
        && hash_equals((string) $q["fingerprint"], $context["fingerprint"]);

    if (!$fresh) {
        $res = delivery_get_rates($address, $items, $declared, $transport);
        if (!$res["ok"]) {
            return null;
        }
        $q = $_SESSION["delivery_quote"];
    }

    foreach ($q["rates"] as $rate) {
        if (hash_equals($rate["code"], $serviceCode)) {
            $rate["environment"] = $q["environment"];
            $rate["parcels"] = $q["parcels"];
            $rate["declared"] = $q["declared"];
            return $rate;
        }
    }
    return null;
}

/* Save the chosen courier service against an order. */
function delivery_save_quote(PDO $pdo, int $orderId, array $rate, array $address): void
{
    $pdo->prepare(
        "INSERT INTO order_delivery_quotes
            (order_id, carrier, environment, service_id, service_code, service_name, quoted_amount, declared_value,
             delivery_address_json, parcels_json, estimated_window_json)
         VALUES (?, 'The Courier Guy', ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    )->execute([
        $orderId,
        (string) ($rate["environment"] ?? "sandbox"),
        $rate["id"],
        $rate["code"],
        $rate["name"],
        $rate["quoted"],
        (float) ($rate["declared"] ?? 0),
        json_encode($address),
        json_encode($rate["parcels"] ?? []),
        json_encode($rate["window"] ?? []),
    ]);
}

/* The customer's cart lines with live promotion prices (used to declare the parcel value). */
function delivery_cart_items(PDO $pdo, int $userId): array
{
    require_once __DIR__ . "/promotions.php";

    $stmt = $pdo->prepare(
        "SELECT ci.quantity, ci.custom_request_id, r.quotation AS cr_quote, v.additional_price, p.product_id, p.category_id, p.base_price
         FROM carts c
         JOIN cart_items ci ON ci.cart_id = c.cart_id
         JOIN product_variants v ON v.variant_id = ci.variant_id
         JOIN products p ON p.product_id = v.product_id
         LEFT JOIN custom_wig_requests r ON r.request_id = ci.custom_request_id
         WHERE c.user_id = ?"
    );
    $stmt->execute([$userId]);
    $items = $stmt->fetchAll();

    foreach ($items as &$it) {
        if ($it["custom_request_id"]) {
            $it["price"] = (float) $it["cr_quote"];
            $it["quantity"] = 1;
            continue;
        }
        [$it["price"]] = price_with_promo($pdo, (float) $it["base_price"] + (float) $it["additional_price"], (int) $it["product_id"], (int) $it["category_id"]);
    }
    return $items;
}

function delivery_items_total(array $items): float
{
    $total = 0.0;
    foreach ($items as $it) {
        $total += (float) $it["price"] * (int) $it["quantity"];
    }
    return $total;
}
