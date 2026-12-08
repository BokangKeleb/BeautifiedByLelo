<?php
/*
 * PayFast helpers.
 *
 *   payfast_config()        settings from config.php / config.local.php
 *   payfast_process_url()   where the customer's browser is sent to pay
 *   payfast_signature()     MD5 signature PayFast uses to check the data
 *   payfast_site_url()      public address of this site
 *   payfast_verify_itn()    the four security checks on a payment notification
 *
 * Official docs: https://developers.payfast.co.za/docs
 */

require_once __DIR__ . "/helpers.php";

function payfast_config(): array
{
    static $cfg = null;

    if ($cfg === null) {
        $all = require __DIR__ . "/config.php";
        $cfg = $all["payfast"];
        $cfg["delivery_fee"] = (float) ($all["delivery_fee"] ?? 0);
    }

    return $cfg;
}

function payfast_process_url(): string
{
    return payfast_config()["mode"] === "live"
        ? "https://www.payfast.co.za/eng/process"
        : "https://sandbox.payfast.co.za/eng/process";
}

function payfast_validate_url(): string
{
    return payfast_config()["mode"] === "live"
        ? "https://www.payfast.co.za/eng/query/validate"
        : "https://sandbox.payfast.co.za/eng/query/validate";
}

/* Public address of the site: the config value, or worked out from the request. */
function payfast_site_url(): string
{
    $cfg = payfast_config();

    if (!empty($cfg["site_url"])) {
        return rtrim($cfg["site_url"], "/") . BASE_URL;
    }

    $https = !empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off";
    return ($https ? "https://" : "http://") . ($_SERVER["HTTP_HOST"] ?? "localhost") . BASE_URL;
}

/*
 * Signature = MD5 of "name=value&name=value..." in the order the fields
 * are sent, values URL-encoded, empty values left out, and the
 * passphrase added at the end when one is set.
 */
function payfast_signature(array $data, string $passphrase = "", bool $keepEmpty = false): string
{
    $parts = [];

    foreach ($data as $key => $value) {
        if ($key === "signature") {
            continue;
        }
        /*
         * The checkout form leaves empty fields out. PayFast's notification (ITN)
         * signature, however, INCLUDES empty fields (custom_str1= and so on), and
         * it must not be trimmed, so the notification check passes $keepEmpty = true.
         */
        $value = $keepEmpty ? stripslashes((string) $value) : trim((string) $value);
        if ($keepEmpty || $value !== "") {
            $parts[] = $key . "=" . urlencode($value);
        }
    }

    $string = implode("&", $parts);

    if ($passphrase !== "") {
        $string .= "&passphrase=" . urlencode(trim($passphrase));
    }

    return md5($string);
}

/* Fields (in PayFast's required order) that the pay page posts to PayFast. */
function payfast_checkout_fields(array $order, array $customer): array
{
    $cfg = payfast_config();
    $base = payfast_site_url();
    $id = (int) $order["order_id"];

    $fields = [
        "merchant_id"   => $cfg["merchant_id"],
        "merchant_key"  => $cfg["merchant_key"],
        "return_url"    => $base . "/order-success.php?order=" . $id,
        "cancel_url"    => $base . "/order-cancelled.php?order=" . $id,
        "notify_url"    => $base . "/payfast_notify.php",
        "name_first"    => $customer["first_name"],
        "name_last"     => $customer["last_name"],
        "email_address" => $customer["email"],
        "m_payment_id"  => (string) $id,
        "amount"        => number_format((float) $order["total_amount"], 2, ".", ""),
        "item_name"     => "Beautified by Lelo order #" . $id,
    ];

    $fields["signature"] = payfast_signature($fields, $cfg["passphrase"]);

    return $fields;
}

/* Is this IP address one of PayFast's servers? */
function payfast_valid_source(string $ip): bool
{
    $hosts = ["www.payfast.co.za", "sandbox.payfast.co.za", "w1w.payfast.co.za", "w2w.payfast.co.za"];

    foreach ($hosts as $host) {
        $ips = gethostbynamel($host);
        if ($ips && in_array($ip, $ips, true)) {
            return true;
        }
    }

    return false;
}

/* Ask PayFast to confirm it really sent this notification. */
function payfast_server_confirms(array $post): bool
{
    $pairs = [];
    foreach ($post as $k => $v) {
        if ($k !== "signature") {
            $pairs[] = $k . "=" . urlencode(stripslashes((string) $v));
        }
    }
    $body = implode("&", $pairs);

    $ch = curl_init(payfast_validate_url());
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $reply = curl_exec($ch);
    curl_close($ch);

    return is_string($reply) && trim($reply) === "VALID";
}

/*
 * The checks PayFast tells merchants to make on every notification.
 * Returns "" when everything is fine, otherwise a short reason.
 * $expectedAmount is the order total stored in OUR database.
 */
function payfast_verify_itn_authenticity(array $post, string $remoteIp, ?callable $sourceVerifier = null, ?callable $serverVerifier = null): string
{
    $cfg = payfast_config();
    $sent = $post['signature'] ?? '';
    $ok = hash_equals(payfast_signature($post, $cfg['passphrase'], true), (string)$sent)
       || hash_equals(payfast_signature($post, $cfg['passphrase'], false), (string)$sent);
    if (!$ok) { return 'bad signature'; }
    if (!hash_equals((string)$cfg['merchant_id'], (string)($post['merchant_id'] ?? ''))) { return 'wrong merchant'; }
    if (empty($post['pf_payment_id'])) { return 'missing payment reference'; }
    if (!is_numeric($post['amount_gross'] ?? null) || !is_finite((float)$post['amount_gross']) || (float)$post['amount_gross'] < 0) { return 'invalid amount'; }
    if ($cfg['verify_remote']) {
        if (!(($sourceVerifier ?? 'payfast_valid_source')($remoteIp))) { return 'unknown source'; }
        if (!(($serverVerifier ?? 'payfast_server_confirms')($post))) { return 'server did not confirm'; }
    }
    return '';
}

function payfast_verify_itn(array $post, float $expectedAmount, string $remoteIp, ?callable $sourceVerifier = null, ?callable $serverVerifier = null): string
{
    $problem=payfast_verify_itn_authenticity($post,$remoteIp,$sourceVerifier,$serverVerifier);
    if ($problem!=='') { return $problem; }
    return abs((float)$post['amount_gross']-$expectedAmount)>0.01 ? 'amount mismatch' : '';
}
