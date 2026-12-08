<?php
/* Shared search handling. No database changes or external search service needed. */

function product_search_query($value): string
{
    // Ignore malformed query arrays, invalid UTF-8 and control characters.
    if (!is_string($value)) {
        return "";
    }
    $value = preg_replace('/[\p{Z}\p{C}\s]+/u', ' ', $value);
    if ($value === null) {
        return "";
    }
    // Match the input's maxlength without requiring PHP's mbstring extension.
    preg_match('/^.{0,120}/us', trim($value), $match);
    return trim($match[0] ?? "");
}

function product_search_conditions(string $query): array
{
    $where = [];
    $params = [];
    if ($query === "") {
        return [$where, $params];
    }

    // Every word must match, but words can appear in different product fields.
    // All values are PDO parameters. Escape LIKE wildcards so 100% and _ are literal.
    foreach (explode(" ", $query) as $word) {
        $pattern = "%" . strtr($word, ["!" => "!!", "%" => "!%", "_" => "!_"]) . "%";
        $where[] = "(p.name LIKE ? ESCAPE '!' OR p.description LIKE ? ESCAPE '!'
                     OR p.hair_type LIKE ? ESCAPE '!' OR p.texture LIKE ? ESCAPE '!'
                     OR p.colour LIKE ? ESCAPE '!'
                     OR EXISTS (SELECT 1 FROM categories sc
                                WHERE sc.category_id = p.category_id AND sc.name LIKE ? ESCAPE '!'))";
        array_push($params, ...array_fill(0, 6, $pattern));
    }
    return [$where, $params];
}
