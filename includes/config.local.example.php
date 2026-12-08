<?php
/*
 * LIVE-HOST SETTINGS.
 * Copy this file to config.local.php (same folder) and fill in your own values.
 * config.local.php is private: it is blocked from the web and must never be shared.
 */
return [
    // Database - copy these from cPanel -> MySQL Databases
    "db_host" => "localhost",
    "db_name" => "your_database",
    "db_user" => "your_user",
    "db_pass" => "your_password",

    // Public business contact information (use only details approved for publication).
    "contact_email"     => "contact@example.com",
    "contact_instagram" => "https://www.instagram.com/your-account",
    "contact_whatsapp"  => "YOUR_WHATSAPP_NUMBER",
    "contact_phone"     => "YOUR_PUBLIC_PHONE_NUMBER",
    "contact_address"   => "", // Leave blank for appointment-only/private locations.
    "contact_hours"     => "YOUR_BUSINESS_HOURS",

    // Emails (appointment updates, password resets, contact form)
    // "smtp" is the most reliable on a live host: it logs in to a mailbox you create in cPanel -> Email Accounts.
    "mail_mode" => "smtp",
    "mail_from" => "no-reply@yourdomain.co.za",   // must be an address on YOUR domain
    "smtp" => [
        "host"   => "mail.yourdomain.co.za",
        "port"   => 465,                        // 465 with "ssl", or 587 with "tls"
        "secure" => "ssl",
        "user"   => "no-reply@yourdomain.co.za",   // the FULL email address
        "pass"   => "THE_MAILBOX_PASSWORD",
    ],
    // If an email does not arrive, read storage/mail-errors.log on the server.

    // R250 fallback only when quotations are disabled or the courier API fails temporarily; collection is free.
    "delivery_fee" => 250.00,

    // PayFast - sandbox account: https://sandbox.payfast.co.za -> Settings
    "payfast" => [
        "mode"         => "sandbox",            // change to "live" only when Lelo has a real, verified PayFast account
        "merchant_id"  => "YOUR_SANDBOX_MERCHANT_ID",
        "merchant_key" => "YOUR_SANDBOX_MERCHANT_KEY",
        "passphrase"   => "YOUR_PASSPHRASE",    // must match the passphrase saved in PayFast (leave "" if none is set)
        // PUBLIC address of the site, https, no trailing slash. PayFast's servers must reach it.
        "site_url"     => "https://yourdomain.co.za",
    ],

    // The Courier Guy quotations. Keep disabled until reviewed private host integration.
    // Charge the returned courier price exactly, including cents. Configuration/address/no-service errors block delivery.
    "shiplogic" => [
        "enabled"     => false,                 // true = customers see live courier prices at checkout
        "api_key"     => "YOUR_SHIPLOGIC_API_KEY",   // sandbox key while testing, production key when live
        "environment" => "sandbox",             // selects the default rates endpoint; use matching credentials
        // production: https://api.portal.thecourierguy.co.za/v2/rates
        // sandbox: https://api.shiplogic.com/v2/rates
        // An explicit "api_url" setting can override the default rates endpoint.
        "origin_id"   => "main",
        "collection"  => [
            "street_address" => "YOUR PRIVATE PICKUP STREET ADDRESS",
            "local_area"     => "YOUR PICKUP SUBURB",
            "city"           => "YOUR PICKUP CITY",
            "zone"           => "YOUR PICKUP PROVINCE",
            "code"           => "YOUR PICKUP POSTAL CODE",
        ],
        // User-authorized quotation estimates, not physically measured parcel weights.
        // Default for unknown styles: one wig per medium; two per large; split larger orders.
        // Reported conditional limits are medium up to two short/straight wigs and large up to six,
        // depending on style/length/curls/mix. They do not change this conservative quote policy.
        "packing" => [
            "mode" => "combined",
            "large_capacity" => 2,
            "medium" => ["length" => 27, "width" => 8, "height" => 21, "weight_kg" => 1.0],
            "large" => ["length" => 30, "width" => 10, "height" => 25, "weights_kg" => [2 => 1.5]],
            "weight_basis" => "user_authorized_general_estimates",
            "capacity_basis" => "conservative_planning_assumption",
            "dimensions_basis" => "supplied_bag_sizes_assumed_for_quotes",
            "estimates_authorized_on" => "2026-11-13",
            "weights_are_measured" => false,
            "capacity_proven" => false,
            "outer_packaging_confirmed" => false,
            "reported_conditional_upper_limits" => ["medium" => 2, "large" => 6],
            "reported_capacity_conditions" => [
                "medium" => "Two only when straight or not very long; no automatic style packing rule.",
                "large" => "Up to six depending on length, straight/mixed styles and curls; not universal.",
            ],
        ],
        "preparation" => [
            "minimum_days" => 3,
            "maximum_days" => 5,
            "day_basis" => "calendar",
        ],
        // Standard delivery guidance; faster services may also be offered when returned by the courier.
        "standard_delivery" => [
            "minimum_days" => 3,
            "maximum_days" => 5,
            "day_basis" => "calendar",
        ],
    ],
];
