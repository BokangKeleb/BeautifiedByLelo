<?php
/*
 * Promotion display pieces, shared by every page (one look everywhere):
 *
 *   promo_featured()        the promotion to feature (the one ending soonest)
 *   promo_headline()        "20% off Lace Front wigs" – the exact benefit, in plain words
 *   promo_end_iso()         when it ends (23:59:59 South African time on the end date)
 *   promo_countdown_html()  a live countdown (js/promos.js keeps it ticking)
 *   promo_announcement_bar()  the slim bar above the header on every page
 *   promo_hero_banner()     the large banner on the homepage and the "On sale" shop page
 *   promo_exit_offer()      the polite "before you go" overlay (desktop only, once per visit)
 */

require_once __DIR__ . "/promotions.php";

function promo_featured(PDO $pdo): ?array
{
    $all = active_promotions($pdo);
    if (!$all) {
        return null;
    }
    usort($all, fn($a, $b) => strcmp($a["end_date"], $b["end_date"]) ?: ((float) $b["discount_value"] <=> (float) $a["discount_value"]));
    return $all[0];
}

function promo_headline(PDO $pdo, array $p): string
{
    $amount = $p["discount_type"] === "Percentage"
        ? rtrim(rtrim(number_format((float) $p["discount_value"], 2), "0"), ".") . "% off"
        : "R " . number_format((float) $p["discount_value"], 0, ".", ",") . " off";

    if ($p["applies_to"] === "All") {
        return $amount . " all wigs";
    }
    if ($p["applies_to"] === "Category") {
        $stmt = $pdo->prepare("SELECT name FROM categories WHERE category_id = ?");
        $stmt->execute([(int) $p["category_id"]]);
        $cat = $stmt->fetchColumn();
        return $amount . ($cat ? " " . $cat . " wigs" : " selected wigs");
    }
    return $amount . " selected wigs";
}

/* Where "Shop the sale" goes. */
function promo_link(array $p): string
{
    return $p["applies_to"] === "Category"
        ? url("products.php?sale=1&category=" . (int) $p["category_id"])
        : url("products.php?sale=1");
}

function promo_end_iso(array $p): string
{
    return date("Y-m-d", strtotime($p["end_date"])) . "T23:59:59+02:00";
}

/* Text fallback for the countdown, worked out on the server (JS then makes it tick). */
function promo_time_left_text(array $p): string
{
    $left = strtotime(promo_end_iso($p)) - time();
    if ($left <= 0) {
        return "ends today";
    }
    $d = intdiv($left, 86400);
    $h = intdiv($left % 86400, 3600);
    $m = intdiv($left % 3600, 60);
    return "ends in " . ($d > 0 ? $d . "d " : "") . $h . "h " . str_pad((string) $m, 2, "0", STR_PAD_LEFT) . "m";
}

/* Compact "ends in 2d 4h 05m" (inline) or boxed DD:HH:MM:SS (big) countdown. */
function promo_countdown_html(array $p, bool $boxes = false): string
{
    $end = e(promo_end_iso($p));
    if (!$boxes) {
        return '<span class="promo-countdown" data-promo-end="' . $end . '">' . e(promo_time_left_text($p)) . '</span>';
    }
    $box = fn($k, $label) => '<span class="promo-cd-box"><strong data-part="' . $k . '">00</strong><small>' . $label . '</small></span>';
    return '<span class="promo-countdown promo-countdown-boxes" data-promo-end="' . $end . '" aria-label="' . e(promo_time_left_text($p)) . '">'
        . $box("d", "days") . $box("h", "hrs") . $box("m", "min") . $box("s", "sec") . '</span>';
}

function promo_announcement_bar(PDO $pdo): string
{
    $p = promo_featured($pdo);
    if (!$p) {
        return "";
    }
    $more = count(active_promotions($pdo)) - 1;
    ob_start(); ?>
    <div class="promo-bar" data-promo-id="<?= (int) $p["promotion_id"] ?>" role="region" aria-label="Current sale">
        <div class="promo-bar-inner">
            <span class="promo-tag"><?= e(promo_badge($p)) ?></span>
            <span class="promo-bar-text"><strong><?= e(promo_headline($pdo, $p)) ?></strong><span class="promo-bar-sep" aria-hidden="true"> · </span><?= promo_countdown_html($p) ?><?php if ($more > 0): ?><span class="promo-bar-more"> · +<?= $more ?> more offer<?= $more === 1 ? "" : "s" ?></span><?php endif; ?></span>
            <a class="promo-bar-link" href="<?= e(promo_link($p)) ?>">Shop the sale <span aria-hidden="true">&rarr;</span></a>
            <button type="button" class="promo-bar-close" aria-label="Hide this offer">&times;</button>
        </div>
    </div>
    <?php return ob_get_clean();
}

function promo_hero_banner(PDO $pdo, ?array $p = null): string
{
    $p = $p ?? promo_featured($pdo);
    if (!$p) {
        return "";
    }
    ob_start(); ?>
    <section class="promo-hero" aria-label="<?= e($p["name"]) ?>">
        <div class="promo-hero-amount" aria-hidden="true"><?= e(promo_badge($p)) ?></div>
        <div class="promo-hero-text">
            <p class="promo-hero-kicker"><span></span>Limited time · <?= e($p["name"]) ?></p>
            <h2><?= e(promo_headline($pdo, $p)) ?></h2>
            <?php if ($p["description"]): ?><p class="promo-hero-desc"><?= e($p["description"]) ?></p><?php endif; ?>
            <p class="promo-hero-ends">Ends <?= e(date("l j F", strtotime($p["end_date"]))) ?> at midnight</p>
        </div>
        <div class="promo-hero-side">
            <?= promo_countdown_html($p, true) ?>
            <a class="promo-hero-cta" href="<?= e(promo_link($p)) ?>">Shop the sale <span aria-hidden="true">&rarr;</span></a>
        </div>
    </section>
    <?php return ob_get_clean();
}

function promo_exit_offer(PDO $pdo): string
{
    $p = promo_featured($pdo);
    if (!$p) {
        return "";
    }
    ob_start(); ?>
    <div class="promo-exit" id="promo-exit" data-promo-id="<?= (int) $p["promotion_id"] ?>" hidden>
        <div class="promo-exit-backdrop" data-close></div>
        <div class="promo-exit-panel" role="dialog" aria-modal="true" aria-labelledby="promo-exit-title">
            <button type="button" class="promo-exit-close" data-close aria-label="Close">&times;</button>
            <span class="promo-tag promo-tag-lg"><?= e(promo_badge($p)) ?></span>
            <h2 id="promo-exit-title">Before you go</h2>
            <p class="promo-exit-headline"><?= e(promo_headline($pdo, $p)) ?></p>
            <p class="promo-exit-sub"><?= e($p["name"]) ?> · <?= promo_countdown_html($p) ?></p>
            <div class="promo-exit-actions">
                <a class="promo-hero-cta" href="<?= e(promo_link($p)) ?>">Shop the sale <span aria-hidden="true">&rarr;</span></a>
                <button type="button" class="promo-exit-no" data-close>No thanks</button>
            </div>
        </div>
    </div>
    <?php return ob_get_clean();
}
