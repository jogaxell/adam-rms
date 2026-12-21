<?php
require_once __DIR__ . '/Modules.php';

/** The permissions as the role pages show them (v2): in groups, each with a line saying what it does */
class PermissionGroups
{
    private const AREAS = ["Projects" => "Jobs"]; // Category => the name shown

    /** serverActions.php has no one-line descriptions of its own */
    private const SERVER = [
        "ASSETS:EDIT:ANY_ASSET_TYPE" => "Edit any asset type, including the shared ones that belong to no business.",
        "USERS:VIEW" => "See the list of all users on the server.",
        "USERS:EDIT" => "Change the details of any user.",
        "USERS:EDIT:THUMBNAIL" => "Set the profile picture of any user.",
        "USERS:EDIT:NOTIFICATION_SETTINGS" => "Change another user's notification settings.",
        "USERS:EDIT:SUSPEND" => "Suspend users, or lift a suspension.",
        "USERS:DELETE" => "Delete users.",
        "USERS:VIEW:OWN_POSITIONS" => "See your own server positions.",
        "USERS:VIEW:MAILINGS" => "See the emails sent to a user.",
        "USERS:VIEW_SITE_AS" => "View the site as another user.",
        "INSTANCES:VIEW" => "See the list of all businesses.",
        "INSTANCES:CREATE" => "Create businesses, even where the configuration stops others from doing so.",
        "INSTANCES:FULL_PERMISSIONS_IN_INSTANCE" => "Sign in to any business with every permission.",
        "INSTANCES:DELETE" => "Delete businesses.",
        "INSTANCES:PERMANENTLY_DELETE" => "Delete businesses and their data for good.",
        "INSTANCES:EDIT" => "Change any business's details and limits.",
        "PERMISSIONS:VIEW" => "See server permissions and the roles for new businesses.",
        "PERMISSIONS:EDIT" => "Change server groups, positions and the roles for new businesses. Powerful.",
        "PERMISSIONS:EDIT:USER_POSITION" => "Give users server positions.",
        "VIEW-AUDIT-LOG" => "Read the audit log.",
        "VIEW-ANALYTICS" => "See the server's analytics.",
        "USE-DEV" => "Use the development site.",
        "CONFIG:SET" => "Change the server configuration.",
    ];

    /**
     * [{key, name, off, permissions: [{key, description, caution, dependencies}]}]. Business permissions are grouped by
     * the module they belong to, else by category; pass the business's modules to mark the groups that are switched off.
     */
    public static function build(array $actions, bool $server = false, array $enabled = []): array
    {
        $groups = [];
        uasort($actions, fn($a, $b) => [$a['Table'], $a['Type'], $a['Detail']] <=> [$b['Table'], $b['Type'], $b['Detail']]);
        foreach ($actions as $key => $action) {
            $module = $server ? null : Modules::ofPermission($key);
            $id = $module ?? $action['Category'];
            if (!isset($groups[$id])) $groups[$id] = [
                "key" => preg_replace('/[^a-z0-9]+/i', '-', $id),
                "name" => $module ? Modules::MODULES[$module][0] : (self::AREAS[$id] ?? $id),
                "off" => $module !== null and !($enabled[$module] ?? true),
                "order" => $module ? 100 + array_search($module, array_keys(Modules::MODULES)) : ($id === "Projects" ? 0 : 1),
                "permissions" => [],
            ];
            $groups[$id]["permissions"][] = [
                "key" => $key,
                "description" => $server ? (self::SERVER[$key] ?? $action['LEGACY-Description']) : $action['Description'],
                "caution" => $action['Caution'] ?? null,
                "dependencies" => array_values(array_filter($action['Dependencies'] ?? [])),
            ];
        }
        uasort($groups, fn($a, $b) => [$a['order'], $a['name']] <=> [$b['order'], $b['name']]);
        return array_values($groups);
    }

    /** The keys added to or removed from a comma-separated list by a request's addpermission/removepermission (one or many) */
    public static function change(?string $stored, array $post, array $actions): ?string
    {
        $have = array_values(array_filter(array_map('trim', explode(",", (string) $stored))));
        $add = array_values(array_filter((array) ($post['addpermission'] ?? []), 'is_string'));
        $remove = array_values(array_filter((array) ($post['removepermission'] ?? []), 'is_string'));
        if (!$add and !$remove) return null;
        if (array_diff($add, array_keys($actions))) return null;
        $have = array_unique(array_diff(array_merge($have, $add), $remove));
        sort($have);
        return implode(",", $have);
    }

    /**
     * Whether some user can still open and change server permissions. Call it inside the transaction that changed
     * groups or positions, and roll back if not.
     */
    public static function serverAdminLeft(): bool
    {
        global $DBLIB;
        $groups = [];
        foreach ($DBLIB->rawQuery("SELECT positionsGroups_id, positionsGroups_actions FROM positionsGroups") as $group) {
            $groups[$group['positionsGroups_id']] = explode(",", (string) $group['positionsGroups_actions']);
        }
        $holders = $DBLIB->rawQuery("SELECT DISTINCT positions.positions_positionsGroups, userPositions.userPositions_extraPermissions
            FROM userPositions
            JOIN users ON users.users_userid = userPositions.users_userid AND users.users_deleted = 0 AND users.users_suspended = 0
            LEFT JOIN positions ON positions.positions_id = userPositions.positions_id");
        foreach ($holders as $holder) {
            $actions = explode(",", (string) $holder['userPositions_extraPermissions']);
            foreach (explode(",", (string) $holder['positions_positionsGroups']) as $id) $actions = array_merge($actions, $groups[(int) $id] ?? []);
            if (in_array("PERMISSIONS:VIEW", $actions) and in_array("PERMISSIONS:EDIT", $actions)) return true;
        }
        return false;
    }
}
