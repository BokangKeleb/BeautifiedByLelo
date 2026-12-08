<?php
/* Explicit CLI maintenance for a reviewed installation. Never invoked by a web request. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$option = $argv[1] ?? '--help';
if ($option === '--help' && count($argv) <= 2) {
    echo <<<'HELP'
BBL website maintenance (CLI only)

Usage: php tools/website-maintenance.php [--help|--check-schema|--migrate|--run]

  --help          Show this help without loading settings or connecting to a database.
  --check-schema  Read database metadata; check cumulative changes and appointments.
  --migrate       Run application migrations, then verify the required schema.
  --run           Check schema, expire eligible unpaid orders and inactive general
                  enquiries, then process up to 50 pending notification emails.

Run --migrate only after backing up the installation and database. Application
migrations add schema and backfill metadata. Older migrations can verify existing
accounts and remove duplicate product reviews before adding a unique key.
The check verifies required objects; it is not a complete database integrity audit.

--run uses the configured installation/database and can send configured email.
It also uses the application's normal schema bootstrap. It does not call payment
or courier providers. Review production settings and database ownership first.
Schedule --run once a minute after a successful reviewed installation.
Do not schedule --migrate or replace a production database with a local export.

HELP;
    exit(0);
}
if (count($argv) !== 2 || !in_array($option, ['--check-schema', '--migrate', '--run'], true)) {
    fwrite(STDERR, "Usage: php tools/website-maintenance.php [--help|--check-schema|--migrate|--run]\n");
    exit(2);
}

/* Only schema object names are reported; settings and credential values stay private. */
function maintenance_schema_missing(PDO $pdo): array
{
    $required = [
        'email_outbox' => [
            'id', 'event_key', 'notification_id', 'recipient', 'subject', 'body', 'path',
            'message_id', 'status', 'attempts', 'last_error', 'claimed_at', 'created_at',
            'accepted_at', 'completed_at',
        ],
        'contact_messages' => [
            'id', 'user_id', 'request_key', 'reply_text', 'replied_at', 'context_type',
            'context_id', 'lifecycle_status', 'last_activity_at', 'closed_at',
            'closed_by_user_id', 'closed_by_role', 'lifecycle_version',
        ],
        'contact_message_replies' => [
            'id', 'message_id', 'sender_user_id', 'sender_role', 'body', 'request_key', 'created_at',
        ],
        'contact_message_reads' => [
            'message_id', 'recipient_user_id', 'recipient_role', 'last_reply_id',
            'original_read', 'legacy_read', 'updated_at',
        ],
        'orders' => [
            'payment_submitted_at', 'payment_received_amount', 'payment_received_at',
            'payment_started_at', 'payment_resolved_at', 'payment_verification_status',
            'cancellation_reason', 'cancelled_at', 'cancelled_by_user_id', 'cancelled_by_role',
        ],
        'order_payment_receipts' => [
            'id', 'order_id', 'payment_method', 'transaction_reference', 'amount', 'received_at',
        ],
        'appointments' => [
            'appointment_id', 'user_id', 'appointment_type', 'appointment_date',
            'start_time', 'end_time', 'status', 'notes', 'admin_note',
        ],
        'appointment_schedule_days' => ['appointment_date'],
        'notifications' => ['notification_id', 'user_id', 'type', 'message'],
    ];
    $requiredIndexes = [
        'email_outbox' => ['email_event_key', 'email_pending', 'email_notification'],
        'contact_messages' => ['contact_message_request_key', 'contact_context_owner', 'contact_inactivity'],
        'contact_message_replies' => ['contact_reply_request_key'],
        'contact_message_reads' => ['PRIMARY', 'message_read_recipient'],
        'order_payment_receipts' => ['order_receipt'],
        'appointments' => ['appointment_day_status'],
        'appointment_schedule_days' => ['PRIMARY'],
    ];
    $columns = [];
    foreach ($pdo->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE()') as $row) {
        $columns[$row['TABLE_NAME']][$row['COLUMN_NAME']] = true;
    }
    $indexes = [];
    foreach ($pdo->query('SELECT TABLE_NAME, INDEX_NAME FROM information_schema.statistics WHERE table_schema = DATABASE()') as $row) {
        $indexes[$row['TABLE_NAME']][$row['INDEX_NAME']] = true;
    }
    $missing = [];
    foreach ($required as $table => $names) {
        if (!isset($columns[$table])) {
            $missing[] = 'table ' . $table;
            continue;
        }
        foreach ($names as $name) {
            if (!isset($columns[$table][$name])) {
                $missing[] = 'column ' . $table . '.' . $name;
            }
        }
        foreach ($requiredIndexes[$table] ?? [] as $name) {
            if (!isset($indexes[$table][$name])) {
                $missing[] = 'index ' . $table . '.' . $name;
            }
        }
    }
    // These writes share one transaction; MyISAM would bypass rollback and row locks.
    foreach ($pdo->query('SELECT TABLE_NAME, ENGINE FROM information_schema.tables WHERE table_schema = DATABASE()') as $row) {
        if (in_array($row['TABLE_NAME'], ['appointments', 'appointment_schedule_days', 'notifications', 'email_outbox'], true)
            && strcasecmp((string) $row['ENGINE'], 'InnoDB') !== 0) {
            $missing[] = 'InnoDB engine for ' . $row['TABLE_NAME'];
        }
    }
    return $missing;
}

$finished = false;
/* includes/db.php terminates on connection failure; make that a failing CLI exit too. */
register_shutdown_function(static function () use (&$finished): void {
    if (!$finished) {
        fwrite(STDERR, "Maintenance did not complete. Review the private PHP error log before retrying.\n");
        exit(1);
    }
});

try {
    $project = dirname(__DIR__);
    $settings = require $project . '/includes/config.php';
    $pdo = new PDO(
        "mysql:host={$settings['db_host']};dbname={$settings['db_name']};charset=utf8mb4",
        $settings['db_user'],
        $settings['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
    );
    unset($settings);

    if ($option === '--check-schema') {
        $missing = maintenance_schema_missing($pdo);
    } else {
        if ($option === '--run') {
            $missing = maintenance_schema_missing($pdo);
            if ($missing) {
                throw new DomainException('Required schema objects are missing: ' . implode(', ', $missing));
            }
        }
        define('BBL_EMAIL_NO_AUTO_DISPATCH', true);
        define('BBL_CONVERSATION_NO_AUTO_EXPIRE', true);
        // Configured site_url supplies the public origin and any installation subfolder.
        $_SERVER['DOCUMENT_ROOT'] = $project;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        require $project . '/includes/db.php';
        $missing = maintenance_schema_missing($pdo);
    }

    if ($missing) {
        throw new DomainException('Required schema objects are missing: ' . implode(', ', $missing));
    }
    echo "Required cumulative schema, appointment indexes and transactional table engines are present.\n";

    if ($option === '--migrate') {
        echo "Application migration completed; metadata backfills may have changed existing rows.\n";
    } elseif ($option === '--run') {
        require_once $project . '/includes/orders.php';
        order_expire_unpaid($pdo);
        $closed = message_lifecycle_expire_due($pdo);
        $emails = notification_email_dispatch($pdo, 50);
        echo "Eligible unpaid-order expiry check completed.\n";
        echo "Archived general enquiries: $closed. Conversation history retained.\n";
        echo 'Email processing: ' . json_encode($emails, JSON_UNESCAPED_SLASHES) . "\n";
        if (($emails['failed'] ?? 0) || ($emails['uncertain'] ?? 0) || ($emails['skipped'] ?? false)) {
            fwrite(STDERR, "Review email outbox errors before retrying; uncertain/processing outcomes require provider review.\n");
            $finished = true;
            exit(1);
        }
    }
    $finished = true;
    exit(0);
} catch (DomainException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $finished = true;
    exit(1);
} catch (Throwable $e) {
    // Exception text from a database driver or settings file may contain private values.
    fwrite(STDERR, "Maintenance failed. Check the configured database, PHP extensions and private PHP error log.\n");
    $finished = true;
    exit(1);
}
