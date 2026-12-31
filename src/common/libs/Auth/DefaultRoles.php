<?php
/**
 * The roles a new business starts with (v2). They are kept server-wide in defaultInstancePositions, where server
 * administrators change them; each new business gets its own copy, which it then changes freely. A role's actions are
 * permission keys, or "*" for every permission (the Administrator, so later permissions come along too).
 */
class DefaultRoles
{
    /** The roles shipped with v2: name => permission keys, or "*" */
    public static function shipped(array $instanceActions): array
    {
        $all = array_keys($instanceActions);
        $matching = fn(array $patterns, array $except = []) => array_values(array_filter($all, function ($key) use ($patterns, $except) {
            foreach ($except as $pattern) if (fnmatch($pattern, $key)) return false;
            foreach ($patterns as $pattern) if (fnmatch($pattern, $key)) return true;
            return false;
        }));
        $viewing = ["PROJECTS:VIEW", "PROJECTS:PROJECT_CREW:VIEW", "PROJECTS:RESOURCES:VIEW", "PROJECTS:PROJECT_STATUSES:VIEW", "PROJECTS:PROJECT_TYPES:VIEW",
            "CLIENTS:VIEW", "LOCATIONS:VIEW", "ASSETS:ASSET_CATEGORIES:VIEW", "ASSETS:ASSET_BARCODES:VIEW", "ASSETS:ASSET_FILE_ATTACHMENTS:VIEW", "ASSETS:ASSET_TYPE_FILE_ATTACHMENTS:VIEW",
            "MAINTENANCE_JOBS:VIEW", "INSPECTIONS:VIEW", "TRAINING:VIEW", "BUSINESS:VEHICLES:VIEW", "BUSINESS:USERS:VIEW:LIST"];
        return [
            "Administrator" => "*",
            "Project manager" => $matching(array_merge($viewing, ["PROJECTS:*", "CLIENTS:*", "FILES:*", "BUSINESS:USERS:VIEW:*", "LOCATIONS:LOCATION_BARCODES:VIEW"]),
                ["PROJECTS:PROJECT_STATUSES:CREATE", "PROJECTS:PROJECT_STATUSES:EDIT", "PROJECTS:PROJECT_STATUSES:DELETE", "PROJECTS:PROJECT_TYPES:CREATE", "PROJECTS:PROJECT_TYPES:EDIT", "PROJECTS:PROJECT_TYPES:DELETE"]),
            "Warehouse" => $matching(array_merge($viewing, ["PROJECTS:PROJECT_ASSETS:*", "PROJECTS:PROJECT_NOTES:*", "ASSETS:*", "LOCATIONS:*", "MAINTENANCE_JOBS:*", "INSPECTIONS:INSPECT", "PROJECTS:RESOURCES:VIEW"]),
                ["ASSETS:DELETE", "ASSETS:IMPORT", "ASSETS:TRANSFER", "ASSETS:ASSET_CATEGORIES:CREATE", "ASSETS:ASSET_CATEGORIES:EDIT", "ASSETS:ASSET_CATEGORIES:DELETE",
                    "PROJECTS:PROJECT_ASSETS:EDIT:CUSTOM_PRICE", "PROJECTS:PROJECT_ASSETS:EDIT:DISCOUNT"]),
            "Technician" => $matching(array_merge($viewing, ["PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES", "PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS", "PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN",
                "PROJECTS:PROJECT_NOTES:CREATE:NOTES", "LOCATIONS:LOCATION_BARCODES:VIEW", "MAINTENANCE_JOBS:EDIT:ADD_MESSAGE_TO_JOB", "INSPECTIONS:INSPECT"])),
            "Finance" => $matching(array_merge($viewing, ["PROJECTS:PROJECT_PAYMENTS:*", "PROJECTS:PROJECT_COSTS:*", "FINANCE:*", "CLIENTS:*", "PROJECTS:EDIT:INVOICE_NOTES", "PROJECTS:EDIT:CLIENT",
                "PROJECTS:PROJECT_ASSETS:EDIT:CUSTOM_PRICE", "PROJECTS:PROJECT_ASSETS:EDIT:DISCOUNT", "BUSINESS:BUSINESS_STATS:VIEW"])),
            "Viewer" => $matching($viewing),
        ];
    }

    /** The server's templates, in order */
    public static function templates(): array
    {
        global $DBLIB;
        return $DBLIB->rawQuery("SELECT * FROM defaultInstancePositions WHERE defaultInstancePositions_deleted = 0 ORDER BY defaultInstancePositions_rank, defaultInstancePositions_id");
    }

    /** A template's actions as stored on a business's role */
    public static function actions(string $stored, array $instanceActions): string
    {
        if (trim($stored) === "*") return implode(",", array_keys($instanceActions));
        return implode(",", array_values(array_intersect(array_map('trim', explode(",", $stored)), array_keys($instanceActions))));
    }

    /**
     * Gives a business the templates it doesn't have a role of the same name for. Returns [name => instancePositions_id]
     * of the roles added. A new business's first role (the lowest rank) is the one its creator gets.
     */
    public static function addTo(int $instanceId, array $instanceActions): array
    {
        global $DBLIB;
        $have = array_map('mb_strtolower', array_column($DBLIB->rawQuery("SELECT instancePositions_displayName FROM instancePositions WHERE instances_id = ? AND instancePositions_deleted = 0", [$instanceId]), 'instancePositions_displayName'));
        $nextRank = (int) ($DBLIB->rawQueryOne("SELECT MAX(instancePositions_rank) AS r FROM instancePositions WHERE instances_id = ? AND instancePositions_deleted = 0", [$instanceId])['r'] ?? 0);
        $added = [];
        foreach (self::templates() as $template) {
            if (in_array(mb_strtolower($template['defaultInstancePositions_name']), $have, true)) continue;
            $id = $DBLIB->insert("instancePositions", ["instances_id" => $instanceId, "instancePositions_displayName" => $template['defaultInstancePositions_name'],
                "instancePositions_rank" => ++$nextRank, "instancePositions_actions" => self::actions($template['defaultInstancePositions_actions'], $instanceActions)]);
            if (!$id) throw new Exception("Could not add the role " . $template['defaultInstancePositions_name']);
            $added[$template['defaultInstancePositions_name']] = $id;
        }
        return $added;
    }
}
