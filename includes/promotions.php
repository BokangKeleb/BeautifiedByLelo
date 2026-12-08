<?php
/*
 * Promotions: sale prices.
 *
 * A promotion has a discount (percentage or fixed rand amount), a date range,
 * and applies to ALL wigs, one CATEGORY, or SELECTED wigs. When more than one
 * promotion covers a wig, the customer gets the one that saves the most
 * (promotions never stack).
 *
 * Sale prices are rounded to whole rand so the price on the page is exactly
 * the price charged by PayFast.
 */

require_once __DIR__ . "/db.php";

/* All promotions that are live today, with the wigs they cover. Loaded once per request. */
function active_promotions(PDO $pdo): array
{
    static $cache = null;

    if ($cache !== null) {
        return $cache;
    }

    $promos = $pdo->query(
        "SELECT promotion_id, name, description, discount_type, discount_value, start_date, end_date, applies_to, category_id
         FROM promotions
         WHERE status = 'Active' AND CURDATE() BETWEEN start_date AND end_date
         ORDER BY promotion_id"
    )->fetchAll();

    foreach ($promos as &$p) {
        $p["product_ids"] = [];
        if ($p["applies_to"] === "Selected") {
            $stmt = $pdo->prepare("SELECT product_id FROM promotion_products WHERE promotion_id = ?");
            $stmt->execute([$p["promotion_id"]]);
            $p["product_ids"] = array_map("intval", $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
    }
    unset($p);

    return $cache = $promos;
}

function promo_covers(array $promo, int $productId, int $categoryId): bool
{
    return match ($promo["applies_to"]) {
        "All"      => true,
        "Category" => (int) $promo["category_id"] === $categoryId,
        default    => in_array($productId, $promo["product_ids"], true),
    };
}

function promo_apply(array $promo, float $price): float
{
    $value = (float) $promo["discount_value"];
    $sale = $promo["discount_type"] === "Percentage" ? $price * (1 - $value / 100) : $price - $value;

    return max(1.0, round($sale));
}

/*
 * Price a customer pays for a wig at $price (base + length extra).
 * Returns [final price, promotion or null].
 */
function price_with_promo(PDO $pdo, float $price, int $productId, int $categoryId): array
{
    $best = null;
    $bestPrice = $price;

    foreach (active_promotions($pdo) as $promo) {
        if (promo_covers($promo, $productId, $categoryId)) {
            $candidate = promo_apply($promo, $price);
            if ($candidate < $bestPrice) {
                $bestPrice = $candidate;
                $best = $promo;
            }
        }
    }

    return [$bestPrice, $best];
}

/* "-15%" or "-R 200" label for a promotion. */
function promo_badge(array $promo): string
{
    return $promo["discount_type"] === "Percentage"
        ? "-" . rtrim(rtrim(number_format((float) $promo["discount_value"], 2), "0"), ".") . "%"
        : "-R " . number_format((float) $promo["discount_value"], 0, ".", ",");
}

/* Price block for a product card: sale price, old price struck through, badge. */
function product_price_html(PDO $pdo, array $p): string
{
    $from = (float) $p["base_price"] + (float) ($p["min_add"] ?? 0);
    $varies = (float) $p["base_price"] + (float) ($p["max_add"] ?? 0) > $from;
    [$final, $promo] = price_with_promo($pdo, $from, (int) $p["product_id"], (int) ($p["category_id"] ?? 0));
    $prefix = $varies ? "From " : "";

    if (!$promo) {
        return '<p class="product-price">' . e($prefix . money($from)) . '</p>';
    }

    return '<p class="product-price on-sale">' . e($prefix . money($final)) . ' <s>' . e(money($from)) . '</s> '
         . '<em class="sale-badge">' . e(promo_badge($promo)) . '</em></p>';
}

/* Ids of wigs and categories covered by any live promotion (for the "On sale" filter). null = everything. */
function sale_scope(PDO $pdo): array
{
    $ids = [];
    $cats = [];

    foreach (active_promotions($pdo) as $promo) {
        if ($promo["applies_to"] === "All") {
            return ["all" => true, "ids" => [], "cats" => []];
        }
        if ($promo["applies_to"] === "Category") {
            $cats[] = (int) $promo["category_id"];
        } else {
            $ids = array_merge($ids, $promo["product_ids"]);
        }
    }

    return ["all" => false, "ids" => array_values(array_unique($ids)), "cats" => array_values(array_unique($cats))];
}
