<?php

/*
 * Product Catalogue ("Shop Wigs")
 *
 * Shows every active product from the database. The customer can
 * filter by category, texture, length, colour, price and
 * availability, sort the list, and move between pages.
 *
 * All filters are sent in the URL (GET), so a filtered shop page
 * can be bookmarked or shared.
 */

require_once "includes/shop.php";
require_once "includes/promotions.php";
require_once "includes/search.php";

$perPage = 9;

// ---------- Read the filters from the URL ----------
$searchQuery = product_search_query($_GET["q"] ?? "");
$category = (int) ($_GET["category"] ?? 0);
$texture = trim($_GET["texture"] ?? "");
$length = trim($_GET["length"] ?? "");
$colour = trim($_GET["colour"] ?? "");
$price = $_GET["price"] ?? "";
$availability = $_GET["availability"] ?? "";
$sort = $_GET["sort"] ?? "newest";
$page = max(1, (int) ($_GET["page"] ?? 1));

$priceBands = [
    "under-2000" => ["Under R2,000", null, 1999.99],
    "2000-2500"  => ["R2,000 – R2,500", 2000, 2500],
    "over-2500"  => ["Over R2,500", 2500.01, null],
];

$sortOptions = [
    "newest"     => ["Newest first", "p.created_at DESC, p.product_id DESC"],
    "price-low"  => ["Price: low to high", "p.base_price ASC, p.product_id ASC"],
    "price-high" => ["Price: high to low", "p.base_price DESC, p.product_id ASC"],
    "name"       => ["Name A–Z", "p.name ASC"],
];

if (!isset($sortOptions[$sort])) {
    $sort = "newest";
}

// ---------- Build the query (every value is a bound parameter) ----------
$where = ["p.is_active = 1"];
$params = [];

[$searchWhere, $searchParams] = product_search_conditions($searchQuery);
$where = array_merge($where, $searchWhere);
$params = array_merge($params, $searchParams);

if ($category > 0) {
    $where[] = "p.category_id = ?";
    $params[] = $category;
}

if ($texture !== "") {
    $where[] = "p.texture = ?";
    $params[] = $texture;
}

if ($colour !== "") {
    $where[] = "p.colour = ?";
    $params[] = $colour;
}

if ($length !== "") {
    $where[] = "EXISTS (SELECT 1 FROM product_variants lv
                        WHERE lv.product_id = p.product_id AND lv.length = ?)";
    $params[] = $length;
}

if (isset($priceBands[$price])) {
    [, $low, $high] = $priceBands[$price];

    if ($low !== null) {
        $where[] = "p.base_price >= ?";
        $params[] = $low;
    }
    if ($high !== null) {
        $where[] = "p.base_price <= ?";
        $params[] = $high;
    }
}

// "On sale" filter: wigs covered by a live promotion.
$onSale = ($_GET["sale"] ?? "") === "1";
if ($onSale) {
    $scope = sale_scope($pdo);
    if (!$scope["all"]) {
        $or = [];
        if ($scope["ids"]) {
            $or[] = "p.product_id IN (" . implode(",", array_map("intval", $scope["ids"])) . ")";
        }
        if ($scope["cats"]) {
            $or[] = "p.category_id IN (" . implode(",", array_map("intval", $scope["cats"])) . ")";
        }
        $where[] = $or ? "(" . implode(" OR ", $or) . ")" : "1 = 0";
    }
}

$having = "";
if ($availability === "in-stock") {
    $having = "HAVING stock > 0";
} elseif ($availability === "out-of-stock") {
    $having = "HAVING stock = 0";
}

$baseSql = "SELECT p.product_id, p.category_id, p.name, p.base_price, p.image_url, p.created_at,
                   COALESCE(MIN(v.additional_price), 0) AS min_add,
                   COALESCE(MAX(v.additional_price), 0) AS max_add,
                   COALESCE(SUM(i.quantity), 0) AS stock
            FROM products p
            LEFT JOIN product_variants v ON v.product_id = p.product_id
            LEFT JOIN inventory i ON i.variant_id = v.variant_id
            WHERE " . implode(" AND ", $where) . "
            GROUP BY p.product_id
            $having";

// Total number of matching products (for the page numbers).
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM ($baseSql) AS matches");
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();

$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);

// One page of products.
$listStmt = $pdo->prepare(
    $baseSql . "
     ORDER BY " . $sortOptions[$sort][1] . "
     LIMIT " . (int) $perPage . " OFFSET " . (int) (($page - 1) * $perPage)
);
$listStmt->execute($params);
$products = $listStmt->fetchAll();

// ---------- Options for the filter drop-downs ----------
$categories = $pdo->query("SELECT category_id, name FROM categories ORDER BY category_id")->fetchAll();
$textures = $pdo->query("SELECT DISTINCT texture FROM products WHERE is_active = 1 AND texture <> '' ORDER BY texture")->fetchAll(PDO::FETCH_COLUMN);
$colours = $pdo->query("SELECT DISTINCT colour FROM products WHERE is_active = 1 AND colour <> '' ORDER BY colour")->fetchAll(PDO::FETCH_COLUMN);
$lengths = $pdo->query("SELECT DISTINCT v.length FROM product_variants v JOIN products p ON p.product_id = v.product_id
                        WHERE p.is_active = 1 ORDER BY CAST(v.length AS UNSIGNED), v.length")->fetchAll(PDO::FETCH_COLUMN);

// ---------- Page heading ----------
$shopTitle = "Shop Wigs";
foreach ($categories as $c) {
    if ((int) $c["category_id"] === $category) {
        $shopTitle = $c["name"];
    }
}

$filtersActive = $onSale || $category || $texture !== "" || $length !== "" || $colour !== "" || isset($priceBands[$price]) || $availability !== "";

$clearFiltersUrl = "products.php" . ($searchQuery !== "" ? "?" . http_build_query(["q" => $searchQuery]) : "");

// Link to another page number, keeping the current filters.
function page_link(int $n): string
{
    $query = $_GET;
    $query["q"] = product_search_query($query["q"] ?? "");
    $query["page"] = $n;
    return "products.php?" . http_build_query($query);
}

$pageTitle = $searchQuery !== "" ? "Search results" : $shopTitle;
$pageScripts = ["js/shop.js"];

include "includes/header.php";
?>

<main>

    <!-- =====================================================
         SHOP HEADER
         ===================================================== -->

    <section class="shop-header">

        <h1 class="shop-title"><?= e($searchQuery !== "" ? "Search results" : $shopTitle) ?></h1>

        <p class="shop-description">
            <?php if ($searchQuery !== ""): ?>
                Results for “<?= e($searchQuery) ?>”. Refine your search with the filters below.
                <a href="<?= e(url("products.php")) ?>">Clear search</a>
            <?php else: ?>
                Filter by texture, length, colour and availability.
            <?php endif; ?>
        </p>

    </section>

    <?php if ($onSale && $searchQuery === ""): ?>
        <div class="promo-hero-wrap promo-hero-shop"><?= promo_hero_banner($pdo) ?></div>
    <?php endif; ?>


    <!-- =====================================================
         SHOP CONTENT
         ===================================================== -->

    <section class="shop-layout">

        <!-- FILTER PANEL: a GET form, so every filter ends up in the URL -->
        <aside class="filter-panel">

            <form method="GET" action="<?= e(url("products.php")) ?>" id="filter-form">
                <input type="hidden" name="q" value="<?= e($searchQuery) ?>">

                <!-- On phones the filters fold away so the wigs are visible first. -->
                <details class="filter-details" id="filter-details" <?= $filtersActive ? "open" : "" ?>>

                <summary class="filter-title">FILTERS<?= $filtersActive ? " (on)" : "" ?></summary>

                <div class="filter-group">
                    <label class="check-line"><input type="checkbox" name="sale" value="1" <?= $onSale ? "checked" : "" ?>> On sale only</label>
                </div>

                <div class="filter-group">
                    <label for="category">Category</label>
                    <select id="category" name="category">
                        <option value="">All categories</option>
                        <?php foreach ($categories as $c): ?>
                            <option value="<?= (int) $c["category_id"] ?>" <?= $category === (int) $c["category_id"] ? "selected" : "" ?>><?= e($c["name"]) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <label for="texture">Texture</label>
                    <select id="texture" name="texture">
                        <option value="">All textures</option>
                        <?php foreach ($textures as $t): ?>
                            <option value="<?= e($t) ?>" <?= $texture === $t ? "selected" : "" ?>><?= e($t) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <label for="length">Length</label>
                    <select id="length" name="length">
                        <option value="">All lengths</option>
                        <?php foreach ($lengths as $l): ?>
                            <option value="<?= e($l) ?>" <?= $length === $l ? "selected" : "" ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <label for="colour">Colour</label>
                    <select id="colour" name="colour">
                        <option value="">All colours</option>
                        <?php foreach ($colours as $c): ?>
                            <option value="<?= e($c) ?>" <?= $colour === $c ? "selected" : "" ?>><?= e($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <label for="price">Price</label>
                    <select id="price" name="price">
                        <option value="">All prices</option>
                        <?php foreach ($priceBands as $key => $band): ?>
                            <option value="<?= e($key) ?>" <?= $price === $key ? "selected" : "" ?>><?= e($band[0]) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <label for="availability">Availability</label>
                    <select id="availability" name="availability">
                        <option value="">All products</option>
                        <option value="in-stock" <?= $availability === "in-stock" ? "selected" : "" ?>>In stock</option>
                        <option value="out-of-stock" <?= $availability === "out-of-stock" ? "selected" : "" ?>>Out of stock</option>
                    </select>
                </div>

                <div class="filter-group">
                    <label for="sort">Sort by</label>
                    <select id="sort" name="sort">
                        <?php foreach ($sortOptions as $key => $opt): ?>
                            <option value="<?= e($key) ?>" <?= $sort === $key ? "selected" : "" ?>><?= e($opt[0]) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Works without JavaScript; the page also submits itself when a filter changes. -->
                <button type="submit" class="filter-apply">APPLY FILTERS</button>

                <?php if ($filtersActive): ?>
                    <a href="<?= e(url($clearFiltersUrl)) ?>" class="filter-clear">Clear all filters</a>
                <?php endif; ?>

                </details>

            </form>

        </aside>


        <!-- PRODUCT GRID -->
        <div class="shop-results">

            <p class="results-count" aria-live="polite">
                <?= $total ?> <?= $total === 1 ? "wig" : "wigs" ?> found
            </p>

            <?php if (!$products): ?>

                <div class="empty-state">
                    <h2><?= $searchQuery !== "" ? "No wigs match your search" : "No wigs match those filters" ?></h2>
                    <p><?= $searchQuery !== "" ? "Try a different name, texture or colour, remove a filter, or browse all wigs." : "Try removing a filter, or browse the whole collection." ?></p>
                    <a href="<?= e(url("products.php")) ?>" class="hero-button hero-button-primary">VIEW ALL WIGS</a>
                </div>

            <?php else: ?>

                <?php $ratings = product_ratings($pdo, array_column($products, "product_id")); ?>
                <div class="product-grid">

                    <?php foreach ($products as $p): ?>

                        <article class="product-card">

                            <a href="<?= e(url("product-details.php?id=" . (int) $p["product_id"])) ?>"
                               class="product-image <?= (int) $p["stock"] === 0 ? "is-sold-out" : "" ?>"
                               aria-label="<?= e($p["name"]) ?>">
                                <?= product_image_html($p) ?>
                                <?php [, $cardPromo] = price_with_promo($pdo, (float) $p["base_price"] + (float) $p["min_add"], (int) $p["product_id"], (int) $p["category_id"]); ?>
                                <?php if ($cardPromo): ?><em class="badge-sale"><?= e(promo_badge($cardPromo)) ?></em><?php endif; ?>
                                <?php if ((int) $p["stock"] === 0): ?>
                                    <em class="badge-sold-out">SOLD OUT</em>
                                <?php endif; ?>
                            </a>

                            <div class="product-info">
                                <h2><a href="<?= e(url("product-details.php?id=" . (int) $p["product_id"])) ?>"><?= e($p["name"]) ?></a></h2>
                                <?= rating_line_html($ratings, (int) $p["product_id"]) ?>
                                <?= product_price_html($pdo, $p) ?>
                            </div>

                        </article>

                    <?php endforeach; ?>

                </div>

                <?php if ($pages > 1): ?>
                    <nav class="pagination" aria-label="Pages">
                        <?php if ($page > 1): ?>
                            <a href="<?= e(page_link($page - 1)) ?>">← Previous</a>
                        <?php endif; ?>

                        <?php for ($n = 1; $n <= $pages; $n++): ?>
                            <a href="<?= e(page_link($n)) ?>" <?= $n === $page ? 'aria-current="page" class="is-current"' : "" ?>><?= $n ?></a>
                        <?php endfor; ?>

                        <?php if ($page < $pages): ?>
                            <a href="<?= e(page_link($page + 1)) ?>">Next →</a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>

            <?php endif; ?>

        </div>

    </section>

</main>

<?php include "includes/footer.php"; ?>
