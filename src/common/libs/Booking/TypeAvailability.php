<?php

require_once __DIR__ . '/BookingAvailability.php';

/**
 * Who has an asset type when: what the type's page shows about one business's stock of it. Jobs of businesses the user
 * doesn't belong to (or can't see jobs in) are counted, but not named.
 */
class TypeAvailability
{
    private const RANGE_DAYS = 90;
    private const MOST_BARS = 120;
    /** Days shown around the job a shortage link came from */
    private const AROUND_DAYS = 3;

    /**
     * @param array $get from, to (dates), focus (a job of the current business to look at), show ("short": only jobs that
     *   are short, and the focus job)
     */
    public static function forType(int $typeId, int $stockInstance, array $get): array
    {
        global $DBLIB, $AUTH;
        $instanceId = (int) $AUTH->data['instance']['instances_id'];
        $today = date("Y-m-d");

        $focus = null;
        if (is_numeric($get['focus'] ?? null)) {
            $DBLIB->where("projects_id", $get['focus']);
            $DBLIB->where("instances_id", $instanceId);
            $DBLIB->where("projects_deleted", 0);
            $DBLIB->where("projects_dates_deliver_start IS NOT NULL");
            $DBLIB->where("projects_dates_deliver_end IS NOT NULL");
            $focus = $DBLIB->getOne("projects", ["projects_id", "projects_name", "projects_dates_deliver_start", "projects_dates_deliver_end"]);
        }
        $date = fn($value) => (is_string($value) and preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) and strtotime($value . " UTC") !== false) ? $value : null;
        $shift = fn(string $day, int $days) => gmdate("Y-m-d", strtotime($day . " UTC") + $days * 86400);
        $from = $date($get['from'] ?? null) ?? ($focus ? $shift(substr($focus['projects_dates_deliver_start'], 0, 10), -self::AROUND_DAYS) : $today);
        $to = $date($get['to'] ?? null) ?? ($focus ? $shift(substr($focus['projects_dates_deliver_end'], 0, 10), self::AROUND_DAYS) : $shift($from, self::RANGE_DAYS));
        if ($to < $from) $to = $from;
        if ($to > $shift($from, 1100)) $to = $shift($from, 1100);
        $start = strtotime($from . " 00:00:00 UTC");
        $end = strtotime($to . " 23:59:59 UTC");

        $type = BookingAvailability::ofType($typeId, $stockInstance);
        $jobs = self::jobs($typeId, $stockInstance, $type);
        $onlyShort = ($get['show'] ?? '') === 'short' or ($focus and !isset($get['show']));

        // Short from today on, whatever the range shows
        $upcoming = array_values(array_filter($jobs, fn($job) => $job['short'] > 0 and $job['end'] >= strtotime($today . " UTC")));
        $inRange = array_values(array_filter($jobs, fn($job) => $job['start'] <= $end and $job['end'] >= $start));
        $shortInRange = count(array_filter($inRange, fn($job) => $job['short'] > 0));
        $shown = $onlyShort ? array_values(array_filter($inRange, fn($job) => $job['short'] > 0 or ($focus and $job['projects_id'] == $focus['projects_id']))) : $inRange;
        // Where each bar sits on the range, in percent
        $length = max(1, $end - $start);
        foreach ($shown as &$job) {
            $job['left'] = round((max($job['start'], $start) - $start) / $length * 100, 2);
            $job['width'] = max(1, round((min($job['end'], $end) - max($job['start'], $start)) / $length * 100, 2));
            $job['focus'] = $focus and $job['projects_id'] == $focus['projects_id'];
        }
        unset($job);

        return [
            "from" => $from, "to" => $to, "today" => $today, "focus" => $focus, "onlyShort" => $onlyShort,
            "jobs" => $shown, "hidden" => count($inRange) - count($shown), "shortInRange" => $shortInRange, "upcoming" => $upcoming,
            "chart" => self::chart($type, $start, $end), "dates" => self::dates($start, $end),
            "now" => ($today >= $from and $today <= $to) ? round((strtotime(date("Y-m-d H:i:s") . " UTC") - $start) / $length * 100, 2) : null,
            "stock" => self::stock($typeId, $stockInstance, $type),
            "others" => self::otherBusinesses($typeId, $stockInstance, $from, $to),
            "incomplete" => self::incomplete($typeId, $stockInstance, $from . " 00:00:00", $to . " 23:59:59"),
        ];
    }

    /** Case units of the type with a unit taken out in the range: "R-01 incomplete: Receiver SN 2 on DV-004" */
    private static function incomplete(int $typeId, int $stockInstance, string $start, string $end): array
    {
        global $DBLIB;
        require_once __DIR__ . '/Cases.php';
        if (!Cases::type($typeId, $stockInstance)) return [];
        $units = array_column($DBLIB->rawQuery("SELECT assets_id FROM assets WHERE assetTypes_id = ? AND instances_id = ? AND assets_deleted = 0", [$typeId, $stockInstance]), 'assets_id');
        return self::takenOutLines(Cases::takenOut($units, $start, $end));
    }

    /** Rows of Cases::takenOut(), naming only the jobs the user may see */
    public static function takenOutLines(array $rows): array
    {
        global $AUTH;
        return array_map(function ($row) use ($AUTH) {
            $visible = self::seesJobsOf((int) $row['instances_id']);
            return ["case" => $row['case_tag'], "unit" => $row['name'] . " " . $row['assets_tag'], "job" => $visible ? ($row['projects_number'] ?: $row['projects_name']) : "a job of another business",
                "projects_id" => ($visible and $row['instances_id'] == $AUTH->data['instance']['instances_id']) ? (int) $row['projects_id'] : null, "from" => $row['start'], "to" => $row['end']];
        }, $rows);
    }

    /** May the user see this business's jobs? */
    private static function seesJobsOf(int $instanceId): bool
    {
        global $AUTH;
        foreach ($AUTH->data['instances'] as $business) if ($business['instances_id'] == $instanceId) return in_array("PROJECTS:VIEW", $business['permissions']);
        return false;
    }

    /** Every job with dates that has the type on a line from this stock, or had it before its status released it */
    private static function jobs(int $typeId, int $stockInstance, array $type, array $except = []): array
    {
        global $DBLIB, $AUTH;
        $DBLIB->join("projects", "projectsLines.projects_id=projects.projects_id", "INNER");
        $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "INNER");
        $DBLIB->join("instances", "projects.instances_id=instances.instances_id", "INNER");
        $DBLIB->where("projectsLines.assetTypes_id", $typeId);
        $DBLIB->where("projectsLines.projectsLines_stockInstance", $stockInstance);
        $DBLIB->where("projectsLines.projectsLines_deleted", 0);
        $DBLIB->where("projectsLines.projectsLines_kind", "type");
        $DBLIB->where("projectsLines.projectsLines_perCase IS NULL"); // Contents of a case come with it
        $DBLIB->where("projects.projects_deleted", 0);
        $DBLIB->where("projects.projects_dates_deliver_start IS NOT NULL");
        $DBLIB->where("projects.projects_dates_deliver_end IS NOT NULL");
        if ($except) $DBLIB->where("projects.projects_id", $except, "NOT IN");
        $DBLIB->orderBy("projects.projects_dates_deliver_start", "ASC");
        $DBLIB->orderBy("projects.projects_id", "ASC");
        $rows = $DBLIB->get("projectsLines", null, ["projectsLines.projectsLines_id", "projectsLines.projectsLines_quantity", "projects.projects_id", "projects.projects_name", "projects.instances_id", "instances.instances_name",
            "projects.projects_dates_deliver_start", "projects.projects_dates_deliver_end", "projectsStatuses.projectsStatuses_name", "projectsStatuses.projectsStatuses_foregroundColour", "projectsStatuses.projectsStatuses_backgroundColour", "projectsStatuses.projectsStatuses_stockEffect",
            "(SELECT COALESCE(SUM(projectsSubHires_quantity), 0) FROM projectsSubHires WHERE projectsSubHires.projectsLines_id = projectsLines.projectsLines_id AND projectsSubHires_deleted = 0) AS subHired",
            "(SELECT COUNT(*) FROM assetsAssignments WHERE assetsAssignments.projectsLines_id = projectsLines.projectsLines_id AND assetsAssignments_deleted = 0) AS chosen"]);
        $jobs = [];
        foreach ($rows as $row) {
            $id = (int) $row['projects_id'];
            if (!isset($jobs[$id])) {
                $visible = self::seesJobsOf((int) $row['instances_id']);
                $own = $row['instances_id'] == $AUTH->data['instance']['instances_id'];
                $jobs[$id] = [
                    "projects_id" => $visible ? $id : null, "name" => $visible ? $row['projects_name'] : "A job of another business", "link" => $visible && $own,
                    "business" => $own ? null : ($visible ? $row['instances_name'] : null),
                    "start" => strtotime($row['projects_dates_deliver_start'] . " UTC"), "end" => strtotime($row['projects_dates_deliver_end'] . " UTC"),
                    "from" => $row['projects_dates_deliver_start'], "to" => $row['projects_dates_deliver_end'],
                    "status" => $visible ? $row['projectsStatuses_name'] : null, "foreground" => $row['projectsStatuses_foregroundColour'], "background" => $row['projectsStatuses_backgroundColour'],
                    "effect" => $row['projectsStatuses_stockEffect'], "quantity" => 0, "subHired" => 0, "chosen" => 0, "short" => 0,
                ];
            }
            $jobs[$id]['quantity'] += (int) $row['projectsLines_quantity'];
            $jobs[$id]['subHired'] += min((int) $row['subHired'], (int) $row['projectsLines_quantity']);
            $jobs[$id]['chosen'] += (int) $row['chosen'];
            $jobs[$id]['short'] += $type['short'][(int) $row['projectsLines_id']] ?? 0;
        }
        return array_values($jobs);
    }

    /** The jobs with units of the type still to choose, without those in $except, with how many as "open" */
    public static function openJobs(int $typeId, int $stockInstance, array $except): array
    {
        $open = [];
        foreach (self::jobs($typeId, $stockInstance, BookingAvailability::ofType($typeId, $stockInstance), $except) as $job) {
            $job['open'] = $job['quantity'] - $job['subHired'] - $job['chosen'];
            if ($job['open'] > 0 and $job['effect'] !== 'release') $open[] = $job;
        }
        return $open;
    }

    /**
     * Booked against usable stock over the range, a bar per day (or per few days): the most booked at once in it.
     * Only jobs whose status books stock count, as only they take it from others
     */
    private static function chart(array $type, int $start, int $end): array
    {
        $days = (int) ceil(($end - $start) / 86400);
        $step = max(1, (int) ceil($days / self::MOST_BARS));
        $bars = [];
        for ($time = $start; $time < $end; $time += $step * 86400) {
            $last = min($end, $time + $step * 86400 - 1);
            $usable = count(array_filter($type['units'], fn($unit) => $unit['until'] === null or $unit['until'] >= $last));
            $booked = $usable - BookingAvailability::spare($type['units'], $type['lines'], $time, $last);
            $bars[] = ["from" => gmdate("Y-m-d", $time), "to" => gmdate("Y-m-d", $last), "booked" => $booked, "stock" => $usable];
        }
        $ticks = self::scale($bars ? max(1, ...array_column($bars, 'booked'), ...array_column($bars, 'stock')) : 1);
        $top = end($ticks);
        foreach ($bars as &$bar) {
            $bar['height'] = round(min($bar['booked'], $bar['stock']) / $top * 100, 1);
            $bar['over'] = round(max(0, $bar['booked'] - $bar['stock']) / $top * 100, 1);
            $bar['line'] = round($bar['stock'] / $top * 100, 1);
        }
        return ["bars" => $bars, "step" => $step, "stock" => count($type['units']), "ticks" => array_map(fn($value) => ["value" => $value, "at" => round($value / $top * 100, 1)], $ticks)];
    }

    /** The numbers beside a chart that goes up to $most: at most four steps of 1, 2, 5, 10, 20, 50 ... from 0 */
    private static function scale(int $most): array
    {
        $step = 1;
        for ($i = 0; $most / $step > 4; $i++) $step = [2, 5, 10][$i % 3] * 10 ** intdiv($i, 3);
        return range(0, (int) ceil($most / $step) * $step, $step);
    }

    /** The dates along the range, at most eight: days, Mondays or the first of months, whatever the length needs */
    private static function dates(int $start, int $end): array
    {
        $days = ($end - $start) / 86400;
        $times = [];
        if ($days <= 56) {
            $step = $days <= 8 ? 1 : ($days <= 16 ? 2 : 7);
            $first = $step === 7 ? $start + (8 - (int) gmdate("N", $start)) % 7 * 86400 : $start;
            for ($time = $first; $time < $end; $time += $step * 86400) $times[] = $time;
        } else {
            $step = (int) ceil($days / 30.5 / 8);
            $month = (int) gmdate("n", $start) + (gmdate("j", $start) === "1" ? 0 : 1);
            for (; ($time = gmmktime(0, 0, 0, $month, 1, (int) gmdate("Y", $start))) < $end; $month += $step) $times[] = $time;
        }
        return array_map(fn($time) => ["date" => gmdate("Y-m-d", $time), "month" => $days > 56, "at" => round(($time - $start) / ($end - $start) * 100, 2)], $times);
    }

    /** The units as they are now */
    private static function stock(int $typeId, int $stockInstance, array $type): array
    {
        global $DBLIB;
        $DBLIB->where("assetTypes_id", $typeId);
        $DBLIB->where("instances_id", $stockInstance);
        $DBLIB->where("assets_deleted", 0);
        $DBLIB->where("(assets_endDate IS NULL OR assets_endDate >= CURRENT_TIMESTAMP())");
        $ids = array_map('intval', array_column($DBLIB->get("assets", null, ["assets_id"]), 'assets_id'));
        $count = function (string $condition) use ($ids) {
            global $DBLIB;
            if (!$ids) return 0;
            return (int) $DBLIB->rawQueryValue("SELECT COUNT(DISTINCT assetsAssignments.assets_id) FROM assetsAssignments
                INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id
                LEFT JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
                WHERE assetsAssignments.assets_id IN (" . implode(",", $ids) . ") AND assetsAssignments_deleted = 0 AND projects_deleted = 0 AND " . $condition . " LIMIT 1");
        };
        $now = strtotime(date("Y-m-d H:i:s") . " UTC");
        return [
            "units" => count($ids),
            "out" => $count("assetsAssignmentsStatus_step = 'out' AND assetsAssignments_missing IS NULL"),
            "missing" => $count("assetsAssignments_missing IS NOT NULL"),
            "blocked" => count(array_intersect_key(BookingAvailability::blockedAssets([$stockInstance]), array_flip($ids))),
            "free" => max(0, BookingAvailability::spare($type['units'], $type['lines'], $now, $now)),
        ];
    }

    /** Other businesses the user may book from that have this type too (only a shared type can), with what they have free */
    private static function otherBusinesses(int $typeId, int $stockInstance, string $from, string $to): array
    {
        global $DBLIB, $AUTH;
        $others = [];
        foreach ($AUTH->data['instances'] as $business) {
            $id = (int) $business['instances_id'];
            if ($id === $stockInstance) continue;
            $stock = BookingAvailability::forPeriod([$typeId], $id, $from . " 00:00:00", $to . " 23:59:59")[$typeId] ?? null;
            if ($stock and $stock['owned'] > 0) $others[] = ["id" => $id, "name" => $business['instances_name'], "owned" => $stock['owned'], "free" => $stock['free']];
        }
        return $others;
    }
}
