<?php
require_once __DIR__ . '/DispatchList.php';
require_once __DIR__ . '/BookingAvailability.php';

/**
 * The scanner page's jobs (v2): which go out, which are due back, and what one still needs. The same counts as Asset
 * Dispatch (DispatchList), made small enough to be fetched again after every scan
 */
class Packing
{
    /** Shortages are worked out job by job, so only for the jobs that go out soon */
    private const SHORT_DAYS = 14;
    private const SHORT_JOBS = 40;

    /**
     * The jobs to check out: not ended more than a week ago and still using material, soonest first. With $back those with
     * something out instead, whenever they were
     * @return array<int, array{id: int, number: string, name: string, client: ?string, start: ?string, end: ?string, day: ?array, dates: string, total: int, picked: int, out: int, back: int, missing: int, short: int, group: string}>
     */
    public static function jobs(int $instanceId, bool $back): array
    {
        global $DBLIB;
        $now = time();
        $where = $back ? "projects.projects_id IN (SELECT projects_id FROM assetsAssignments INNER JOIN assetsAssignmentsStatus AS outNow ON outNow.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
                    WHERE assetsAssignments_deleted = 0 AND projectsLines_id IS NOT NULL AND outNow.assetsAssignmentsStatus_step = 'out' AND assetsAssignments_missing IS NULL
                UNION SELECT projects_id FROM projectsSubHires WHERE projectsSubHires_deleted = 0 AND projectsSubHires_out > projectsSubHires_back
                UNION SELECT projects_id FROM projectsLines WHERE projectsLines_deleted = 0 AND projectsLines_dispatch = 1 AND projectsLines_kind = 'text' AND projectsLines_out > projectsLines_back)"
            : "projectsStatuses_stockEffect != 'release' AND (projects_dates_deliver_end IS NULL OR projects_dates_deliver_end >= ?)
                AND EXISTS (SELECT 1 FROM projectsLines WHERE projectsLines.projects_id = projects.projects_id AND projectsLines_deleted = 0 AND (projectsLines_kind = 'type' OR (projectsLines_kind = 'text' AND projectsLines_dispatch = 1 AND projectsLines_quantity > 0)))";
        $order = $back ? "projects_dates_deliver_end IS NULL, projects_dates_deliver_end" : "projects_dates_deliver_start IS NULL, projects_dates_deliver_start";
        $jobs = $DBLIB->rawQuery("SELECT projects.projects_id, projects_name, projects_number, projects_dates_deliver_start, projects_dates_deliver_end, clients_name
            FROM projects INNER JOIN projectsTypes ON projectsTypes.projectsTypes_id = projects.projectsTypes_id
            INNER JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id
            LEFT JOIN clients ON clients.clients_id = projects.clients_id
            WHERE projects.instances_id = ? AND projects_deleted = 0 AND projects_archived = 0 AND projectsTypes_config_assets = 1 AND $where
            ORDER BY $order, projects.projects_id LIMIT 300", $back ? [$instanceId] : [$instanceId, date("Y-m-d H:i:s", strtotime("-7 days"))]);
        if (!$jobs) return [];
        $counts = self::counts(array_map('intval', array_column($jobs, 'projects_id')));
        $checked = 0;
        $list = [];
        foreach ($jobs as $job) {
            $id = (int) $job['projects_id'];
            $start = $job['projects_dates_deliver_start'] ? strtotime($job['projects_dates_deliver_start']) : null;
            $end = $job['projects_dates_deliver_end'] ? strtotime($job['projects_dates_deliver_end']) : null;
            $count = $counts[$id] ?? ["total" => 0, "picked" => 0, "out" => 0, "back" => 0, "missing" => 0];
            if ($back) $group = ($end !== null and $end < strtotime("tomorrow")) ? "due" : "out";
            elseif ($count['total'] > 0 and $count['out'] >= $count['total']) $group = "gone";
            else $group = ($start !== null and $start < strtotime("tomorrow +10 days")) ? "soon" : "later";
            $short = 0;
            if (!$back and $group !== "gone" and $start !== null and $start < strtotime("+" . self::SHORT_DAYS . " days") and ($end === null or $end > $now) and $checked++ < self::SHORT_JOBS) {
                $short = (int) array_sum(array_column(BookingAvailability::forProject($id), 'short'));
            }
            $day = $back ? $job['projects_dates_deliver_end'] : $job['projects_dates_deliver_start'];
            $list[] = ["id" => $id, "number" => (string) ($job['projects_number'] ?: $id), "name" => $job['projects_name'], "client" => $job['clients_name'],
                "start" => $job['projects_dates_deliver_start'], "end" => $job['projects_dates_deliver_end'], "when" => $day ? DateFormat::dayMonth($day, true) : null,
                "overdue" => ($back and $end !== null and $end < $now), "short" => $short, "group" => $group] + $count;
        }
        return $list;
    }

    /** How far each job's material is, sub-hired units and free text lines (as DispatchList::textCount) included, by the numbers DispatchList has. One query for all of them */
    private static function counts(array $projectIds): array
    {
        global $DBLIB;
        $in = implode(",", $projectIds);
        $rows = $DBLIB->rawQuery("SELECT projectsLines.projects_id,
                SUM(IF(projectsLines_kind = 'text', IF(projectsLines_quantity = FLOOR(projectsLines_quantity), projectsLines_quantity, 1), GREATEST(projectsLines_quantity, COALESCE(units.number, 0) + COALESCE(hired.number, 0)))) AS total,
                SUM(IF(projectsLines_kind = 'text', GREATEST(projectsLines_prepared, projectsLines_out, projectsLines_back), COALESCE(units.picked, 0) + COALESCE(hired.picked, 0))) AS picked,
                SUM(IF(projectsLines_kind = 'text', GREATEST(projectsLines_out, projectsLines_back), COALESCE(units.gone, 0) + COALESCE(hired.gone, 0))) AS gone,
                SUM(IF(projectsLines_kind = 'text', projectsLines_back, COALESCE(units.back, 0) + COALESCE(hired.back, 0))) AS back, SUM(COALESCE(units.missing, 0)) AS missing
            FROM projectsLines
            LEFT JOIN (SELECT projectsLines_id, COUNT(*) AS number, SUM(assetsAssignmentsStatus_step IN ('prepared', 'out', 'back')) AS picked, SUM(assetsAssignmentsStatus_step IN ('out', 'back')) AS gone,
                    SUM(assetsAssignmentsStatus_step = 'back' AND assetsAssignments_missing IS NULL) AS back, SUM(assetsAssignments_missing IS NOT NULL) AS missing
                FROM assetsAssignments INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id AND assets_deleted = 0
                LEFT JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
                WHERE assetsAssignments.projects_id IN ($in) AND assetsAssignments_deleted = 0 AND projectsLines_id IS NOT NULL GROUP BY projectsLines_id) AS units ON units.projectsLines_id = projectsLines.projectsLines_id
            LEFT JOIN (SELECT projectsLines_id, SUM(projectsSubHires_quantity) AS number, SUM(GREATEST(projectsSubHires_prepared, projectsSubHires_out, projectsSubHires_back)) AS picked,
                    SUM(GREATEST(projectsSubHires_out, projectsSubHires_back)) AS gone, SUM(projectsSubHires_back) AS back
                FROM projectsSubHires WHERE projects_id IN ($in) AND projectsSubHires_deleted = 0 GROUP BY projectsLines_id) AS hired ON hired.projectsLines_id = projectsLines.projectsLines_id
            WHERE projectsLines.projects_id IN ($in) AND projectsLines_deleted = 0 AND (projectsLines_kind = 'type' OR (projectsLines_kind = 'text' AND projectsLines_dispatch = 1 AND projectsLines_quantity > 0)) GROUP BY projectsLines.projects_id");
        $counts = [];
        foreach ($rows as $row) $counts[$row['projects_id']] = ["total" => (int) $row['total'], "picked" => (int) $row['picked'], "out" => (int) $row['gone'], "back" => (int) $row['back'], "missing" => (int) $row['missing']];
        return $counts;
    }

    /**
     * One job's lines with how many of each are picked, out and back
     * @param array $project A projects row, checked to belong to the user's business
     * @return array{job: array, sections: array} sections: name and rows, each with kind (type, package or text), quantity, name, comment, depth, owner (another business whose stock it is), suppliers, short, problems, its own counts and units (tag, rank as in DispatchList::RANKS, missing)
     */
    public static function job(array $project): array
    {
        global $AUTH;
        require_once __DIR__ . '/JobMaterial.php';
        require_once __DIR__ . '/../bCMS/projectFinance.php';
        $material = new JobMaterial($project, (new projectFinance())->durationMathsForProject($project), $AUTH->data['instance']['instances_config_currency']);
        $attention = Warehouse::attention((int) $project['projects_id'], $project['projects_dates_deliver_end']);
        $list = DispatchList::build($material, $project, $attention, $AUTH->data['instance']['modules']);
        $sums = ["total" => 0, "picked" => 0, "out" => 0, "back" => 0, "missing" => 0];
        $sections = [];
        foreach ($list['sections'] as $section) {
            $rows = [];
            foreach ($section['rows'] as $row) {
                $missing = count(array_filter($row['units'], fn($unit) => $unit['missing']));
                $problems = [];
                foreach ($row['units'] as $unit) foreach ($unit['problems'] as $problem) $problems[$problem] = ($problems[$problem] ?? 0) + 1;
                $own = ["total" => (int) $row['own']['total'], "picked" => (int) $row['own']['picked'], "out" => (int) $row['own']['gone'], "back" => (int) $row['own']['back'], "missing" => $missing];
                foreach ($own as $key => $value) $sums[$key] += $value;
                $rows[] = ["id" => (int) $row['id'], "kind" => $row['kind'], "name" => $row['name'], "quantity" => $row['quantity'], "comment" => $row['comment'], "depth" => $row['depth'],
                    "may" => $row['may'], "short" => $row['short'], "subHired" => (int) array_sum($row['suppliers']),
                    "suppliers" => array_map(fn($name, $quantity) => ["name" => (string) $name, "quantity" => $quantity], array_keys($row['suppliers']), array_values($row['suppliers'])),
                    "owner" => ($row['kind'] === 'type' and $row['owner'] !== (int) $project['instances_id']) ? $row['ownerName'] : null, "problems" => $problems,
                    "units" => array_map(fn($unit) => ["tag" => $unit['tag'], "rank" => $unit['rank'], "missing" => $unit['missing']], $row['units'])] + $own;
            }
            $sections[] = ["name" => $section['name'], "rows" => $rows];
        }
        return ["job" => ["id" => (int) $project['projects_id'], "number" => (string) ($project['projects_number'] ?: $project['projects_id']), "name" => $project['projects_name']] + $sums, "sections" => $sections];
    }
}
