<?php
/*
 * Shop helper functions (products, images, ratings, cart count).
 * Loaded by the pages that show products or the cart.
 */

require_once __DIR__ . "/db.php";
require_once __DIR__ . "/images.php";

/*
 * Returns the web path of a product's photo, or null when the
 * product has no photo (or the file is missing). Pages then show
 * a neutral placeholder instead of a broken image.
 */
function product_photo(?string $path): ?string
{
    return local_image_url($path);
}

/* Photo (or placeholder) for a product card / gallery. */
function product_image_html(array $product, string $alt = ""): string
{
    $photo = product_photo($product["image_url"] ?? "");

    if ($photo) {
        return '<img src="' . e($photo) . '" alt="' . e($alt !== "" ? $alt : $product["name"]) . '" ' . image_size_attributes($product["image_url"] ?? null) . ' loading="lazy" decoding="async">';
    }

    return '<span>' . e($product["name"]) . '</span>';
}

/* ★★★★☆ for a rating from 1 to 5. */
function stars(float $rating): string
{
    $full = (int) round($rating);
    return str_repeat("★", $full) . str_repeat("☆", 5 - $full);
}

/* Price text: "R 2,499" or "From R 2,499" when sizes cost different amounts. */
function price_label(array $product): string
{
    $min = (float) $product["base_price"] + (float) ($product["min_add"] ?? 0);
    $max = (float) $product["base_price"] + (float) ($product["max_add"] ?? 0);

    return ($max > $min ? "From " : "") . money($min);
}

/* Number of items in the logged-in customer's cart. */
function cart_count(PDO $pdo): int
{
    $id = customer_id();

    if ($id === null) {
        return 0;
    }

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(ci.quantity), 0)
         FROM carts c
         JOIN cart_items ci ON ci.cart_id = c.cart_id
         WHERE c.user_id = ?"
    );
    $stmt->execute([$id]);

    return (int) $stmt->fetchColumn();
}


/* Average rating and review count for a set of products, in one query: [id => [avg, count]]. */
function product_ratings(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_map("intval", $ids)));
    if (!$ids) {
        return [];
    }
    try {
        $in = implode(",", array_fill(0, count($ids), "?"));
        $stmt = $pdo->prepare("SELECT product_id, AVG(rating), COUNT(*) FROM reviews WHERE product_id IN ($in) GROUP BY product_id");
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
            $out[(int) $row[0]] = [(float) $row[1], (int) $row[2]];
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/* Small "★★★★☆ 4.5 (3)" line for a product card; empty when there are no reviews yet. */
function rating_line_html(array $ratings, int $productId): string
{
    if (empty($ratings[$productId])) {
        return "";
    }
    [$avg, $count] = $ratings[$productId];
    return '<p class="card-rating" aria-label="Rated ' . e(round($avg, 1)) . ' out of 5 from ' . $count . ' review' . ($count === 1 ? "" : "s") . '">'
        . '<span class="stars">' . stars($avg) . '</span> ' . e(number_format($avg, 1)) . ' <span class="muted">(' . $count . ')</span></p>';
}
