<?php

require_once __DIR__ . '/JobMaterialEditor.php';
require_once __DIR__ . '/Cases.php';

/**
 * Units coming back to the warehouse: check-in across all jobs, missing units, and what a job still needs.
 * Every method works inside the current business and assumes the caller checked the user's permissions.
 */
class Warehouse
{
    /** A scan's outcome, which also picks the sound the scanner plays */
    public const DONE = "done";
    public const ALREADY = "already";
    public const UNKNOWN = "unknown";
    public const PROBLEM = "problem";

    /**
     * Whether the user may work with a unit of this business on a job of the current one. Changing what happens to another
     * business's asset needs the permission there as well; the caller has checked it in the current (the job's) business
     */
    public static function mayHandle(int $ownerInstance, string $permission = "PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS"): bool
    {
        global $AUTH;
        return $ownerInstance === (int) $AUTH->data['instance']['instances_id'] or $AUTH->instancePermissionCheckIn($ownerInstance, $permission);
    }

    /** What to say when mayHandle() is false */
    public static function refusal(int $ownerInstance): string
    {
        global $DBLIB;
        $name = $DBLIB->rawQueryOne("SELECT instances_name FROM instances WHERE instances_id = ?", [$ownerInstance])['instances_name'] ?? "another business";
        return "It belongs to " . $name . ". You need the permission for this there too.";
    }

    /**
     * The asset with this barcode or tag, among the businesses the user can see
     * @return array|null assets_id, assets_tag, instances_id, assetTypes_name, assetsBarcodes_id (null for a tag without a barcode)
     */
    public static function asset(string $code, array $instanceIds, int $preferInstance = 0): ?array
    {
        global $DBLIB;
        $code = trim($code);
        if ($code === '' or !$instanceIds) return null;
        $in = implode(",", array_map('intval', $instanceIds));
        // A barcode wins over a tag, as a barcode is what a scanner reads
        return $DBLIB->rawQueryOne("SELECT assets.assets_id, assets.assets_tag, assets.instances_id, assets.assets_value, assetTypes.assetTypes_name, assetTypes.assetTypes_value, assetsBarcodes.assetsBarcodes_id
            FROM assets INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
            LEFT JOIN assetsBarcodes ON assetsBarcodes.assets_id = assets.assets_id AND assetsBarcodes_deleted = 0 AND assetsBarcodes_value = ?
            WHERE assets.instances_id IN ($in) AND assets.assets_deleted = 0 AND (assetsBarcodes.assetsBarcodes_id IS NOT NULL OR assets.assets_tag = ?)
            ORDER BY assetsBarcodes.assetsBarcodes_id IS NULL,
                EXISTS (SELECT 1 FROM assetsAssignments INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id
                    LEFT JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
                    WHERE assetsAssignments.assets_id = assets.assets_id AND assetsAssignments_deleted = 0 AND projects.instances_id = ? AND projects_deleted = 0 AND projects_archived = 0
                    AND (assetsAssignmentsStatus_step = 'out' OR assetsAssignments_missing IS NOT NULL)) DESC,
                assets.instances_id = ? DESC, assets.assets_id LIMIT 1", [$code, $code, $preferInstance, $preferInstance]) ?: null;
    }

    /**
     * The user's other businesses that have an asset with the same barcode or tag: the scan may have meant theirs.
     * Only those they are a member of (not one a server administrator is looking into) and may see the codes of assets in
     * @return string[] Their names
     */
    public static function sameCode(string $code, int $ownerInstance): array
    {
        global $DBLIB, $AUTH;
        $code = trim($code);
        $others = [];
        foreach ($AUTH->data['instances'] as $business) {
            $id = (int) $business['instances_id'];
            if ($id !== $ownerInstance and !empty($business['userInstances_id']) and in_array("ASSETS:ASSET_BARCODES:VIEW", $business['permissions'])) $others[] = $id;
        }
        if ($code === '' or !$others) return [];
        return array_column($DBLIB->rawQuery("SELECT instances_name FROM instances WHERE instances_deleted = 0 AND instances_id IN (" . implode(",", $others) . ") AND EXISTS (
                SELECT 1 FROM assets WHERE assets.instances_id = instances.instances_id AND assets_deleted = 0 AND (assets_endDate IS NULL OR assets_endDate > ?)
                AND (assets_tag = ? OR EXISTS (SELECT 1 FROM assetsBarcodes WHERE assetsBarcodes.assets_id = assets.assets_id AND assetsBarcodes_deleted = 0 AND assetsBarcodes_value = ?)))
            ORDER BY instances_name", [date('Y-m-d H:i:s'), $code, $code]), 'instances_name');
    }

    /** What a scanner shows of whose asset it was: the business when it isn't the current one, and others with the same code */
    public static function scanOwner(string $code, int $ownerInstance): array
    {
        global $AUTH;
        $owner = null;
        if ($ownerInstance !== (int) $AUTH->data['instance']['instances_id']) foreach ($AUTH->data['instances'] as $business) if ((int) $business['instances_id'] === $ownerInstance) $owner = $business['instances_name'];
        return ["owner" => $owner, "sameCode" => self::sameCode($code, $ownerInstance)];
    }

    /** A status of this business, with its step, or null */
    public static function status(int $statusId, int $instanceId): ?array
    {
        global $DBLIB;
        return $DBLIB->rawQueryOne("SELECT assetsAssignmentsStatus_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step FROM assetsAssignmentsStatus
            WHERE assetsAssignmentsStatus_id = ? AND instances_id = ? AND assetsAssignmentsStatus_deleted = 0", [$statusId, $instanceId]) ?: null;
    }

    /** The statuses of a business in their order, and those an administrator hasn't given a step yet */
    public static function statuses(int $instanceId): array
    {
        global $DBLIB;
        $statuses = $DBLIB->rawQuery("SELECT assetsAssignmentsStatus_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step FROM assetsAssignmentsStatus
            WHERE instances_id = ? AND assetsAssignmentsStatus_deleted = 0 ORDER BY assetsAssignmentsStatus_order, assetsAssignmentsStatus_id", [$instanceId]);
        return ["all" => $statuses, "back" => array_values(array_filter($statuses, fn($status) => $status['assetsAssignmentsStatus_step'] === 'back')),
            "noStep" => array_values(array_filter($statuses, fn($status) => $status['assetsAssignmentsStatus_step'] === null))];
    }

    /** The jobs the asset is on in this business that aren't deleted or archived, with its status there, most recent job first */
    private static function places(int $assetId, int $instanceId): array
    {
        global $DBLIB;
        return $DBLIB->rawQuery("SELECT assetsAssignments.assetsAssignments_id, assetsAssignments.assetsAssignmentsStatus_id, assetsAssignments.assetsAssignments_missing,
                projects.projects_id, projects.projects_name, projects.projects_dates_deliver_end, assetsAssignmentsStatus.assetsAssignmentsStatus_step, assetsAssignmentsStatus.assetsAssignmentsStatus_name
            FROM assetsAssignments INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id
            LEFT JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
            WHERE assetsAssignments.assets_id = ? AND assetsAssignments_deleted = 0 AND assetsAssignments.projectsLines_id IS NOT NULL
            AND projects.instances_id = ? AND projects_deleted = 0 AND projects_archived = 0
            ORDER BY projects.projects_dates_deliver_start DESC, projects.projects_id DESC", [$assetId, $instanceId]);
    }

    /**
     * Checks a unit in from whichever job it is out on. Nothing changes unless that job is clear
     * @return array{outcome: string, message: string, asset?: array, project?: array, undo?: array, contents?: array}
     *   undo: what check-in changed, for undo(). contents: units on the same job that came with it, to mark missing
     */
    public static function checkIn(string $code, int $backStatusId, int $instanceId, array $instanceIds, int $userId): array
    {
        global $DBLIB, $bCMS;
        $status = self::status($backStatusId, $instanceId);
        if (!$status or $status['assetsAssignmentsStatus_step'] !== 'back') return ["outcome" => self::PROBLEM, "message" => "Choose a status that means the asset is back"];
        $asset = self::asset($code, $instanceIds, $instanceId); // Tags and codes are only unique within a business
        if (!$asset) return ["outcome" => self::UNKNOWN, "message" => "Unknown code " . $code, "code" => $code];
        $name = trim($asset['assetTypes_name'] . " " . $asset['assets_tag']);
        $info = ["assets_id" => (int) $asset['assets_id'], "assets_tag" => $asset['assets_tag'], "assetTypes_name" => $asset['assetTypes_name']] + self::scanOwner($code, (int) $asset['instances_id'])
            // Only found by its tag: this business could still register the code
            + ["unregistered" => (!$asset['assetsBarcodes_id'] and (int) $asset['instances_id'] === $instanceId) ? (int) $asset['assets_id'] : null];

        if (!self::mayHandle((int) $asset['instances_id'], "PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN")) return ["outcome" => self::PROBLEM, "asset" => $info, "message" => $name . ": " . self::refusal((int) $asset['instances_id'])];

        $places = self::places((int) $asset['assets_id'], $instanceId);
        $out = array_values(array_filter($places, fn($place) => $place['assetsAssignmentsStatus_step'] === 'out' or $place['assetsAssignments_missing'] !== null));
        if (count($out) > 1) return ["outcome" => self::PROBLEM, "asset" => $info,
            "message" => $name . " is out on " . count($out) . " jobs: " . implode(", ", array_column($out, 'projects_name')) . ". Check it in on the right job."];
        if (!$out) {
            $back = array_values(array_filter($places, fn($place) => $place['assetsAssignmentsStatus_step'] === 'back'));
            $prepared = array_values(array_filter($places, fn($place) => $place['assetsAssignmentsStatus_step'] === 'prepared'));
            $next = $prepared ? " It is prepared for " . $prepared[0]['projects_name'] . "." : "";
            if ($back) return ["outcome" => self::ALREADY, "asset" => $info, "message" => $name . " is already back from " . $back[0]['projects_name'] . "." . $next];
            if ($prepared) return ["outcome" => self::PROBLEM, "asset" => $info, "message" => $name . " is prepared for " . $prepared[0]['projects_name'] . " but not out yet. Nothing was changed."];
            return ["outcome" => self::PROBLEM, "asset" => $info, "message" => $name . " isn't out on any job. Nothing was changed."];
        }

        $place = $out[0];
        // Only if nobody changed it since it was read
        $DBLIB->where("assetsAssignments_id", $place['assetsAssignments_id']);
        $DBLIB->where("assetsAssignments_deleted", 0);
        $DBLIB->where($place['assetsAssignmentsStatus_id'] === null ? "assetsAssignmentsStatus_id IS NULL" : "assetsAssignmentsStatus_id = " . (int) $place['assetsAssignmentsStatus_id']);
        if (!$DBLIB->update("assetsAssignments", ["assetsAssignmentsStatus_id" => $status['assetsAssignmentsStatus_id'], "assetsAssignments_missing" => null], 1) or $DBLIB->count !== 1) {
            return ["outcome" => self::PROBLEM, "asset" => $info, "message" => "Someone else just changed " . $name . ". Scan it again."];
        }
        $bCMS->auditLog("EDIT-STATUS", "assetsAssignments", "checked in as " . $status['assetsAssignmentsStatus_name'], $userId, null, $place['projects_id']);
        $scan = ["users_userid" => $userId, "assetsBarcodesScans_timestamp" => date('Y-m-d H:i:s'), "assetsBarcodesScans_validation" => "Checked in from Project " . $place['projects_name']];
        if ($asset['assetsBarcodes_id']) $DBLIB->insert("assetsBarcodesScans", ["assetsBarcodes_id" => $asset['assetsBarcodes_id']] + $scan);

        $found = $place['assetsAssignments_missing'] !== null;
        // A case brings back what is in it
        $inside = array_values(array_filter(Cases::onJob((int) $place['projects_id'], (int) $asset['assets_id']), fn($unit) => $unit['assetsAssignments_missing'] !== null
            or ($unit['assetsAssignmentsStatus_id'] !== null and (self::status((int) $unit['assetsAssignmentsStatus_id'], $instanceId)['assetsAssignmentsStatus_step'] ?? null) === 'out')));
        foreach ($inside as $unit) {
            $DBLIB->where("assetsAssignments_id", $unit['assetsAssignments_id']);
            $DBLIB->update("assetsAssignments", ["assetsAssignmentsStatus_id" => $status['assetsAssignmentsStatus_id'], "assetsAssignments_missing" => null]);
        }
        Cases::recordScan(array_column($inside, 'assets_id'), $scan);
        return [
            "outcome" => self::DONE, "asset" => $info,
            "message" => $name . ($found ? " was missing and is back from " : " is back from ") . $place['projects_name'] . ($inside ? ", with " . count($inside) . " inside" : ""),
            "project" => ["projects_id" => (int) $place['projects_id'], "projects_name" => $place['projects_name']],
            "undo" => ["assetsAssignments_id" => (int) $place['assetsAssignments_id'], "from" => $place['assetsAssignmentsStatus_id'] === null ? null : (int) $place['assetsAssignmentsStatus_id'],
                "missing" => $place['assetsAssignments_missing'], "to" => (int) $status['assetsAssignmentsStatus_id'],
                "inside" => array_map(fn($unit) => ["assetsAssignments_id" => (int) $unit['assetsAssignments_id'], "from" => $unit['assetsAssignmentsStatus_id'] === null ? null : (int) $unit['assetsAssignmentsStatus_id'], "missing" => $unit['assetsAssignments_missing']], $inside)],
            "contents" => self::contents((int) $asset['assets_id'], (int) $place['projects_id']),
        ];
    }

    /** What is in this asset on the job (its contents and what was packed into it), so anything that didn't come back can be marked missing */
    public static function contents(int $assetId, int $projectId): array
    {
        global $DBLIB;
        $inside = Cases::onJob($projectId, $assetId);
        if (!$inside) return [];
        return $DBLIB->rawQuery("SELECT assetsAssignments.assetsAssignments_id, assets.assets_id, assets.assets_tag, assetTypes.assetTypes_name, assetsAssignments.assetsAssignments_missing,
                assetsAssignmentsStatus.assetsAssignmentsStatus_name, assetsAssignmentsStatus.assetsAssignmentsStatus_step
            FROM assetsAssignments INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id
            INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
            LEFT JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
            WHERE assetsAssignments.assetsAssignments_id IN (" . implode(",", array_map('intval', array_column($inside, 'assetsAssignments_id'))) . ")
            ORDER BY assets.assets_tag");
    }

    /** Puts back what checkIn() changed, as long as nobody changed the unit since */
    public static function undo(array $undo, int $instanceId, int $userId, string $log = "check-in undone", string $permission = "PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN"): bool
    {
        global $DBLIB, $bCMS;
        $unit = $DBLIB->rawQueryOne("SELECT assetsAssignments.assetsAssignments_id, assetsAssignments.projects_id, assets.instances_id FROM assetsAssignments
            INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id
            INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id
            WHERE assetsAssignments_id = ? AND assetsAssignmentsStatus_id = ? AND assetsAssignments_deleted = 0 AND projects.instances_id = ? AND projects_deleted = 0",
            [(int) ($undo['assetsAssignments_id'] ?? 0), (int) ($undo['to'] ?? 0), $instanceId]);
        if (!$unit or !self::mayHandle((int) $unit['instances_id'], $permission)) return false;
        // The unit can have had a status of this business or of the one that owns it
        $known = fn($id) => (bool) (self::status((int) $id, $instanceId) ?? self::status((int) $id, (int) $unit['instances_id']));
        if ($undo['from'] !== null and !$known($undo['from'])) return false;
        $missing = $undo['missing'] ?? null;
        if ($missing !== null and strtotime($missing) === false) return false;
        $DBLIB->where("assetsAssignments_id", $unit['assetsAssignments_id']);
        $DBLIB->where("assetsAssignmentsStatus_id", (int) $undo['to']);
        if (!$DBLIB->update("assetsAssignments", ["assetsAssignmentsStatus_id" => $undo['from'] === null ? null : (int) $undo['from'], "assetsAssignments_missing" => $missing], 1) or $DBLIB->count !== 1) return false;
        // What was packed into a case for this isn't in it any more
        if (!empty($undo['packed'])) $DBLIB->rawQuery("UPDATE assetsAssignments SET assetsAssignments_case = NULL WHERE assetsAssignments_id = ?", [$unit['assetsAssignments_id']]);
        // What came back in a case goes back to how it was, unless it was changed since
        foreach ((array) ($undo['inside'] ?? []) as $inside) {
            if (!is_array($inside) or !is_numeric($inside['assetsAssignments_id'] ?? null)) continue;
            if (($inside['from'] ?? null) !== null and !$known($inside['from'])) continue;
            $insideMissing = $inside['missing'] ?? null;
            if ($insideMissing !== null and strtotime($insideMissing) === false) continue;
            $DBLIB->where("assetsAssignments_id", (int) $inside['assetsAssignments_id']);
            $DBLIB->where("projects_id", $unit['projects_id']);
            $DBLIB->where("assetsAssignmentsStatus_id", (int) $undo['to']);
            $DBLIB->update("assetsAssignments", ["assetsAssignmentsStatus_id" => ($inside['from'] ?? null) === null ? null : (int) $inside['from'], "assetsAssignments_missing" => $insideMissing]);
        }
        $bCMS->auditLog("EDIT-STATUS", "assetsAssignments", $log, $userId, null, $unit['projects_id']);
        return true;
    }

    /** The units of a job in this business, for marking them, or a BookingException naming what's wrong */
    private static function units(array $assignmentIds, int $instanceId): array
    {
        global $DBLIB;
        $ids = array_unique(array_map('intval', $assignmentIds));
        if (!$ids) return [];
        $units = $DBLIB->rawQuery("SELECT assetsAssignments.assetsAssignments_id, assetsAssignments.projects_id, assetsAssignments.assetsAssignments_missing, projects.projects_name,
                assets.assets_id, assets.assets_tag, assets.instances_id, assets.assets_value, assetTypes.assetTypes_name, assetTypes.assetTypes_value, assetsAssignmentsStatus.assetsAssignmentsStatus_step
            FROM assetsAssignments INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id
            INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
            LEFT JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
            WHERE assetsAssignments_id IN (" . implode(",", $ids) . ") AND assetsAssignments_deleted = 0 AND assetsAssignments.projectsLines_id IS NOT NULL
            AND projects.instances_id = ? AND projects_deleted = 0", [$instanceId]);
        if (count($units) !== count($ids)) throw new BookingException("An asset isn't on the job any more. Please reload the page.");
        return $units;
    }

    /**
     * Marks units as not having come back, or clears the mark. A missing unit can't be booked until it's found or written off.
     * Only units that left the warehouse can go missing.
     */
    public static function markMissing(array $assignmentIds, bool $missing, int $instanceId, int $userId): int
    {
        global $DBLIB, $bCMS;
        $units = self::units($assignmentIds, $instanceId);
        foreach ($units as $unit) if (!self::mayHandle((int) $unit['instances_id'], "PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN")) throw new BookingException(self::refusal((int) $unit['instances_id']));
        $change = [];
        foreach ($units as $unit) {
            if (($unit['assetsAssignments_missing'] !== null) === $missing) continue;
            // A unit can be found missing on its way out or when what it came back in is unpacked
            if ($missing and !in_array($unit['assetsAssignmentsStatus_step'], ['out', 'back'], true)) throw new BookingException(trim($unit['assetTypes_name'] . " " . $unit['assets_tag']) . " hasn't gone out, so it can't be missing.");
            $change[] = $unit;
        }
        foreach ($change as $unit) {
            $DBLIB->where("assetsAssignments_id", $unit['assetsAssignments_id']);
            $DBLIB->update("assetsAssignments", ["assetsAssignments_missing" => $missing ? date('Y-m-d H:i:s') : null]);
            $bCMS->auditLog($missing ? "MISSING" : "FOUND", "assetsAssignments", trim($unit['assetTypes_name'] . " " . $unit['assets_tag']), $userId, null, $unit['projects_id']);
        }
        return count($change);
    }

    /** What a missing unit would cost to replace: its own value, or its type's */
    public static function replacementValue(array $unit): int
    {
        return (int) ($unit['assets_value'] ?? $unit['assetTypes_value'] ?? 0);
    }

    /**
     * Gives up on a missing unit: it is retired from today, so nobody books it again, and stays on its job as missing.
     * With $charge a line with its replacement value is added to the job, which can then be edited like any other line.
     * @return int|null The added line
     */
    public static function writeOff(int $assignmentId, bool $charge, int $instanceId, int $userId): ?int
    {
        global $DBLIB, $bCMS;
        $unit = self::units([$assignmentId], $instanceId)[0];
        // Writing off retires the asset, so it takes the right to edit assets in the business that owns it
        if (!self::mayHandle((int) $unit['instances_id'], "ASSETS:EDIT")) throw new BookingException(self::refusal((int) $unit['instances_id']));
        if ($unit['assetsAssignments_missing'] === null) throw new BookingException("Only a missing asset can be written off.");
        $name = trim($unit['assetTypes_name'] . " " . $unit['assets_tag']);
        $line = null;
        if ($charge) {
            $line = JobMaterialEditor::run((int) $unit['projects_id'], fn($job) => $job->addText("Replacement: " . $name, 1, self::replacementValue($unit), 0, "Didn't come back", dispatch: false))['result'];
        }
        $DBLIB->where("assets_id", $unit['assets_id']);
        $DBLIB->where("(assets_endDate IS NULL OR assets_endDate > ?)", [date('Y-m-d H:i:s')]);
        $DBLIB->update("assets", ["assets_endDate" => date('Y-m-d H:i:s')]);
        JobMaterialEditor::assetGone((int) $unit['assets_id']);
        $bCMS->auditLog("WRITE-OFF", "assets", $name . " written off on " . $unit['projects_name'], $userId, null, $unit['projects_id'], $unit['assets_id']);
        return $line;
    }

    /**
     * What a job still needs from the warehouse, for the box on its page. Shortages and units still to choose are in JobMaterial's totals
     * @return array{toPick: int, missing: array, overdue: int} overdue: units still out after the job ended
     */
    public static function attention(int $projectId, ?string $deliverEnd): array
    {
        global $DBLIB;
        $counts = $DBLIB->rawQueryOne("SELECT SUM(assetsAssignmentsStatus_step IS NULL OR assetsAssignmentsStatus_step = 'pick') AS toPick,
                SUM(assetsAssignmentsStatus_step = 'out' AND assetsAssignments_missing IS NULL) AS stillOut
            FROM assetsAssignments LEFT JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
            WHERE projects_id = ? AND assetsAssignments_deleted = 0 AND projectsLines_id IS NOT NULL", [$projectId]);
        $missing = $DBLIB->rawQuery("SELECT assetsAssignments.assetsAssignments_id, assetsAssignments.assetsAssignments_missing, assets.assets_id, assets.assets_tag, assets.assets_value, assets.assets_endDate, assets.assetTypes_id,
                assetTypes.assetTypes_name, assetTypes.assetTypes_value
            FROM assetsAssignments INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
            WHERE assetsAssignments.projects_id = ? AND assetsAssignments_deleted = 0 AND assetsAssignments_missing IS NOT NULL ORDER BY assets.assets_tag", [$projectId]);
        foreach ($missing as &$unit) {
            $unit['replacementValue'] = self::replacementValue($unit);
            $unit['writtenOff'] = ($unit['assets_endDate'] !== null && strtotime($unit['assets_endDate']) <= time());
        }
        unset($unit);
        $ended = ($deliverEnd !== null && strtotime($deliverEnd) < time());
        return ["toPick" => (int) $counts['toPick'], "missing" => $missing,
            "overdue" => $ended ? (int) $counts['stillOut'] : 0];
    }
}
