<?php

/**
 * The periods a crew or vehicle booking covers (v2): one row for each in projectsResourcesPeriods, with its time. A
 * "slot" is such a row. A booking without any covers its own start to end; one with slots is there only in them, so
 * its start and end are the first and last of them and there may be gaps in between.
 */
class ResourcePeriods
{
    /**
     * The slots of these bookings, by booking id, in time order. "name" is null once the period has been removed
     * @return array<int, array<int, array{id: int, periodId: ?int, name: ?string, start: string, end: string}>>
     */
    public static function slots(array $resourceIds): array
    {
        global $DBLIB;
        $resourceIds = array_values(array_unique(array_filter(array_map('intval', $resourceIds))));
        $slots = [];
        foreach (array_chunk($resourceIds, 500) as $chunk) {
            foreach ($DBLIB->rawQuery("SELECT s.*, p.projectsPeriods_name FROM projectsResourcesPeriods AS s
                    LEFT JOIN projectsPeriods AS p ON p.projectsPeriods_id = s.projectsPeriods_id AND p.projectsPeriods_deleted = 0
                    WHERE s.projectsResources_id IN (" . implode(",", $chunk) . ") ORDER BY s.projectsResourcesPeriods_start, s.projectsResourcesPeriods_id") as $row) {
                $slots[$row['projectsResources_id']][] = self::slot($row);
            }
        }
        return $slots;
    }

    private static function slot(array $row): array
    {
        return ["id" => (int) $row['projectsResourcesPeriods_id'], "periodId" => $row['projectsPeriods_id'] === null ? null : (int) $row['projectsPeriods_id'],
            "name" => $row['projectsPeriods_name'] ?? null, "start" => $row['projectsResourcesPeriods_start'], "end" => $row['projectsResourcesPeriods_end']];
    }

    /**
     * Whose periods a job's bookings can be for, its own first: a sub-job also has the main job's, and a main job
     * its sub-jobs'
     * @return array<int, array{projects_id: int, name: string, own: bool, periods: array}>
     */
    public static function groups(int $projectId): array
    {
        global $DBLIB;
        $fields = "projects_id, projects_name, projects_number, projects_parent_project_id, instances_id";
        $job = $DBLIB->rawQueryOne("SELECT " . $fields . " FROM projects WHERE projects_id = ?", [$projectId]);
        if (!$job) return [];
        if ($job['projects_parent_project_id']) {
            $others = $DBLIB->rawQuery("SELECT " . $fields . " FROM projects WHERE projects_id = ? AND instances_id = ? AND projects_deleted = 0", [$job['projects_parent_project_id'], $job['instances_id']]);
        } else {
            $others = $DBLIB->rawQuery("SELECT " . $fields . " FROM projects WHERE projects_parent_project_id = ? AND instances_id = ? AND projects_deleted = 0 ORDER BY projects_dates_deliver_start, projects_id", [$projectId, $job['instances_id']]);
        }
        $groups = [];
        foreach ([$job, ...$others] as $source) {
            $groups[] = ["projects_id" => (int) $source['projects_id'], "own" => (int) $source['projects_id'] === $projectId,
                "name" => "#" . ($source['projects_number'] ?: $source['projects_id']) . " " . $source['projects_name'],
                "periods" => $DBLIB->rawQuery("SELECT projectsPeriods_id, projectsPeriods_name, projectsPeriods_start, projectsPeriods_end FROM projectsPeriods WHERE projects_id = ? AND projectsPeriods_deleted = 0
                    ORDER BY projectsPeriods_rank, projectsPeriods_start, projectsPeriods_id", [$source['projects_id']])];
        }
        return $groups;
    }

    /**
     * The main job's bookings for a sub-job's own periods: each with only those slots, and the main job's number
     * ("main") and id ("mainId"). Cancelled ones are left out
     * @return array<int, array> projectsResources rows with resource type, role and vehicle
     */
    public static function fromMainJob(int $subJobId): array
    {
        global $DBLIB;
        $rows = $DBLIB->rawQuery("SELECT s.projectsResourcesPeriods_id, s.projectsPeriods_id, s.projectsResourcesPeriods_start, s.projectsResourcesPeriods_end, p.projectsPeriods_name,
                r.*, t.resourceTypes_kind, t.resourceTypes_name, t.resourceTypes_colour, c.crewRoles_name, v.vehicles_name, v.vehicles_licensePlate,
                main.projects_id AS mainId, main.projects_number AS mainNumber
            FROM projects AS sub
            INNER JOIN projects AS main ON main.projects_id = sub.projects_parent_project_id AND main.instances_id = sub.instances_id AND main.projects_deleted = 0
            INNER JOIN projectsPeriods AS p ON p.projects_id = sub.projects_id AND p.projectsPeriods_deleted = 0
            INNER JOIN projectsResourcesPeriods AS s ON s.projectsPeriods_id = p.projectsPeriods_id
            INNER JOIN projectsResources AS r ON r.projectsResources_id = s.projectsResources_id AND r.projects_id = main.projects_id AND r.projectsResources_deleted = 0 AND r.projectsResources_status != 'cancelled'
            INNER JOIN resourceTypes AS t ON t.resourceTypes_id = r.resourceTypes_id
            LEFT JOIN crewRoles AS c ON c.crewRoles_id = r.crewRoles_id
            LEFT JOIN vehicles AS v ON v.vehicles_id = r.vehicles_id
            WHERE sub.projects_id = ? ORDER BY s.projectsResourcesPeriods_start, s.projectsResourcesPeriods_id", [$subJobId]);
        $bookings = [];
        foreach ($rows as $row) {
            $id = (int) $row['projectsResources_id'];
            $bookings[$id] ??= $row + ["slots" => [], "main" => $row['mainNumber'] ?: "#" . $row['mainId']];
            $bookings[$id]['slots'][] = self::slot($row);
        }
        return array_values($bookings);
    }

    /** Every slot of this job's bookings, by slot id */
    public static function ofProject(int $projectId): array
    {
        global $DBLIB;
        $slots = [];
        foreach ($DBLIB->rawQuery("SELECT s.* FROM projectsResourcesPeriods AS s INNER JOIN projectsResources AS r ON r.projectsResources_id = s.projectsResources_id
                WHERE r.projects_id = ?", [$projectId]) as $row) $slots[(int) $row['projectsResourcesPeriods_id']] = self::slot($row);
        return $slots;
    }

    /** When a booking is there: its slots, or else its own start and end. $booking has "slots" or "projectsResources_id" */
    public static function times(array $booking): array
    {
        $slots = $booking['slots'] ?? (empty($booking['projectsResources_id']) ? [] : (self::slots([$booking['projectsResources_id']])[$booking['projectsResources_id']] ?? []));
        return $slots ?: [["start" => $booking['projectsResources_start'], "end" => $booking['projectsResources_end'], "name" => null]];
    }

    /**
     * What was chosen for a booking: period ids, and "s12" for a slot already on one of the job's bookings (which keeps
     * its times - also when its period has been removed). A period already on the edited booking keeps the time it has
     * there; a new one brings the period's, which may not be known yet ("start" null).
     * @param array $current the edited booking's slots
     * @return ?array slots without ids; null when something chosen isn't on this job, or on one whose periods it can use
     */
    public static function choose(int $projectId, array $chosen, array $current): ?array
    {
        global $DBLIB;
        if (!$chosen) return [];
        $periods = [];
        foreach (self::groups($projectId) as $group) {
            foreach ($group['periods'] as $period) $periods[(int) $period['projectsPeriods_id']] = $period;
        }
        $kept = array_column(array_filter($current, fn($slot) => $slot['periodId'] !== null), null, 'periodId');
        $onJob = null;
        $slots = [];
        foreach ($chosen as $value) {
            $value = trim((string) $value);
            if (preg_match('/^s(\d{1,10})$/', $value, $match)) {
                $onJob ??= self::ofProject($projectId);
                $slot = $onJob[(int) $match[1]] ?? null;
                if (!$slot) return null;
                $periodId = isset($periods[$slot['periodId']]) ? $slot['periodId'] : null;
                // One whose period is gone keeps pointing to it, so it isn't taken for another
                $slots[$slot['periodId'] ? "p" . $slot['periodId'] : "s" . $slot['id']] = ["periodId" => $slot['periodId'], "name" => $periodId ? $periods[$periodId]['projectsPeriods_name'] : null, "start" => $slot['start'], "end" => $slot['end']];
            } elseif (preg_match('/^\d{1,10}$/', $value) and isset($periods[(int) $value])) {
                $period = $periods[(int) $value];
                $slots["p" . $value] = ["periodId" => (int) $value, "name" => $period['projectsPeriods_name'],
                    "start" => $kept[(int) $value]['start'] ?? $period['projectsPeriods_start'], "end" => $kept[(int) $value]['end'] ?? $period['projectsPeriods_end']];
            } else return null;
        }
        $slots = array_values($slots);
        usort($slots, fn($a, $b) => strcmp((string) $a['start'], (string) $b['start']));
        return $slots;
    }

    /** Replaces a booking's slots. Call inside a transaction */
    public static function save(int $resourceId, array $slots): bool
    {
        global $DBLIB;
        $DBLIB->where("projectsResources_id", $resourceId);
        if (!$DBLIB->delete("projectsResourcesPeriods")) return false;
        foreach ($slots as $slot) {
            if (!$DBLIB->insert("projectsResourcesPeriods", ["projectsResources_id" => $resourceId, "projectsPeriods_id" => $slot['periodId'],
                "projectsResourcesPeriods_start" => $slot['start'], "projectsResourcesPeriods_end" => $slot['end']])) return false;
        }
        return true;
    }

    /**
     * Periods of a job were removed: a booking that was only for one of them keeps its times and loses the period.
     * One with several keeps them all, or its gaps and price would change.
     */
    public static function periodsRemoved(array $periodIds): void
    {
        global $DBLIB;
        $ids = implode(",", array_map('intval', $periodIds));
        if ($ids === '') return;
        $DBLIB->rawQuery("DELETE s FROM projectsResourcesPeriods AS s LEFT JOIN (
                SELECT projectsResources_id, COUNT(*) AS slots FROM projectsResourcesPeriods GROUP BY projectsResources_id
            ) AS counted ON counted.projectsResources_id = s.projectsResources_id
            WHERE s.projectsPeriods_id IN (" . $ids . ") AND counted.slots = 1");
    }

    /** The first and last moment of a job: its delivery dates and its dates in use together. Null where it has none */
    public static function jobSpan(array $job): array
    {
        $starts = array_filter([$job['projects_dates_deliver_start'] ?? null, $job['projects_dates_use_start'] ?? null]);
        $ends = array_filter([$job['projects_dates_deliver_end'] ?? null, $job['projects_dates_use_end'] ?? null]);
        return ["start" => $starts ? min($starts) : null, "end" => $ends ? max($ends) : null];
    }

    /** A time moved by seconds on the clock, so 08:00 stays 08:00 across a change to summer time */
    private static function moved(string $time, int $seconds): string
    {
        return gmdate("Y-m-d H:i:s", strtotime($time . " UTC") + $seconds);
    }
    private static function between(string $from, string $to): int
    {
        return strtotime($to . " UTC") - strtotime($from . " UTC");
    }

    /**
     * Periods got other times: the crew and vehicles booked for them follow. One booked at a time of its own (an hour
     * earlier, say) stays as far from the period's; one that had nothing to do with it any more gets the period's times.
     * Call inside a transaction
     * @param array $before Crewmail::periods() before, by id
     * @param array $after and after
     * @return int[] The jobs whose bookings changed
     */
    public static function periodsMoved(array $before, array $after): array
    {
        global $DBLIB;
        $bookings = [];
        foreach ($after as $id => $period) {
            [$from, $to] = [$before[$id]['projectsPeriods_start'] ?? null, $before[$id]['projectsPeriods_end'] ?? null];
            [$start, $end] = [$period['projectsPeriods_start'], $period['projectsPeriods_end']];
            if (!$from or !$to or !$start or !$end or ($from === $start and $to === $end)) continue;
            foreach ($DBLIB->rawQuery("SELECT s.* FROM projectsResourcesPeriods AS s INNER JOIN projectsResources AS r ON r.projectsResources_id = s.projectsResources_id
                    WHERE s.projectsPeriods_id = ? AND r.projectsResources_deleted = 0", [$id]) as $slot) {
                [$slotStart, $slotEnd] = [$slot['projectsResourcesPeriods_start'], $slot['projectsResourcesPeriods_end']];
                $newStart = self::moved($slotStart, self::between($from, $start));
                $newEnd = self::moved($slotEnd, self::between($to, $end));
                if ($slotEnd <= $from or $slotStart >= $to or $newEnd <= $newStart) [$newStart, $newEnd] = [$start, $end];
                $DBLIB->rawQuery("UPDATE projectsResourcesPeriods SET projectsResourcesPeriods_start = ?, projectsResourcesPeriods_end = ? WHERE projectsResourcesPeriods_id = ?", [$newStart, $newEnd, $slot['projectsResourcesPeriods_id']]);
                $bookings[] = (int) $slot['projectsResources_id'];
            }
        }
        return self::fitBookings($bookings);
    }

    /** Sets bookings' start and end to the first and last of their slots. @return int[] The jobs they are on */
    private static function fitBookings(array $bookings): array
    {
        global $DBLIB;
        $bookings = implode(",", array_unique($bookings));
        if ($bookings === "") return [];
        $DBLIB->rawQuery("UPDATE projectsResources AS r INNER JOIN (
                SELECT projectsResources_id, MIN(projectsResourcesPeriods_start) AS first, MAX(projectsResourcesPeriods_end) AS last FROM projectsResourcesPeriods WHERE projectsResources_id IN (" . $bookings . ") GROUP BY projectsResources_id
            ) AS slots ON slots.projectsResources_id = r.projectsResources_id SET r.projectsResources_start = slots.first, r.projectsResources_end = slots.last");
        return array_map('intval', array_column($DBLIB->rawQuery("SELECT DISTINCT projects_id FROM projectsResources WHERE projectsResources_id IN (" . $bookings . ")"), 'projects_id'));
    }

    /**
     * A job's dates changed. When it moved (its start and its end both, in the same direction) its periods move by as much
     * as its start did, and so do the crew and vehicles booked for them or, without a period, within the old dates.
     * A job that only got longer or shorter leaves them where they are. Call inside a transaction
     * @param array $before the job's row before
     * @param array $after and after
     * @return int[] The jobs whose periods or bookings changed, whose totals the caller works out again
     */
    public static function jobMoved(array $before, array $after): array
    {
        global $DBLIB;
        // The dates that decide when the job is: delivery, or without it, in use
        $main = fn(array $job) => ($job['projects_dates_deliver_start'] and $job['projects_dates_deliver_end']) ? "deliver" : (($job['projects_dates_use_start'] and $job['projects_dates_use_end']) ? "use" : null);
        $kind = $main($before);
        if (!$kind or $main($after) !== $kind) return [];
        [$start, $end] = ["projects_dates_" . $kind . "_start", "projects_dates_" . $kind . "_end"];
        $shift = self::between($before[$start], $after[$start]);
        if (!$shift or ($shift > 0) !== (self::between($before[$end], $after[$end]) > 0) or $before[$end] === $after[$end]) return [];

        $projectId = (int) $before['projects_id'];
        $move = fn(string $table, string $column, string $where, array $values) => $DBLIB->rawQuery("UPDATE " . $table . " SET " . $column . "_start = DATE_ADD(" . $column . "_start, INTERVAL ? SECOND), " . $column . "_end = DATE_ADD(" . $column . "_end, INTERVAL ? SECOND) WHERE " . $where, [$shift, $shift, ...$values]);
        // Bookings without a period first, while "within the old dates" still holds
        $span = self::jobSpan($before);
        $free = array_column($DBLIB->rawQuery("SELECT r.projectsResources_id FROM projectsResources AS r INNER JOIN resourceTypes AS t ON t.resourceTypes_id = r.resourceTypes_id
            WHERE r.projects_id = ? AND r.projectsResources_deleted = 0 AND t.resourceTypes_kind IN ('crew', 'vehicle') AND r.projectsResources_start < ? AND r.projectsResources_end > ?
            AND NOT EXISTS (SELECT 1 FROM projectsResourcesPeriods AS s WHERE s.projectsResources_id = r.projectsResources_id)", [$projectId, $span['end'], $span['start']]), 'projectsResources_id');
        if ($free) $move("projectsResources", "projectsResources", "projectsResources_id IN (" . implode(",", array_map('intval', $free)) . ")", []);
        // This job's periods, removed ones too as bookings can still be for them
        $move("projectsPeriods", "projectsPeriods", "projects_id = ? AND projectsPeriods_start IS NOT NULL AND projectsPeriods_end IS NOT NULL", [$projectId]);
        $slots = $DBLIB->rawQuery("SELECT s.projectsResourcesPeriods_id, s.projectsResources_id FROM projectsResourcesPeriods AS s INNER JOIN projectsResources AS r ON r.projectsResources_id = s.projectsResources_id
            LEFT JOIN projectsPeriods AS p ON p.projectsPeriods_id = s.projectsPeriods_id
            WHERE r.projectsResources_deleted = 0 AND (p.projects_id = ? OR (p.projectsPeriods_id IS NULL AND r.projects_id = ?))", [$projectId, $projectId]);
        if ($slots) $move("projectsResourcesPeriods", "projectsResourcesPeriods", "projectsResourcesPeriods_id IN (" . implode(",", array_map('intval', array_column($slots, 'projectsResourcesPeriods_id'))) . ")", []);
        return array_values(array_unique([$projectId, ...self::fitBookings(array_map('intval', array_column($slots, 'projectsResources_id')))]));
    }

    /** jobMoved() for a job whose new dates are already stored, noting that its Crewmail is out of date */
    public static function followDates(array $before): void
    {
        global $DBLIB;
        $after = $DBLIB->rawQueryOne("SELECT projects_id, projects_dates_use_start, projects_dates_use_end, projects_dates_deliver_start, projects_dates_deliver_end FROM projects WHERE projects_id = ?", [$before['projects_id']]);
        require_once __DIR__ . '/Crewmail.php';
        $jobs = self::jobMoved($before, $after);
        foreach ($jobs as $job) Crewmail::changed($job);
        if ($jobs) JobTotals::refresh(...$jobs);
    }
}
