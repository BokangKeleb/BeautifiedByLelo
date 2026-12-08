<?php
/*
 * Custom wig requests: shared helpers.
 *
 * Life of a request:
 *   Pending -> (admin) Reviewing / Quoted (price + message) -> (customer) Accepted or Declined
 *   Accepted -> the wig is put in the customer's cart at the quoted price
 *   Paid     -> the request becomes "Ordered" (automatic), the admin makes the wig, then "Completed"
 *
 * The cart and orders need a product variant, so every custom wig uses ONE hidden
 * placeholder product ("Custom wig (made to order)"). Its price is never used: the cart
 * and checkout take the price from the quotation instead.
 */

require_once __DIR__ . "/orders.php";
require_once __DIR__ . "/custom_wig_length.php";

const CUSTOM_WIG_PRODUCT = "Custom wig (made to order)";
const CUSTOM_MAX_IMAGES = 4;
const CUSTOM_STATUSES = ["Pending", "Reviewing", "Quoted", "Accepted", "Declined", "Ordered", "Completed", "Cancelled"];

/* The placeholder variant used for custom wigs (created the first time it is needed). */
function custom_wig_variant_id(PDO $pdo): int
{
    $stmt = $pdo->prepare(
        "SELECT v.variant_id FROM products p JOIN product_variants v ON v.product_id = p.product_id
         WHERE p.name = ? ORDER BY v.variant_id LIMIT 1"
    );
    $stmt->execute([CUSTOM_WIG_PRODUCT]);
    $id = $stmt->fetchColumn();

    if ($id) {
        return (int) $id;
    }

    $category = (int) $pdo->query("SELECT MIN(category_id) FROM categories")->fetchColumn();
    if (!$category) {
        $pdo->exec("INSERT INTO categories (name, description) VALUES ('Wigs', 'Our wigs')");
        $category = (int) $pdo->lastInsertId();
    }

    $pdo->prepare("INSERT INTO products (category_id, name, description, base_price, is_active) VALUES (?, ?, 'Made to order for one customer. Hidden from the shop.', 0, 0)")
        ->execute([$category, CUSTOM_WIG_PRODUCT]);
    $productId = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO product_variants (product_id, length, style, additional_price, sku) VALUES (?, 'Custom', 'Custom', 0, ?)")
        ->execute([$productId, "CUSTOM-" . $productId]);
    $variantId = (int) $pdo->lastInsertId();

    // Plenty of "stock": every custom order takes one and a cancelled order gives it back.
    $pdo->prepare("INSERT INTO inventory (variant_id, quantity, reorder_level) VALUES (?, 1000000, 0)")->execute([$variantId]);

    return $variantId;
}

function custom_request_get(PDO $pdo, int $requestId, ?int $userId = null)
{
    $sql = "SELECT * FROM custom_wig_requests WHERE request_id = ?" . ($userId !== null ? " AND user_id = ?" : "");
    $stmt = $pdo->prepare($sql);
    $stmt->execute($userId !== null ? [$requestId, $userId] : [$requestId]);
    return $stmt->fetch() ?: null;
}

/* All the photos of a request (the old single photo column is included for older requests). */
function custom_request_images(PDO $pdo, array $request): array
{
    $stmt = $pdo->prepare("SELECT filename FROM custom_request_images WHERE request_id = ? ORDER BY image_id");
    $stmt->execute([$request["request_id"]]);
    $files = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!empty($request["inspiration_image"]) && !in_array($request["inspiration_image"], $files, true)) {
        array_unshift($files, $request["inspiration_image"]);
    }

    return array_values(array_filter($files, fn($f) => strpos($f, "..") === false));
}

/* Where is this request? "cart", "ordered" (an unfinished or paid order has it) or "" (neither). */
function custom_request_place(PDO $pdo, int $requestId): string
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM order_items oi JOIN orders o ON o.order_id = oi.order_id
         WHERE oi.custom_request_id = ? AND o.status <> 'Cancelled'"
    );
    $stmt->execute([$requestId]);
    if ((int) $stmt->fetchColumn() > 0) {
        return "ordered";
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM cart_items WHERE custom_request_id = ?");
    $stmt->execute([$requestId]);
    return (int) $stmt->fetchColumn() > 0 ? "cart" : "";
}

/*
 * Put an ACCEPTED request in the customer's cart at its quoted price.
 * Returns "" when done, otherwise the reason it could not be added.
 */
function custom_request_add_to_cart(PDO $pdo, int $userId, int $requestId): string
{
    $req = custom_request_get($pdo, $requestId, $userId);

    if (!$req) {
        return "We couldn't find that request.";
    }
    if ($req["status"] !== "Accepted") {
        return "Only an accepted quotation can be added to the cart.";
    }
    if ($req["quotation"] === null || (float) $req["quotation"] <= 0) {
        return "This request has no price yet.";
    }

    $place = custom_request_place($pdo, $requestId);
    if ($place === "ordered") {
        return "This custom wig is already part of an order.";
    }
    if ($place === "cart") {
        return "";
    }

    $stmt = $pdo->prepare("SELECT cart_id FROM carts WHERE user_id = ? ORDER BY cart_id LIMIT 1");
    $stmt->execute([$userId]);
    $cartId = $stmt->fetchColumn();
    if (!$cartId) {
        $pdo->prepare("INSERT INTO carts (user_id) VALUES (?)")->execute([$userId]);
        $cartId = $pdo->lastInsertId();
    }

    $pdo->prepare("INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price, custom_request_id) VALUES (?, ?, 1, ?, ?)")
        ->execute([$cartId, custom_wig_variant_id($pdo), $req["quotation"], $requestId]);

    return "";
}

/* Tell the customer about their request: an in-site message plus an email. */
function custom_request_tell_customer(PDO $pdo, int $requestId, string $message, ?string $eventKey = null): void
{
    $req = custom_request_get($pdo, $requestId);
    if (!$req) {
        return;
    }

    order_notify($pdo, (int) $req["user_id"], "Custom wig", $message,
        $eventKey, "account.php?tab=requests#req-$requestId");
}

/*
 * Save the uploaded pictures of a request. $files is the $_FILES["inspiration_image"] entry
 * (several files allowed). Returns [saved relative paths, error messages].
 * Every file must be a real JPG, PNG or WEBP under 5 MB; at least one is required.
 */
function custom_save_uploads(array $files, string $dir, int $max = CUSTOM_MAX_IMAGES): array
{
    $paths = [];
    $errors = [];
    $types = [IMAGETYPE_JPEG => "jpg", IMAGETYPE_PNG => "png", IMAGETYPE_WEBP => "webp"];

    $names = $files["name"] ?? [];
    if (!is_array($names)) {
        // A single-file form: normalise to the multi-file shape.
        foreach (["name", "type", "tmp_name", "error", "size"] as $k) {
            $files[$k] = [$files[$k] ?? null];
        }
        $names = $files["name"];
    }

    $chosen = [];
    foreach ($names as $i => $_) {
        if (($files["error"][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $chosen[] = $i;
        }
    }

    if (!$chosen) {
        return [[], ["Please add at least one picture of the wig or style you want. It helps us quote you accurately."]];
    }
    if (count($chosen) > $max) {
        return [[], ["You can add up to $max pictures."]];
    }

    // Check everything before saving anything.
    foreach ($chosen as $i) {
        $info = $files["error"][$i] === UPLOAD_ERR_OK ? @getimagesize($files["tmp_name"][$i]) : false;
        if (!$info || !isset($types[$info[2]]) || $files["size"][$i] > 5 * 1024 * 1024) {
            return [[], ["Each picture must be a real JPG, PNG or WEBP image under 5 MB."]];
        }
    }

    foreach ($chosen as $i) {
        $info = getimagesize($files["tmp_name"][$i]);
        $name = bin2hex(random_bytes(12)) . "." . $types[$info[2]];
        if (move_uploaded_file($files["tmp_name"][$i], $dir . "/" . $name)) {
            $paths[] = "uploads/inspiration/" . $name;
        } else {
            $errors[] = "We couldn't save one of your pictures. Please try again.";
        }
    }

    return [$paths, $errors];
}
