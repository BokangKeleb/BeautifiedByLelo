<?php
/*
 * Keeps the database up to date automatically.
 *
 * Every time the site gets a new feature that needs a new table or
 * column, it is added here. The first request in each browser session
 * checks that everything exists and creates whatever is missing, so
 * nobody has to remember to run a migration file by hand.
 * (The files in /database are still there as a record of the changes.)
 *
 * The routine can be rerun, but some migrations backfill metadata or remove
 * duplicate reviews before adding a unique key. Back up and rehearse changes
 * on a private copy of the current database before production integration.
 */

function column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?"
    );
    $stmt->execute([$table, $column]);
    return (bool) $stmt->fetchColumn();
}

function index_exists(PDO $pdo, string $table, string $index): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?"
    );
    $stmt->execute([$table, $index]);
    return (bool) $stmt->fetchColumn();
}

function table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?"
    );
    $stmt->execute([$table]);
    return (bool) $stmt->fetchColumn();
}

function ensure_schema(PDO $pdo): void
{
    // Checked once per browser session, so normal page loads stay fast.
    if (!empty($_SESSION["schema_ok_v17_exchange_flow"])) {
        return;
    }

    try {

        // Phase 3: delivery fee and the PayFast notification log
        if (!column_exists($pdo, "orders", "delivery_fee")) {
            $pdo->exec("ALTER TABLE `orders` ADD COLUMN `delivery_fee` decimal(10,2) NOT NULL DEFAULT 0.00 AFTER `total_amount`");
        }

        if (!table_exists($pdo, "payment_notifications")) {
            $pdo->exec(
                "CREATE TABLE `payment_notifications` (
                  `id` int(11) NOT NULL AUTO_INCREMENT,
                  `order_id` int(11) DEFAULT NULL,
                  `payfast_payment_id` varchar(50) DEFAULT NULL,
                  `payment_status` varchar(30) DEFAULT NULL,
                  `amount_gross` decimal(10,2) DEFAULT NULL,
                  `result` varchar(60) NOT NULL,
                  `received_at` timestamp NOT NULL DEFAULT current_timestamp(),
                  PRIMARY KEY (`id`),
                  KEY `order_id` (`order_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
            );
        }

        // Phase 4: inspiration photo on custom requests, one review per customer per wig
        if (!column_exists($pdo, "custom_wig_requests", "inspiration_image")) {
            $pdo->exec("ALTER TABLE `custom_wig_requests` ADD COLUMN `inspiration_image` varchar(255) DEFAULT NULL AFTER `additional_requirements`");
        }

        if (!index_exists($pdo, "reviews", "one_review_per_customer_product")) {
            // Keep the newest review if someone already has two for the same wig.
            $pdo->exec(
                "DELETE r1 FROM reviews r1 JOIN reviews r2
                 ON r1.user_id = r2.user_id AND r1.product_id = r2.product_id AND r1.review_id < r2.review_id"
            );
            $pdo->exec("ALTER TABLE `reviews` ADD UNIQUE KEY `one_review_per_customer_product` (`user_id`, `product_id`)");
        }

        // Login security: failed-attempt log and password-reset links
        if (!table_exists($pdo, "login_attempts")) {
            $pdo->exec(
                "CREATE TABLE `login_attempts` (
                  `id` int(11) NOT NULL AUTO_INCREMENT,
                  `kind` varchar(20) NOT NULL,
                  `identifier` varchar(150) NOT NULL,
                  `ip` varchar(45) NOT NULL,
                  `attempted_at` timestamp NOT NULL DEFAULT current_timestamp(),
                  PRIMARY KEY (`id`),
                  KEY `lookup` (`kind`, `identifier`, `attempted_at`),
                  KEY `by_ip` (`kind`, `ip`, `attempted_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
            );
        }

        if (!table_exists($pdo, "password_resets")) {
            $pdo->exec(
                "CREATE TABLE `password_resets` (
                  `id` int(11) NOT NULL AUTO_INCREMENT,
                  `user_id` int(11) NOT NULL,
                  `token_hash` char(64) NOT NULL,
                  `expires_at` datetime NOT NULL,
                  `used_at` datetime DEFAULT NULL,
                  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                  PRIMARY KEY (`id`),
                  UNIQUE KEY `token_hash` (`token_hash`),
                  KEY `user_id` (`user_id`),
                  CONSTRAINT `password_resets_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
            );
        }

        // Admin "manage customers": a customer account can be disabled without deleting its orders
        if (!column_exists($pdo, "users", "is_active")) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `is_active` tinyint(1) NOT NULL DEFAULT 1");
        }

        // Appointments: the admin's message/reason shown to the customer
        if (!column_exists($pdo, "appointments", "admin_note")) {
            $pdo->exec("ALTER TABLE `appointments` ADD COLUMN `admin_note` text DEFAULT NULL");
        }

        // Serialize changes on a date, even before its first appointment exists.
        if (!table_exists($pdo, 'appointment_schedule_days')) {
            $pdo->exec('CREATE TABLE IF NOT EXISTS appointment_schedule_days (
                appointment_date DATE NOT NULL PRIMARY KEY
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
        }
        if (!index_exists($pdo, 'appointments', 'appointment_day_status')) {
            $pdo->exec('ALTER TABLE appointments ADD KEY appointment_day_status (appointment_date, status)');
        }
        // Past appointments expire automatically; remember what they were (Pending or Confirmed).
        if (!column_exists($pdo, "appointments", "expired_from")) {
            $pdo->exec("ALTER TABLE `appointments` ADD COLUMN `expired_from` varchar(20) DEFAULT NULL");
        }

        // Promotions: what a promotion applies to (all wigs, one category, or selected wigs)
        if (!column_exists($pdo, "promotions", "applies_to")) {
            $pdo->exec("ALTER TABLE `promotions` ADD COLUMN `applies_to` varchar(20) NOT NULL DEFAULT 'Selected', ADD COLUMN `category_id` int(11) DEFAULT NULL");
        }

        // Messages sent through the Contact page
        if (!table_exists($pdo, "contact_messages")) {
            $pdo->exec(
                "CREATE TABLE `contact_messages` (
                  `id` int(11) NOT NULL AUTO_INCREMENT,
                  `name` varchar(100) NOT NULL,
                  `email` varchar(150) NOT NULL,
                  `phone` varchar(20) DEFAULT NULL,
                  `subject` varchar(150) NOT NULL,
                  `message` text NOT NULL,
                  `is_read` tinyint(1) NOT NULL DEFAULT 0,
                  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                  PRIMARY KEY (`id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
            );
        }

        // Exchange requests with condition, wanted item and photos
        foreach ([
            "desired_exchange" => "varchar(500) DEFAULT NULL AFTER `condition_status`",
            "image_1"          => "varchar(255) DEFAULT NULL AFTER `desired_exchange`",
            "image_2"          => "varchar(255) DEFAULT NULL AFTER `image_1`",
        ] as $col => $def) {
            if (!column_exists($pdo, "exchange_requests", $col)) {
                $pdo->exec("ALTER TABLE `exchange_requests` ADD COLUMN `$col` $def");
            }
        }

        // Gallery pictures and category pictures
        if (!table_exists($pdo, "gallery_images")) {
            $pdo->exec(
                "CREATE TABLE `gallery_images` (
                  `gallery_id` int(11) NOT NULL AUTO_INCREMENT,
                  `image_filename` varchar(255) NOT NULL,
                  `caption` varchar(255) DEFAULT NULL,
                  `display_location` enum('gallery','homepage_campaign') NOT NULL DEFAULT 'gallery',
                  `is_active` tinyint(1) NOT NULL DEFAULT 0,
                  `display_order` int(10) unsigned NOT NULL DEFAULT 0,
                  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp(),
                  PRIMARY KEY (`gallery_id`),
                  KEY `gallery_display` (`is_active`, `display_order`, `gallery_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
            );
        }

        if (!column_exists($pdo, "categories", "image_filename")) {
            $pdo->exec("ALTER TABLE `categories` ADD COLUMN `image_filename` varchar(255) DEFAULT NULL");
        }

        // The Courier Guy delivery quote that was chosen for an order
        if (!table_exists($pdo, "order_delivery_quotes")) {
            $pdo->exec(
                "CREATE TABLE `order_delivery_quotes` (
                  `order_id` int(11) NOT NULL,
                  `carrier` varchar(80) NOT NULL,
                  `environment` varchar(20) NOT NULL DEFAULT 'sandbox',
                  `service_id` varchar(100) DEFAULT NULL,
                  `service_code` varchar(100) DEFAULT NULL,
                  `service_name` varchar(150) NOT NULL,
                  `quoted_amount` decimal(10,2) NOT NULL,
                  `declared_value` decimal(10,2) NOT NULL DEFAULT 0.00,
                  `delivery_address_json` text DEFAULT NULL,
                  `parcels_json` text DEFAULT NULL,
                  `estimated_window_json` text DEFAULT NULL,
                  `quoted_at` datetime NOT NULL DEFAULT current_timestamp(),
                  PRIMARY KEY (`order_id`),
                  CONSTRAINT `order_delivery_quotes_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`order_id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
            );
        }


        // Admin replies to contact messages (sent by email and kept on the message)
        if (!column_exists($pdo, "contact_messages", "reply_text")) {
            $pdo->exec("ALTER TABLE `contact_messages` ADD COLUMN `reply_text` text DEFAULT NULL");
        }
        if (!column_exists($pdo, "contact_messages", "replied_at")) {
            $pdo->exec("ALTER TABLE `contact_messages` ADD COLUMN `replied_at` datetime DEFAULT NULL");
        }

        // The customer confirmed their delivery address was correct (and accepted responsibility)
        if (!column_exists($pdo, "orders", "address_confirmed_at")) {
            $pdo->exec("ALTER TABLE `orders` ADD COLUMN `address_confirmed_at` datetime DEFAULT NULL");
        }

        // The customer accepted the exchange conditions
        if (!column_exists($pdo, "exchange_requests", "terms_accepted_at")) {
            $pdo->exec("ALTER TABLE `exchange_requests` ADD COLUMN `terms_accepted_at` datetime DEFAULT NULL");
        }

        // ---- v8 (Phase 5.4) ----

        // Email verification: customers must confirm their address before they can log in
        if (!column_exists($pdo, "users", "email_verified_at")) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `email_verified_at` datetime DEFAULT NULL");
            // Everyone who already has an account counts as verified, so nobody is locked out.
            $pdo->exec("UPDATE `users` SET `email_verified_at` = NOW() WHERE `email_verified_at` IS NULL");
        }
        if (!table_exists($pdo, "email_verifications")) {
            $pdo->exec(
                "CREATE TABLE `email_verifications` (
                  `id` int(11) NOT NULL AUTO_INCREMENT,
                  `user_id` int(11) NOT NULL,
                  `token_hash` char(64) NOT NULL,
                  `expires_at` datetime NOT NULL,
                  `used_at` datetime DEFAULT NULL,
                  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                  PRIMARY KEY (`id`),
                  UNIQUE KEY `token_hash` (`token_hash`),
                  KEY `user_id` (`user_id`),
                  CONSTRAINT `email_verifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
            );
        }

        // Disabling an account records the reason, which the customer is told
        if (!column_exists($pdo, "users", "disabled_reason")) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `disabled_reason` varchar(300) DEFAULT NULL, ADD COLUMN `disabled_at` datetime DEFAULT NULL");
        }

        // Reviews are left from a paid order
        if (!column_exists($pdo, "reviews", "order_id")) {
            $pdo->exec("ALTER TABLE `reviews` ADD COLUMN `order_id` int(11) DEFAULT NULL");
        }

        // Several pictures per custom wig request
        if (!table_exists($pdo, "custom_request_images")) {
            $pdo->exec(
                "CREATE TABLE `custom_request_images` (
                  `image_id` int(11) NOT NULL AUTO_INCREMENT,
                  `request_id` int(11) NOT NULL,
                  `filename` varchar(255) NOT NULL,
                  PRIMARY KEY (`image_id`),
                  KEY `request_id` (`request_id`),
                  CONSTRAINT `custom_request_images_ibfk_1` FOREIGN KEY (`request_id`) REFERENCES `custom_wig_requests` (`request_id`) ON DELETE CASCADE ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
            );
        }

        // Extra photos per product (for example the wig worn, from other angles)
        if (!table_exists($pdo, "product_images")) {
            $pdo->exec(
                "CREATE TABLE `product_images` (
                  `image_id` int(11) NOT NULL AUTO_INCREMENT,
                  `product_id` int(11) NOT NULL,
                  `filename` varchar(255) NOT NULL,
                  `caption` varchar(120) DEFAULT NULL,
                  `sort_order` int(11) NOT NULL DEFAULT 0,
                  PRIMARY KEY (`image_id`),
                  KEY `product_id` (`product_id`),
                  CONSTRAINT `product_images_ibfk_1` FOREIGN KEY (`product_id`) REFERENCES `products` (`product_id`) ON DELETE CASCADE ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
            );
        }

        // Custom wig: the admin's message with the quote, and a cart line that points back to the request
        if (!column_exists($pdo, "custom_wig_requests", "admin_message")) {
            $pdo->exec("ALTER TABLE `custom_wig_requests` ADD COLUMN `admin_message` text DEFAULT NULL, ADD COLUMN `quoted_at` datetime DEFAULT NULL");
        }
        if (!column_exists($pdo, "cart_items", "custom_request_id")) {
            $pdo->exec("ALTER TABLE `cart_items` ADD COLUMN `custom_request_id` int(11) DEFAULT NULL");
        }
        if (!column_exists($pdo, "order_items", "custom_request_id")) {
            $pdo->exec("ALTER TABLE `order_items` ADD COLUMN `custom_request_id` int(11) DEFAULT NULL");
        }

        // v9: the customer came back from PayFast, so the order must never ask for payment again
        if (!column_exists($pdo, "orders", "payment_submitted_at")) {
            $pdo->exec("ALTER TABLE `orders` ADD COLUMN `payment_submitted_at` datetime DEFAULT NULL");
        }

        // Durable notification emails and authenticated contact-message links.
        require_once __DIR__ . '/email_notifications.php';
        require_once __DIR__ . '/messages.php';
        notification_email_schema($pdo);
        message_email_schema($pdo);
        require_once __DIR__ . "/order_payments.php";
        order_payment_schema($pdo);

        // v15: collection orders get their own steps (Ready for Collection -> Collected),
        // and the moment an order is finished is recorded for the 7-day exchange window.
        if (!column_exists($pdo, "orders", "completed_at")) {
            $pdo->exec("ALTER TABLE `orders` ADD COLUMN `completed_at` datetime DEFAULT NULL");
            $pdo->exec("UPDATE orders SET status = 'Ready for Collection' WHERE delivery_method = 'Collection' AND status = 'Ready for Delivery'");
            $pdo->exec("UPDATE orders SET status = 'Collected' WHERE delivery_method = 'Collection' AND status = 'Delivered'");
            // Best known finish time: when the customer was told it was delivered/collected, otherwise the order date.
            $pdo->exec("UPDATE orders o SET o.completed_at = COALESCE(
                    (SELECT MAX(n.sent_date) FROM notifications n
                      WHERE n.user_id = o.user_id AND (n.message LIKE CONCAT('Order #', o.order_id, ' was delivered%')
                                                    OR n.message LIKE CONCAT('Order #', o.order_id, ' was collected%'))),
                    o.order_date)
                WHERE o.status IN ('Delivered', 'Collected') AND o.completed_at IS NULL");
        }

        // v15: admin alerts for new activity, kept until the admin acknowledges them.
        require_once __DIR__ . "/admin_alerts.php";
        admin_alerts_schema($pdo);

        // v16: courier waybill entered by the admin when an order is marked Shipped.
        if (!column_exists($pdo, "orders", "tracking_number")) {
            $pdo->exec("ALTER TABLE `orders` ADD COLUMN `courier_name` varchar(60) DEFAULT NULL, ADD COLUMN `tracking_number` varchar(40) DEFAULT NULL, ADD COLUMN `shipped_at` datetime DEFAULT NULL");
        }

        // v17: exchange steps after approval (return, received, replacement, completed).
        require_once __DIR__ . "/exchanges.php";
        exchange_schema($pdo);

        $_SESSION["schema_ok_v17_exchange_flow"] = true;

    } catch (Throwable $e) {
        // Do not stop the site: log it, and try again on the next visit.
        error_log("Schema update failed: " . $e->getMessage());
    }
}
