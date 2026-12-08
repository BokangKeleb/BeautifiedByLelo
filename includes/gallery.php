<?php
/* One gallery contract for admin, website gallery and homepage campaigns. */
require_once __DIR__ . '/images.php';
function gallery_ready(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT gallery_id,image_filename,caption,display_location,is_active,display_order,uploaded_at FROM gallery_images LIMIT 0');
        return true;
    } catch (PDOException $error) {
        if (in_array((int) ($error->errorInfo[1] ?? 0), [1146, 1054], true)) { return false; }
        throw $error;
    }
}

function gallery_fields(array $input): array
{
    $caption = is_string($input['caption'] ?? null) ? trim($input['caption']) : '';
    if (!preg_match('/^.{1,255}$/us', $caption)) {
        throw new InvalidArgumentException('Add a picture description of 1–255 characters.');
    }
    $order = filter_var($input['display_order'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 999999]]);
    $location = $input['display_location'] ?? 'gallery';
    if ($order === false || $order === null) { throw new InvalidArgumentException('Display order must be a number from 0 to 999999.'); }
    if (!in_array($location, ['gallery', 'homepage_campaign'], true)) { throw new InvalidArgumentException('Choose a valid display location.'); }
    return [$caption, $order, isset($input['is_active']) ? 1 : 0, $location];
}

function gallery_filename_valid(string $filename): bool
{
    return preg_match('/^[a-f0-9]{32}\\.(jpg|jpeg|png|webp|gif)$/D', $filename) === 1;
}

function gallery_image_url(string $filename): string
{
    return gallery_filename_valid($filename) ? (local_image_url('uploads/gallery/' . $filename) ?? '') : '';
}

function gallery_upload(array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) { throw new InvalidArgumentException('Choose an image within your server upload limit.'); }
    $tmp = $file['tmp_name'] ?? '';
    if (!is_string($tmp) || !is_uploaded_file($tmp) || filesize($tmp) <= 0 || filesize($tmp) > 5 * 1024 * 1024) {
        throw new InvalidArgumentException('Choose an image smaller than 5 MB.');
    }
    $info = @getimagesize($tmp);
    $types = [
        IMAGETYPE_JPEG => ['jpg', 'image/jpeg'], IMAGETYPE_PNG => ['png', 'image/png'],
        IMAGETYPE_WEBP => ['webp', 'image/webp'], IMAGETYPE_GIF => ['gif', 'image/gif'],
    ];
    $type = $info ? ($types[$info[2]] ?? null) : null;
    if (!$type || (new finfo(FILEINFO_MIME_TYPE))->file($tmp) !== $type[1]) { throw new InvalidArgumentException('Use a valid JPG, PNG, WebP or GIF image.'); }
    if ($info[0] > 6000 || $info[1] > 6000 || $info[0] * $info[1] > 24000000) { throw new InvalidArgumentException('Resize the picture to at most 6000 pixels per side and 24 megapixels.'); }
    $directory = __DIR__ . '/../uploads/gallery/';
    if (!is_dir($directory) || !is_writable($directory)) { throw new RuntimeException('Gallery upload folder is unavailable.'); }
    $filename = bin2hex(random_bytes(16)) . '.' . $type[0];
    if (!move_uploaded_file($tmp, $directory . $filename)) { throw new RuntimeException('Could not save the picture.'); }
    return $filename;
}

function gallery_remove_file(string $filename): void
{
    if (!gallery_filename_valid($filename)) { return; }
    $path = __DIR__ . '/../uploads/gallery/' . $filename;
    if (is_file($path) && !unlink($path)) { error_log('Gallery file cleanup failed; record removal succeeded.'); }
}

function gallery_insert(PDO $pdo, string $filename, array $fields): void
{
    if (!gallery_filename_valid($filename)) { throw new InvalidArgumentException('Invalid image filename.'); }
    [$caption, $order, $active, $location] = $fields;
    $pdo->prepare('INSERT INTO gallery_images(image_filename,caption,display_order,is_active,display_location) VALUES(?,?,?,?,?)')
        ->execute([$filename, $caption, $order, $active, $location]);
}

function gallery_save(PDO $pdo, int $id, array $fields): void
{
    [$caption, $order, $active, $location] = $fields;
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT gallery_id FROM gallery_images WHERE gallery_id=? FOR UPDATE');
        $stmt->execute([$id]);
        if (!$stmt->fetchColumn()) { throw new InvalidArgumentException('This picture no longer exists.'); }
        $pdo->prepare('UPDATE gallery_images SET caption=?,display_order=?,is_active=?,display_location=? WHERE gallery_id=?')
            ->execute([$caption, $order, $active, $location, $id]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function gallery_delete(PDO $pdo, int $id): bool
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT image_filename FROM gallery_images WHERE gallery_id=? FOR UPDATE');
        $stmt->execute([$id]);
        $filename = $stmt->fetchColumn();
        if ($filename === false) { $pdo->rollBack(); return false; }
        if (!gallery_filename_valid((string) $filename)) { throw new InvalidArgumentException('Review this legacy image filename before deleting it.'); }
        $pdo->prepare('DELETE FROM gallery_images WHERE gallery_id=?')->execute([$id]);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM gallery_images WHERE image_filename=?');
        $stmt->execute([$filename]);
        $shared = (int) $stmt->fetchColumn() > 0;
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
    if (!$shared) { gallery_remove_file((string) $filename); }
    return true;
}
