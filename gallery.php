<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/gallery.php';
$pageTitle = 'Gallery / Recent work';
$pageStyles = ['css/gallery.css'];
$ready = gallery_ready($pdo);
$perPage = 24;
$page = max(1, (int) ($_GET['page'] ?? 1));
$total = 0; $images = [];
if ($ready) {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM gallery_images WHERE is_active=1 AND display_location=?');
    $stmt->execute(['gallery']); $total = (int) $stmt->fetchColumn();
}
$pages = max(1, (int) ceil($total / $perPage)); $page = min($page, $pages);
if ($ready) {
    $stmt = $pdo->prepare('SELECT image_filename,caption FROM gallery_images WHERE is_active=1 AND display_location=? ORDER BY display_order,uploaded_at DESC,gallery_id DESC LIMIT ? OFFSET ?');
    $stmt->bindValue(1, 'gallery'); $stmt->bindValue(2, $perPage, PDO::PARAM_INT);
    $stmt->bindValue(3, ($page - 1) * $perPage, PDO::PARAM_INT); $stmt->execute();
    $images = $stmt->fetchAll();
} else { http_response_code(503); }
include __DIR__ . '/includes/header.php';
?>
<main class="bbl-gallery">
    <p class="gallery-eyebrow">BEAUTIFIED BY LELO</p>
    <h1>Gallery / Recent work</h1>
    <p class="gallery-intro">Explore Lelo’s latest looks and find inspiration for your next style.</p>
    <?php if (!$ready): ?>
        <div class="gallery-notice" role="status">Our gallery is temporarily unavailable. Please try again later.</div>
    <?php elseif (!$images): ?>
        <div class="gallery-notice"><h2>New looks coming soon</h2><p>Lelo’s recent work will appear here.</p><a href="<?= e(url('products.php')) ?>">Explore our wigs</a></div>
    <?php else: ?>
        <div class="gallery-grid">
            <?php foreach ($images as $picture): ?>
                <figure class="gallery-picture">
                    <?php $galleryPhoto = gallery_image_url((string) $picture['image_filename']); ?>
                    <?php if ($galleryPhoto !== ''): ?>
                        <img src="<?= e($galleryPhoto) ?>" alt="<?= e($picture['caption']) ?>" loading="lazy" decoding="async" <?= image_size_attributes('uploads/gallery/' . $picture['image_filename']) ?>>
                    <?php else: ?>
                        <span>Image unavailable</span>
                    <?php endif; ?>
                    <figcaption><?= e($picture['caption']) ?></figcaption>
                </figure>
            <?php endforeach; ?>
        </div>
        <nav class="gallery-pagination" aria-label="Gallery pages">
            <?php if ($page > 1): ?><a href="?page=<?= $page - 1 ?>">Previous</a><?php endif; ?>
            <span>Page <?= $page ?> of <?= $pages ?></span>
            <?php if ($page < $pages): ?><a href="?page=<?= $page + 1 ?>">Next</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
