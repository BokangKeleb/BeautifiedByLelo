<?php
// Resolve from the application root, including nested admin/exchange pages.
require_once __DIR__ . '/images.php';
$faviconUrl = brand_logo_url();
?>
<?php if ($faviconUrl): ?><link rel="icon" type="image/png" href="<?= e($faviconUrl) ?>"><?php endif; ?>
