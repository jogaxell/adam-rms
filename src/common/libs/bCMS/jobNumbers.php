<?php

/**
 * Automatic job numbers (fork). A business can give its new projects a number made from a format such as
 * DV-{YY}{NNN}: {YYYY} {YY} {MM} {DD} are the day the project is created, {N} the counter ({NNN}: at least 3 digits).
 * Sub-jobs can instead take their parent's number with a letter or number after it (2026-014-A).
 * Without a format a project has no number of its own and shows its ID.
 *
 * $settings is the business's row of instances.
 */
class JobNumbers
{
    public const RESETS = ["never" => "Never", "year" => "Every year", "month" => "Every month"];
    public const SUBJOBS = ["own" => "Their own number from the format", "letters" => "Parent number and a letter (-A, -B)", "numbers" => "Parent number and a number (-1, -2)"];
    /** One-click examples in the business settings */
    public const PRESETS = [
        ["format" => "{YYYY}-{MM}-{NNN}", "reset" => "month", "label" => "Year, month and a number per month"],
        ["format" => "{YY}{NNNN}", "reset" => "year", "label" => "Year and a number per year"],
        ["format" => "{NNNN}", "reset" => "never", "label" => "Just a running number"],
    ];
    private const TOKEN = '/\{(YYYY|YY|MM|DD|N+)\}/';

    /** Why the format can't be used, or null */
    public static function formatError(string $format, string $reset): ?string
    {
        if (!isset(self::RESETS[$reset])) return "Unknown counter restart";
        if (mb_strlen($format) > 40) return "The format can be at most 40 characters";
        preg_match_all(self::TOKEN, $format, $tokens);
        $literal = preg_replace(self::TOKEN, "", $format);
        if (strpbrk($literal, "{}") !== false) return "Unknown token - use {YYYY}, {YY}, {MM}, {DD} and {N} (or {NNN})";
        if (!preg_match('/^[A-Za-z0-9\-_\/.]*$/D', $literal)) return "A job number can only have letters, digits and - _ / . (no spaces)";
        if (!preg_match('/^[A-Za-z0-9{]/', $format)) return "A job number has to start with a letter or digit";
        $counters = array_filter($tokens[1], fn($token) => $token[0] === "N");
        if (count($counters) !== 1) return "The format needs exactly one counter, {N} or for example {NNN}";
        $hasYear = count(array_intersect($tokens[1], ["YYYY", "YY"])) > 0;
        if ($reset === "year" and !$hasYear) return "A counter that restarts every year needs {YY} or {YYYY} in the format";
        if ($reset === "month" and (!$hasYear or !in_array("MM", $tokens[1]))) return "A counter that restarts every month needs the year and {MM} in the format";
        return null;
    }

    public static function render(string $format, int $counter, ?int $time = null): string
    {
        $time ??= time();
        return preg_replace_callback(self::TOKEN, function ($match) use ($counter, $time) {
            if ($match[1][0] === "N") return str_pad((string) $counter, strlen($match[1]), "0", STR_PAD_LEFT);
            return date(["YYYY" => "Y", "YY" => "y", "MM" => "m", "DD" => "d"][$match[1]], $time);
        }, $format);
    }

    /** The counter in use now: each year or month has its own when the counter restarts */
    public static function period(string $reset, ?int $time = null): string
    {
        $time ??= time();
        return $reset === "year" ? date("Y", $time) : ($reset === "month" ? date("Y-m", $time) : "");
    }

    public static function counter(int $instanceId, string $reset, ?int $time = null): int
    {
        global $DBLIB;
        $row = $DBLIB->rawQueryOne("SELECT jobNumberCounters_next FROM jobNumberCounters WHERE instances_id = ? AND jobNumberCounters_period = ?", [$instanceId, self::period($reset, $time)]);
        return $row ? (int) $row['jobNumberCounters_next'] : 1;
    }

    public static function setCounter(int $instanceId, string $reset, int $next, ?int $time = null): void
    {
        global $DBLIB;
        $DBLIB->rawQuery("INSERT INTO jobNumberCounters (instances_id, jobNumberCounters_period, jobNumberCounters_next) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE jobNumberCounters_next = ?", [$instanceId, self::period($reset, $time), $next, $next]);
    }

    /** The number a project created now would get (nothing is taken), or null without a format */
    public static function preview(array $settings, ?array $parent = null, ?int $counter = null): ?string
    {
        if (!$settings['instances_jobNumberFormat']) return null;
        $instanceId = (int) $settings['instances_id'];
        return self::find($settings, $parent, $counter ?? self::counter($instanceId, $settings['instances_jobNumberReset']))[0];
    }

    /**
     * Takes the next number, or null without a format. Call inside a transaction, before anything else is read in it,
     * and save the number on the project in it: the counter's row stays locked until the commit, so projects created
     * at the same time wait here and then see each other's numbers. A rollback gives the number back.
     */
    public static function reserve(array $settings, ?array $parent = null, ?int $time = null): ?string
    {
        global $DBLIB;
        if (!$settings['instances_jobNumberFormat']) return null;
        $instanceId = (int) $settings['instances_id'];
        $time ??= time(); // One moment for the period and the tokens, also at midnight
        $period = self::period($settings['instances_jobNumberReset'], $time);
        $DBLIB->rawQuery("INSERT INTO jobNumberCounters (instances_id, jobNumberCounters_period, jobNumberCounters_next) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE jobNumberCounters_next = jobNumberCounters_next", [$instanceId, $period]);
        $row = $DBLIB->rawQueryOne("SELECT jobNumberCounters_next FROM jobNumberCounters WHERE instances_id = ? AND jobNumberCounters_period = ? FOR UPDATE", [$instanceId, $period]);
        [$number, $used] = self::find($settings, $parent, (int) $row['jobNumberCounters_next'], $time);
        if ($used !== null) self::setCounter($instanceId, $settings['instances_jobNumberReset'], $used + 1, $time);
        return $number;
    }

    /** [the first free number, the counter value it used or null for a sub-job's suffix] */
    private static function find(array $settings, ?array $parent, int $counter, ?int $time = null): array
    {
        $instanceId = (int) $settings['instances_id'];
        if ($parent and $settings['instances_jobNumberSubJobs'] !== "own") {
            $base = ($parent['projects_number'] ?? "") !== "" ? $parent['projects_number'] : (string) $parent['projects_id'];
            for ($i = 1; ; $i++) {
                $number = $base . "-" . ($settings['instances_jobNumberSubJobs'] === "letters" ? self::letters($i) : $i);
                if (mb_strlen($number) > 50) break; // Sub-jobs of sub-jobs far enough down: count instead
                if (self::isFree($instanceId, $number)) return [$number, null];
            }
        }
        for ($i = $counter; ; $i++) {
            $number = self::render($settings['instances_jobNumberFormat'], $i, $time);
            if (self::isFree($instanceId, $number)) return [$number, $i];
        }
    }

    /** Not on any project of the business (deleted ones included), nor shown as the ID of one without a number */
    private static function isFree(int $instanceId, string $number): bool
    {
        global $DBLIB;
        if ($DBLIB->rawQueryOne("SELECT projects_id FROM projects WHERE instances_id = ? AND projects_number = ?", [$instanceId, $number])) return false;
        if (ctype_digit($number) and (string) (int) $number === $number and $DBLIB->rawQueryOne("SELECT projects_id FROM projects WHERE instances_id = ? AND projects_id = ? AND projects_number IS NULL AND projects_deleted = 0", [$instanceId, (int) $number])) return false;
        return true;
    }

    /** 1 = A, 26 = Z, 27 = AA */
    private static function letters(int $i): string
    {
        for ($letters = ""; $i > 0; $i = intdiv($i - 1, 26)) $letters = chr(65 + ($i - 1) % 26) . $letters;
        return $letters;
    }
}
