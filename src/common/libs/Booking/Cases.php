<?php

/**
 * Cases. A business makes an asset type a case and lists its contents (types × quantity). One that isn't fixed only says
 * that: its contents are booked as ordinary lines below it, and which units go in is chosen on each job. A unit of a
 * fixed one is filled with the units linked into it (assets_linkedTo, fixed: assets_caseFixed), at any depth. They are inside: not stock of their
 * type. A unit booked without its case is taken out (assetsAssignments_takenOut), which leaves the case incomplete for
 * that job's dates. Units packed into a case for one job remember it on their assignment (assetsAssignments_case).
 */
class Cases
{
    /**
     * The units linked into these cases, at any depth
     * @return array<int, array> by assets_id: assets_id, assets_tag, assets_linkedTo, assets_caseFixed, assetTypes_name, depth
     */
    public static function contents(array $caseIds): array
    {
        global $DBLIB;
        $found = [];
        $level = array_values(array_unique(array_map('intval', $caseIds)));
        for ($depth = 1; $level and $depth <= 10; $depth++) {
            $rows = $DBLIB->rawQuery("SELECT assets.assets_id, assets.assets_tag, assets.assets_linkedTo, assets.assets_caseFixed, assets.assets_isCase, assetTypes.assetTypes_name
                FROM assets INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
                WHERE assets.assets_linkedTo IN (" . implode(",", $level) . ") AND assets.assets_deleted = 0 ORDER BY assets.assets_tag");
            $level = [];
            foreach ($rows as $row) {
                if (isset($found[$row['assets_id']]) or in_array((int) $row['assets_id'], $caseIds)) continue;
                $found[$row['assets_id']] = $row + ["depth" => $depth];
                $level[] = (int) $row['assets_id'];
            }
        }
        return $found;
    }

    /** The case a fixed unit belongs to, at the top, or null if it can be booked on its own */
    public static function fixedIn(int $assetId): ?array
    {
        global $DBLIB;
        $asset = $DBLIB->rawQueryOne("SELECT assets_linkedTo, assets_caseFixed FROM assets WHERE assets_id = ?", [$assetId]);
        if (!$asset or !$asset['assets_caseFixed'] or !$asset['assets_linkedTo']) return null;
        return $DBLIB->rawQueryOne("SELECT assets.assets_id, assets.assets_tag, assetTypes.assetTypes_name FROM assets INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
            WHERE assets.assets_id = ? AND assets.assets_deleted = 0", [$asset['assets_linkedTo']]) ?: null;
    }

    /**
     * The assignments on a job of what is in a case: its contents, and what was packed into it for this job, at any depth
     * @return array[] assetsAssignments_id, assets_id, assetsAssignmentsStatus_id, assetsAssignments_missing
     */
    public static function onJob(int $projectId, int $caseId): array
    {
        global $DBLIB;
        $found = [];
        $level = [$caseId];
        for ($depth = 0; $level and $depth < 10; $depth++) {
            $in = implode(",", $level);
            $rows = $DBLIB->rawQuery("SELECT assetsAssignments.assetsAssignments_id, assetsAssignments.assets_id, assetsAssignments.assetsAssignmentsStatus_id, assetsAssignments.assetsAssignments_missing
                FROM assetsAssignments INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id
                WHERE assetsAssignments.projects_id = ? AND assetsAssignments_deleted = 0 AND assetsAssignments.projectsLines_id IS NOT NULL AND assets.assets_deleted = 0
                AND (assets.assets_linkedTo IN ($in) OR assetsAssignments.assetsAssignments_case IN ($in))", [$projectId]);
            $level = [];
            foreach ($rows as $row) {
                if (isset($found[$row['assets_id']]) or $row['assets_id'] == $caseId) continue;
                $found[$row['assets_id']] = $row;
                $level[] = (int) $row['assets_id'];
            }
        }
        return array_values($found);
    }

    /**
     * Fixed contents of these cases that maintenance blocks or flags, or whose inspection is due, so the case can say "1 of 2 is blocked"
     * @return array<int, array{fixed: int, blocked: int, flagged: int, inspectionDue: int}> by case
     */
    public static function warnings(array $caseIds): array
    {
        require_once __DIR__ . '/AssetInfo.php';
        $warnings = [];
        $contents = array_filter(self::contents($caseIds), fn($unit) => $unit['assets_caseFixed']);
        if (!$contents) return [];
        $marks = AssetInfo::marks(array_keys($contents));
        require_once __DIR__ . '/Inspections.php';
        $due = Inspections::dueBefore(array_keys($contents), null);
        // Each fixed unit counts for the case at the top
        $top = function (int $assetId) use ($contents, $caseIds): int {
            while (isset($contents[$assetId]) and !in_array($assetId, $caseIds)) $assetId = (int) $contents[$assetId]['assets_linkedTo'];
            return $assetId;
        };
        foreach ($contents as $id => $unit) {
            $case = $top((int) $unit['assets_linkedTo']);
            $warnings[$case] ??= ["fixed" => 0, "blocked" => 0, "flagged" => 0, "inspectionDue" => 0];
            if (isset($due[$id])) $warnings[$case]['inspectionDue']++;
            $warnings[$case]['fixed']++;
            if (($marks[$id]['COUNT']['BLOCK'] ?? 0) > 0) $warnings[$case]['blocked']++;
            elseif (($marks[$id]['COUNT']['FLAG'] ?? 0) > 0) $warnings[$case]['flagged']++;
        }
        return $warnings;
    }

    /* ---- Case types ---- */

    /**
     * Which of these types are cases of this business, with their content lists
     * @return array<int, array{fixed: bool, priceIncludes: bool, contents: array<int, int>, names: array<int, string>}> by case type; contents: quantity by content type
     */
    public static function types(array $typeIds, int $instanceId): array
    {
        global $DBLIB;
        $typeIds = array_values(array_unique(array_filter(array_map('intval', $typeIds))));
        if (!$typeIds) return [];
        $in = implode(",", $typeIds);
        $types = [];
        foreach ($DBLIB->rawQuery("SELECT assetTypes_id, assetTypesCases_fixed, assetTypesCases_priceIncludes FROM assetTypesCases WHERE instances_id = ? AND assetTypes_id IN ($in)", [$instanceId]) as $row) {
            $types[(int) $row['assetTypes_id']] = ["fixed" => (bool) $row['assetTypesCases_fixed'], "priceIncludes" => (bool) $row['assetTypesCases_priceIncludes'], "contents" => [], "names" => []];
        }
        if (!$types) return [];
        foreach ($DBLIB->rawQuery("SELECT contents.assetTypes_id, contents.contentType_id, contents.assetTypesCaseContents_quantity AS quantity, assetTypes.assetTypes_name
            FROM assetTypesCaseContents AS contents INNER JOIN assetTypes ON assetTypes.assetTypes_id = contents.contentType_id AND assetTypes.assetTypes_deleted = 0
            WHERE contents.instances_id = ? AND contents.assetTypes_id IN ($in) ORDER BY assetTypes.assetTypes_name, contents.contentType_id", [$instanceId]) as $row) {
            if (!isset($types[$row['assetTypes_id']])) continue;
            $types[$row['assetTypes_id']]['contents'][(int) $row['contentType_id']] = (int) $row['quantity'];
            $types[$row['assetTypes_id']]['names'][(int) $row['contentType_id']] = $row['assetTypes_name'];
        }
        return $types;
    }

    public static function type(int $typeId, int $instanceId): ?array
    {
        return self::types([$typeId], $instanceId)[$typeId] ?? null;
    }

    /**
     * The cases of a business that a type goes in and whose contents are chosen on the job
     * @return array<int, array{name: string, contents: array<int, int>, names: array<int, string>}> by case type
     */
    public static function holding(int $typeId, int $instanceId): array
    {
        global $DBLIB;
        $rows = $DBLIB->rawQuery("SELECT assetTypes.assetTypes_id AS id, assetTypes_name AS name FROM assetTypesCaseContents AS contents
            INNER JOIN assetTypesCases ON assetTypesCases.instances_id = contents.instances_id AND assetTypesCases.assetTypes_id = contents.assetTypes_id AND assetTypesCases_fixed = 0
            INNER JOIN assetTypes ON assetTypes.assetTypes_id = contents.assetTypes_id AND assetTypes_deleted = 0
            WHERE contents.instances_id = ? AND contents.contentType_id = ? ORDER BY assetTypes_name", [$instanceId, $typeId]);
        $types = self::types(array_column($rows, 'id'), $instanceId);
        $cases = [];
        foreach ($rows as $row) $cases[(int) $row['id']] = ["name" => $row['name']] + $types[(int) $row['id']];
        return $cases;
    }

    /** Makes a type a (fixed) case of this business, if it isn't a case yet */
    public static function markType(int $typeId, int $instanceId): void
    {
        global $DBLIB;
        $DBLIB->rawQuery("INSERT IGNORE INTO assetTypesCases (instances_id, assetTypes_id) VALUES (?, ?)", [$instanceId, $typeId]);
        $DBLIB->rawQuery("UPDATE assets SET assets_isCase = 1 WHERE instances_id = ? AND assetTypes_id = ?", [$instanceId, $typeId]);
    }

    /**
     * Makes a case type fixed or not. The contents of cases booked already change with it: to ordinary lines, or on jobs
     * that aren't over to lines that follow the case, as far as nobody changed them or chose assets
     */
    public static function setFixed(int $typeId, int $instanceId, bool $fixed): void
    {
        global $DBLIB;
        $DBLIB->rawQuery("UPDATE assetTypesCases SET assetTypesCases_fixed = ? WHERE instances_id = ? AND assetTypes_id = ?", [(int) $fixed, $instanceId, $typeId]);
        if (!$fixed) {
            $DBLIB->rawQuery("UPDATE projectsLines AS content INNER JOIN projectsLines AS holder ON holder.projectsLines_id = content.projectsLines_parent
                SET content.projectsLines_included = (content.projectsLines_dayRate <=> 0 AND content.projectsLines_weekRate <=> 0), content.projectsLines_perCase = NULL
                WHERE holder.assetTypes_id = ? AND holder.projectsLines_stockInstance = ? AND content.projectsLines_perCase IS NOT NULL", [$typeId, $instanceId]);
            return;
        }
        $DBLIB->rawQuery("UPDATE projectsLines AS content INNER JOIN projectsLines AS holder ON holder.projectsLines_id = content.projectsLines_parent
            INNER JOIN projects ON projects.projects_id = content.projects_id AND projects_dates_deliver_end >= ?
            INNER JOIN assetTypesCaseContents AS list ON list.instances_id = holder.projectsLines_stockInstance AND list.assetTypes_id = holder.assetTypes_id AND list.contentType_id = content.assetTypes_id
            SET content.projectsLines_perCase = list.assetTypesCaseContents_quantity
            WHERE holder.assetTypes_id = ? AND holder.projectsLines_stockInstance = ? AND content.projectsLines_kind = 'type' AND content.projectsLines_perCase IS NULL AND content.projectsLines_deleted = 0
            AND content.projectsLines_quantity = holder.projectsLines_quantity * list.assetTypesCaseContents_quantity
            AND NOT EXISTS (SELECT 1 FROM assetsAssignments WHERE assetsAssignments.projectsLines_id = content.projectsLines_id AND assetsAssignments_deleted = 0)
            AND NOT EXISTS (SELECT 1 FROM projectsSubHires WHERE projectsSubHires.projectsLines_id = content.projectsLines_id AND projectsSubHires_deleted = 0)", [date('Y-m-d H:i:s'), $typeId, $instanceId]);
    }

    /**
     * What is directly in these units now: not deleted, retired or missing
     * @return array<int, array<int, array>> by case unit, then by unit: assets_id, assets_tag, assetTypes_id, assetTypes_name
     */
    public static function inside(array $caseIds): array
    {
        global $DBLIB;
        $caseIds = array_values(array_unique(array_map('intval', $caseIds)));
        if (!$caseIds) return [];
        $inside = [];
        foreach ($DBLIB->rawQuery("SELECT assets.assets_id, assets.assets_tag, assets.assets_linkedTo, assets.assetTypes_id, assetTypes.assetTypes_name
            FROM assets INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
            WHERE assets.assets_linkedTo IN (" . implode(",", $caseIds) . ") AND assets.assets_deleted = 0 AND (assets.assets_endDate IS NULL OR assets.assets_endDate > ?)
            AND NOT EXISTS (SELECT 1 FROM assetsAssignments WHERE assetsAssignments.assets_id = assets.assets_id AND assetsAssignments_deleted = 0 AND assetsAssignments_missing IS NOT NULL)
            ORDER BY assetTypes.assetTypes_name, assets.assets_tag", [date('Y-m-d H:i:s')]) as $row) {
            $inside[(int) $row['assets_linkedTo']][(int) $row['assets_id']] = $row;
        }
        return $inside;
    }

    /**
     * How full case units are, against their type's list. Units of types that aren't fixed cases are left out
     * @return array<int, array{assets_tag: string, type: int, units: array, expected: array, missing: array<string, int>, extra: array<string, int>, complete: bool}>
     */
    public static function filling(array $unitIds): array
    {
        global $DBLIB;
        $unitIds = array_values(array_unique(array_map('intval', $unitIds)));
        if (!$unitIds) return [];
        $units = $DBLIB->rawQuery("SELECT assets_id, assets_tag, assetTypes_id, instances_id FROM assets WHERE assets_id IN (" . implode(",", $unitIds) . ") AND assets_deleted = 0 ORDER BY assets_tag");
        $definitions = [];
        foreach (array_unique(array_column($units, 'instances_id')) as $instance) {
            $definitions[$instance] = self::types(array_column(array_filter($units, fn($unit) => $unit['instances_id'] == $instance), 'assetTypes_id'), (int) $instance);
        }
        $inside = self::inside(array_column($units, 'assets_id'));
        $filling = [];
        foreach ($units as $unit) {
            $type = $definitions[$unit['instances_id']][$unit['assetTypes_id']] ?? null;
            if (!$type or !$type['fixed']) continue;
            $contents = $inside[(int) $unit['assets_id']] ?? [];
            $have = array_count_values(array_map(fn($content) => (int) $content['assetTypes_id'], $contents));
            $names = $type['names'] + array_column($contents, 'assetTypes_name', 'assetTypes_id');
            $missing = $extra = [];
            foreach ($type['contents'] + $have as $typeId => $ignored) {
                $difference = ($have[$typeId] ?? 0) - ($type['contents'][$typeId] ?? 0);
                if ($difference < 0) $missing[$names[$typeId]] = -$difference;
                if ($difference > 0 and $type['contents']) $extra[$names[$typeId]] = $difference;
            }
            $filling[(int) $unit['assets_id']] = ["assets_tag" => $unit['assets_tag'], "type" => (int) $unit['assetTypes_id'], "units" => array_values($contents),
                "expected" => array_map(fn($typeId) => ["id" => $typeId, "name" => $names[$typeId], "quantity" => $type['contents'][$typeId], "have" => $have[$typeId] ?? 0], array_keys($type['contents'])),
                "missing" => $missing, "extra" => $extra, "complete" => !$missing];
        }
        return $filling;
    }

    /**
     * What isn't in fixed cases while they are on a job: missing from the unit itself, or taken out for those dates. What
     * was packed into the case for the job in its place counts as there
     * @return array<int, array<string, int>> by case unit that lacks something: how many, by name of the type
     */
    public static function lacking(array $caseIds, array $project): array
    {
        global $DBLIB;
        $filling = self::filling($caseIds);
        if (!$filling) return [];
        $lacking = array_column(array_map(fn($id, $case) => ["id" => $id, "missing" => $case['missing']], array_keys($filling), $filling), 'missing', 'id');
        foreach (self::takenOut(array_keys($filling), $project['projects_dates_deliver_start'] ?? null, $project['projects_dates_deliver_end'] ?? null) as $out) {
            if ($out['effect'] !== 'book' and $out['projects_id'] != $project['projects_id']) continue;
            $lacking[(int) $out['caseId']][$out['name']] = ($lacking[(int) $out['caseId']][$out['name']] ?? 0) + 1;
        }
        foreach ($DBLIB->rawQuery("SELECT assetsAssignments_case AS caseId, assetTypes_name AS name FROM assetsAssignments INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id
            INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id WHERE projects_id = ? AND assetsAssignments_deleted = 0 AND projectsLines_id IS NOT NULL
            AND assetsAssignments_case IN (" . implode(",", array_keys($filling)) . ") AND NOT assets.assets_linkedTo <=> assetsAssignments_case", [$project['projects_id']]) as $packed) {
            if (isset($lacking[$packed['caseId']][$packed['name']])) $lacking[$packed['caseId']][$packed['name']]--;
        }
        return array_filter(array_map(fn($missing) => array_filter($missing, fn($count) => $count > 0), $lacking));
    }

    /** "Missing 1 × Receiver, 2 × Cable" */
    public static function lackingText(array $missing): string
    {
        return "Missing " . implode(", ", array_map(fn($name, $count) => $count . " × " . $name, array_keys($missing), $missing));
    }

    /**
     * The lines whose units still go into a case that isn't fixed, on its way to a step
     * @param string $step prepared or out
     * @return array[] rows of projectsLines, with name and limit: how many more go into this case
     */
    public static function toPack(int $projectId, int $caseId, string $step): array
    {
        global $DBLIB;
        $case = $DBLIB->rawQueryOne("SELECT projectsLines.projectsLines_id, projectsLines_quantity, assets.assetTypes_id, assets.instances_id FROM assetsAssignments
            INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id INNER JOIN projectsLines ON projectsLines.projectsLines_id = assetsAssignments.projectsLines_id
            WHERE assetsAssignments.projects_id = ? AND assetsAssignments.assets_id = ? AND assetsAssignments_deleted = 0 AND projectsLines_deleted = 0", [$projectId, $caseId]);
        $type = $case ? self::type((int) $case['assetTypes_id'], (int) $case['instances_id']) : null;
        if (!$type or $type['fixed'] or !$type['contents']) return [];
        $there = $step === 'out' ? "'out', 'back'" : "'prepared', 'out', 'back'";
        $lines = [];
        foreach ($DBLIB->rawQuery("SELECT projectsLines.*, assetTypes_name AS name,
                (SELECT COUNT(*) FROM assetsAssignments INNER JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
                    WHERE assetsAssignments.projectsLines_id = projectsLines.projectsLines_id AND assetsAssignments_deleted = 0 AND assetsAssignmentsStatus_step IN ($there)) AS there,
                (SELECT COUNT(*) FROM assetsAssignments WHERE assetsAssignments.projectsLines_id = projectsLines.projectsLines_id AND assetsAssignments_deleted = 0 AND assetsAssignments_case = ?) AS packed,
                (SELECT COALESCE(SUM(projectsSubHires_quantity), 0) FROM projectsSubHires WHERE projectsSubHires.projectsLines_id = projectsLines.projectsLines_id AND projectsSubHires_deleted = 0) AS subHired
            FROM projectsLines INNER JOIN assetTypes ON assetTypes.assetTypes_id = projectsLines.assetTypes_id
            WHERE projectsLines_parent = ? AND projects_id = ? AND projectsLines_deleted = 0 AND projectsLines_kind = 'type' AND projectsLines_perCase IS NULL
            AND projectsLines.assetTypes_id IN (" . implode(",", array_keys($type['contents'])) . ") ORDER BY projectsLines_rank, projectsLines_id", [$caseId, $case['projectsLines_id'], $projectId]) as $line) {
            $line['limit'] = min((int) ceil($line['projectsLines_quantity'] / $case['projectsLines_quantity']) - $line['packed'], $line['projectsLines_quantity'] - $line['subHired'] - $line['there']);
            if ($line['limit'] > 0) $lines[] = $line;
        }
        return $lines;
    }

    /** Records a scan on assets that were moved along inside a scanned case */
    public static function recordScan(array $assetIds, array $scan): void
    {
        global $DBLIB;
        if (!$assetIds) return;
        $scans = array_map(fn($row) => ["assetsBarcodes_id" => $row['id'], "assetsBarcodesScans_barcodeWasScanned" => 0] + $scan,
            $DBLIB->rawQuery("SELECT MIN(assetsBarcodes_id) AS id FROM assetsBarcodes WHERE assetsBarcodes_deleted = 0 AND assets_id IN (" . implode(",", array_map('intval', $assetIds)) . ") GROUP BY assets_id"));
        if ($scans) $DBLIB->insertMulti("assetsBarcodesScans", $scans);
    }

    /**
     * Units booked without their case on jobs that aren't over or cancelled: which case is incomplete when, and why
     * @param array|null $caseIds Only these cases
     * @return array[] case (assets_id), case_tag, assets_tag, name (its type), projects_id, projects_name, projects_number, instances_id (the job's), effect, start, end
     */
    public static function takenOut(?array $caseIds, ?string $start = null, ?string $end = null): array
    {
        global $DBLIB;
        if ($caseIds !== null and !$caseIds) return [];
        $where = $caseIds === null ? "" : " AND assetsAssignments.assetsAssignments_takenOut IN (" . implode(",", array_map('intval', $caseIds)) . ")";
        $values = [];
        if ($start !== null and $end !== null) {
            $where .= " AND projects.projects_dates_deliver_start <= ? AND projects.projects_dates_deliver_end >= ?";
            $values = [$end, $start];
        }
        return $DBLIB->rawQuery("SELECT assetsAssignments.assetsAssignments_takenOut AS caseId, holder.assets_tag AS case_tag, assets.assets_tag, assetTypes.assetTypes_name AS name,
                projects.projects_id, projects.projects_name, projects.projects_number, projects.instances_id, projectsStatuses.projectsStatuses_stockEffect AS effect,
                projects.projects_dates_deliver_start AS start, projects.projects_dates_deliver_end AS end
            FROM assetsAssignments
            INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id AND assets.assets_linkedTo = assetsAssignments.assetsAssignments_takenOut AND assets.assets_deleted = 0
            INNER JOIN assets AS holder ON holder.assets_id = assetsAssignments.assetsAssignments_takenOut
            INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
            INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id AND projects.projects_deleted = 0
            INNER JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id AND projectsStatuses.projectsStatuses_stockEffect != 'release'
            WHERE assetsAssignments_deleted = 0 AND assetsAssignments.projectsLines_id IS NOT NULL AND projects.projects_dates_deliver_start IS NOT NULL AND projects.projects_dates_deliver_end IS NOT NULL$where
            ORDER BY projects.projects_dates_deliver_start, holder.assets_tag, assets.assets_tag", $values ?: null);
    }

    /** The case at the top a unit is inside of, or null */
    public static function topOf(int $assetId): ?array
    {
        $top = null;
        for ($depth = 0; $depth < 10 and $case = self::fixedIn($assetId); $depth++) {
            $top = $case;
            $assetId = (int) $case['assets_id'];
        }
        return $top;
    }
}
