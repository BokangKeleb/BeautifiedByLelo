<?php
// CLI only; never expose an email worker through a website route.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('BBL_EMAIL_NO_AUTO_DISPATCH', true);
require dirname(__DIR__) . '/includes/db.php';

$option = $argv[1] ?? '';
if ($option === '--status') {
    $rows = $pdo->query('SELECT status, COUNT(*) AS count FROM email_outbox GROUP BY status ORDER BY status')->fetchAll();
    echo json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit;
}
if (str_starts_with($option, '--retry=')) {
    $id = substr($option, 8);
    if (!ctype_digit($id) || (int) $id < 1 || !notification_email_retry($pdo, (int) $id)) {
        fwrite(STDERR, "Only a known failed email can be retried. Processing/uncertain outcomes require manual review.\n");
        exit(1);
    }
} elseif ($option !== '') {
    fwrite(STDERR, "Usage: php tools/process-email-outbox.php [--status|--retry=ID]\n");
    exit(1);
}
echo json_encode(notification_email_dispatch($pdo, 50), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
