<?php
/**
 * What a new business starts with besides its roles (v2): project types, project statuses, asset statuses and crew roles.
 * The "Add standard ..." buttons in the settings add them to an existing business.
 *
 * Every add...() only adds the entries whose name the business doesn't have (ignoring case), after the ones it has, and
 * returns the added names. Nothing that exists is changed.
 */
class Defaults
{
    private const TYPE_OPTIONS = ["finance", "files", "assets", "client", "venue", "notes", "crew"];

    /** name => the options that are off */
    public const PROJECT_TYPES = [
        "Full Service" => [],
        "Dry Hire" => ["venue", "crew"],
        "Service without material" => ["assets"],
        "Material Sale" => ["crew"],
    ];

    /** [name, description, text colour, background colour, stock effect]. A status that releases the stock is also closed (assetsReleased), except Awaiting payment */
    public const PROJECT_STATUSES = [
        ["Added to RMS", "Added, not yet looked at", "#000000", "#f5f5f5", "hold"],
        ["Potential project", "Being discussed before planning starts", "#000000", "#e2d9f3", "hold"],
        ["Planning in progress", "Being planned before a quote is sent", "#000000", "#cfe2ff", "hold"],
        ["Quote sent", "Waiting for client confirmation", "#000000", "#ffdd99", "hold"],
        ["Confirmed", "Booking confirmed with the client", "#000000", "#8fe38f", "book"],
        ["Prep", "Being prepared, not checked out yet", "#000000", "#ffe866", "book"],
        ["Checked out", "Items checked out, job in progress", "#ffffff", "#0056b3", "book"],
        ["Check-in overdue", "Not returned yet, overdue for check-in", "#ffffff", "#c82333", "book"],
        ["Returned", "Waiting to be checked in", "#000000", "#a5e3ee", "book"],
        ["Material missing", "Items missing after the job", "#ffffff", "#7a1f1f", "book"],
        ["Checked in", "Inventory checked in, ready to archive", "#000000", "#c3e6cb", "release"],
        ["Cancelled", "Project cancelled", "#ffffff", "#6c757d", "release"],
        ["Awaiting payment", "Checked in, waiting for payment", "#000000", "#ffc78a", "release"],
        ["Completed", "Material checked in, payment received", "#ffffff", "#1e6b30", "release"],
        ["Sale completed", "Material sold, job archived", "#ffffff", "#0b5345", "release"],
    ];

    /** name => warehouse step */
    public const ASSET_STATUSES = [
        "Pending pick" => "pick",
        "Prepping" => "prepared",
        "Dispatched" => "out",
        "Back" => "back",
    ];

    public const CREW_ROLES = [
        "Sound engineer (FOH)", "Monitor engineer", "Lighting technician", "Lighting operator", "Video technician",
        "Rigger", "Stagehand", "Stage manager", "Driver", "Project lead",
    ];

    /** @return string[] */
    public static function addProjectTypes(int $instanceId): array
    {
        $rows = [];
        foreach (self::PROJECT_TYPES as $name => $off) {
            $row = ["projectsTypes_name" => $name];
            foreach (self::TYPE_OPTIONS as $option) $row["projectsTypes_config_" . $option] = in_array($option, $off, true) ? 0 : 1;
            $rows[$name] = $row;
        }
        return self::add($instanceId, "projectsTypes", "projectsTypes", $rows);
    }

    /** @return string[] */
    public static function addProjectStatuses(int $instanceId): array
    {
        $rows = [];
        foreach (self::PROJECT_STATUSES as [$name, $description, $foreground, $background, $effect]) {
            $rows[$name] = [
                "projectsStatuses_name" => $name,
                "projectsStatuses_description" => $description,
                "projectsStatuses_foregroundColour" => $foreground,
                "projectsStatuses_backgroundColour" => $background,
                "projectsStatuses_stockEffect" => $effect,
                "projectsStatuses_assetsReleased" => $effect === "release" && $name !== "Awaiting payment" ? 1 : 0, // Still open: its money is outstanding
            ];
        }
        return self::add($instanceId, "projectsStatuses", "projectsStatuses", $rows, "projectsStatuses_rank");
    }

    /** @return string[] */
    public static function addAssetStatuses(int $instanceId): array
    {
        $rows = [];
        foreach (self::ASSET_STATUSES as $name => $step) $rows[$name] = ["assetsAssignmentsStatus_name" => $name, "assetsAssignmentsStatus_step" => $step];
        return self::add($instanceId, "assetsAssignmentsStatus", "assetsAssignmentsStatus", $rows, "assetsAssignmentsStatus_order");
    }

    /** @return string[] */
    public static function addCrewRoles(int $instanceId): array
    {
        $rows = [];
        foreach (self::CREW_ROLES as $name) $rows[$name] = ["crewRoles_name" => $name];
        return self::add($instanceId, "crewRoles", "crewRoles", $rows, "crewRoles_rank");
    }

    /**
     * @param array<string, array> $rows name => columns
     * @return string[]
     */
    private static function add(int $instanceId, string $table, string $prefix, array $rows, ?string $orderColumn = null): array
    {
        global $DBLIB;
        $existing = $DBLIB->rawQuery("SELECT " . $prefix . "_name AS name" . ($orderColumn ? ", " . $orderColumn . " AS position" : "") . " FROM " . $table
            . " WHERE instances_id = ? AND " . $prefix . "_deleted = 0", [$instanceId]);
        $have = array_map(fn($row) => mb_strtolower(trim((string) $row['name'])), $existing);
        $next = ($orderColumn and $existing) ? max(array_map('intval', array_column($existing, 'position'))) + 1 : 0;
        $added = [];
        foreach ($rows as $name => $row) {
            if (in_array(mb_strtolower($name), $have, true)) continue;
            if ($orderColumn) $row[$orderColumn] = $next++;
            if (!$DBLIB->insert($table, ["instances_id" => $instanceId] + $row)) throw new Exception("Could not add " . $name);
            $added[] = $name;
        }
        return $added;
    }
}
