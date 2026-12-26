<?php

/**
 * How dates and times are written (fork). Screens follow the signed-in user's choice (Account), documents and messages
 * sent to others always use the standard: DD.MM.YYYY and the 24 hour clock. Only for display - what is stored and sent
 * to the server stays in machine formats. The browser's half is static-assets/js/dates.js
 */
class DateFormat
{
    /** Choice => [PHP date, PHP date without the year] */
    public const DATES = [
        "DD.MM.YYYY" => ["d.m.Y", "d.m."],
        "DD/MM/YYYY" => ["d/m/Y", "d/m"],
        "MM/DD/YYYY" => ["m/d/Y", "m/d"],
        "YYYY-MM-DD" => ["Y-m-d", "m-d"],
    ];
    public const TIMES = ["24", "12"];
    /** Short weekday names, Sunday first. The browser's half has the same lists */
    public const WEEKDAYS = [
        "en" => ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"],
        "de" => ["So", "Mo", "Di", "Mi", "Do", "Fr", "Sa"],
    ];
    private const STANDARD = ["date" => "DD.MM.YYYY", "time" => "24"];

    /** The signed-in user's choice, or the standard when nobody is signed in */
    public static function preferences(): array
    {
        global $AUTH;
        $user = isset($AUTH) && is_array($AUTH->data ?? null) ? $AUTH->data : [];
        return [
            "date" => isset(self::DATES[$user['users_dateFormat'] ?? '']) ? $user['users_dateFormat'] : self::STANDARD['date'],
            "time" => in_array($user['users_timeFormat'] ?? '', self::TIMES, true) ? $user['users_timeFormat'] : self::STANDARD['time'],
            "weekdays" => isset(self::WEEKDAYS[$user['users_weekdayNames'] ?? '']) ? $user['users_weekdayNames'] : "en",
        ];
    }

    /** The short name of a date's weekday, in the signed-in user's choice (also where the date itself is standard) */
    public static function weekday($value): string
    {
        $timestamp = self::timestamp($value);
        return $timestamp === null ? "" : self::WEEKDAYS[self::preferences()['weekdays']][(int) date("w", $timestamp)];
    }

    /** @param string|int|\DateTimeInterface|null $value @return int|null Null for no date */
    private static function timestamp($value): ?int
    {
        if ($value instanceof \DateTimeInterface) return $value->getTimestamp();
        if (is_int($value)) return $value;
        if ($value === null or trim((string) $value) === '') return null;
        $time = strtotime((string) $value);
        return $time === false ? null : $time;
    }

    private static function write($value, string $date, bool $time, bool $weekday, bool $seconds, bool $standard): string
    {
        $timestamp = self::timestamp($value);
        if ($timestamp === null) return "";
        $preferences = $standard ? self::STANDARD : self::preferences();
        $parts = [];
        if ($date === "full") $parts[] = self::DATES[$preferences['date']][0];
        elseif ($date === "dayMonth") $parts[] = self::DATES[$preferences['date']][1];
        if ($time) $parts[] = $preferences['time'] === "12" ? ($seconds ? "g:i:s a" : "g:i a") : ($seconds ? "H:i:s" : "H:i");
        return ($weekday ? self::weekday($timestamp) . " " : "") . date(implode(" ", $parts), $timestamp);
    }

    public static function date($value, bool $weekday = false, bool $standard = false): string
    {
        return self::write($value, "full", false, $weekday, false, $standard);
    }

    /** A date without its year, where the year is clear */
    public static function dayMonth($value, bool $weekday = false, bool $standard = false): string
    {
        return self::write($value, "dayMonth", false, $weekday, false, $standard);
    }

    public static function time($value, bool $seconds = false, bool $standard = false): string
    {
        return self::write($value, "", true, false, $seconds, $standard);
    }

    public static function dateTime($value, bool $weekday = false, bool $seconds = false, bool $standard = false): string
    {
        return self::write($value, "full", true, $weekday, $seconds, $standard);
    }

    public static function dayMonthTime($value, bool $weekday = false, bool $standard = false): string
    {
        return self::write($value, "dayMonth", true, $weekday, false, $standard);
    }
}
