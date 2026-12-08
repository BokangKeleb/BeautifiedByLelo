<?php
/* Optional scheduler entry point. The website also checks expiry on each request. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('BBL_EMAIL_NO_AUTO_DISPATCH', true);
define('BBL_CONVERSATION_NO_AUTO_EXPIRE', true);
require dirname(__DIR__) . '/includes/db.php';
$option = $argv[1] ?? '--dry-run';
if (!in_array($option, ['--dry-run', '--run'], true)) {
    fwrite(STDERR, "Usage: php tools/expire-conversations.php [--dry-run|--run]\n");
    exit(1);
}
$days = message_lifecycle_inactivity_days();
if ($option === '--run') {
    $closed = message_lifecycle_expire_due($pdo);
    echo "Archived $closed inactive general enquiries; conversation history was retained.\n";
} else {
    $count = (int) $pdo->query("SELECT COUNT(*) FROM contact_messages m WHERE lifecycle_status = 'open' AND context_type = 'general'
        AND GREATEST(COALESCE(m.last_activity_at, m.created_at), COALESCE(m.replied_at, m.created_at),
            COALESCE((SELECT MAX(r.created_at) FROM contact_message_replies r WHERE r.message_id = m.id), m.created_at)) <= DATE_SUB(NOW(), INTERVAL $days DAY)")->fetchColumn();
    echo "$count general enquiries are due to close after $days days without activity. Dry run: no conversations closed.\n";
}
