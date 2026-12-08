<?php
/*
 * South African time (UTC+2, no daylight saving) for everything people see.
 *
 * The database server may run on another clock (often UTC on shared hosting).
 * Times written by MySQL (NOW(), CURRENT_TIMESTAMP) are in the database's own
 * clock, so they are converted here before they are shown or compared with
 * "today" in South Africa.
 */

const BBL_TIMEZONE = 'Africa/Johannesburg';

// PHP's own date functions (date(), "today", appointment dates) also use South African time.
date_default_timezone_set(BBL_TIMEZONE);

function sa_zone(): DateTimeZone
{
    static $zone = null;
    return $zone ??= new DateTimeZone(BBL_TIMEZONE);
}

function sa_now(): DateTimeImmutable
{
    return new DateTimeImmutable('now', sa_zone());
}

/* Today's date in South Africa, as Y-m-d. */
function sa_today(): string
{
    return sa_now()->format('Y-m-d');
}

/* How far the database clock is ahead of UTC, in seconds (asked once per request). */
function db_utc_offset_seconds(): int
{
    static $offset = null;
    if ($offset !== null) {
        return $offset;
    }
    global $pdo;
    try {
        $seconds = $pdo instanceof PDO ? (int) $pdo->query('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())')->fetchColumn() : 0;
    } catch (Throwable $e) {
        $seconds = 0;
    }
    return $offset = (int) (round($seconds / 900) * 900); // whole quarter hours
}

/* A date-time written by the database, as a South African DateTimeImmutable. */
function sa_from_db(?string $value): ?DateTimeImmutable
{
    if ($value === null || trim($value) === '' || str_starts_with($value, '0000-00-00')) {
        return null;
    }
    try {
        $utc = new DateTimeImmutable($value, new DateTimeZone('UTC'));
    } catch (Throwable $e) {
        return null;
    }
    return $utc->modify(-db_utc_offset_seconds() . ' seconds')->setTimezone(sa_zone());
}

/* Format a database date-time in South African time, e.g. "14 Nov 2026, 16:39". */
function sa_format(?string $value, string $format = 'j M Y, H:i', string $empty = ''): string
{
    $dt = sa_from_db($value);
    return $dt ? $dt->format($format) : $empty;
}

/* A South African moment written as the database's own clock, for SQL comparisons. */
function sa_to_db(DateTimeImmutable $moment): string
{
    return $moment->setTimezone(new DateTimeZone('UTC'))->modify(db_utc_offset_seconds() . ' seconds')->format('Y-m-d H:i:s');
}
