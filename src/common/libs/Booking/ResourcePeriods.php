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
     * Whose periods a job's bookings can be for, its own first: a sub-job that uses the main job's periods also has
     * those, and a main job also has its sub-jobs'
     * @return array<int, array{projects_id: int, name: string, own: bool, periods: array}>
     */
    public static function groups(int $projectId): array
    {
        global $DBLIB;
        $fields = "projects_id, projects_name, projects_number, projects_parent_project_id, projects_useParentPeriods, instances_id";
        $job = $DBLIB->rawQueryOne("SELECT " . $fields . " FROM projects WHERE projects_id = ?", [$projectId]);
        if (!$job) return [];
        if ($job['projects_parent_project_id']) {
            $others = $job['projects_useParentPeriods'] ? $DBLIB->rawQuery("SELECT " . $fields . " FROM projects WHERE projects_id = ? AND instances_id = ? AND projects_deleted = 0", [$job['projects_parent_project_id'], $job['instances_id']]) : [];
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
}
