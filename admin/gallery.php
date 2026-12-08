<?php
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/gallery.php';
$allowedLocations = ['homepage_campaign' => 'Homepage Campaign', 'gallery' => 'Customer Gallery'];
$ready = gallery_ready($pdo);
$message = '';
$messageType = 'success';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    $newFilename = null;
    try {
        $action = $_POST['action'] ?? '';
        if ($action === 'upload') {
            $fields = gallery_fields($_POST);
            $newFilename = gallery_upload($_FILES['gallery_image'] ?? []);
            gallery_insert($pdo, $newFilename, $fields);
            $newFilename = null;
            flash('success', 'Image uploaded.');
        } elseif (in_array($action, ['save', 'delete'], true)) {
            $id = filter_var($_POST['gallery_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || $id < 1) { throw new InvalidArgumentException('Choose a valid gallery image.'); }
            if ($action === 'save') {
                gallery_save($pdo, $id, gallery_fields($_POST));
                flash('success', 'Gallery updated.');
            } else {
                flash('success', gallery_delete($pdo, $id) ? 'Image deleted.' : 'Image was already removed.');
            }
        } else { throw new InvalidArgumentException('Choose a valid gallery action.'); }
        redirect('admin/gallery.php');
    } catch (Throwable $error) {
        if ($newFilename !== null) { gallery_remove_file($newFilename); }
        $messageType = 'error';
        if ($error instanceof InvalidArgumentException) { $message = $error->getMessage(); }
        else { error_log('Gallery update: ' . $error->getMessage()); $message = 'The image could not be saved. Please try again.'; }
    }
}
foreach (flash_take() as $notice) { $message = $notice['message']; }
if (!$ready) { http_response_code(503); $messageType = 'error'; $message = 'Gallery setup is required. Coordinate the gallery/category migration before using this page.'; }
$total = $ready ? (int) $pdo->query('SELECT COUNT(*) FROM gallery_images')->fetchColumn() : 0;
$pages = max(1, (int) ceil($total / 24));
$page = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
$images = [];
if ($ready) {
    $stmt = $pdo->prepare('SELECT * FROM gallery_images ORDER BY display_order, uploaded_at DESC, gallery_id DESC LIMIT 24 OFFSET ?');
    $stmt->bindValue(1, ($page - 1) * 24, PDO::PARAM_INT); $stmt->execute();
    $images = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gallery Management | Beautified By Lelo</title>
    <?php include __DIR__ . "/../includes/favicon.php"; ?>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f5f5f5;
            color: #222;
        }

        .sidebar {
            width: 300px;
            background: #111;
            color: white;
            min-height: 100vh;
            position: fixed;
            left: 0;
            top: 0;
            bottom: 0;
            overflow-y: auto;
        }

        .brand {
            font-size: 27px;
            font-weight: bold;
            padding: 28px 20px;
        }

        .nav a {
            display: block;
            padding: 18px 20px;
            color: white;
            text-decoration: none;
            font-size: 18px;
        }

        .nav a:hover,
        .nav a.active {
            background: #292929;
        }

        .main {
            margin-left: 300px;
            width: calc(100% - 300px);
            min-width: 0;
            padding: 40px;
        }

        .container {
            max-width: 1200px;
            margin: auto;
        }

        h1 {
            margin-top: 0;
            font-size: 36px;
        }

        .muted {
            color: #777;
        }

        .panel {
            background: white;
            padding: 25px;
            border-radius: 14px;
            margin-bottom: 25px;
            box-shadow: 0 3px 15px rgba(0, 0, 0, 0.05);
        }

        .upload-form {
            display: grid;
            gap: 15px;
        }

        .upload-form input,
        .upload-form textarea,
        .upload-form select {
            width: 100%;
            padding: 12px;
            border: 1px solid #ddd;
            border-radius: 7px;
            font: inherit;
            background: white;
        }

        .upload-form textarea {
            resize: vertical;
        }

        .btn {
            display: inline-block;
            padding: 11px 16px;
            border: 0;
            border-radius: 7px;
            background: #111;
            color: white;
            text-decoration: none;
            cursor: pointer;
            font: inherit;
        }

        .btn:hover {
            background: #333;
        }

        .btn-delete {
            background: #a32121;
        }

        .btn-delete:hover {
            background: #7f1919;
        }

        .notice {
            padding: 14px;
            border-radius: 8px;
            margin-bottom: 20px;
            background: #dcfce7;
            color: #166534;
        }

        .notice.error {
            background: #fee2e2;
            color: #991b1b;
        }

        .gallery-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
            gap: 20px;
        }

        .gallery-card {
            min-width: 0;
            border: 1px solid #eee;
            border-radius: 10px;
            overflow: hidden;
            background: white;
        }

        .gallery-card img {
            display: block;
            width: 100%;
            height: 210px;
            object-fit: cover;
            background: #eee;
        }

        .gallery-info {
            padding: 14px;
            overflow-wrap: anywhere;
        }

        .gallery-info p {
            margin-top: 0;
        }

        .gallery-info form {
            margin-top: 12px;
        }

        .location-label {
            display: inline-block;
            margin-bottom: 10px;
            padding: 5px 8px;
            border-radius: 5px;
            background: #f1e8d9;
            color: #514332;
            font-size: 12px;
            font-weight: bold;
        }

        .empty {
            color: #777;
            padding: 20px 0;
        }

        @media (max-width: 900px) {
            .sidebar {
                width: 220px;
            }

            .main {
                margin-left: 220px;
                width: calc(100% - 220px);
                padding: 20px;
            }
        }

        @media (max-width: 600px) {
            .sidebar {
                width: 170px;
            }

            .brand {
                font-size: 19px;
                padding: 20px 12px;
            }

            .nav a {
                padding: 14px 12px;
                font-size: 14px;
            }

            .main {
                margin-left: 170px;
                width: calc(100% - 170px);
                padding: 14px;
            }

            .panel {
                padding: 16px;
            }

            h1 {
                font-size: 28px;
            }

            .gallery-grid {
                grid-template-columns: 1fr;
            }
        }
    .upload-form input[type="checkbox"] { width:20px; height:20px; vertical-align:middle; } .gallery-edit-form { margin-bottom:20px; }
</style>
</head>

<body class="bbl-admin">

<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>

<main class="main">
    <div class="container">

        <h1>Gallery Management</h1><p><a href="<?= e(url('gallery.php')) ?>">View website gallery</a></p>
        <p class="muted">
            Upload and manage images displayed on the customer website.
        </p>

        <?php if ($message !== ''): ?>
            <div class="notice <?= $messageType === 'error' ? 'error' : '' ?>">
                <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <section class="panel">
            <h2>Upload a Gallery Image</h2>
            <p class="muted">
                JPG, PNG, WEBP or GIF. Maximum file size: 5 MB.
            </p>

            <form class="upload-form" method="POST" enctype="multipart/form-data">
                <?= csrf_field() ?>

                <input type="hidden" name="action" value="upload">

                <label for="gallery_image">Choose image</label>
                <input
                    type="file"
                    id="gallery_image"
                    name="gallery_image"
                    accept=".jpg,.jpeg,.png,.webp,.gif,image/jpeg,image/png,image/webp,image/gif"
                    required
                >

                <label for="caption">Caption / picture description</label>
                <textarea
                    id="caption"
                    name="caption"
                    rows="3"
                    maxlength="255"
                    placeholder="Describe this image..." required
                ></textarea>

                <label for="display_location">Display Location</label>
                <select id="display_location" name="display_location" required>
                    <option value="gallery">Customer Gallery</option>
                    <option value="homepage_campaign">Homepage Campaign (big photo on the homepage)</option>
                </select>
                <p style="font-size:13px;color:#666;margin:6px 0 0">Homepage Campaign: use a portrait (tall) photo of a finished wig, ideally at least 1000 × 1250 pixels.</p>
                <label for="display_order">Display order</label>
                <input id="display_order" type="number" name="display_order" min="0" max="999999" value="0" required>
                <label><input type="checkbox" name="is_active" value="1" checked> Publish on website</label>

                <div>
                    <button class="btn" type="submit">Upload Image</button>
                </div>
            </form>
        </section>

        <section class="panel">
            <h2>Uploaded Images</h2>

            <?php if (count($images) === 0): ?>
                <p class="empty">No gallery images have been uploaded yet.</p>
            <?php else: ?>
                <div class="gallery-grid">
                    <?php foreach ($images as $image): ?>
                        <article class="gallery-card">
                            <img
                                src="<?= htmlspecialchars(
                                    gallery_image_url((string) $image['image_filename']),
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>"
                                alt="<?= htmlspecialchars(
                                    $image['caption'] ?: 'Gallery image',
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>"
                                <?= image_size_attributes('uploads/gallery/' . $image['image_filename']) ?>
                                loading="lazy"
                            >

                            <div class="gallery-info">
                                <span class="location-label">
                                    <?= htmlspecialchars(
                                        $allowedLocations[$image['display_location']]
                                            ?? 'Unknown location',
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>
                                </span>

                                <p>
                                    <strong>
                                        <?= htmlspecialchars(
                                            $image['caption'] ?: 'No caption',
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?>
                                    </strong>
                                </p>

                                <small class="muted">
                                    Uploaded:
                                    <?= htmlspecialchars(
                                        $image['uploaded_at'],
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>
                                </small>

                                <form method="POST" class="upload-form gallery-edit-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="save">
                                    <input type="hidden" name="gallery_id" value="<?= (int) $image['gallery_id'] ?>">
                                    <label>Caption / picture description
                                        <textarea name="caption" maxlength="255" required><?= e($image['caption']) ?></textarea>
                                    </label>
                                    <label>Display order
                                        <input type="number" name="display_order" min="0" max="999999" value="<?= (int) $image['display_order'] ?>" required>
                                    </label>
                                    <label>Display location
                                        <select name="display_location">
                                            <?php foreach ($allowedLocations as $value => $label): ?>
                                                <option value="<?= e($value) ?>" <?= $image['display_location'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <label><input type="checkbox" name="is_active" value="1" <?= $image['is_active'] ? 'checked' : '' ?>> Publish on website</label>
                                    <button class="btn" type="submit">Save changes</button>
                                </form>
                                <form
                                    method="POST"
                                    onsubmit="return confirm('Delete this gallery image?');"
                                >
                                    <?= csrf_field() ?>

                                    <input type="hidden" name="action" value="delete">
                                    <input
                                        type="hidden"
                                        name="gallery_id"
                                        value="<?= (int) $image['gallery_id'] ?>"
                                    >

                                    <button class="btn btn-delete" type="submit">
                                        Delete Image
                                    </button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

    </div>
        <nav aria-label="Admin gallery pages">
            <?php if ($page > 1): ?><a href="?page=<?= $page - 1 ?>">Previous</a><?php endif; ?>
            <span>Page <?= $page ?> of <?= $pages ?></span>
            <?php if ($page < $pages): ?><a href="?page=<?= $page + 1 ?>">Next</a><?php endif; ?>
        </nav>
</main>

</body>
</html>
