<?php
/*
 * Beautified by Lelo - public-safe default settings.
 *
 * This file intentionally contains no live credentials, private addresses,
 * customer data, or payment/courier API keys. Copy
 * config.local.example.php to config.local.php and configure that ignored
 * local file for your own development or deployment environment.
 */

$config = [
    // Database credentials must be supplied in config.local.php.
    "db_host"  => "localhost",
    "db_name"  => "your_database",
    "db_user"  => "your_database_user",
    "db_pass"  => "",
    "site_name" => "Beautified by Lelo",
    "debug"    => false,

    // Public business contact details are configured locally.
    "contact_email"     => "",
    "contact_instagram" => "",
    "contact_whatsapp"  => "",
    "contact_phone"     => "",
    "contact_address"   => "",
    "contact_hours"     => "",

    // Log mail locally by default. Configure SMTP in config.local.php.
    "mail_mode" => "log",
    "mail_from" => "",
    "smtp" => [
        "host"   => "localhost",
        "port"   => 587,
        "secure" => "tls",
        "user"   => "",
        "pass"   => "",
    ],

    // Appointments.
    "appointment_days"  => [1, 2, 3, 4, 5, 6],
    "appointment_slots" => ["09:00", "10:00", "11:00", "12:00", "13:00", "14:00", "15:00", "16:00"],
    "appointment_minutes" => 60,

    // Fallback delivery fee. Set the business amount in config.local.php.
    "delivery_fee" => 99.00,

    // Courier quotations stay disabled until configured with a private API key.
    "shiplogic" => [
        "enabled"     => false,
        "api_key"     => "",
        "environment" => "sandbox",
        "api_url"     => "https://api.shiplogic.com/v2/rates",
        "collection"  => [
            "company"        => "Beautified by Lelo",
            "street_address" => "",
            "local_area"     => "",
            "city"           => "",
            "zone"            => "",
            "code"            => "",
        ],
        "parcel"      => ["length" => 42.5, "width" => 38.5, "height" => 5.5, "weight" => 3.0],
        "quote_ttl_seconds" => 600,
    ],

    // PayFast is sandbox-only by default. Supply merchant details privately.
    "payfast" => [
        "mode"         => "sandbox",
        "merchant_id"  => "YOUR_SANDBOX_MERCHANT_ID",
        "merchant_key" => "YOUR_SANDBOX_MERCHANT_KEY",
        "passphrase"   => "",
        "site_url"     => "http://localhost",
        "verify_remote" => true,
    ],
];

// Private local settings override these safe defaults.
$localConfigPath = __DIR__ . "/config.local.php";
if (is_file($localConfigPath)) {
    $local = require $localConfigPath;
    if (is_array($local)) {
        if (isset($local["payfast"]) && is_array($local["payfast"])) {
            $local["payfast"] = array_merge($config["payfast"], $local["payfast"]);
        }
        foreach (["shiplogic", "smtp"] as $group) {
            if (isset($local[$group]) && is_array($local[$group])) {
                $merged = array_merge($config[$group], $local[$group]);
                foreach ($config[$group] as $key => $value) {
                    if (is_array($value) && isset($local[$group][$key]) && is_array($local[$group][$key])) {
                        $merged[$key] = array_merge($value, $local[$group][$key]);
                    }
                }
                $local[$group] = $merged;
            }
        }
        $config = array_merge($config, $local);
    }
}

return $config;
