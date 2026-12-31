<?php

/** Maintenance marks and last known places of many assets at once */
class AssetInfo
{
    private const JOB_FIELDS = ["maintenanceJobs.maintenanceJobs_id", "maintenanceJobs.maintenanceJobs_title", "maintenanceJobs.maintenanceJobs_faultDescription", "maintenanceJobs.maintenanceJobs_assets", "maintenanceJobs.maintenanceJobs_assetsResolved",
        "maintenanceJobs.maintenanceJobs_flagAssets", "maintenanceJobs.maintenanceJobs_blockAssets", "maintenanceJobsStatuses.maintenanceJobsStatuses_name"];

    /**
     * The open maintenance jobs that flag or block each asset
     * @return array<int, array{FLAG: array, BLOCK: array, COUNT: array{FLAG: int, BLOCK: int}}> by assets_id, for every asset asked for
     */
    public static function marks(array $assetIds): array
    {
        global $DBLIB;
        $marks = array_fill_keys($assetIds, ["BLOCK" => [], "FLAG" => [], "COUNT" => ["BLOCK" => 0, "FLAG" => 0]]);
        if (!$marks) return [];
        // The assets of a maintenance job are a comma separated list, so the jobs are read once and matched here
        $DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
        $DBLIB->where("(maintenanceJobs.maintenanceJobs_blockAssets = 1 OR maintenanceJobs.maintenanceJobs_flagAssets = 1)");
        $DBLIB->where("maintenanceJobs.instances_id IN (SELECT instances_id FROM assets WHERE assets_id IN (" . implode(",", array_map('intval', array_keys($marks))) . "))");
        $DBLIB->join("maintenanceJobsStatuses", "maintenanceJobs.maintenanceJobsStatuses_id=maintenanceJobsStatuses.maintenanceJobsStatuses_id", "LEFT");
        $DBLIB->orderBy("maintenanceJobs.maintenanceJobs_priority", "DESC");
        foreach ($DBLIB->get("maintenanceJobs", null, self::JOB_FIELDS) as $job) {
            $open = array_diff(explode(",", (string) $job['maintenanceJobs_assets']), explode(",", (string) $job['maintenanceJobs_assetsResolved']));
            foreach (array_unique($open) as $assetId) {
                if (!isset($marks[$assetId])) continue;
                foreach (["BLOCK" => "maintenanceJobs_blockAssets", "FLAG" => "maintenanceJobs_flagAssets"] as $kind => $column) {
                    if ($job[$column] != 1) continue;
                    $marks[$assetId][$kind][] = $job;
                    $marks[$assetId]['COUNT'][$kind]++;
                }
            }
        }
        // A failed inspection marks the unit too, until a later one passes: it blocks or only warns, as its template says.
        // It stands for the job it went on, so it's one mark
        require_once __DIR__ . '/Inspections.php';
        $failures = Inspections::failures(array_keys($marks));
        $jobIds = [];
        foreach ($failures as $templates) foreach ($templates as $failure) if ($failure['job'] !== null) $jobIds[] = $failure['job'];
        $jobs = [];
        if ($jobIds) {
            $DBLIB->where("maintenanceJobs.maintenanceJobs_id", $jobIds, "IN");
            $DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
            $DBLIB->join("maintenanceJobsStatuses", "maintenanceJobs.maintenanceJobsStatuses_id=maintenanceJobsStatuses.maintenanceJobsStatuses_id", "LEFT");
            $jobs = array_column($DBLIB->get("maintenanceJobs", null, self::JOB_FIELDS), null, 'maintenanceJobs_id');
        }
        foreach ($failures as $assetId => $templates) {
            if (!isset($marks[$assetId])) continue;
            foreach (array_reverse($templates) as $failure) {
                $blocks = $failure['effect'] === 'block';
                $kind = $blocks ? 'BLOCK' : 'FLAG';
                $marks[$assetId][$kind] = array_values(array_filter($marks[$assetId][$kind], fn($job) => isset($job['inspection']) or (int) $job['maintenanceJobs_id'] !== $failure['job']));
                $job = $failure['job'] !== null ? ($jobs[$failure['job']] ?? null) : null;
                array_unshift($marks[$assetId][$kind], ["maintenanceJobs_id" => $job ? $failure['job'] : null,
                    "maintenanceJobs_title" => ($blocks ? "Failed inspection: " : "Inspection failed (warning): ") . $failure['name'],
                    "maintenanceJobs_faultDescription" => "", "maintenanceJobs_flagAssets" => (int) !$blocks, "maintenanceJobs_blockAssets" => (int) $blocks,
                    "maintenanceJobsStatuses_name" => $job['maintenanceJobsStatuses_name'] ?? null, "inspection" => $failure]);
            }
            foreach (["BLOCK", "FLAG"] as $kind) $marks[$assetId]['COUNT'][$kind] = count($marks[$assetId][$kind]);
        }
        return $marks;
    }

    /** @return array<int, array> the latest scan by assets_id, only for assets that were ever scanned */
    public static function latestScans(array $assetIds): array
    {
        global $DBLIB;
        if (!$assetIds) return [];
        $ids = implode(",", array_map('intval', $assetIds));
        $scans = $DBLIB->rawQuery("SELECT latest.*, users.users_name1, users.users_name2, locations.locations_name, locations.locations_id, inside.assetTypes_id, assetTypes.assetTypes_name, inside.assets_tag
            FROM (SELECT assetsBarcodesScans.*, assetsBarcodes.assets_id AS scanned_assets_id,
                    ROW_NUMBER() OVER (PARTITION BY assetsBarcodes.assets_id ORDER BY assetsBarcodesScans_timestamp DESC, assetsBarcodesScans_id DESC) AS position
                FROM assetsBarcodesScans INNER JOIN assetsBarcodes ON assetsBarcodes.assetsBarcodes_id = assetsBarcodesScans.assetsBarcodes_id
                WHERE assetsBarcodes.assetsBarcodes_deleted = 0 AND assetsBarcodes.assets_id IN ($ids)) AS latest
            LEFT JOIN locationsBarcodes ON locationsBarcodes.locationsBarcodes_id = latest.locationsBarcodes_id
            LEFT JOIN locations ON locations.locations_id = locationsBarcodes.locations_id
            LEFT JOIN assets AS inside ON inside.assets_id = latest.location_assets_id
            LEFT JOIN assetTypes ON assetTypes.assetTypes_id = inside.assetTypes_id
            LEFT JOIN users ON users.users_userid = latest.users_userid
            WHERE latest.position = 1");
        return array_column($scans, null, 'scanned_assets_id');
    }

    /** The asset with this tag or barcode in some businesses, or null */
    public static function byTag(string $tag, array $instanceIds): ?int
    {
        global $DBLIB;
        if ($tag === '' or !$instanceIds) return null;
        $in = implode(",", array_map('intval', $instanceIds));
        $asset = $DBLIB->rawQueryOne("SELECT assets_id FROM assets WHERE instances_id IN ($in) AND assets_deleted = 0 AND (assets_tag = ? OR EXISTS (SELECT 1 FROM assetsBarcodes
            WHERE assetsBarcodes.assets_id = assets.assets_id AND assetsBarcodes_deleted = 0 AND assetsBarcodes_value = ?)) ORDER BY assets_tag = ? DESC, assets_id LIMIT 1", [$tag, $tag, $tag]);
        return $asset ? (int) $asset['assets_id'] : null;
    }
}
