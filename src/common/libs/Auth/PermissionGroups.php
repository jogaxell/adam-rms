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
        "USERS:VIEW:OWN_POSITIONS" => "See your own server roles.",
        "USERS:VIEW:MAILINGS" => "See the emails sent to a user.",
        "USERS:VIEW_SITE_AS" => "View the site as another user.",
        "INSTANCES:VIEW" => "See the list of all businesses.",
        "INSTANCES:CREATE" => "Create businesses, even where the configuration stops others from doing so.",
        "INSTANCES:FULL_PERMISSIONS_IN_INSTANCE" => "Sign in to any business with every permission.",
        "INSTANCES:DELETE" => "Delete businesses.",
        "INSTANCES:PERMANENTLY_DELETE" => "Delete businesses and their data for good.",
        "INSTANCES:EDIT" => "Change any business's details and limits.",
        "PERMISSIONS:VIEW" => "See server permissions and the roles for new businesses.",
        "PERMISSIONS:EDIT" => "Change server roles and the roles for new businesses. Powerful.",
        "PERMISSIONS:EDIT:USER_POSITION" => "Give users server roles.",
        "VIEW-AUDIT-LOG" => "Read the audit log.",
        "VIEW-ANALYTICS" => "See the server's analytics.",
        "USE-DEV" => "Use the development site.",
        "CONFIG:SET" => "Change the server configuration.",
    ];

    /**
     * The permissions in the layout the roles pages have always had: Category, then Table, then Type, then the single
     * permissions (Element), sorted by those. Each level carries its row count for rowspans.
     * [{name, count, tables: [{name, count, types: [{name, count, permissions: [{key, detail, description, caution,
     * dependencies, off}]}]}]}]. Pass the business's modules to mark permissions whose module is switched off.
     */
    public static function build(array $actions, bool $server = false, array $enabled = []): array
    {
        uksort($actions, fn($a, $b) => [$actions[$a]['Category'], $actions[$a]['Table'], $actions[$a]['Type'], $actions[$a]['Detail'], $a]
            <=> [$actions[$b]['Category'], $actions[$b]['Table'], $actions[$b]['Type'], $actions[$b]['Detail'], $b]);
        $categories = [];
        foreach ($actions as $key => $action) {
            $module = $server ? null : Modules::ofPermission($key);
            $category = (string) $action['Category'];
            $table = (string) $action['Table'];
            $type = (string) $action['Type'];
            $categories[$category] ??= ["name" => self::AREAS[$category] ?? $category, "key" => preg_replace('/[^a-z0-9]+/i', '-', $category), "count" => 0, "tables" => []];
            $categories[$category]["tables"][$table] ??= ["name" => $table, "count" => 0, "types" => []];
            $categories[$category]["tables"][$table]["types"][$type] ??= ["name" => $type, "count" => 0, "permissions" => []];
            $categories[$category]["count"]++;
            $categories[$category]["tables"][$table]["count"]++;
            $categories[$category]["tables"][$table]["types"][$type]["count"]++;
            $categories[$category]["tables"][$table]["types"][$type]["permissions"][] = [
                "key" => $key,
                "detail" => (string) $action['Detail'],
                "description" => $server ? (self::SERVER[$key] ?? $action['LEGACY-Description']) : $action['Description'],
                "caution" => $action['Caution'] ?? null,
                "dependencies" => array_values(array_filter($action['Dependencies'] ?? [])),
                "off" => $module !== null and !($enabled[$module] ?? true) ? Modules::MODULES[$module][0] : null,
            ];
        }
        // Lists, not maps, for Twig's loops
        return array_values(array_map(function ($category) {
            $category["tables"] = array_values(array_map(function ($table) {
                $table["types"] = array_values($table["types"]);
                return $table;
            }, $category["tables"]));
            return $category;
        }, $categories));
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

    /** The users who can open and change server permissions, through their server roles or extra permissions */
    public static function serverAdmins(): array
    {
        global $DBLIB;
        $holders = $DBLIB->rawQuery("SELECT userPositions.users_userid, positions.positions_actions, userPositions.userPositions_extraPermissions
            FROM userPositions
            JOIN users ON users.users_userid = userPositions.users_userid AND users.users_deleted = 0 AND users.users_suspended = 0
            LEFT JOIN positions ON positions.positions_id = userPositions.positions_id");
        $actions = [];
        foreach ($holders as $holder) {
            $userid = (int) $holder['users_userid'];
            $actions[$userid] = array_merge($actions[$userid] ?? [], explode(",", (string) $holder['positions_actions']), explode(",", (string) $holder['userPositions_extraPermissions']));
        }
        return array_keys(array_filter($actions, fn($list) => in_array("PERMISSIONS:VIEW", $list) and in_array("PERMISSIONS:EDIT", $list)));
    }

    /**
     * Why a change to server roles may not be saved, or null if it may. Call serverAdmins() before the change and this
     * after it, both inside its transaction, and roll back on a message.
     */
    public static function lockOut(array $adminsBefore, int $editor): ?string
    {
        $admins = self::serverAdmins();
        if (!$admins) return "Nobody would be able to change server permissions any more, so this was not saved.";
        if (in_array($editor, $adminsBefore) and !in_array($editor, $admins)) return "You would no longer be able to change server permissions yourself, so this was not saved.";
        return null;
    }
}
