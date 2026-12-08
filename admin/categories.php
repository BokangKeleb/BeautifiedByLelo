<?php

require_once "../includes/admin_auth.php";
require_once "../includes/images.php";

/*
 * Categories: rename, change the picture, or delete.
 * (New categories are added on the Products page.)
 * A category that still has wigs in it cannot be deleted: move or delete those wigs first.
 */

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, "UTF-8"); }

$uploadDir = __DIR__ . "/../uploads/categories/";
$allowed = ["image/jpeg" => "jpg", "image/png" => "png", "image/webp" => "webp"];

/* Saves an uploaded picture and returns [filename|null, error|null]. Returns [null, null] when no file was chosen. */
function category_save_picture(string $field, string $dir, array $allowed): array
{
    if (empty($_FILES[$field]) || $_FILES[$field]["error"] === UPLOAD_ERR_NO_FILE) {
        return [null, null];
    }
    $file = $_FILES[$field];
    if ($file["error"] !== UPLOAD_ERR_OK || $file["size"] <= 0 || $file["size"] > 5 * 1024 * 1024) {
        return [null, "The picture must be a JPG, PNG or WEBP under 5 MB."];
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file["tmp_name"]);
    if (!isset($allowed[$mime]) || !@getimagesize($file["tmp_name"])) {
        return [null, "The picture must be a JPG, PNG or WEBP under 5 MB."];
    }
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return [null, "Could not prepare the picture folder."];
    }
    $name = bin2hex(random_bytes(16)) . "." . $allowed[$mime];
    if (!move_uploaded_file($file["tmp_name"], $dir . $name)) {
        return [null, "Could not save the picture."];
    }
    return [$name, null];
}

function category_delete_picture(?string $filename, string $dir): void
{
    if ($filename && preg_match('/^[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp|gif)$/iD', $filename) && is_file($dir . $filename)) {
        @unlink($dir . $filename);
    }
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $id = (int) ($_POST["category_id"] ?? 0);
    $action = $_POST["action"] ?? "";

    $stmt = $pdo->prepare("SELECT * FROM categories WHERE category_id = ?");
    $stmt->execute([$id]);
    $cat = $stmt->fetch();

    if (!$cat) {
        flash("error", "That category no longer exists.");
    } elseif ($action === "save") {

        $name = trim(preg_replace("/\s+/", " ", $_POST["name"] ?? ""));
        $description = trim($_POST["description"] ?? "");

        $dupe = $pdo->prepare("SELECT COUNT(*) FROM categories WHERE LOWER(name) = LOWER(?) AND category_id <> ?");
        $dupe->execute([$name, $id]);

        if ($name === "" || mb_strlen($name) > 100) {
            flash("error", "A category name is required (up to 100 characters).");
        } elseif ((int) $dupe->fetchColumn() > 0) {
            flash("error", "Another category is already called \"$name\".");
        } elseif (mb_strlen($description) > 500) {
            flash("error", "The description can be at most 500 characters.");
        } else {
            [$newPicture, $pictureError] = category_save_picture("category_image", $uploadDir, $allowed);

            if ($pictureError) {
                flash("error", $pictureError);
            } else {
                $pdo->prepare("UPDATE categories SET name = ?, description = ?, image_filename = COALESCE(?, image_filename) WHERE category_id = ?")
                    ->execute([$name, $description !== "" ? $description : null, $newPicture, $id]);
                if ($newPicture) {
                    category_delete_picture($cat["image_filename"], $uploadDir);
                }
                flash("success", "Category \"$name\" was updated.");
            }
        }

    } elseif ($action === "delete") {

        $count = $pdo->prepare("SELECT COUNT(*) FROM products WHERE category_id = ?");
        $count->execute([$id]);
        $inside = (int) $count->fetchColumn();

        if (trim($_POST["confirm_name"] ?? "") !== $cat["name"]) {
            flash("error", "To delete a category, type its exact name in the confirmation box.");
        } elseif ($inside > 0) {
            flash("error", "\"" . $cat["name"] . "\" still has $inside wig" . ($inside === 1 ? "" : "s") . " in it. Move those wigs to another category (Products page) before deleting it.");
        } else {
            try {
                $pdo->prepare("DELETE FROM categories WHERE category_id = ?")->execute([$id]);
                category_delete_picture($cat["image_filename"], $uploadDir);
                flash("success", "Category \"" . $cat["name"] . "\" was deleted.");
            } catch (PDOException $ex) {
                flash("error", "That category is still in use and could not be deleted.");
            }
        }
    }

    redirect("admin/categories.php");
}

$categories = $pdo->query(
    "SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.category_id) AS product_count
     FROM categories c ORDER BY c.name"
)->fetchAll();
$flash = flash_take();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Categories | Beautified By Lelo</title>
    <?php include __DIR__ . "/../includes/favicon.php"; ?>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, sans-serif; background: #f7f7f7; color: #222; }
        .main { padding: 40px; }
        .page-header h1 { margin: 0 0 8px; font-size: 32px; }
        .page-header p { margin: 0 0 24px; color: #666; }
        .alert { padding: 12px 16px; border-radius: 10px; margin-bottom: 20px; background: #d9f2df; color: #1f6b32; }
        .alert.error { background: #fdecea; color: #8a1f17; }
        .cat { background: #fff; border-radius: 16px; padding: 22px 24px; box-shadow: 0 3px 15px rgba(0,0,0,0.06); margin-bottom: 16px; display: grid; grid-template-columns: 120px 1fr; gap: 22px; }
        .cat img, .cat .noimg { width: 120px; height: 120px; object-fit: cover; border-radius: 12px; background: #eee; display: flex; align-items: center; justify-content: center; color: #999; font-size: 12px; }
        .cat h2 { margin: 0 0 4px; font-size: 20px; }
        .cat .meta { color: #777; font-size: 13px; margin-bottom: 12px; }
        label { display: block; font-size: 13px; font-weight: bold; margin: 10px 0 4px; }
        input[type=text], textarea { width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 8px; font: inherit; }
        textarea { min-height: 70px; }
        .row { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 14px; align-items: center; }
        .btn { border: none; border-radius: 8px; padding: 10px 16px; cursor: pointer; font-size: 14px; background: #f1f1f1; color: #222; text-decoration: none; }
        .btn-black { background: #111; color: #fff; }
        .btn-danger { background: #f8d7da; color: #842029; }
        details.danger { margin-top: 14px; border-top: 1px solid #eee; padding-top: 12px; }
        details.danger summary { cursor: pointer; color: #842029; font-size: 14px; }
        @media (max-width: 700px) { .cat { grid-template-columns: 1fr; } .main { padding: 20px; } }
    </style>
</head>
<body class="bbl-admin">
<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>
<div class="main">
    <div class="page-header">
        <h1>Categories</h1>
        <p>Rename a category, change its picture, or delete it. To add a new one, use <a href="products.php">Products</a>.</p>
    </div>

    <?php foreach ($flash as $m): ?><div class="alert <?= $m["type"] === "error" ? "error" : "" ?>" role="alert"><?= h($m["message"]) ?></div><?php endforeach; ?>

    <?php if (!$categories): ?><div class="cat"><p>No categories yet. Add one on the Products page.</p></div><?php endif; ?>

    <?php foreach ($categories as $c): $pic = category_image_url($c["image_filename"]); $n = (int) $c["product_count"]; ?>
        <section class="cat">
            <?php if ($pic): ?><img src="<?= h($pic) ?>" alt="" <?= image_size_attributes('uploads/categories/' . $c["image_filename"]) ?> loading="lazy"><?php else: ?><div class="noimg">No picture</div><?php endif; ?>
            <div>
                <h2><?= h($c["name"]) ?></h2>
                <div class="meta"><?= $n ?> wig<?= $n === 1 ? "" : "s" ?> in this category</div>

                <form method="POST" action="categories.php" enctype="multipart/form-data">
                    <?= csrf_field() ?>
                    <input type="hidden" name="category_id" value="<?= (int) $c["category_id"] ?>">
                    <input type="hidden" name="action" value="save">
                    <label for="name-<?= (int) $c["category_id"] ?>">Name</label>
                    <input type="text" id="name-<?= (int) $c["category_id"] ?>" name="name" value="<?= h($c["name"]) ?>" maxlength="100" required>
                    <label for="desc-<?= (int) $c["category_id"] ?>">Description (optional)</label>
                    <textarea id="desc-<?= (int) $c["category_id"] ?>" name="description" maxlength="500"><?= h($c["description"]) ?></textarea>
                    <label for="pic-<?= (int) $c["category_id"] ?>">New picture (leave empty to keep the current one)</label>
                    <input type="file" id="pic-<?= (int) $c["category_id"] ?>" name="category_image" accept="image/jpeg,image/png,image/webp">
                    <div class="row"><button class="btn btn-black">Save changes</button></div>
                </form>

                <details class="danger">
                    <summary>Delete this category</summary>
                    <?php if ($n > 0): ?>
                        <p>This category still has <?= $n ?> wig<?= $n === 1 ? "" : "s" ?>. Move <?= $n === 1 ? "it" : "them" ?> to another category on the Products page first; then you can delete this one.</p>
                    <?php else: ?>
                        <form method="POST" action="categories.php">
                            <?= csrf_field() ?>
                            <input type="hidden" name="category_id" value="<?= (int) $c["category_id"] ?>">
                            <input type="hidden" name="action" value="delete">
                            <label for="del-<?= (int) $c["category_id"] ?>">Type <strong><?= h($c["name"]) ?></strong> to confirm</label>
                            <input type="text" id="del-<?= (int) $c["category_id"] ?>" name="confirm_name" autocomplete="off" required>
                            <div class="row"><button class="btn btn-danger">Delete category</button></div>
                        </form>
                    <?php endif; ?>
                </details>
            </div>
        </section>
    <?php endforeach; ?>
</div>
</body>
</html>
