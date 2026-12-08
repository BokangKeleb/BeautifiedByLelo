<?php

require_once "../includes/admin_auth.php";
require_once "../includes/security.php";
require_once "../includes/shop.php";

/*
 * Extra photos for one product: the wig worn, other angles, close-ups.
 * They appear as small pictures under the main photo on the product page.
 */

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, "UTF-8"); }

const MAX_PRODUCT_PHOTOS = 8;

$productId = (int) ($_GET["product"] ?? $_POST["product"] ?? 0);
$stmt = $pdo->prepare("SELECT product_id, name FROM products WHERE product_id = ? AND name <> 'Custom wig (made to order)'");
$stmt->execute([$productId]);
$product = $stmt->fetch();

if (!$product) {
    flash("error", "That product was not found.");
    redirect("admin/products.php");
}

$dir = __DIR__ . "/../uploads/products";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $action = $_POST["action"] ?? "";
    $back = "admin/product-photos.php?product=" . $productId;

    if ($action === "delete") {
        $stmt = $pdo->prepare("SELECT filename FROM product_images WHERE image_id = ? AND product_id = ?");
        $stmt->execute([(int) ($_POST["image_id"] ?? 0), $productId]);
        $file = $stmt->fetchColumn();

        if ($file) {
            $pdo->prepare("DELETE FROM product_images WHERE image_id = ?")->execute([(int) $_POST["image_id"]]);
            if (strpos($file, "uploads/products/") === 0 && strpos($file, "..") === false) {
                @unlink(__DIR__ . "/../" . $file);
            }
            flash("success", "Photo removed.");
        }
        redirect($back);
    }

    if ($action === "upload") {
        $caption = trim($_POST["caption"] ?? "");
        $count = $pdo->prepare("SELECT COUNT(*) FROM product_images WHERE product_id = ?");
        $count->execute([$productId]);
        $have = (int) $count->fetchColumn();
        $files = $_FILES["photos"] ?? null;
        $types = [IMAGETYPE_JPEG => "jpg", IMAGETYPE_PNG => "png", IMAGETYPE_WEBP => "webp"];
        $problem = "";
        $chosen = [];

        if (mb_strlen($caption) > 120) {
            $problem = "The caption can be at most 120 characters.";
        } elseif ($files && is_array($files["name"])) {
            foreach ($files["name"] as $i => $_) {
                if ($files["error"][$i] !== UPLOAD_ERR_NO_FILE) {
                    $chosen[] = $i;
                }
            }
        }

        if ($problem === "" && !$chosen) {
            $problem = "Please choose at least one photo.";
        } elseif ($problem === "" && $have + count($chosen) > MAX_PRODUCT_PHOTOS) {
            $problem = "A product can have up to " . MAX_PRODUCT_PHOTOS . " extra photos (it has $have).";
        }

        if ($problem === "") {
            foreach ($chosen as $i) {
                $info = $files["error"][$i] === UPLOAD_ERR_OK ? @getimagesize($files["tmp_name"][$i]) : false;
                if (!$info || !isset($types[$info[2]]) || $files["size"][$i] > 5 * 1024 * 1024) {
                    $problem = "Each photo must be a real JPG, PNG or WEBP image under 5 MB.";
                    break;
                }
            }
        }

        if ($problem !== "") {
            flash("error", $problem);
        } else {
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $saved = 0;
            foreach ($chosen as $i) {
                $info = getimagesize($files["tmp_name"][$i]);
                $name = "extra-" . $productId . "-" . bin2hex(random_bytes(8)) . "." . $types[$info[2]];
                if (move_uploaded_file($files["tmp_name"][$i], $dir . "/" . $name)) {
                    $pdo->prepare("INSERT INTO product_images (product_id, filename, caption, sort_order) VALUES (?, ?, ?, ?)")
                        ->execute([$productId, "uploads/products/" . $name, $caption ?: null, $have + $saved]);
                    $saved++;
                }
            }
            flash($saved ? "success" : "error", $saved ? "$saved photo" . ($saved > 1 ? "s" : "") . " added." : "The photos could not be saved. Check that uploads/products is writable.");
        }
        redirect($back);
    }
}

$stmt = $pdo->prepare("SELECT * FROM product_images WHERE product_id = ? ORDER BY sort_order, image_id");
$stmt->execute([$productId]);
$photos = $stmt->fetchAll();
$flash = flash_take();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Product photos | Beautified By Lelo</title>
    <?php include __DIR__ . "/../includes/favicon.php"; ?>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, sans-serif; background: #f7f7f7; color: #222; }
        .sidebar { position: fixed; left: 0; top: 0; width: 250px; height: 100vh; background: #111; color: white; padding-top: 25px; overflow-y: auto; }
        .sidebar a { display: block; padding: 18px 25px; color: white; text-decoration: none; font-size: 17px; }
        .sidebar a:hover, .sidebar a.active { background: #2b2b2b; }
        .main { margin-left: 250px; padding: 40px; max-width: 900px; }
        h1 { margin: 0 0 8px; } .sub { color: #666; margin: 0 0 28px; }
        .card { background: white; border-radius: 18px; padding: 30px; box-shadow: 0 3px 15px rgba(0,0,0,.06); margin-bottom: 22px; }
        label { display: block; font-size: 13px; font-weight: bold; margin: 14px 0 6px; }
        input[type=text], input[type=file] { width: 100%; padding: 12px; border: 1px solid #ccc; border-radius: 10px; font-size: 15px; background: #fff; }
        button, .btn { padding: 12px 22px; background: #111; color: #fff; border: 0; border-radius: 10px; font-size: 15px; cursor: pointer; text-decoration: none; display: inline-block; }
        .btn-danger { background: #b3261e; padding: 8px 14px; font-size: 13px; }
        .alert { padding: 12px 16px; border-radius: 10px; margin-bottom: 20px; background: #d9f2df; color: #1f6b32; }
        .alert.error { background: #f8d7da; color: #8a1f26; }
        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 16px; }
        .grid figure { margin: 0; } .grid img { width: 100%; height: 150px; object-fit: cover; border-radius: 10px; border: 1px solid #ddd; }
        .grid figcaption { font-size: 13px; color: #555; margin: 6px 0; }
        small { color: #777; }
        @media (max-width: 800px) { .sidebar { position: static; width: 100%; height: auto; } .main { margin-left: 0; padding: 20px; } }
    </style>
</head>
<body class="bbl-admin">
<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>

<div class="main">
    <p><a href="products.php">← Back to products</a></p>
    <h1>Photos: <?= h($product["name"]) ?></h1>
    <p class="sub">Add extra pictures, for example the wig being worn or other angles. They appear under the main photo on the product page. The main photo is changed from Edit.</p>

    <?php foreach ($flash as $m): ?><div class="alert <?= $m["type"] === "error" ? "error" : "" ?>"><?= h($m["message"]) ?></div><?php endforeach; ?>

    <div class="card">
        <h3 style="margin-top:0">Add photos (<?= count($photos) ?> of <?= MAX_PRODUCT_PHOTOS ?> used)</h3>
        <form method="POST" action="product-photos.php?product=<?= (int) $productId ?>" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="upload">
            <input type="hidden" name="product" value="<?= (int) $productId ?>">
            <label for="photos">Photos (JPG, PNG or WEBP, under 5 MB each; choose several at once)</label>
            <input type="file" id="photos" name="photos[]" multiple accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" required>
            <label for="caption">Caption (optional, for example "Worn, front view")</label>
            <input type="text" id="caption" name="caption" maxlength="120">
            <p><button type="submit">Upload</button></p>
        </form>
    </div>

    <div class="card">
        <h3 style="margin-top:0">Current photos</h3>
        <?php if (!$photos): ?><p class="sub" style="margin:0">No extra photos yet.</p><?php endif; ?>
        <div class="grid">
            <?php foreach ($photos as $ph): ?>
                <figure>
                    <?php if (product_photo($ph["filename"])): ?><img src="<?= h(product_photo($ph["filename"])) ?>" alt="<?= h($ph["caption"] ?: "Product photo") ?>" <?= image_size_attributes($ph["filename"]) ?> loading="lazy"><?php else: ?><div style="height:150px;background:#eee;border-radius:10px"></div><?php endif; ?>
                    <figcaption><?= h($ph["caption"] ?: "") ?></figcaption>
                    <form method="POST" action="product-photos.php?product=<?= (int) $productId ?>" onsubmit="return confirm('Remove this photo?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="product" value="<?= (int) $productId ?>">
                        <input type="hidden" name="image_id" value="<?= (int) $ph["image_id"] ?>">
                        <button type="submit" class="btn-danger">Remove</button>
                    </form>
                </figure>
            <?php endforeach; ?>
        </div>
    </div>
</div>
</body>
</html>
