<?php
/**
 * Where the current page is (fork): the breadcrumb path at the top of every page and the sidebar entry to keep marked.
 * Both come from here, worked out from the page's script, its query and what it has loaded, so pages need no code of
 * their own. A page can still set $PAGEDATA['breadcrumbs'] = [[label, url], ...] (after "Home", urls below the root).
 */
class Navigation
{
    /** page => [label, sidebar entry]. Pages of the settings sidebars are named by those menus instead */
    private const PAGES = [
        "assets.php" => ["Assets", "assets.php"],
        "assetTypes.php" => ["Assets", "assets.php"],
        "asset.php" => ["Assets", "assets.php"],
        "newAsset.php" => ["Assets", "newAsset.php"],
        "packages.php" => ["Packages", "packages.php"],
        "clients.php" => ["Clients", "clients.php"],
        "vehicles.php" => ["Vehicles", "vehicles.php"],
        "ledger.php" => ["Payments", "ledger.php"],
        "manufacturers.php" => ["Manufacturers", "instances/navigation.php"],
        "search.php" => ["Search", null],
        "user.php" => [null, null],
        "instances/calendar.php" => ["Calendar", "instances/calendar.php"],
        "instances/join.php" => ["Join business", null],
        "instances/new.php" => ["New business", null],
        "maintenance/index.php" => ["Maintenance", "maintenance/"],
        "maintenance/job.php" => ["Maintenance", "maintenance/"],
        "maintenance/barcode.php" => ["Barcode scanner", "maintenance/barcode.php"],
        "maintenance/barcodeGenerator.php" => ["Barcode scanner", "maintenance/barcode.php"],
        "maintenance/labelDesigner.php" => ["Barcode scanner", "maintenance/barcode.php"],
        "maintenance/barcodePrint.php" => ["Barcode scanner", "maintenance/barcode.php"],
        "inspections/index.php" => ["Inspections", "inspections/"],
        "inspections/templates.php" => ["Inspections", "inspections/"],
        "inspections/inspect.php" => ["Inspections", "inspections/"],
        "inspections/record.php" => ["Inspections", "inspections/"],
        "training/index.php" => ["Training", "training/"],
        "training/module.php" => ["Training", "training/"],
        "training/crew.php" => ["Training", "training/"],
        "cms/list.php" => ["Pages", "cms/list.php"],
        "cms/customDashboards.php" => ["Pages", "cms/list.php"],
        "cms/edit.php" => ["Pages", "cms/list.php"],
        "cms/log.php" => ["Pages", "cms/list.php"],
        "cms/stats.php" => ["Pages", "cms/list.php"],
        "project/list.php" => ["Projects", "project/list.php"],
        "project/new.php" => ["Projects", "project/new.php"],
        "project/index.php" => ["Projects", "project/list.php"],
        "project/crew/vacancies.php" => ["Open crew places", "project/crew/vacancies.php"],
        "project/crew/vacancy.php" => ["Open crew places", "project/crew/vacancies.php"],
        "project/crew/applications.php" => ["Open crew places", "project/crew/vacancies.php"],
        "project/crew/vacantCrew.php" => ["Projects", "project/list.php"],
    ];

    /** Where a section's own crumb leads */
    private const SECTIONS = [
        "Assets" => "assets.php", "Packages" => "packages.php", "Clients" => "clients.php", "Vehicles" => "vehicles.php",
        "Payments" => "ledger.php", "Manufacturers" => "manufacturers.php", "Calendar" => "instances/calendar.php",
        "Maintenance" => "maintenance/", "Barcode scanner" => "maintenance/barcode.php", "Inspections" => "inspections/",
        "Training" => "training/", "Pages" => "cms/list.php", "Projects" => "project/list.php",
        "Open crew places" => "project/crew/vacancies.php",
    ];

    /**
     * → {crumbs: [{label, url}], sidebar: [urls, the first one the sidebar has is marked], tabs: whether the job
     * page's tabs add a crumb of their own}
     *
     * @param array $page the template's variables
     * @param array $settings SettingsMenu::build(), $server ServerSettings::menu()
     */
    public static function build(bID $auth, array $config, array $page, array $settings, array $server): array
    {
        $root = $config['ROOTURL'] . '/'; // As the menus write their links
        $src = realpath(__DIR__ . '/../../');
        $script = str_replace('\\', '/', substr((string) realpath($_SERVER['SCRIPT_FILENAME'] ?? ''), strlen($src) + 1));
        $instance = $auth->data['instance']['instances_id'] ?? 0;

        $crumbs = [];
        $sidebar = [];
        $tabs = false;
        $add = function ($label, $url = null) use (&$crumbs, $root) {
            if ($label !== null and trim((string) $label) !== '') $crumbs[] = ["label" => trim((string) $label), "url" => $url === null ? null : $root . $url];
        };
        $result = function () use (&$crumbs, &$sidebar, &$tabs, $root) {
            array_unshift($crumbs, ["label" => "Home", "url" => $root]);
            return ["crumbs" => $crumbs, "sidebar" => array_map(fn($url) => $root . $url, $sidebar), "tabs" => $tabs];
        };

        $title = $page['pageConfig']['TITLE'] ?? null;
        [$section, $entry] = self::PAGES[$script] ?? [null, null];
        if ($entry !== null) $sidebar[] = $entry;

        if (isset($page['breadcrumbs'])) {
            foreach ($page['breadcrumbs'] as $crumb) $add($crumb[0], $crumb[1] ?? null);
            return $result();
        }
        if (str_starts_with($title ?? '', '404') or $script === '404.php') {
            $add("Not found");
            $sidebar = [];
            return $result();
        }
        if ($script === 'index.php') {
            $sidebar = [""];
            return $result();
        }

        // Settings and server settings: named as their sidebar names them
        foreach ([[$server, "Server settings", $server['url'] ?? null], [$settings, "Business settings", $root . "instances/navigation.php"]] as [$menu, $name, $overview]) {
            if (!($menu['open'] ?? false)) continue;
            $crumbs[] = ["label" => $name, "url" => $overview];
            foreach ($menu['groups'] as $group => $items) {
                foreach ($items as $item) {
                    if (!$item['current']) continue;
                    if ($item['url'] !== $overview or $name === "Server settings") {
                        // The server settings have no overview to jump into, so their groups aren't a step of the path
                        if ($name === "Business settings") $crumbs[] = ["label" => $group, "url" => $overview . "#settings-" . strtolower($group)];
                        $crumbs[] = ["label" => $item['label'], "url" => $item['url']];
                    }
                    break 2;
                }
            }
            if ($script === 'server/analytics/pageViews.php') $add("Page views");
            elseif ($script === 'server/analytics/tables.php') $add("Database tables");
            elseif ($script === 'user.php') $add(self::userName($page));
            elseif ($script === 'location/index.php') {
                if (isset($page['LOCATION']['locations_name'])) {
                    $add($page['LOCATION']['locations_name'] . " files");
                } elseif (isset($_GET['archive'])) $add("Archive");
            } elseif ($script === 'location/warehouse.php') $add($page['location']['locations_name'] ?? null);
            return $result();
        }

        if ($section !== null) $add($section, self::SECTIONS[$section] ?? null);

        // A job's path: Projects / [main job /] number and name
        $job = function (int $id, bool $mark = true) use (&$sidebar, $add, $instance, $auth) {
            $project = self::row("SELECT projects_id, projects_number, projects_name, projects_parent_project_id FROM projects WHERE projects_id = ? AND instances_id = ? AND projects_deleted = 0", [$id, $instance]);
            if (!$project) return false;
            $chain = [$project];
            if ($project['projects_parent_project_id']) {
                $parent = self::row("SELECT projects_id, projects_number, projects_name FROM projects WHERE projects_id = ? AND instances_id = ? AND projects_deleted = 0", [$project['projects_parent_project_id'], $instance]);
                if ($parent) array_unshift($chain, $parent);
            }
            foreach ($chain as $one) $add((($one['projects_number'] ?? '') !== '' ? $one['projects_number'] : $one['projects_id']) . " " . $one['projects_name'], "project/?id=" . $one['projects_id']);
            // A job that isn't in the sidebar (archived) marks the list
            if ($mark) array_unshift($sidebar, "project/?id=" . $project['projects_id']);
            return true;
        };

        switch ($script) {
            case 'assets.php':
                if (ctype_digit((string) ($_GET['project'] ?? '')) and $auth->instancePermissionCheck("PROJECTS:VIEW")) {
                    $crumbs = [];
                    $sidebar = ["project/list.php"];
                    $add("Projects", "project/list.php");
                    $job((int) $_GET['project']);
                    $add("Add assets");
                } elseif (ctype_digit((string) ($_GET['location'] ?? ''))) {
                    $add(self::row("SELECT locations_name FROM locations WHERE locations_id = ? AND instances_id = ?", [$_GET['location'], $instance])['locations_name'] ?? null);
                }
                break;
            case 'asset.php':
                $type = $page['asset'] ?? null;
                if (!$type) break;
                $add($type['assetTypes_name'], "asset.php?id=" . $type['assetTypes_id']);
                if (isset($_GET['asset']) and count($page['assets'] ?? []) === 1) $add($GLOBALS['bCMS']->aTag($page['assets'][0]['assets_tag']));
                break;
            case 'assetTypes.php':
                $add("Asset types");
                break;
            case 'newAsset.php':
                $add("New asset");
                break;
            case 'maintenance/barcodeGenerator.php':
            case 'maintenance/barcodePrint.php':
                $add("Labels");
                break;
            case 'clients.php':
            case 'vehicles.php':
                if (isset($_GET['archive'])) $add("Archive");
                break;
            case 'instances/calendar.php':
                $add($page['LOCATION']['locations_name'] ?? null);
                break;
            case 'maintenance/index.php':
                if (!empty($page['filterAsset'])) $add($GLOBALS['bCMS']->aTag($page['filterAsset']['assets_tag']) . " " . $page['filterAsset']['assetTypes_name']);
                break;
            case 'maintenance/job.php':
                $add(isset($page['job']['maintenanceJobs_id']) ? "#" . $page['job']['maintenanceJobs_id'] . " " . $page['job']['maintenanceJobs_title'] : "New job");
                break;
            case 'inspections/templates.php':
                $add("Templates");
                break;
            case 'inspections/inspect.php':
                $add(isset($page['asset']['assets_tag']) ? "Inspect " . $page['asset']['assets_tag'] : "Inspect");
                break;
            case 'inspections/record.php':
                $add(isset($page['record']['assets_tag']) ? "Record " . $page['record']['assets_tag'] : "Record");
                break;
            case 'training/crew.php':
                $add("Crew");
                break;
            case 'training/module.php':
                $module = $page['module'] ?? null;
                if (!$module) break;
                $add($module['modules_name'], "training/module.php?id=" . $module['modules_id']);
                if (isset($_GET['steps'])) $add("Steps");
                elseif (isset($_GET['users'])) $add("Crew");
                elseif (isset($_GET['settings'])) $add("Settings");
                break;
            case 'cms/list.php':
                if (isset($_GET['archive'])) $add("Archive");
                break;
            case 'cms/customDashboards.php':
                $add("Custom dashboards");
                break;
            case 'cms/edit.php':
            case 'cms/log.php':
            case 'cms/stats.php':
            case 'cms/index.php':
                $id = (int) ($_GET['p'] ?? 0);
                $cms = self::row("SELECT cmsPages_name, cmsPages_subOf FROM cmsPages WHERE cmsPages_id = ? AND instances_id = ?", [$id, $instance]);
                if (!$cms) break;
                array_unshift($sidebar, "cms/?p=" . $id);
                if ($script === 'cms/index.php') {
                    $sidebar[] = "cms/list.php";
                    // A page read from the menu: its parent page, not the list of pages
                    if ($cms['cmsPages_subOf']) $add(self::row("SELECT cmsPages_name FROM cmsPages WHERE cmsPages_id = ? AND instances_id = ?", [$cms['cmsPages_subOf'], $instance])['cmsPages_name'] ?? null, "cms/?p=" . $cms['cmsPages_subOf']);
                }
                $add($cms['cmsPages_name'], "cms/?p=" . $id);
                if ($script === 'cms/edit.php') $add("Edit");
                elseif ($script === 'cms/log.php') $add("Access log");
                elseif ($script === 'cms/stats.php') $add("Statistics");
                break;
            case 'project/list.php':
                $add($page['STATUS']['projectsStatuses_name'] ?? null);
                $add($page['CLIENT']['clients_name'] ?? null);
                $add($page['LOCATION']['locations_name'] ?? null);
                break;
            case 'project/new.php':
                $add("New project");
                break;
            case 'project/index.php':
                if ($job((int) ($page['project']['projects_id'] ?? 0))) $tabs = true;
                break;
            case 'project/crew/vacantCrew.php':
                $job((int) ($page['project']['projects_id'] ?? 0));
                $add("Advertised roles");
                break;
            case 'project/crew/vacancy.php':
            case 'project/crew/applications.php':
                $role = $page['role'] ?? null;
                if (!$role) break;
                $sidebar[] = "project/?id=" . $role['projects_id']; // For those without the list of open places
                $add($role['projectsVacantRoles_name'] . " · " . ($role['projects_name'] ?? ''), "project/crew/vacancy.php?id=" . $role['projectsVacantRoles_id']);
                if ($script === 'project/crew/applications.php') $add("Applications");
                break;
            case 'user.php':
                if (($page['user']['users_userid'] ?? null) == $auth->data['users_userid']) {
                    $sidebar = ["user.php"];
                    $add("My account");
                } else {
                    $sidebar = ["instances/navigation.php"];
                    $add(self::userName($page));
                }
                break;
            default:
                // Anything not listed: at least its title
                if ($section === null) $add($title);
        }
        return $result();
    }

    private static function userName(array $page): string
    {
        return trim(($page['user']['users_name1'] ?? '') . " " . ($page['user']['users_name2'] ?? ''));
    }

    private static function row(string $query, array $values): ?array
    {
        global $DBLIB;
        return $DBLIB->rawQuery($query, $values)[0] ?? null;
    }
}
