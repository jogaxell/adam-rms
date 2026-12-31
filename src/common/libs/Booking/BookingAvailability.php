<?php

/**
 * What stock is free, held and short (v2 booking, tasks/v2.md).
 *
 * Stock is counted per asset type and owning business, at every moment: two jobs that don't overlap each other only need
 * the same units once. A job whose status holds stock never takes it from anybody. If jobs that book stock need more
 * than there is, the one booked first keeps it, and the later one is short.
 *
 * shortages() and spare() only work on the arrays they get; the rest loads those from the database. Times are Unix
 * timestamps, and a job needs its units up to and including its end, so one that starts at the second another ends
 * overlaps it, as it always has.
 *
 * A unit: ["until" => last moment it can be used, or null, "off" => [[from, to], ...] while it can't (a case with a unit taken out)]
 * A line: ["id", "project", "quantity", "start", "end", "effect" => hold|book, "booked" => timestamp or null, "sort" => position on the job]
 */
class BookingAvailability
{
    /**
     * What projects_booked becomes when a job's status changes. Moving between two statuses that both book keeps the
     * job's place in the queue
     * @param string|null $since projects_booked until now
     * @param string|null $oldEffect projectsStatuses_stockEffect of the status it had, null for a new job
     */
    public static function bookedSince(?string $since, ?string $oldEffect, string $newEffect): ?string
    {
        if ($newEffect !== 'book') return null;
        return ($since !== null and $oldEffect === 'book') ? $since : date('Y-m-d H:i:s');
    }

    /** Units still in use at a moment */
    private static function stockAt(array $units, int $time): int
    {
        return count(array_filter($units, function ($unit) use ($time) {
            if ($unit['until'] !== null and $unit['until'] < $time) return false;
            foreach ($unit['off'] ?? [] as [$from, $to]) if ($from <= $time and $to >= $time) return false;
            return true;
        }));
    }

    /**
     * The moments between $start and $end at which demand can go up or stock down
     * @return int[]
     */
    private static function moments(int $start, int $end, array $lines, array $units): array
    {
        $moments = [$start => true];
        foreach ($lines as $line) if ($line['start'] > $start and $line['start'] <= $end) $moments[$line['start']] = true;
        foreach ($units as $unit) if ($unit['until'] !== null and $unit['until'] >= $start and $unit['until'] < $end) $moments[$unit['until'] + 1] = true;
        foreach ($units as $unit) foreach ($unit['off'] ?? [] as [$from, $to]) {
            if ($from > $start and $from <= $end) $moments[$from] = true;
            if ($to >= $start and $to < $end) $moments[$to + 1] = true;
        }
        return array_keys($moments);
    }

    /** Whether $a gets its stock before $b. Every line of a job that books comes before every job that only holds */
    private static function comesBefore(array $a, array $b): bool
    {
        $rank = fn($line) => [$line['effect'] === 'book' ? 0 : 1, $line['booked'] ?? PHP_INT_MAX, $line['project'], $line['sort'], $line['id']];
        return $rank($a) < $rank($b);
    }

    /**
     * How many units each line is short of
     * @param array $units The type's usable units
     * @param array $lines Every line of the type that holds or books
     * @param int|null $projectId Only work out this job's lines
     * @return array<int, int> line id => units short, 0 if it is covered
     */
    public static function shortages(array $units, array $lines, ?int $projectId = null): array
    {
        $short = [];
        foreach ($lines as $line) {
            if ($projectId !== null and $line['project'] !== $projectId) continue;
            // Stock taken before this line gets any: what is booked earlier, and this job's own lines above it
            $before = array_filter($lines, fn($other) => $other['id'] !== $line['id'] and $other['start'] <= $line['end'] and $other['end'] >= $line['start']
                and ($other['effect'] === 'book' or $other['project'] === $line['project']) and self::comesBefore($other, $line));
            $short[$line['id']] = 0;
            foreach (self::moments($line['start'], $line['end'], $before, $units) as $time) {
                $taken = array_sum(array_map(fn($other) => ($other['start'] <= $time and $other['end'] >= $time) ? $other['quantity'] : 0, $before));
                $short[$line['id']] = max($short[$line['id']], min($line['quantity'], $taken + $line['quantity'] - self::stockAt($units, $time)));
            }
        }
        return $short;
    }

    /**
     * How many units are left for the whole of a period, after everything booked and the lines of $projectId. Below 0
     * if it is overbooked already
     */
    public static function spare(array $units, array $lines, int $start, int $end, ?int $projectId = null): int
    {
        $counted = array_filter($lines, fn($line) => $line['start'] <= $end and $line['end'] >= $start and ($line['effect'] === 'book' or $line['project'] === $projectId));
        $spare = PHP_INT_MAX;
        foreach (self::moments($start, $end, $counted, $units) as $time) {
            $taken = array_sum(array_map(fn($line) => ($line['start'] <= $time and $line['end'] >= $time) ? $line['quantity'] : 0, $counted));
            $spare = min($spare, self::stockAt($units, $time) - $taken);
        }
        return $spare;
    }

    /**
     * How many of a line's units are only free because a buffer after a return is ignored. Never a shortage, only a hint
     * @return array{units: int, hours: float}|null hours = the shortest rest among them
     */
    public static function tightReturn(array $units, array $lines, array $line, int $bufferHours): ?array
    {
        if ($bufferHours < 1) return null;
        $buffer = $bufferHours * 3600;
        $rested = array_map(fn($other) => $other['project'] === $line['project'] ? $other : ["end" => $other['end'] + $buffer] + $other, $lines);
        // Jobs ending within the buffer before this one starts. Asked as if this job came last, as its place in the queue doesn't matter here
        $last = ["effect" => "hold"] + $line;
        $replace = fn($all) => array_map(fn($other) => $other['id'] === $line['id'] ? $last : $other, $all);
        $tight = self::shortages($units, $replace($rested), $line['project'])[$line['id']] - self::shortages($units, $replace($lines), $line['project'])[$line['id']];
        if ($tight < 1) return null;
        $gaps = [];
        foreach ($lines as $other) if ($other['effect'] === 'book' and $other['project'] !== $line['project'] and $other['end'] < $line['start'] and $other['end'] + $buffer >= $line['start']) $gaps[] = $line['start'] - $other['end'];
        return $gaps ? ["units" => $tight, "hours" => round(min($gaps) / 3600, 1)] : null;
    }

    private static function time(?string $value): ?int
    {
        return $value === null ? null : strtotime($value . ' UTC'); // Only ever compared with each other, so the zone doesn't matter - but summer time would
    }

    /**
     * Assets of the given businesses that maintenance, or a failed inspection of a blocking template, blocks. The same rule as AssetInfo::marks()
     * @return array<int, true>
     */
    public static function blockedAssets(array $instanceIds): array
    {
        global $DBLIB;
        if (!$instanceIds) return [];
        $DBLIB->where("instances_id", $instanceIds, "IN");
        $DBLIB->where("maintenanceJobs_deleted", 0);
        $DBLIB->where("maintenanceJobs_blockAssets", 1);
        $blocked = [];
        foreach ($DBLIB->get("maintenanceJobs", null, ["maintenanceJobs_assets", "maintenanceJobs_assetsResolved"]) as $job) {
            foreach (array_diff(explode(",", (string) $job['maintenanceJobs_assets']), explode(",", (string) $job['maintenanceJobs_assetsResolved'])) as $asset) if ($asset !== '') $blocked[(int) $asset] = true;
        }
        require_once __DIR__ . '/Inspections.php';
        foreach (Inspections::failures(null, $instanceIds) as $asset => $failures) {
            if (in_array('block', array_column($failures, 'effect'), true)) $blocked[$asset] = true;
        }
        return $blocked;
    }

    /**
     * The stock and all its bookings for some asset types of one owning business
     * @param string|null $start Only bookings that reach into this period, or end within the longest buffer before it
     * @param int|null $projectId The job asking: what it takes out of cases counts even while its status only holds
     * @return array<int, array{owned: int, units: array, lines: array, buffer: int}> by assetTypes_id
     */
    private static function load(array $typeIds, int $stockInstance, ?string $start, ?string $end, int $longestBuffer = 0, ?int $projectId = null): array
    {
        global $DBLIB;
        if (!$typeIds) return [];
        $DBLIB->where("assetTypes_id", $typeIds, "IN");
        $types = [];
        foreach ($DBLIB->get("assetTypes", null, ["assetTypes_id", "assetTypes_bufferHours"]) as $type) $types[$type['assetTypes_id']] = ["owned" => 0, "units" => [], "lines" => [], "buffer" => (int) $type['assetTypes_bufferHours']];
        if ($types) $longestBuffer = max($longestBuffer, ...array_column($types, 'buffer'));

        $DBLIB->where("assets.assetTypes_id", $typeIds, "IN");
        $DBLIB->where("assets.instances_id", $stockInstance);
        $DBLIB->where("assets.assets_deleted", 0);
        // Units fixed in a case aren't stock of their type: they only go out with their case
        $DBLIB->where("(assets.assets_caseFixed = 0 OR assets.assets_linkedTo IS NULL)");
        $assets = $DBLIB->get("assets", null, ["assets_id", "assetTypes_id", "assets_endDate",
            "EXISTS (SELECT 1 FROM assetsAssignments WHERE assetsAssignments.assets_id = assets.assets_id AND assetsAssignments_deleted = 0 AND assetsAssignments_missing IS NOT NULL) AS missing"]);
        $blocked = self::blockedAssets([$stockInstance]);
        // A fixed case only counts when it is complete (one that isn't covers the line it was chosen for), and not while a unit is taken out of it
        require_once __DIR__ . '/Cases.php';
        $cases = Cases::types($typeIds, $stockInstance);
        $filling = [];
        $off = [];
        $alone = [];
        if ($cases) {
            $caseUnits = array_column(array_filter($assets, fn($asset) => isset($cases[$asset['assetTypes_id']])), 'assets_id');
            $filling = Cases::filling($caseUnits);
            foreach (Cases::takenOut($caseUnits, $start, $end) as $out) {
                if ($out['effect'] === 'book' or $out['projects_id'] == $projectId) $off[$out['caseId']][] = [self::time($out['start']), self::time($out['end'])];
            }
        }
        foreach ($assets as $asset) {
            $until = self::time($asset['assets_endDate']);
            if ($until === null or $until >= time()) $types[$asset['assetTypes_id']]['owned']++;
            if ($asset['missing'] or isset($blocked[$asset['assets_id']])) continue;
            if (!($filling[$asset['assets_id']]['complete'] ?? true)) {
                $alone[] = (int) $asset['assets_id'];
                continue;
            }
            $types[$asset['assetTypes_id']]['units'][] = ["until" => $until] + (isset($off[$asset['assets_id']]) ? ["off" => $off[$asset['assets_id']]] : []);
        }

        $DBLIB->join("projects", "projectsLines.projects_id=projects.projects_id", "INNER");
        $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "INNER");
        $DBLIB->where("projectsLines.assetTypes_id", $typeIds, "IN");
        $DBLIB->where("projectsLines.projectsLines_stockInstance", $stockInstance);
        $DBLIB->where("projectsLines.projectsLines_deleted", 0);
        $DBLIB->where("projectsLines.projectsLines_kind", "type");
        $DBLIB->where("projectsLines.projectsLines_perCase IS NULL"); // Contents of a case come with it
        $DBLIB->where("projects.projects_deleted", 0);
        $DBLIB->where("projectsStatuses.projectsStatuses_stockEffect", "release", "!=");
        $DBLIB->where("projects.projects_dates_deliver_start IS NOT NULL");
        $DBLIB->where("projects.projects_dates_deliver_end IS NOT NULL");
        if ($start !== null and $end !== null) {
            $DBLIB->where("projects.projects_dates_deliver_start", $end, "<=");
            $DBLIB->where("projects.projects_dates_deliver_end", date('Y-m-d H:i:s', strtotime($start) - ($longestBuffer + 1) * 3600), ">=");
        }
        foreach ($DBLIB->get("projectsLines", null, ["projectsLines.projectsLines_id", "projectsLines.assetTypes_id", "projectsLines.projectsLines_quantity", "projectsLines.projectsLines_rank", "projects.projects_id", "projects.projects_name",
            "projects.projects_dates_deliver_start", "projects.projects_dates_deliver_end", "projects.projects_booked", "projectsStatuses.projectsStatuses_stockEffect",
            "(SELECT COUNT(*) FROM assetsAssignments INNER JOIN assets AS fixed ON fixed.assets_id = assetsAssignments.assets_id WHERE assetsAssignments.projectsLines_id = projectsLines.projectsLines_id
                AND assetsAssignments_deleted = 0 AND ((fixed.assets_caseFixed = 1 AND fixed.assets_linkedTo IS NOT NULL)" . ($alone ? " OR fixed.assets_id IN (" . implode(",", $alone) . ")" : "") . ")) AS fixedUnits",
            "(SELECT COALESCE(SUM(projectsSubHires_quantity), 0) FROM projectsSubHires WHERE projectsSubHires.projectsLines_id = projectsLines.projectsLines_id AND projectsSubHires_deleted = 0) AS subHired"]) as $row) {
            $types[$row['assetTypes_id']]['lines'][] = [
                "id" => (int) $row['projectsLines_id'], "project" => (int) $row['projects_id'], "name" => $row['projects_name'], "quantity" => max(0, (int) $row['projectsLines_quantity'] - (int) $row['fixedUnits'] - (int) $row['subHired']), // Fixed units come from their case, sub-hired ones from the supplier
                "start" => self::time($row['projects_dates_deliver_start']), "end" => self::time($row['projects_dates_deliver_end']),
                "effect" => $row['projectsStatuses_stockEffect'], "booked" => self::time($row['projects_booked']), "sort" => (int) $row['projectsLines_rank'],
                "subHired" => (int) $row['subHired'], "withoutSubHire" => max(0, (int) $row['projectsLines_quantity'] - (int) $row['fixedUnits']),
            ];
        }
        return $types;
    }

    /**
     * All stock of one type of one owning business and every job that holds or books it, with how short each line is
     * @return array{owned: int, units: array, lines: array, short: array<int, int>} see load()
     */
    public static function ofType(int $typeId, int $stockInstance): array
    {
        $type = self::load([$typeId], $stockInstance, null, null)[$typeId] ?? ["owned" => 0, "units" => [], "lines" => []];
        return $type + ["short" => self::shortages($type['units'], $type['lines'])];
    }

    /**
     * The stock of some asset types for a period, e.g. for the asset search
     * @param int|null $projectId The job to add to: its own lines count as taken, and it isn't listed among the others
     * @return array<int, array{owned: int, free: int, held: int, heldBy: array<int, string>, bookedBy: array<int, string>}> by assetTypes_id.
     *   held = how many of the free ones other jobs hold at once, at most
     */
    public static function forPeriod(array $typeIds, int $stockInstance, string $start, string $end, ?int $projectId = null): array
    {
        $loaded = self::load($typeIds, $stockInstance, $start, $end, 0, $projectId);
        $start = self::time($start);
        $end = self::time($end);
        $result = [];
        foreach ($loaded as $typeId => $type) {
            $others = array_filter($type['lines'], fn($line) => $line['project'] !== $projectId and $line['start'] <= $end and $line['end'] >= $start);
            $holding = array_filter($others, fn($line) => $line['effect'] === 'hold');
            $free = max(0, self::spare($type['units'], $type['lines'], $start, $end, $projectId));
            $heldAtOnce = -self::spare([], array_map(fn($line) => ["effect" => "book"] + $line, $holding), $start, $end);
            $result[$typeId] = [
                "owned" => $type['owned'], "free" => $free, "held" => min($free, $heldAtOnce),
                "heldBy" => array_column($holding, 'name', 'project'),
                "bookedBy" => array_column(array_filter($others, fn($line) => $line['effect'] === 'book'), 'name', 'project'),
            ];
        }
        return $result;
    }

    /**
     * How many of some types are free on each day of a period, for the chart when adding material. A day the job runs
     * on only counts the job's own hours of it, so the lowest of those days is forPeriod()'s free
     * @return array<int, array<int, array{date: string, free: int, job: bool}>> by assetTypes_id
     */
    public static function perDay(array $typeIds, int $stockInstance, string $from, string $to, string $jobStart, string $jobEnd, int $projectId): array
    {
        $start = self::time($jobStart);
        $end = self::time($jobEnd);
        $first = self::time(substr($from, 0, 10) . " 00:00:00");
        $last = self::time(substr($to, 0, 10) . " 00:00:00");
        $result = [];
        foreach (self::load($typeIds, $stockInstance, gmdate("Y-m-d H:i:s", $first), gmdate("Y-m-d H:i:s", $last + 86399), 0, $projectId) as $typeId => $type) {
            for ($day = $first; $day <= $last; $day += 86400) {
                $job = ($day <= $end and $day + 86399 >= $start);
                $free = self::spare($type['units'], $type['lines'], $job ? max($day, $start) : $day, $job ? min($day + 86399, $end) : $day + 86399, $projectId);
                $result[$typeId][] = ["date" => gmdate("Y-m-d", $day), "free" => max(0, $free), "job" => $job];
            }
        }
        return $result;
    }

    /**
     * How a job's lines are covered
     * @return array<int, array{short: int, others: int, tight: array|null, taken: array, spare?: int}> by projectsLines_id. spare (only on lines with a
     *   sub-hire) = how many sub-hired units are more than the line needs. others = how many units of the
     *   type jobs booked later are short of because of this job, which was booked first. taken = chosen units another job
     *   has booked at the same time: [["assets_id", "projects_id", "projects_name"], ...]. Empty without delivery dates or once its status releases the stock
     */
    public static function forProject(int $projectId): array
    {
        global $DBLIB;
        $DBLIB->where("projects_id", $projectId);
        $DBLIB->where("projectsLines_deleted", 0);
        $DBLIB->where("projectsLines_kind", "type");
        $rows = array_column($DBLIB->get("projectsLines", null, ["projectsLines_id", "assetTypes_id", "projectsLines_stockInstance", "projectsLines_bufferHours"]), null, 'projectsLines_id');
        $typesByOwner = [];
        foreach ($rows as $row) $typesByOwner[$row['projectsLines_stockInstance']][$row['assetTypes_id']] = $row['assetTypes_id'];

        $DBLIB->where("projects_id", $projectId);
        $dates = $DBLIB->getOne("projects", ["projects_dates_deliver_start", "projects_dates_deliver_end"]);
        $buffers = array_filter(array_column($rows, 'projectsLines_bufferHours'));
        $result = [];
        foreach ($typesByOwner as $owner => $typeIds) {
            foreach (self::load(array_values($typeIds), (int) $owner, $dates['projects_dates_deliver_start'], $dates['projects_dates_deliver_end'], $buffers ? (int) max($buffers) : 0, $projectId) as $type) {
                $shortages = self::shortages($type['units'], $type['lines'], $projectId);
                $others = null;
                foreach ($shortages as $lineId => $short) {
                    $line = $type['lines'][array_search($lineId, array_column($type['lines'], 'id'))];
                    $others ??= $line['effect'] === 'book' ? max(0, -self::spare($type['units'], $type['lines'], $line['start'], $line['end'], $projectId) - array_sum($shortages)) : 0;
                    // How short the line would be without its supplier, to tell whether too many are sub-hired
                    $spare = [];
                    if ($line['subHired']) {
                        $alone = array_map(fn($other) => $other['id'] === $lineId ? ["quantity" => $other['withoutSubHire']] + $other : $other, $type['lines']);
                        $spare = ["spare" => max(0, $line['subHired'] - self::shortages($type['units'], $alone, $projectId)[$lineId])];
                    }
                    $result[$lineId] = ["short" => $short, "others" => $others, "tight" => self::tightReturn($type['units'], $type['lines'], $line, (int) ($rows[$lineId]['projectsLines_bufferHours'] ?? $type['buffer'])), "taken" => []] + $spare;
                }
            }
        }
        foreach (self::takenUnits($projectId) as $unit) if (isset($result[$unit['projectsLines_id']])) $result[$unit['projectsLines_id']]['taken'][] = ["assets_id" => $unit['assets_id'], "projects_id" => $unit['projects_id'], "projects_name" => $unit['projects_name']];
        return $result;
    }

    /** Units chosen on a job that another job, whose status books stock, has chosen for an overlapping time */
    private static function takenUnits(int $projectId): array
    {
        global $DBLIB;
        return $DBLIB->rawQuery("SELECT own.projectsLines_id, own.assets_id, other.projects_id, otherJob.projects_name
            FROM assetsAssignments AS own
            INNER JOIN projects AS ownJob ON ownJob.projects_id = own.projects_id
            INNER JOIN assetsAssignments AS other ON other.assets_id = own.assets_id AND other.projects_id != own.projects_id
            INNER JOIN projects AS otherJob ON otherJob.projects_id = other.projects_id
            INNER JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = otherJob.projectsStatuses_id
            WHERE own.projects_id = ? AND own.projectsLines_id IS NOT NULL AND own.assetsAssignments_deleted = 0
            AND other.assetsAssignments_deleted = 0 AND other.projectsLines_id IS NOT NULL
            AND otherJob.projects_deleted = 0 AND projectsStatuses.projectsStatuses_stockEffect = 'book'
            AND otherJob.projects_dates_deliver_start <= ownJob.projects_dates_deliver_end AND otherJob.projects_dates_deliver_end >= ownJob.projects_dates_deliver_start", [$projectId]);
    }
}
