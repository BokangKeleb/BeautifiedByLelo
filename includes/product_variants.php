<?php
/* Called inside the admin product transaction. Preserve variant IDs and stock. */
function saveVariants(mysqli $conn, int $productId): void
{
    $lengths = $_POST['variant_length'] ?? [];
    $styles = $_POST['variant_style'] ?? [];
    $prices = $_POST['variant_price'] ?? [];
    $ids = $_POST['variant_id'] ?? [];
    if (!is_array($lengths) || !is_array($styles) || !is_array($prices) || !is_array($ids) || count($lengths) > 100) {
        throw new InvalidArgumentException('Refresh the product form and enter valid variants.');
    }
    $stmt = $conn->prepare('SELECT variant_id FROM product_variants WHERE product_id=? FOR UPDATE');
    $stmt->bind_param('i', $productId); $stmt->execute();
    $existing = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) { $existing[(int) $row['variant_id']] = true; }
    $stmt->close();
    if ($existing && !$ids && ($_POST['variant_form_version'] ?? '') !== '2') { throw new InvalidArgumentException('Refresh this product form before saving existing variants.'); }
    $seen = [];
    foreach ($lengths as $key => $rawLength) {
        if (!is_string($rawLength) || !is_scalar($styles[$key] ?? '') || !is_scalar($prices[$key] ?? '0')) {
            throw new InvalidArgumentException('Enter valid variant fields.');
        }
        $id = filter_var($ids[$key] ?? 0, FILTER_VALIDATE_INT);
        if ($id === false || $id < 0 || ($id > 0 && (!isset($existing[$id]) || isset($seen[$id])))) {
            throw new InvalidArgumentException('A product variant is invalid. Refresh the form.');
        }
        $length = trim($rawLength); $style = trim((string) ($styles[$key] ?? ''));
        $price = trim((string) ($prices[$key] ?? '0')); if ($price === '') { $price = '0'; }
        if ($length === '') { continue; }
        if (mb_strlen($length) > 50 || mb_strlen($style) > 100 || !preg_match('/^\\d{1,8}(?:\\.\\d{1,2})?$/D', $price)) {
            throw new InvalidArgumentException('Use valid lengths/styles and non-negative prices with at most two decimals.');
        }
        if ($id > 0) {
            $stmt = $conn->prepare('UPDATE product_variants SET length=?,style=?,additional_price=? WHERE variant_id=? AND product_id=?');
            $stmt->bind_param('sssii', $length, $style, $price, $id, $productId);
            $seen[$id] = true;
        } else {
            $sku = 'BBL-' . $productId . '-' . bin2hex(random_bytes(5));
            $stmt = $conn->prepare('INSERT INTO product_variants(product_id,sku,length,style,additional_price) VALUES(?,?,?,?,?)');
            $stmt->bind_param('issss', $productId, $sku, $length, $style, $price);
        }
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('The product variants could not be saved.'); }
        $stmt->close();
    }
    foreach ($existing as $id => $_) {
        if (isset($seen[$id])) { continue; }
        $stmt = $conn->prepare('SELECT (SELECT COUNT(*) FROM order_items WHERE variant_id=?) + (SELECT COUNT(*) FROM cart_items WHERE variant_id=?) AS references_count');
        $stmt->bind_param('ii', $id, $id); $stmt->execute();
        $referenced = (int) $stmt->get_result()->fetch_assoc()['references_count']; $stmt->close();
        if ($referenced > 0) { throw new InvalidArgumentException('A variant used by a cart or order cannot be removed. Keep it or deactivate the product.'); }
        $stockCheck = $conn->prepare('SELECT quantity FROM inventory WHERE variant_id=?');
        $stockCheck->bind_param('i', $id); $stockCheck->execute();
        $stock = $stockCheck->get_result()->fetch_assoc(); $stockCheck->close();
        if ((int) ($stock['quantity'] ?? 0) > 0) { throw new InvalidArgumentException('A variant with stock cannot be removed. Keep it or deactivate the product.'); }
        $stmt = $conn->prepare('DELETE FROM product_variants WHERE variant_id=? AND product_id=?');
        $stmt->bind_param('ii', $id, $productId);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('The unused variant could not be removed.'); }
        $stmt->close();
    }
}

/* Delete only unused, zero-stock products. Keep order/cart history and stock intact. */
function deleteProductSafely(mysqli $conn, int $productId): ?string
{
    if (!$conn->begin_transaction()) { throw new RuntimeException('The product deletion transaction could not be started.'); }
    try {
        $stmt = $conn->prepare('SELECT image_url FROM products WHERE product_id=? FOR UPDATE');
        $stmt->bind_param('i', $productId); $stmt->execute();
        $product = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$product) { throw new InvalidArgumentException('The product could not be found. Refresh the page.'); }
        $stmt = $conn->prepare('SELECT variant_id FROM product_variants WHERE product_id=? FOR UPDATE');
        $stmt->bind_param('i', $productId); $stmt->execute();
        $variants = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        foreach ($variants as $variant) {
            $id = (int) $variant['variant_id'];
            $stmt = $conn->prepare('SELECT (SELECT COUNT(*) FROM order_items WHERE variant_id=?) + (SELECT COUNT(*) FROM cart_items WHERE variant_id=?) AS references_count');
            $stmt->bind_param('ii', $id, $id); $stmt->execute();
            $references = (int) $stmt->get_result()->fetch_assoc()['references_count']; $stmt->close();
            if ($references > 0) { throw new InvalidArgumentException('A product used by a cart or order cannot be deleted. Deactivate it instead.'); }
            $stmt = $conn->prepare('SELECT quantity FROM inventory WHERE variant_id=? FOR UPDATE');
            $stmt->bind_param('i', $id); $stmt->execute();
            $stock = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if ((int) ($stock['quantity'] ?? 0) > 0) { throw new InvalidArgumentException('A product with stock cannot be deleted. Deactivate it instead.'); }
        }
        foreach ($variants as $variant) {
            $id = (int) $variant['variant_id'];
            $stmt = $conn->prepare('DELETE FROM inventory WHERE variant_id=?');
            $stmt->bind_param('i', $id);
            if (!$stmt->execute()) { throw new mysqli_sql_exception('Product inventory deletion failed.', $stmt->errno); }
            $stmt->close();
        }
        $stmt = $conn->prepare('DELETE FROM product_variants WHERE product_id=?');
        $stmt->bind_param('i', $productId);
        if (!$stmt->execute()) { throw new mysqli_sql_exception('Product variant deletion failed.', $stmt->errno); }
        $stmt->close();
        $stmt = $conn->prepare('DELETE FROM products WHERE product_id=?');
        $stmt->bind_param('i', $productId);
        if (!$stmt->execute()) { throw new mysqli_sql_exception('Product deletion failed.', $stmt->errno); }
        $stmt->close();
        if (!$conn->commit()) { throw new RuntimeException('The product deletion transaction could not be committed.'); }
        return $product['image_url'] ?? null;
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
}

function removeUnusedProductImage(mysqli $conn, ?string $image): void
{
    if (!$image || !preg_match('~^uploads/products/([A-Za-z0-9_.-]+\\.(?:jpg|jpeg|png|webp))$~D', $image, $match)) { return; }
    $stmt = $conn->prepare('SELECT COUNT(*) AS uses_count FROM products WHERE image_url=?');
    $stmt->bind_param('s', $image); $stmt->execute();
    $uses = (int) $stmt->get_result()->fetch_assoc()['uses_count']; $stmt->close();
    $directory = realpath(__DIR__ . '/../uploads/products');
    $path = realpath(__DIR__ . '/../' . $image);
    if ($uses === 0 && $directory && $path && dirname($path) === $directory && is_file($path) && !is_link(__DIR__ . '/../' . $image)) { @unlink($path); }
}
