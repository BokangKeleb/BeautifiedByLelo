<?php

require_once "../includes/admin_auth.php";
require_once __DIR__ . '/../includes/product_variants.php';
require_once __DIR__ . '/../includes/images.php';


/* ==============================
   VARIABLES
   ============================== */

$message = "";
$error = "";

$editMode = false;
$editProduct = null;
$editVariants = [];


/* ==============================
   HELPER
   ============================== */

function clean($value)
{
    return htmlspecialchars(
        $value ?? '',
        ENT_QUOTES,
        'UTF-8'
    );
}


/* ==============================
   DELETE PRODUCT
   ============================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete'])) {
    $productId = filter_var($_POST['delete'], FILTER_VALIDATE_INT);
    if (!$productId || $productId < 1) {
        $error = 'Select a valid product.';
    } else {
        try {
            $oldImage = deleteProductSafely($conn, $productId);
            $message = 'Product deleted successfully.';
            removeUnusedProductImage($conn, $oldImage);
        } catch (Throwable $exception) {
            error_log('Product deletion rejected or rolled back.');
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage()
                : 'The product could not be deleted. Its variants and stock were preserved.';
        }
    }
}

/* ==============================
   ACTIVATE / DEACTIVATE
   ============================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle'])) {

    $productId = intval($_POST['toggle']);

    if ($productId > 0) {

        $stmt = $conn->prepare(
            "UPDATE products
             SET is_active = NOT is_active
             WHERE product_id = ?"
        );

        $stmt->bind_param(
            "i",
            $productId
        );

        $stmt->execute();

        $stmt->close();

        header("Location: products.php");

        exit;
    }
}


/* ==============================
   CREATE CATEGORY
   ============================== */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['add_category'])
) {
    if (!csrf_valid()) {
        http_response_code(400);
        exit('Your session expired. Refresh the page and try again.');
    }

    $categoryName = trim($_POST['category_name'] ?? '');

    if ($categoryName === '') {
        $error = 'Please enter a category name.';
    } elseif (mb_strlen($categoryName) > 100) {
        $error = 'Category names cannot exceed 100 characters.';
    } else {
        $imageFilename = null;
        $uploadedPath = null;

        /* Check whether the category already exists. */
        $check = $conn->prepare(
            'SELECT category_id FROM categories WHERE name = ? LIMIT 1'
        );
        $check->bind_param('s', $categoryName);
        $check->execute();
        $exists = $check->get_result()->num_rows > 0;
        $check->close();

        if ($exists) {
            $error = 'That category already exists.';
        } else {
            /* Category image is required. */
            if (
                !isset($_FILES['category_image']) ||
                $_FILES['category_image']['error'] !== UPLOAD_ERR_OK
            ) {
                $error = 'Please select a category image.';
            } else {
                $file = $_FILES['category_image'];
                $maxSize = 5 * 1024 * 1024;
                $imageInfo = @getimagesize($file['tmp_name']);
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($file['tmp_name']);

                $allowedTypes = [
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    'image/webp' => 'webp'
                ];

                if (
                    $file['size'] <= 0 ||
                    $file['size'] > $maxSize ||
                    !$imageInfo ||
                    !isset($allowedTypes[$mime])
                ) {
                    $error = 'Use a valid JPG, PNG or WEBP image under 5 MB.';
                } else {
                    $uploadDirectory = __DIR__ . '/../uploads/categories/';

                    if (
                        !is_dir($uploadDirectory) &&
                        !mkdir($uploadDirectory, 0755, true) &&
                        !is_dir($uploadDirectory)
                    ) {
                        $error = 'Could not create the category image folder.';
                    } else {
                        $imageFilename = bin2hex(random_bytes(16))
                            . '.' . $allowedTypes[$mime];

                        $uploadedPath = $uploadDirectory . $imageFilename;

                        if (!move_uploaded_file(
                            $file['tmp_name'],
                            $uploadedPath
                        )) {
                            $error = 'Could not upload the category image.';
                        }
                    }
                }
            }

            /* Save category and image filename. */
            if ($error === '') {
                $stmt = $conn->prepare(
                    'INSERT INTO categories (name, image_filename)
                     VALUES (?, ?)'
                );

                $stmt->bind_param('ss', $categoryName, $imageFilename);

                if ($stmt->execute()) {
                    $message = 'Category created successfully. '
                        . 'It is now available in the product category dropdown.';
                } else {
                    if ($uploadedPath && is_file($uploadedPath)) {
                        @unlink($uploadedPath);
                    }

                    $error = 'Could not create category: ' . $stmt->error;
                }

                $stmt->close();
            }
        }
    }
}


/* ==============================
   SAVE PRODUCT
   ============================== */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['save_product'])
) {

    $productId = intval(
        $_POST['product_id'] ?? 0
    );

    $name = trim(
        $_POST['name'] ?? ''
    );

    $description = trim(
        $_POST['description'] ?? ''
    );

    $categoryId = intval(
        $_POST['category_id'] ?? 0
    );

    $basePriceInput = trim($_POST['base_price'] ?? '0');
    $basePrice = (float) $basePriceInput;

    $hairType = trim(
        $_POST['hair_type'] ?? ''
    );

    $texture = trim(
        $_POST['texture'] ?? ''
    );

    $colour = trim(
        $_POST['colour'] ?? ''
    );

    $isActive = isset(
        $_POST['is_active']
    ) ? 1 : 0;


    /* ==============================
       VALIDATION
       ============================== */

    if ($name === '') {

        $error = "Product name is required.";

    } elseif ($categoryId <= 0) {

        $error = "Please select a category.";

    } elseif ($basePrice < 0) {

        $error = "Price cannot be negative.";

    } elseif (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $basePriceInput)) {

        $error = 'Enter a valid price with no more than two decimal places.';

    }


    /* ==============================
       IMAGE UPLOAD
       ============================== */

    $imagePath = "";

    if ($error === "") {

        /*
         * If editing, keep the existing image.
         */

        if ($productId > 0) {

            $stmt = $conn->prepare(
                "SELECT image_url
                 FROM products
                 WHERE product_id = ?"
            );

            $stmt->bind_param(
                "i",
                $productId
            );

            $stmt->execute();

            $result = $stmt->get_result();

            if ($result->num_rows > 0) {

                $existingProduct =
                    $result->fetch_assoc();

                $imagePath =
                    $existingProduct['image_url'];
            }

            $stmt->close();
        }


        /*
         * Upload new image if selected.
         */

        if (
            isset($_FILES['product_image']) &&
            $_FILES['product_image']['error'] === UPLOAD_ERR_OK
        ) {

            $uploadDirectory =
                "../uploads/products/";

            if (!is_dir($uploadDirectory)) {

                mkdir(
                    $uploadDirectory,
                    0755,
                    true
                );
            }


            $originalName =
                $_FILES['product_image']['name'];

            $tmpName =
                $_FILES['product_image']['tmp_name'];

            $fileExtension =
                strtolower(
                    pathinfo(
                        $originalName,
                        PATHINFO_EXTENSION
                    )
                );


            $allowedExtensions = [
                "jpg",
                "jpeg",
                "png",
                "webp"
            ];


            if (
                !in_array(
                    $fileExtension,
                    $allowedExtensions
                )
            ) {

                $error =
                    "Invalid image type. Please use JPG, JPEG, PNG or WEBP.";

            } elseif (
                $_FILES['product_image']['size'] > 5 * 1024 * 1024
                || !($imgInfo = @getimagesize($_FILES['product_image']['tmp_name']))
                || !in_array($imgInfo[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            ) {

                $error =
                    "The file must be a real JPG, PNG or WEBP image under 5 MB.";

            } else {

                $newFileName =
                    uniqid(
                        "product_",
                        true
                    ) .
                    "." .
                    $fileExtension;


                $destination =
                    $uploadDirectory .
                    $newFileName;


                if (
                    move_uploaded_file(
                        $tmpName,
                        $destination
                    )
                ) {

                    $imagePath =
                        "uploads/products/" .
                        $newFileName;

                } else {

                    $error =
                        "Could not upload product image.";
                }
            }
        }
    }


    /* ==============================
       UPDATE / ADD
       ============================== */

    if ($error === "") {
        $conn->begin_transaction();
        try {


        /* ---------- UPDATE ---------- */

        if ($productId > 0) {

            $stmt = $conn->prepare(
                "UPDATE products
                 SET
                    name = ?,
                    description = ?,
                    category_id = ?,
                    base_price = ?,
                    hair_type = ?,
                    texture = ?,
                    colour = ?,
                    image_url = ?,
                    is_active = ?
                 WHERE product_id = ?"
            );


            $stmt->bind_param(
                "ssidssssii",
                $name,
                $description,
                $categoryId,
                $basePrice,
                $hairType,
                $texture,
                $colour,
                $imagePath,
                $isActive,
                $productId
            );


            if ($stmt->execute()) {

                saveVariants(
                    $conn,
                    $productId
                );

                $message =
                    "Product updated successfully.";

            } else {

                $error =
                    "Could not update product: " .
                    $stmt->error;
            }


            $stmt->close();


        }


        /* ---------- ADD ---------- */

        else {

            $stmt = $conn->prepare(
                "INSERT INTO products
                (
                    name,
                    description,
                    category_id,
                    base_price,
                    hair_type,
                    texture,
                    colour,
                    image_url,
                    is_active
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );


            $stmt->bind_param(
                "ssidssssi",
                $name,
                $description,
                $categoryId,
                $basePrice,
                $hairType,
                $texture,
                $colour,
                $imagePath,
                $isActive
            );


            if ($stmt->execute()) {

                $newProductId =
                    $stmt->insert_id;


                saveVariants(
                    $conn,
                    $newProductId
                );


                $message =
                    "Product added successfully.";

            } else {

                $error =
                    "Could not add product: " .
                    $stmt->error;
            }


            $stmt->close();
        }
                if ($error === '') { $conn->commit(); } else { $conn->rollback(); }
        } catch (Throwable $exception) {
            $conn->rollback();
            error_log('Product update rolled back.');
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'The product could not be saved. No stock or variants were changed.';
            $message = '';
        }
    }
}
/* ==============================
   SAVE VARIANTS
   ============================== */



/* ==============================
   EDIT PRODUCT
   ============================== */

if (isset($_GET['edit'])) {

    $editId =
        intval($_GET['edit']);


    if ($editId > 0) {

        $stmt = $conn->prepare(
            "SELECT *
             FROM products
             WHERE product_id = ?"
        );


        $stmt->bind_param(
            "i",
            $editId
        );

        $stmt->execute();


        $result =
            $stmt->get_result();


        if (
            $result->num_rows > 0
        ) {

            $editMode = true;

            $editProduct =
                $result->fetch_assoc();


            /*
             * Get product variants.
             */

            $variantStmt =
                $conn->prepare(
                    "SELECT *
                     FROM product_variants
                     WHERE product_id = ?
                     ORDER BY variant_id ASC"
                );


            $variantStmt->bind_param(
                "i",
                $editId
            );

            $variantStmt->execute();


            $variantResult =
                $variantStmt->get_result();


            while (
                $variant =
                $variantResult->fetch_assoc()
            ) {

                $editVariants[] =
                    $variant;
            }


            $variantStmt->close();
        }


        $stmt->close();
    }
}


/* ==============================
   CATEGORIES
   ============================== */

$categories = [];


$categoryResult =
    $conn->query(
        "SELECT
            category_id,
            name
         FROM categories
         ORDER BY name ASC"
    );


if ($categoryResult) {

    while (
        $category =
        $categoryResult->fetch_assoc()
    ) {

        $categories[] =
            $category;
    }
}


/* ==============================
   PRODUCTS
   ============================== */

$products = [];


$productResult =
    $conn->query(
        "SELECT
            p.*,
            c.name AS category_name
         FROM products p
         LEFT JOIN categories c
            ON p.category_id = c.category_id
         WHERE p.name <> 'Custom wig (made to order)'
         ORDER BY p.product_id DESC"
    );


if ($productResult) {

    while (
        $product =
        $productResult->fetch_assoc()
    ) {

        $products[] =
            $product;
    }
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

<title>
    <?php include __DIR__ . "/../includes/favicon.php"; ?>
    Products | Beautified By Lelo
</title>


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


/* ==============================
   SIDEBAR
   ============================== */

.sidebar {

    position: fixed;

    left: 0;

    top: 0;

    width: 240px;

    height: 100vh;

    background: #111;

    padding-top: 25px;
}


.logo {

    color: white;

    text-align: center;

    font-size: 20px;

    font-weight: bold;

    margin-bottom: 35px;
}


.sidebar a {

    display: block;

    padding: 15px 25px;

    color: white;

    text-decoration: none;
}


.sidebar a:hover,
.sidebar a.active {

    background: #292929;
}


/* ==============================
   MAIN
   ============================== */

.main {

    margin-left: 240px;

    padding: 35px;
}


.page-header {

    display: flex;

    justify-content: space-between;

    align-items: center;

    margin-bottom: 30px;
}


.page-header h1 {

    margin: 0;

    font-size: 28px;
}


.dashboard-link {

    color: #111;

    text-decoration: none;

    font-weight: bold;
}


/* ==============================
   MESSAGES
   ============================== */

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


/* ==============================
   CARDS
   ============================== */

.form-card,
.table-card {

    background: white;

    padding: 30px;

    border-radius: 12px;

    box-shadow:
        0 2px 10px
        rgba(0,0,0,0.08);

    margin-bottom: 30px;
}


.form-card h2,
.table-card h2 {

    margin-top: 0;
}


/* ==============================
   FORM GRID
   ============================== */

.form-grid {

    display: grid;

    grid-template-columns:
        repeat(2, 1fr);

    gap: 20px;
}


.form-group {

    display: flex;

    flex-direction: column;
}


.form-group label {

    margin-bottom: 7px;

    font-weight: bold;

    font-size: 14px;
}


.form-group input,
.form-group select,
.form-group textarea {

    padding: 11px;

    border: 1px solid #ccc;

    border-radius: 6px;

    font-size: 14px;
}


.form-group textarea {

    min-height: 110px;

    resize: vertical;
}


.full {

    grid-column: span 2;
}


/* ==============================
   IMAGE
   ============================== */

.image-preview {

    margin-top: 12px;

    width: 120px;

    height: 120px;

    object-fit: cover;

    border-radius: 8px;

    border: 1px solid #ddd;
}


/* ==============================
   VARIANTS
   ============================== */

.variants-section {

    margin-top: 30px;

    padding-top: 25px;

    border-top: 1px solid #eee;
}


.variants-header {

    display: flex;

    justify-content: space-between;

    align-items: center;

    margin-bottom: 10px;
}


.variants-header h3 {

    margin: 0;
}


.variants-section p {

    color: #666;

    font-size: 14px;
}


.add-variant {

    background: #111;

    color: white;

    border: none;

    padding: 9px 14px;

    border-radius: 5px;

    cursor: pointer;
}


.variant-row {

    display: grid;

    grid-template-columns:
        1fr 1fr 160px 80px;

    gap: 10px;

    margin-bottom: 10px;

    align-items: center;
}


.variant-row input {

    padding: 10px;

    border: 1px solid #ccc;

    border-radius: 5px;
}


.remove-variant {

    background: #eee;

    border: none;

    padding: 9px;

    border-radius: 5px;

    cursor: pointer;
}


/* ==============================
   FORM BUTTONS
   ============================== */

.form-actions {

    margin-top: 25px;

    display: flex;

    gap: 10px;
}


.save-button {

    background: #111;

    color: white;

    border: none;

    padding: 12px 20px;

    border-radius: 6px;

    cursor: pointer;
}


.cancel-button {

    background: #eee;

    color: #222;

    text-decoration: none;

    padding: 12px 20px;

    border-radius: 6px;
}


/* ==============================
   TABLE
   ============================== */

.table-card {

    overflow-x: auto;
}


table {

    width: 100%;

    border-collapse: collapse;

    min-width: 850px;
}


th {

    background: #f4f4f4;

    text-align: left;

    padding: 15px;

    font-size: 14px;
}


td {

    padding: 15px;

    border-bottom:
        1px solid #eee;

    vertical-align: middle;
}


tr:hover {

    background: #fafafa;
}


/* ==============================
   PRODUCT IMAGE
   ============================== */

.product-image {

    width: 55px;

    height: 55px;

    object-fit: cover;

    border-radius: 6px;
}


/* ==============================
   STATUS
   ============================== */

.status {

    display: inline-block;

    padding: 7px 12px;

    border-radius: 20px;

    font-size: 12px;

    font-weight: bold;
}


.active {

    background: #d4edda;

    color: #155724;
}


.inactive {

    background: #f8d7da;

    color: #721c24;
}


/* ==============================
   ACTIONS
   ============================== */

.actions {

    display: flex;

    gap: 8px;

    flex-wrap: wrap;
}


.edit-button,
.toggle-button,
.delete-button {

    padding: 7px 12px;

    border-radius: 5px;

    text-decoration: none;

    font-size: 12px;

    border: none;

    cursor: pointer;
}


.edit-button {

    background: #111;

    color: white;
}


.toggle-button {

    background: #eee;

    color: #222;
}


.delete-button {

    background: #c62828;

    color: white;
}


.delete-button:hover {

    background: #a91f1f;
}


/* ==============================
   MOBILE
   ============================== */

@media (max-width: 900px) {

    .sidebar {

        width: 190px;
    }


    .main {

        margin-left: 190px;

        padding: 20px;
    }


    .form-grid {

        grid-template-columns: 1fr;
    }


    .full {

        grid-column: span 1;
    }


    .variant-row {

        grid-template-columns: 1fr;
    }

}

</style>

</head>


<body class="bbl-admin">


<!-- ==============================
     SIDEBAR
     ============================== -->

<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>


<!-- ==============================
     MAIN
     ============================== -->

<div class="main">


    <div class="page-header">

        <h1>
            Products
        </h1>


        <a
            href="dashboard.php"
            class="dashboard-link"
        >

            ← Dashboard

        </a>

    </div>


    <?php if ($message): ?>

        <div class="success">

            <?php
            echo clean($message);
            ?>

        </div>

    <?php endif; ?>


    <?php if ($error): ?>

        <div class="error">

            <?php
            echo clean($error);
            ?>

        </div>

    <?php endif; ?>


<!-- CREATE CATEGORY FORM -->
<div class="form-card">
    <h2>Create New Category</h2>

    <p>
        Add a category and upload the picture that will represent it
        on the customer website.
    </p>

    <p><a href="categories.php">Edit or delete existing categories &rarr;</a></p>

    <form method="POST" enctype="multipart/form-data">
        <?= csrf_field() ?>

        <div class="form-grid">
            <div class="form-group">
                <label for="category_name">Category Name *</label>

                <input
                    type="text"
                    id="category_name"
                    name="category_name"
                    maxlength="100"
                    placeholder="e.g. Pixie Wigs"
                    required
                >
            </div>

            <div class="form-group">
                <label for="category_image">Category Picture *</label>

                <input
                    type="file"
                    id="category_image"
                    name="category_image"
                    accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                    required
                >
            </div>
        </div>

        <button
            type="submit"
            name="add_category"
            value="1"
            class="save-button"
        >
            Add Category
        </button>
    </form>
</div>


    <!-- ==============================
         PRODUCT FORM
         ============================== -->

    <div class="form-card" id="add-product">

        <h2>

            <?php

            echo $editMode
                ? "Edit Product"
                : "Add New Product";

            ?>

        </h2>


        <form
            method="POST"
            enctype="multipart/form-data"
        >
<?= csrf_field() ?>


            <input
                type="hidden"
                name="product_id"
                value="<?php

                echo $editMode
                    ? intval(
                        $editProduct['product_id']
                    )
                    : 0;

                ?>"
            >


            <div class="form-grid">


                <!-- PRODUCT NAME -->

                <div class="form-group">

                    <label>
                        Product Name *
                    </label>

                    <input
                        type="text"
                        name="name"
                        required
                        value="<?php

                        echo $editMode
                            ? clean(
                                $editProduct['name']
                            )
                            : '';

                        ?>"
                        placeholder="e.g. Brazilian Body Wave"
                    >

                </div>


                <!-- CATEGORY -->

                <div class="form-group">

                    <label>
                        Category *
                    </label>

                    <select
                        name="category_id"
                        required
                    >

                        <option value="">

                            Select a category

                        </option>


                        <?php foreach (
                            $categories
                            as $category
                        ): ?>

                            <option
                                value="<?php
                                    echo intval(
                                        $category[
                                            'category_id'
                                        ]
                                    );
                                ?>"
                                <?php

                                if (
                                    $editMode &&
                                    intval(
                                        $editProduct[
                                            'category_id'
                                        ]
                                    ) ===
                                    intval(
                                        $category[
                                            'category_id'
                                        ]
                                    )
                                ) {

                                    echo "selected";
                                }

                                ?>
                            >

                                <?php
                                echo clean(
                                    $category['name']
                                );
                                ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


                <!-- PRICE -->

                <div class="form-group">

                    <label>
                        Base Price *
                    </label>

                    <input
                        type="number"
                        name="base_price"
                        step="0.01"
                        min="0"
                        required
                        value="<?php

                        echo $editMode
                            ? clean(
                                $editProduct[
                                    'base_price'
                                ]
                            )
                            : '';

                        ?>"
                        placeholder="e.g. 1999.00"
                    >

                </div>


                <!-- HAIR TYPE -->

                <div class="form-group">

                    <label>
                        Hair Type
                    </label>

                    <input
                        type="text"
                        name="hair_type"
                        value="<?php

                        echo $editMode
                            ? clean(
                                $editProduct[
                                    'hair_type'
                                ]
                            )
                            : '';

                        ?>"
                        placeholder="e.g. Human Hair"
                    >

                </div>


                <!-- TEXTURE -->

                <div class="form-group">

                    <label>
                        Texture
                    </label>

                    <input
                        type="text"
                        name="texture"
                        value="<?php

                        echo $editMode
                            ? clean(
                                $editProduct[
                                    'texture'
                                ]
                            )
                            : '';

                        ?>"
                        placeholder="e.g. Body Wave"
                    >

                </div>


                <!-- COLOUR -->

                <div class="form-group">

                    <label>
                        Colour
                    </label>

                    <input
                        type="text"
                        name="colour"
                        value="<?php

                        echo $editMode
                            ? clean(
                                $editProduct[
                                    'colour'
                                ]
                            )
                            : '';

                        ?>"
                        placeholder="e.g. Natural Black"
                    >

                </div>


                <!-- IMAGE -->

                <div class="form-group full">

                    <label>
                        Product Image
                    </label>

                    <input
                        type="file"
                        name="product_image"
                        accept="
                            image/jpeg,
                            image/png,
                            image/webp
                        "
                    >


                    <?php if (
                        $editMode &&
                        ($editPhoto = local_image_url($editProduct['image_url'] ?? null))
                    ): ?>

                        <img
                            src="<?= clean($editPhoto) ?>"
                            class="image-preview"
                            alt="Product image"
                            <?= image_size_attributes($editProduct['image_url']) ?>
                        >

                    <?php endif; ?>

                </div>


                <!-- DESCRIPTION -->

                <div class="form-group full">

                    <label>
                        Description
                    </label>

                    <textarea
                        name="description"
                        placeholder="Describe the product..."
                    ><?php

                    echo $editMode
                        ? clean(
                            $editProduct[
                                'description'
                            ]
                        )
                        : '';

                    ?></textarea>

                </div>

            </div>


            <!-- ==============================
                 VARIANTS
                 ============================== -->

            <div class="variants-section">


                <div class="variants-header">

                    <h3>
                        Product Variants
                    </h3>


                    <button
                        type="button"
                        class="add-variant"
                        onclick="addVariant()"
                    >

                        + Add Variant

                    </button>

                </div>


                <p>

                    Add the available lengths
                    and styles for this product.

                </p>


                <input type="hidden" name="variant_form_version" value="2">
<div id="variants">


                    <?php if (
                        $editMode &&
                        count($editVariants) > 0
                    ): ?>


                        <?php foreach (
                            $editVariants
                            as $variant
                        ): ?>

                            <div
                                class="variant-row"
                            >
<input type="hidden" name="variant_id[]" value="<?= (int) $variant['variant_id'] ?>">


                                <input
                                    type="text"
                                    name="variant_length[]"
                                    value="<?php
                                        echo clean(
                                            $variant[
                                                'length'
                                            ]
                                        );
                                    ?>"
                                    placeholder="
                                        Length e.g. 14 inch
                                    "
                                >


                                <input
                                    type="text"
                                    name="variant_style[]"
                                    value="<?php
                                        echo clean(
                                            $variant[
                                                'style'
                                            ]
                                        );
                                    ?>"
                                    placeholder="
                                        Style e.g. Body Wave
                                    "
                                >


                                <input
                                    type="number"
                                    name="variant_price[]"
                                    value="<?php
                                        echo clean(
                                            $variant[
                                                'additional_price'
                                            ]
                                        );
                                    ?>"
                                    step="0.01"
                                    min="0"
                                    placeholder="
                                        Additional price
                                    "
                                >


                                <button
                                    type="button"
                                    class="remove-variant"
                                    onclick="
                                        removeVariant(this)
                                    "
                                >

                                    Remove

                                </button>


                            </div>

                        <?php endforeach; ?>


                    <?php else: ?>


                        <div
                            class="variant-row"
                        >
<input type="hidden" name="variant_id[]" value="0">

                            <input
                                type="text"
                                name="variant_length[]"
                                placeholder="
                                    Length e.g. 14 inch
                                "
                            >

                            <input
                                type="text"
                                name="variant_style[]"
                                placeholder="
                                    Style e.g. Body Wave
                                "
                            >

                            <input
                                type="number"
                                name="variant_price[]"
                                step="0.01"
                                min="0"
                                placeholder="
                                    Additional price
                                "
                            >

                            <button
                                type="button"
                                class="remove-variant"
                                onclick="
                                    removeVariant(this)
                                "
                            >

                                Remove

                            </button>

                        </div>


                    <?php endif; ?>


                </div>

            </div>


            <!-- ==============================
                 STATUS
                 ============================== -->

            <div class="status-box">

                <input
                    type="checkbox"
                    name="is_active"
                    id="is_active"
                    <?php

                    if (
                        !$editMode ||
                        !empty(
                            $editProduct[
                                'is_active'
                            ]
                        )
                    ) {

                        echo "checked";
                    }

                    ?>
                >


                <label for="is_active">

                    Product is active

                </label>

            </div>


            <!-- ==============================
                 FORM BUTTONS
                 ============================== -->

            <div class="form-actions">


                
            <button
                type="submit"
                name="save_product"
                value="1"
                class="save-button"
            >
            <?php echo $editMode ? "Save Changes" : "Add Product"; ?>
            </button>


                <?php if ($editMode): ?>

                    <a
                        href="products.php"
                        class="cancel-button"
                    >

                        Cancel

                    </a>

                <?php endif; ?>


            </div>


        </form>

    </div>


    <!-- ==============================
         PRODUCT LIST
         ============================== -->

    <div class="table-card">


        <h2>
            All Products
        </h2>


        <?php if (
            count($products) > 0
        ): ?>


            <table>

                <thead>

                    <tr>

                        <th>
                            Image
                        </th>

                        <th>
                            Product
                        </th>

                        <th>
                            Category
                        </th>

                        <th>
                            Price
                        </th>

                        <th>
                            Status
                        </th>

                        <th>
                            Actions
                        </th>

                    </tr>

                </thead>


                <tbody>


                <?php foreach (
                    $products
                    as $product
                ): ?>


                    <tr>


                        <!-- IMAGE -->

                        <td>

                            <?php if (($productPhoto = local_image_url($product['image_url'] ?? null))): ?>

                                <img
                                    src="<?= clean($productPhoto) ?>"
                                    class="product-image"
                                    <?= image_size_attributes($product['image_url']) ?>
                                    loading="lazy"
                                    alt="<?php
                                        echo clean(
                                            $product[
                                                'name'
                                            ]
                                        );
                                    ?>"
                                >

                            <?php else: ?>

                                <span>
                                    No image
                                </span>

                            <?php endif; ?>

                        </td>


                        <!-- NAME -->

                        <td>

                            <strong>

                                <?php
                                echo clean(
                                    $product[
                                        'name'
                                    ]
                                );
                                ?>

                            </strong>

                        </td>


                        <!-- CATEGORY -->

                        <td>

                            <?php
                            echo clean(
                                $product[
                                    'category_name'
                                ] ??
                                'Uncategorised'
                            );
                            ?>

                        </td>


                        <!-- PRICE -->

                        <td>

                            R<?php
                            echo number_format(
                                floatval(
                                    $product[
                                        'base_price'
                                    ]
                                ),
                                2
                            );
                            ?>

                        </td>


                        <!-- STATUS -->

                        <td>

                            <?php if (
                                !empty(
                                    $product[
                                        'is_active'
                                    ]
                                )
                            ): ?>

                                <span
                                    class="
                                        status
                                        active
                                    "
                                >

                                    Active

                                </span>

                            <?php else: ?>

                                <span
                                    class="
                                        status
                                        inactive
                                    "
                                >

                                    Inactive

                                </span>

                            <?php endif; ?>

                        </td>


                        <!-- ACTIONS -->

                        <td>


                            <div class="actions">


                                <!-- EDIT -->

                                <a
                                    href="
                                        products.php?edit=<?php
                                            echo intval(
                                                $product[
                                                    'product_id'
                                                ]
                                            );
                                        ?>
                                    "
                                    class="edit-button"
                                >

                                    Edit

                                </a>

                                <a href="product-photos.php?product=<?= intval($product['product_id']) ?>" class="edit-button">Photos</a>


                                <!-- TOGGLE -->

                                <form method="POST" style="display:inline"><?= csrf_field() ?><input type="hidden" name="toggle" value="<?php
                                            echo intval(
                                                $product[
                                                    'product_id'
                                                ]
                                            );
                                        ?>"><button type="submit" class="toggle-button">

                                    <?php

                                    echo !empty(
                                        $product[
                                            'is_active'
                                        ]
                                    )
                                        ? "Deactivate"
                                        : "Activate";

                                    ?>

                                </button></form>


                                <!-- DELETE -->

                                <form method="POST" style="display:inline" onsubmit="
                                        return confirm(
                                            'Are you sure you want to permanently delete this product? This action cannot be undone.'
                                        );
                                    "><?= csrf_field() ?><input type="hidden" name="delete" value="<?php
                                            echo intval(
                                                $product[
                                                    'product_id'
                                                ]
                                            );
                                        ?>"><button type="submit" class="delete-button">

                                    Delete

                                </button></form>


                            </div>


                        </td>


                    </tr>


                <?php endforeach; ?>


                </tbody>

            </table>


        <?php else: ?>


            <p>

                No products have been added yet.

            </p>


        <?php endif; ?>


    </div>


</div>


<script>

/* ==============================
   ADD VARIANT
   ============================== */

function addVariant() {

    const container =
        document.getElementById(
            "variants"
        );


    const row =
        document.createElement(
            "div"
        );


    row.className =
        "variant-row";


    row.innerHTML = `
<input type="hidden" name="variant_id[]" value="0">

        <input
            type="text"
            name="variant_length[]"
            placeholder="Length e.g. 14 inch"
        >

        <input
            type="text"
            name="variant_style[]"
            placeholder="Style e.g. Body Wave"
        >

        <input
            type="number"
            name="variant_price[]"
            step="0.01"
            min="0"
            placeholder="Additional price"
        >

        <button
            type="button"
            class="remove-variant"
            onclick="removeVariant(this)"
        >
            Remove
        </button>

    `;


    container.appendChild(row);
}


/* ==============================
   REMOVE VARIANT
   ============================== */

function removeVariant(button) {

    const row =
        button.closest(
            ".variant-row"
        );


    if (row) {

        row.remove();
    }
}

</script>


</body>

</html>
