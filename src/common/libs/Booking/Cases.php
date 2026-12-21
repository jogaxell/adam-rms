<?php

/**
 * Cases: assets that hold other units. What is linked to a case (assets_linkedTo) are its contents, at any depth, as a
 * case can stand inside another case. Fixed contents (assets_caseFixed) are only booked with their case. Units packed
 * into a case for one job remember it on their assignment (assetsAssignments_case).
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
}
