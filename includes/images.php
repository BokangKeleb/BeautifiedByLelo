<?php
/* Display only valid, local image files. Missing photographs keep the page's neutral fallback. */
function local_image_metadata(?string $path): ?array
{
    $path = (string) $path;
    static $metadata = [];
    if (array_key_exists($path, $metadata)) { return $metadata[$path]; }
    $metadata[$path] = null;
    if ($path === '' || str_starts_with($path, '/') || str_contains($path, '..') || !preg_match('~^[A-Za-z0-9_./-]+$~D', $path)) {
        return null;
    }
    $directory = realpath(__DIR__ . '/..');
    $file = $directory ? realpath($directory . '/' . $path) : false;
    $prefix = $directory ? strtolower(str_replace('\\', '/', $directory)) . '/' : '';
    if (!$file || !str_starts_with(strtolower(str_replace('\\', '/', $file)), $prefix) || !is_file($file)) {
        return null;
    }
    $size = filesize($file);
    if ($size === false || $size <= 0 || $size > 10 * 1024 * 1024) { return null; }
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    if (!isset($types[$extension])) { return null; }
    $image = @getimagesize($file);
    if (!$image || ($image['mime'] ?? '') !== $types[$extension] ||
        $image[0] > 12000 || $image[1] > 12000 || $image[0] * $image[1] > 40000000 ||
        (new finfo(FILEINFO_MIME_TYPE))->file($file) !== $types[$extension]) {
        return null;
    }
    return $metadata[$path] = ['path' => $path, 'width' => (int)$image[0], 'height' => (int)$image[1]];
}

function local_image_url(?string $path): ?string
{
    $image = local_image_metadata($path);
    return $image ? url($image['path']) : null;
}

/* Intrinsic attributes reserve the correct image ratio before lazy images load.
 * CSS still controls the displayed thumbnail/card size. Never reads a remote URL.
 */
function image_size_attributes(?string $path, int $fallbackWidth = 600, int $fallbackHeight = 600): string
{
    $image = local_image_metadata($path);
    $width = $image['width'] ?? max(1, min(12000, $fallbackWidth));
    $height = $image['height'] ?? max(1, min(12000, $fallbackHeight));
    return 'width="' . (int)$width . '" height="' . (int)$height . '"';
}

/* Use only bundled PNG assets, with a fallback when a deployment omits a variant. */
function brand_logo_path(bool $large = false): ?string
{
    $paths = $large
        ? ['images/bbl_logo_loader.png', 'images/bbl_logo_transparent.png', 'images/bbl_logo_header.png']
        : ['images/bbl_logo_header.png', 'images/bbl_logo_loader.png', 'images/bbl_logo_transparent.png'];
    foreach ($paths as $path) { if (local_image_metadata($path)) { return $path; } }
    return null;
}

function brand_logo_url(bool $large = false): ?string
{
    $path = brand_logo_path($large);
    return $path ? url($path) . '?v=' . (int)filemtime(__DIR__ . '/../' . $path) : null;
}

function category_image_url(?string $filename): ?string
{
    $filename = (string) $filename;
    if (!preg_match('/^[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp|gif)$/iD', $filename)) { return null; }
    return local_image_url('uploads/categories/' . $filename);
}
