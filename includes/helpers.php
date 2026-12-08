<?php
/*
 * Shared helper functions used on every page.
 */

// ---------- Session (started once, with safer cookie settings) ----------
if (session_status() === PHP_SESSION_NONE) {

    session_set_cookie_params([
        "lifetime" => 0,
        "path"     => "/",
        "secure"   => !empty($_SERVER["HTTPS"]),
        "httponly" => true,
        "samesite" => "Lax",
    ]);

    session_start();
}

// ---------- Base URL (works in a sub-folder like /beautifiedByLelo) ----------
if (!defined("BASE_URL")) {

    $root = str_replace("\\", "/", realpath(__DIR__ . "/.."));
    $docRoot = str_replace("\\", "/", realpath($_SERVER["DOCUMENT_ROOT"] ?? "") ?: "");
    $base = $docRoot !== "" ? str_replace($docRoot, "", $root) : "";

    define("BASE_URL", rtrim($base, "/"));
}

require_once __DIR__ . "/sa_time.php";

function url(string $path = ""): string
{
    return BASE_URL . "/" . ltrim($path, "/");
}

function redirect(string $path): void
{
    header("Location: " . (preg_match("#^https?://#", $path) ? $path : url($path)));
    exit;
}

// ---------- Output safety ----------
function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

function money($amount, int $precision = 0): string
{
    return "R " . number_format((float) $amount, $precision, ".", ",");
}

// ---------- CSRF protection for forms ----------
function csrf_token(): string
{
    if (empty($_SESSION["csrf"])) {
        $_SESSION["csrf"] = bin2hex(random_bytes(32));
    }
    return $_SESSION["csrf"];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_valid(): bool
{
    return isset($_POST["csrf"], $_SESSION["csrf"])
        && hash_equals($_SESSION["csrf"], $_POST["csrf"]);
}

/* Stops the request if a POST form did not include a valid token. */
function csrf_require(): void
{
    if ($_SERVER["REQUEST_METHOD"] === "POST" && !csrf_valid()) {
        http_response_code(400);
        die("Your session expired or the form was not valid. Please go back, refresh the page and try again.");
    }
}

// ---------- One-time messages shown after a redirect ----------
function flash(string $type, string $message): void
{
    $_SESSION["flash"][] = ["type" => $type, "message" => $message];
}

function flash_take(): array
{
    $all = $_SESSION["flash"] ?? [];
    unset($_SESSION["flash"]);
    return $all;
}

// ---------- Only allow redirects to pages inside this website ----------
function safe_next(?string $next, string $fallback = "index.php"): string
{
    $next = (string) $next;

    if ($next === "" || preg_match("#^(https?:)?//#i", $next) || strpos($next, "\\") !== false || strpos($next, "..") !== false) {
        return $fallback;
    }

    return ltrim($next, "/");
}

// ---------- Who is logged in ----------
function customer_id(): ?int
{
    return isset($_SESSION["user_id"]) ? (int) $_SESSION["user_id"] : null;
}

function admin_id(): ?int
{
    return isset($_SESSION["admin_id"]) ? (int) $_SESSION["admin_id"] : null;
}

/*
 * A browser can be signed in as a customer OR as an admin, never both.
 * (Both use the same session cookie, so if a customer is signed in and someone
 * signs in to the admin portal in another tab, the customer tab would become admin.)
 * The logins below refuse while the other kind of login is active; this line also
 * removes the admin login from any old session that somehow has both.
 */
if (isset($_SESSION["admin_id"], $_SESSION["user_id"])) {
    unset($_SESSION["admin_id"], $_SESSION["admin_name"]);
}
