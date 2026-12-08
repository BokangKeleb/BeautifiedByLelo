
<?php
require_once __DIR__ . '/../includes/admin_auth.php';

$message = '';
$error = '';

/* ==============================
   SAVE ALL INVENTORY CHANGES
   ============================== */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['save_all_inventory'])
) {
    if (!csrf_valid()) {
        http_response_code(400);
        exit('Your session expired or the form was not valid. Please refresh the page and try again.');
    }

    $quantities = $_POST['quantity'] ?? [];
    $reorderLevels = $_POST['reorder_level'] ?? [];
    $productIds = $_POST['product_id'] ?? [];
    $variantIds = $_POST['variant_id'] ?? [];

    if (
        !is_array($quantities) ||
        !is_array($reorderLevels) ||
        !is_array($productIds) ||
        !is_array($variantIds) ||
        count($quantities) !== count($productIds) ||
        count($quantities) !== count($variantIds) ||
        count($quantities) !== count($reorderLevels)
    ) {
        $error = 'Invalid inventory submission. Please refresh and try again.';
    } elseif (count($quantities) > 500) {
        $error = 'Too many inventory rows were submitted.';
    } else {
        try {
            $formToken = $_POST['inventory_form_token'] ?? '';
            $formSnapshot = $_SESSION['inventory_forms'][$formToken] ?? null;
            if (!$formSnapshot || $formSnapshot['expires'] < time()) {
                throw new RuntimeException('This inventory form expired. Reload the page and review current stock before saving.');
            }
            $conn->begin_transaction();

            $savedCount = 0;

            foreach ($quantities as $key => $rawQuantity) {
                $rawProductId = $productIds[$key] ?? null;
                $rawVariantId = $variantIds[$key] ?? null;
                $rawReorderLevel = $reorderLevels[$key] ?? null;

                $productId = filter_var(
                    $rawProductId,
                    FILTER_VALIDATE_INT
                );

                $variantId = filter_var(
                    $rawVariantId,
                    FILTER_VALIDATE_INT
                );

                $quantity = filter_var(
                    $rawQuantity,
                    FILTER_VALIDATE_INT
                );

                $reorderLevel = filter_var(
                    $rawReorderLevel,
                    FILTER_VALIDATE_INT
                );

                if (
                    $productId === false ||
                    $productId === null ||
                    $productId < 1 ||
                    $variantId === false ||
                    $variantId === null ||
                    $variantId < 0 ||
                    $quantity === false ||
                    $quantity === null ||
                    $quantity < 0 ||
                    $reorderLevel === false ||
                    $reorderLevel === null ||
                    $reorderLevel < 0
                ) {
                    throw new RuntimeException(
                        'Stock quantities and reorder levels must be non-negative whole numbers.'
                    );
                }

                /* Verify the product exists. */
                $checkProduct = $conn->prepare(
                    'SELECT product_id
                     FROM products
                     WHERE product_id = ? FOR UPDATE'
                );

                $checkProduct->bind_param('i', $productId);
                $checkProduct->execute();

                $productResult = $checkProduct->get_result();
                $productExists = $productResult->num_rows > 0;

                $checkProduct->close();

                if (!$productExists) {
                    throw new RuntimeException(
                        'A selected product could not be found. No changes were saved.'
                    );
                }
                $snapshot = $formSnapshot['rows'][$productId . ':' . $variantId] ?? null;
                if (!$snapshot) { throw new RuntimeException('This inventory row changed. Reload the page before saving.'); }
                $newVariant = $variantId === 0;

                /*
                 * Create a default variant if the product
                 * does not have one yet.
                 */
                if ($variantId === 0) {
                    $check = $conn->prepare('SELECT variant_id FROM product_variants WHERE product_id=? FOR UPDATE');
                    $check->bind_param('i', $productId); $check->execute();
                    $nowHasVariant = $check->get_result()->num_rows > 0; $check->close();
                    if ($nowHasVariant) { throw new RuntimeException('This product now has a variant. Reload and review its stock.'); }
                    $sku = 'BBL-' . $productId . '-DEFAULT';
                    $length = 'Default';
                    $style = '';
                    $additionalPrice = 0.0;

                    $createVariant = $conn->prepare(
                        'INSERT INTO product_variants
                            (product_id, sku, length, style, additional_price)
                         VALUES (?, ?, ?, ?, ?)'
                    );

                    $createVariant->bind_param(
                        'isssd',
                        $productId,
                        $sku,
                        $length,
                        $style,
                        $additionalPrice
                    );

                    if (!$createVariant->execute()) {
                        $createVariant->close();

                        throw new RuntimeException(
                            'Could not create a default product variant.'
                        );
                    }

                    $variantId = $createVariant->insert_id;
                    $createVariant->close();

                } else {
                    /* Confirm the variant belongs to this product. */
                    $checkVariant = $conn->prepare(
                        'SELECT variant_id
                         FROM product_variants
                         WHERE variant_id = ?
                           AND product_id = ?'
                    );

                    $checkVariant->bind_param(
                        'ii',
                        $variantId,
                        $productId
                    );

                    $checkVariant->execute();

                    $variantResult = $checkVariant->get_result();
                    $variantExists = $variantResult->num_rows > 0;

                    $checkVariant->close();

                    if (!$variantExists) {
                        throw new RuntimeException(
                            'A product variant was invalid. No changes were saved.'
                        );
                    }
                }

                /* Find existing inventory for this variant. */
                $findInventory = $conn->prepare(
                    'SELECT inventory_id, quantity, reorder_level
                     FROM inventory
                     WHERE variant_id = ?
                     LIMIT 1 FOR UPDATE'
                );

                $findInventory->bind_param('i', $variantId);
                $findInventory->execute();

                $inventoryResult = $findInventory->get_result();
                $inventoryExists = $inventoryResult->num_rows > 0;
                $current = $inventoryResult->fetch_assoc();

                $findInventory->close();

                // Unedited rows must preserve stock reserved since the form was opened.
                if (!$newVariant && $inventoryExists && $quantity === $snapshot['quantity'] && $reorderLevel === $snapshot['reorder_level']) {
                    $savedCount++; continue;
                }
                if (!$newVariant && ((int) ($current['inventory_id'] ?? 0) !== $snapshot['inventory_id'] ||
                    (int) ($current['quantity'] ?? 0) !== $snapshot['quantity'] ||
                    (int) ($current['reorder_level'] ?? 5) !== $snapshot['reorder_level'])) {
                    throw new RuntimeException('Stock changed while this form was open. Reload and review current stock. No changes were saved.');
                }

                /* Update or insert inventory. */
                if ($inventoryExists) {
                    $save = $conn->prepare(
                        'UPDATE inventory
                         SET quantity = ?,
                             reorder_level = ?,
                             last_updated = CURRENT_TIMESTAMP
                         WHERE variant_id = ?'
                    );

                    $save->bind_param(
                        'iii',
                        $quantity,
                        $reorderLevel,
                        $variantId
                    );

                } else {
                    $save = $conn->prepare(
                        'INSERT INTO inventory
                            (variant_id, quantity, reorder_level, last_updated)
                         VALUES (?, ?, ?, CURRENT_TIMESTAMP)'
                    );

                    $save->bind_param(
                        'iii',
                        $variantId,
                        $quantity,
                        $reorderLevel
                    );
                }

                if (!$save->execute()) {
                    $save->close();

                    throw new RuntimeException(
                        'An inventory update failed. No changes were saved.'
                    );
                }

                $save->close();
                $savedCount++;
            }

            $conn->commit();

            $message = 'All inventory changes saved successfully (' .
                $savedCount . ' row(s)).';

        } catch (Throwable $exception) {
            $conn->rollback();

            $error = $exception->getMessage();
        }
    }
}

/* ==============================
   LOAD PRODUCTS AND INVENTORY
   ============================== */

$inventory = [];

$sql = "
    SELECT
        i.inventory_id,
        p.product_id,
        p.name AS product_name,
        pv.variant_id,
        pv.sku,
        pv.length,
        pv.style,
        COALESCE(i.quantity, 0) AS quantity,
        COALESCE(i.reorder_level, 5) AS reorder_level,
        i.last_updated
    FROM products p
    LEFT JOIN product_variants pv
        ON p.product_id = pv.product_id
    LEFT JOIN inventory i
        ON pv.variant_id = i.variant_id
    WHERE p.name <> 'Custom wig (made to order)'
    ORDER BY p.name ASC, pv.variant_id ASC
";

$result = $conn->query($sql);

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $inventory[] = $row;
    }

    $result->free();
}

// Each form retains its own server snapshot, so separate admin tabs remain safe.
$inventoryFormToken = bin2hex(random_bytes(32));
$snapshotRows = [];
foreach ($inventory as $row) {
    $snapshotRows[(int) $row['product_id'] . ':' . (int) ($row['variant_id'] ?? 0)] = [
        'inventory_id'=>(int) ($row['inventory_id'] ?? 0), 'quantity'=>(int) $row['quantity'],
        'reorder_level'=>(int) $row['reorder_level']];
}
foreach (($_SESSION['inventory_forms'] ?? []) as $token => $snapshot) {
    if ($snapshot['expires'] < time()) { unset($_SESSION['inventory_forms'][$token]); }
}
$_SESSION['inventory_forms'][$inventoryFormToken] = ['expires'=>time()+1800, 'rows'=>$snapshotRows];
while (count($_SESSION['inventory_forms']) > 5) { array_shift($_SESSION['inventory_forms']); }

/* ==============================
   HELPER FUNCTIONS
   ============================== */

function clean($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function stockStatus($quantity, $reorderLevel): array
{
    if ($quantity <= 0) {
        return [
            'text' => 'Out of Stock',
            'class' => 'out'
        ];
    }

    if ($quantity <= $reorderLevel) {
        return [
            'text' => 'Low Stock',
            'class' => 'low'
        ];
    }

    return [
        'text' => 'In Stock',
        'class' => 'in'
    ];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Inventory | Beautified By Lelo</title>
    <?php include __DIR__ . "/../includes/favicon.php"; ?>

    <style>
        
* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f7f7f7;
    color: #222;
}

/* ADMIN SIDEBAR */
.sidebar {
    position: fixed;
    top: 0;
    left: 0;
    bottom: 0;
    width: 250px;
    background: #111;
    color: white;
    overflow-y: auto;
    z-index: 1000;
}

.brand {
    padding: 25px 18px;
    font-size: 22px;
    font-weight: bold;
}

.nav {
    display: flex;
    flex-direction: column;
}

.nav a {
    display: block;
    padding: 15px 20px;
    color: white;
    text-decoration: none;
    font-size: 15px;
    border-left: 4px solid transparent;
}

.nav a:hover,
.nav a.active {
    background: #292929;
    border-left-color: #b99a70;
}

/* MAIN CONTENT */
.main {
    margin-left: 250px;
    width: calc(100% - 250px);
    min-width: 0;
    padding: 30px;
}

.page-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 25px;
}

.page-header h1 {
    margin: 0;
    font-size: 30px;
}

/* MESSAGES */
.success,
.error {
    padding: 14px;
    border-radius: 6px;
    margin-bottom: 20px;
}

.success {
    background: #d4edda;
    color: #155724;
}

.error {
    background: #f8d7da;
    color: #721c24;
}

/* INVENTORY CARD */
.table-card {
    width: 100%;
    min-width: 0;
    background: white;
    padding: 24px;
    border-radius: 12px;
    box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
    overflow-x: auto;
}

.table-card h2 {
    margin-top: 0;
    margin-bottom: 12px;
}

.hint {
    color: #666;
    font-size: 14px;
    line-height: 1.5;
}

/* SAVE BUTTONS */
.table-actions {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin: 18px 0;
}

.save-all-button {
    padding: 12px 20px;
    background: #8a6a3f;
    color: white;
    border: none;
    border-radius: 6px;
    cursor: pointer;
    font-size: 15px;
    font-weight: bold;
}

.save-all-button:hover {
    background: #6f5432;
}

/* INVENTORY TABLE */
table {
    width: 100%;
    min-width: 850px;
    border-collapse: collapse;
}

th {
    background: #f4f4f4;
    text-align: left;
    padding: 14px;
    font-size: 14px;
    white-space: nowrap;
}

td {
    padding: 14px;
    border-bottom: 1px solid #eee;
    vertical-align: middle;
}

tbody tr:hover {
    background: #fafafa;
}

.product-name {
    font-weight: bold;
    min-width: 150px;
}

.variant-info {
    color: #666;
    font-size: 13px;
    margin-top: 5px;
}

.sku {
    color: #888;
    font-size: 12px;
}

.stock-input {
    width: 85px;
    max-width: 100%;
    padding: 9px;
    border: 1px solid #ccc;
    border-radius: 5px;
    font-size: 14px;
}

/* STOCK STATUS */
.status {
    display: inline-block;
    padding: 7px 12px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
    white-space: nowrap;
}

.status.in {
    background: #d4edda;
    color: #155724;
}

.status.low {
    background: #fff3cd;
    color: #856404;
}

.status.out {
    background: #f8d7da;
    color: #721c24;
}

/* RESPONSIVE */
@media (max-width: 900px) {
    .sidebar {
        width: 200px;
    }

    .main {
        margin-left: 200px;
        width: calc(100% - 200px);
        padding: 20px;
    }

    .table-card {
        padding: 16px;
    }
}

@media (max-width: 600px) {
    .sidebar {
        width: 155px;
    }

    .brand {
        padding: 18px 10px;
        font-size: 17px;
    }

    .nav a {
        padding: 13px 10px;
        font-size: 13px;
    }

    .main {
        margin-left: 155px;
        width: calc(100% - 155px);
        padding: 12px;
    }

    .page-header h1 {
        font-size: 23px;
    }

    .table-card {
        padding: 12px;
    }

    .table-actions {
        align-items: flex-start;
        flex-direction: column;
    }

    .save-all-button {
        width: 100%;
    }
}

    </style>
</head>

<body class="bbl-admin">

<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>

<main class="main">

    <div class="page-header">
        <h1>Inventory</h1>
    </div>

    <?php if ($message !== ''): ?>
        <div class="success">
            <?= clean($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="error">
            <?= clean($error) ?>
        </div>
    <?php endif; ?>

    <section class="table-card">

        <h2>Product Inventory</h2>

        <p class="hint">
            Edit multiple stock quantities and reorder levels,
            then save everything with one click.
        </p>

        <?php if (count($inventory) > 0): ?>

            <form method="POST" id="inventoryForm">

                <?= csrf_field() ?>
                <input type="hidden" name="inventory_form_token" value="<?= clean($inventoryFormToken) ?>">

                <div class="table-actions">
                    <span class="hint">
                        Changes are not saved until you click Save All Changes.
                    </span>

                    <button
                        type="submit"
                        name="save_all_inventory"
                        value="1"
                        class="save-all-button"
                    >
                        Save All Changes
                    </button>
                </div>

                <table>
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th>Variant</th>
                            <th>SKU</th>
                            <th>Stock Quantity</th>
                            <th>Reorder Level</th>
                            <th>Current Status</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php foreach ($inventory as $item): ?>

                        <?php
                        $key = (string)(
                            $item['variant_id'] ??
                            ('new_' . $item['product_id'])
                        );

                        $status = stockStatus(
                            (int)$item['quantity'],
                            (int)$item['reorder_level']
                        );

                        $variantText = [];

                        if (!empty($item['length'])) {
                            $variantText[] = $item['length'];
                        }

                        if (!empty($item['style'])) {
                            $variantText[] = $item['style'];
                        }
                        ?>

                        <tr>

                            <td>
                                <div class="product-name">
                                    <?= clean($item['product_name']) ?>
                                </div>
                            </td>

                            <td>
                                <div class="variant-info">
                                    <?= count($variantText)
                                        ? clean(implode(' - ', $variantText))
                                        : 'Default' ?>
                                </div>
                            </td>

                            <td>
                                <span class="sku">
                                    <?= clean($item['sku'] ?: 'N/A') ?>
                                </span>
                            </td>

                            <td>
                                <input
                                    type="hidden"
                                    name="product_id[<?= clean($key) ?>]"
                                    value="<?= (int)$item['product_id'] ?>"
                                >

                                <input
                                    type="hidden"
                                    name="variant_id[<?= clean($key) ?>]"
                                    value="<?= (int)($item['variant_id'] ?? 0) ?>"
                                >

                                <input
                                    class="stock-input"
                                    type="number"
                                    name="quantity[<?= clean($key) ?>]"
                                    min="0"
                                    step="1"
                                    value="<?= (int)$item['quantity'] ?>"
                                    required
                                    aria-label="Stock quantity for <?= clean($item['product_name']) ?>"
                                >
                            </td>

                            <td>
                                <input
                                    class="stock-input"
                                    type="number"
                                    name="reorder_level[<?= clean($key) ?>]"
                                    min="0"
                                    step="1"
                                    value="<?= (int)$item['reorder_level'] ?>"
                                    required
                                    aria-label="Reorder level for <?= clean($item['product_name']) ?>"
                                >
                            </td>

                            <td>
                                <span class="status <?= clean($status['class']) ?>">
                                    <?= clean($status['text']) ?>
                                </span>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>
                </table>

                <div class="table-actions">
                    <span class="hint">
                        Review your entries before saving.
                    </span>

                    <button
                        type="submit"
                        name="save_all_inventory"
                        value="1"
                        class="save-all-button"
                    >
                        Save All Changes
                    </button>
                </div>

            </form>

        <?php else: ?>

            <p class="empty">
                No products have been added yet.
            </p>

        <?php endif; ?>

    </section>

</main>

</body>
</html>
