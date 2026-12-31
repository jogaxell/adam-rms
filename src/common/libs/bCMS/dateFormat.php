<?php

/**
 * How dates and times are written (fork). Screens follow the signed-in user's choice (Account), documents and messages
 * sent to others the business's (Documents & invoices), which is also what a user who hasn't chosen gets. Only for display - what is stored and sent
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
    /** A business's choices, stored in instances_documentSettings when they aren't the standard */
    public const CHOICES = ["dateFormat" => ["DD.MM.YYYY", "DD/MM/YYYY", "MM/DD/YYYY", "YYYY-MM-DD"], "timeFormat" => self::TIMES, "weekdays" => ["en", "de"]];
    public const STANDARD = ["dateFormat" => "DD.MM.YYYY", "timeFormat" => "24", "weekdays" => "en"];
    /** The business whose choice counts where nobody is signed in (its public pages) */
    public static ?array $instance = null;

    /** How a business writes dates and times: the current one unless another is given */
    public static function business(?array $instance = null): array
    {
        global $AUTH;
        static $read = [];
        $instance ??= self::$instance ?? (isset($AUTH) && is_array($AUTH->data['instance'] ?? null) ? $AUTH->data['instance'] : []);
        $json = (string) ($instance['instances_documentSettings'] ?? '');
        if (isset($read[$json])) return $read[$json];
        $stored = json_decode($json, true);
        $business = self::STANDARD;
        foreach (self::CHOICES as $key => $choices) if (in_array($stored[$key] ?? null, $choices, true)) $business[$key] = $stored[$key];
        return $read[$json] = $business;
    }
    private static function standard(): array
    {
        $business = self::business();
        return ["date" => $business['dateFormat'], "time" => $business['timeFormat'], "weekdays" => $business['weekdays']];
    }

    /** The signed-in user's choice, or the business's where they haven't chosen or nobody is signed in */
    public static function preferences(): array
    {
        global $AUTH;
        $user = isset($AUTH) && is_array($AUTH->data ?? null) ? $AUTH->data : [];
        $standard = self::standard();
        return [
            "date" => isset(self::DATES[$user['users_dateFormat'] ?? '']) ? $user['users_dateFormat'] : $standard['date'],
            "time" => in_array($user['users_timeFormat'] ?? '', self::TIMES, true) ? $user['users_timeFormat'] : $standard['time'],
            "weekdays" => isset(self::WEEKDAYS[$user['users_weekdayNames'] ?? '']) ? $user['users_weekdayNames'] : $standard['weekdays'],
        ];
    }

    /** The short name of a date's weekday, as the signed-in user or, for documents, the business writes it */
    public static function weekday($value, bool $standard = false): string
    {
        $timestamp = self::timestamp($value);
        return $timestamp === null ? "" : self::WEEKDAYS[($standard ? self::standard() : self::preferences())['weekdays']][(int) date("w", $timestamp)];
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
        $preferences = $standard ? self::standard() : self::preferences();
        $parts = [];
        if ($date === "full") $parts[] = self::DATES[$preferences['date']][0];
        elseif ($date === "dayMonth") $parts[] = self::DATES[$preferences['date']][1];
        if ($time) $parts[] = $preferences['time'] === "12" ? ($seconds ? "g:i:s a" : "g:i a") : ($seconds ? "H:i:s" : "H:i");
        return ($weekday ? self::weekday($timestamp, $standard) . " " : "") . date(implode(" ", $parts), $timestamp);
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
