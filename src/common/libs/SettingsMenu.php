<?php
/**
 * The business settings sidebar (v2): which settings pages there are, which of them this user may open, and whether
 * the current page is one of them, in which case template.twig shows this list in place of the main menu.
 */
class SettingsMenu
{
    /** group => [label, page below the root, icon, permissions (any one), module or null, further paths it covers] */
    private const GROUPS = [
        "Business" => [
            ["Overview", "instances/navigation.php", "fas fa-th-large", [], null],
            ["General", "instances/settings.php", "fas fa-cog", ["BUSINESS:BUSINESS_SETTINGS:VIEW"], null],
            ["Modules", "instances/modules.php", "fas fa-puzzle-piece", ["BUSINESS:BUSINESS_SETTINGS:VIEW"], null],
            ["Logo & email header", "instances/configuration/logo.php", "far fa-images", ["BUSINESS:BUSINESS_SETTINGS:VIEW"], null],
            ["Documents & invoices", "instances/configuration/invoices.php", "fas fa-file-invoice", ["BUSINESS:BUSINESS_SETTINGS:VIEW"], null],
            ["Pricing", "instances/configuration/pricing.php", "fas fa-tags", ["BUSINESS:BUSINESS_SETTINGS:VIEW"], "finance"],
            ["Calendar display", "instances/calendarSettings.php", "far fa-calendar-alt", ["BUSINESS:BUSINESS_SETTINGS:VIEW"], null],
            ["Public site", "instances/public.php", "fab fa-chrome", ["BUSINESS:BUSINESS_SETTINGS:VIEW"], null],
        ],
        // The main menu's other business pages, so they can be reached from the settings too (see SHORTCUTS)
        "Manage" => [
            ["Clients", "clients.php", "fas fa-briefcase", ["CLIENTS:VIEW"], null],
            ["Vehicles", "vehicles.php", "fas fa-truck", ["BUSINESS:VEHICLES:VIEW"], "vehicles"],
            ["Payments", "ledger.php", "fas fa-coins", ["FINANCE:PAYMENTS_LEDGER:VIEW"], "finance"],
            ["Job calendar", "instances/calendar.php", "far fa-calendar-check", [], null],
            ["Pages", "cms/list.php", "far fa-newspaper", ["CMS:CMS_PAGES:CREATE"], "cmsPages"],
        ],
        "People" => [
            ["Users", "instances/users.php", "fas fa-users", ["BUSINESS:USERS:VIEW:LIST"], null],
            ["Roles & permissions", "instances/permissions.php", "fas fa-unlock-alt", ["BUSINESS:ROLES_AND_PERMISSIONS:VIEW"], null],
            ["Signup codes", "instances/signupCodes.php", "fas fa-key", ["BUSINESS:USER_SIGNUP_CODES:VIEW"], null],
            ["Trusted domains", "instances/trustedDomains.php", "far fa-building", ["BUSINESS:SETTINGS:EDIT:TRUSTED_DOMAINS"], null],
            ["Crew roles", "instances/crewRoles.php", "fas fa-id-badge", ["BUSINESS:CREW_ROLES:EDIT"], "crew"],
            ["External crew", "instances/externalCrew.php", "fas fa-user-friends", ["BUSINESS:EXTERNAL_CREW:EDIT"], "crew"],
        ],
        "Jobs" => [
            ["Job settings", "instances/jobSettings.php", "fas fa-sliders-h", ["BUSINESS:BUSINESS_SETTINGS:VIEW"], null],
            ["Project types", "instances/projectTypes.php", "fas fa-shapes", ["PROJECTS:PROJECT_TYPES:VIEW"], null],
            ["Project statuses", "instances/projectStatuses.php", "fas fa-tasks", ["PROJECTS:PROJECT_STATUSES:VIEW"], null],
            ["Resource types", "instances/resourceTypes.php", "fas fa-cubes", ["BUSINESS:RESOURCE_TYPES:EDIT"], "crew"],
        ],
        "Assets" => [
            ["Categories", "instances/customCategories.php", "fas fa-folder", ["ASSETS:ASSET_CATEGORIES:VIEW"], null],
            ["Manufacturers", "manufacturers.php", "fas fa-industry", ["ASSETS:MANUFACTURERS:CREATE", "ASSETS:MANUFACTURERS:EDIT"], null],
            ["Locations", "location/", "fas fa-map-marked-alt", ["LOCATIONS:VIEW"], null],
            ["Asset tags", "instances/configuration/asset-tags.php", "fas fa-hashtag", ["BUSINESS:BUSINESS_SETTINGS:VIEW"], null],
            ["Asset statuses", "instances/configuration/asset-status.php", "fas fa-traffic-light", ["BUSINESS:BUSINESS_SETTINGS:VIEW"], null],
            ["Import", "instances/importAssets.php", "fas fa-file-upload", ["ASSETS:IMPORT"], null],
        ],
        "Reports" => [
            ["Statistics", "instances/stats.php", "fas fa-chart-bar", ["BUSINESS:BUSINESS_STATS:VIEW"], null],
        ],
    ];

    /** Groups of everyday pages: listed with the settings, but opened with the main menu as before */
    private const SHORTCUTS = ["Manage"];

    /** → {open: the current page is a settings page, groups: group => [{label, url, icon, current}]} */
    public static function build(bID $auth, array $config, string $requestUri): array
    {
        $path = (string) parse_url($requestUri, PHP_URL_PATH);
        // Somebody else's account page belongs to the list of users
        parse_str((string) parse_url($requestUri, PHP_URL_QUERY), $query);
        if (str_ends_with($path, "/user.php") and isset($query['id']) and $query['id'] != $auth->data['users_userid'] and $auth->instancePermissionCheck("BUSINESS:USERS:VIEW:LIST")) {
            $path = "/instances/users.php";
        }
        $filesOn = ($config['FILES_ENABLED'] ?? null) === "Enabled" and ($auth->data['instance']['instances_storageEnabled'] ?? 0) == 1;
        $modules = Modules::enabled($auth->data['instance']);
        $open = false;
        $groups = [];
        foreach (self::GROUPS as $group => $items) {
            foreach ($items as [$label, $page, $icon, $permissions, $module]) {
                // A folder covers every page in it
                $current = str_ends_with($page, "/") ? str_contains($path, "/" . $page) : str_ends_with($path, "/" . $page);
                if (in_array($group, self::SHORTCUTS)) $current = false;
                if ($current) $open = true;
                if ($module !== null and !$modules[$module]) continue;
                if ($page === "instances/configuration/logo.php" and !$filesOn and !$current) continue; // Listed while on it
                if ($permissions and !array_filter($permissions, fn($permission) => $auth->instancePermissionCheck($permission))) continue;
                $groups[$group][] = ["label" => $label, "url" => $config['ROOTURL'] . "/" . $page, "icon" => $icon, "current" => $current];
            }
        }
        // Nothing but the overview: there are no settings for this user
        $settings = array_diff_key($groups, array_flip(self::SHORTCUTS));
        if (count($settings) === 1 and count($settings["Business"] ?? []) === 1) $groups = [];
        return ["open" => $open and $groups, "groups" => $groups];
    }
}
