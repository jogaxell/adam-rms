<?php

require_once __DIR__ . '/dashboardTimeline.php';

/**
 * The dashboard (v2): which cards there are, which of them this user may see, how they laid them out in this
 * business, and each card's data. A card is drawn by assets/dashboard/<id>.twig.
 *
 * A layout is an ordered list of ["key", "id", "size" (s = a quarter, m = half, l = full width), "hidden", "settings"].
 * "id" is the kind of card; a kind can be on the dashboard more than once, "key" tells those apart. "At a glance"
 * holds small tiles, listed in its settings: ["tiles" => [["id", "settings"], ...]].
 */
class Dashboard
{
    private const ANY = ["s", "m", "l"];
    private const WIDE = ["m", "l"];

    /** A layout holds at most this many cards, which bounds the queries one page can ask for */
    private const MAX_CARDS = 30;

    /** The tiles of "At a glance": id => [title, icon, colour, what it shows] */
    private const TILES = [
        "ongoing" => ["Active jobs", "fas fa-play-circle", "purple", "Jobs that are on right now"],
        "upcoming" => ["Starting in 10 days", "fas fa-calendar-day", "blue", "Jobs that start soon"],
        "week" => ["Jobs this week", "fas fa-calendar-week", "blue", "Jobs on at any time from Monday to Sunday"],
        "overdue" => ["Overdue jobs", "fas fa-hourglass-end", "pink", "Ended jobs that still hold their stock"],
        "quotes" => ["Quotes awaiting confirmation", "fas fa-file-signature", "orange", "Jobs in the statuses you choose"],
        "out" => ["Assets out now", "fas fa-truck", "purple", "Units checked out and not back yet"],
        "overdueReturns" => ["Overdue returns", "fas fa-undo", "red", "Units still out after their job ended"],
        "short" => ["Short lines", "fas fa-exclamation-circle", "red", "Material short on jobs going out in 14 days"],
        "inspections" => ["Inspections due", "fas fa-stethoscope", "orange", "Units overdue for an inspection"],
        "maintenance" => ["Open maintenance", "fas fa-tools", "orange", "Open maintenance jobs"],
        "payments" => ["Outstanding payments", "fas fa-coins", "gray", "Money still to be paid, in all"],
        "crew" => ["Open crew places", "fas fa-user-plus", "gray", "Crew roles nobody fills yet, in 10 days"],
        "clashes" => ["Resource clashes", "fas fa-exclamation-triangle", "red", "People and vehicles booked twice"],
        "assets" => ["Assets", "fas fa-boxes", "blue", "How many assets you have"],
        "storage" => ["Storage used", "fas fa-hdd", "gray", "How much file storage is used"],
        "users" => ["Users", "fas fa-users", "blue", "How many users the business has"],
    ];

    /** The tiles of a card nobody has changed: what "At a glance" showed before it held tiles */
    private const DEFAULT_TILES = ["ongoing", "upcoming", "overdue", "maintenance", "crew", "clashes"];

    /** id => [title, icon, what it shows, sizes, size when added] */
    private const CARDS = [
        "glance" => ["At a glance", "fas fa-tachometer-alt", "Small tiles with the numbers you want to keep an eye on", self::WIDE, "l"],
        "timeline" => ["Timeline", "fas fa-stream", "Jobs, people and vehicles through the month", self::WIDE, "l"],
        "nextJobs" => ["My next jobs", "fas fa-user-clock", "The jobs you are booked on", self::ANY, "m"],
        "attention" => ["Jobs needing attention", "fas fa-clipboard-check", "Short, still to choose or pick, still out, missing", self::ANY, "m"],
        "warehouse" => ["Today in the warehouse", "fas fa-dolly", "To pick, to check out and due back today", self::ANY, "m"],
        "scan" => ["Quick scan", "fas fa-barcode", "Look up a barcode straight from the dashboard", self::ANY, "m"],
        "inspections" => ["Inspections due", "fas fa-stethoscope", "Units overdue or due in the next 30 days", self::ANY, "s"],
        "myMaintenance" => ["Maintenance jobs", "fas fa-wrench", "Open maintenance jobs, yours or all of them", self::ANY, "m"],
        "maintenanceOutstanding" => ["Open maintenance count", "fas fa-tools", "How many maintenance jobs are open", self::ANY, "s"],
        "payments" => ["Outstanding payments", "fas fa-coins", "Jobs with money still to be paid", self::ANY, "m"],
        "links" => ["Quick links", "fas fa-link", "Links to the pages you use most", self::ANY, "s"],
        "inventoryTotal" => ["Assets", "fas fa-boxes", "Total value and weight of your assets", self::ANY, "s"],
        "userCount" => ["Users", "fas fa-users", "How many users the business has", self::ANY, "s"],
        "storageUsage" => ["File storage", "fas fa-hdd", "How much file storage is used", self::ANY, "s"],
        "calendar" => ["Calendar", "far fa-calendar-alt", "Every job of the business", self::WIDE, "l"],
        "myCalendar" => ["My calendar", "far fa-calendar-check", "The jobs you have a crew role on", self::WIDE, "l"],
    ];

    /** The widgets of the dashboard before v2 step 12, whose names users_widgets holds */
    public const LEGACY_WIDGETS = ["inventoryTotal", "storageUsage", "userCount", "maintenanceOutstanding", "myMaintenance", "myCalendar"];

    private int $instanceId;
    private int $userId;

    public function __construct(private bID $auth)
    {
        $this->instanceId = (int) $auth->data['instance']['instances_id'];
        $this->userId = (int) $auth->data['users_userid'];
    }

    private function can(string ...$permissions): bool
    {
        foreach ($permissions as $permission) if ($this->auth->instancePermissionCheck($permission)) return true;
        return false;
    }

    private function module(string $key): bool
    {
        return (bool) ($this->auth->data['instance']['modules'][$key] ?? true);
    }

    /** Whether this user may see a card: its data is theirs to see and its module is on */
    public function allowed(string $id): bool
    {
        return match ($id) {
            "glance" => (bool) array_filter(array_keys(self::TILES), fn($tile) => $this->tileAllowed($tile)),
            "timeline", "attention", "calendar" => $this->can("PROJECTS:VIEW"),
            "nextJobs", "myCalendar" => $this->module("crew"),
            "warehouse" => $this->can("PROJECTS:VIEW") and $this->can("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS", "PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN"),
            "scan" => $this->module("scanning") and $this->can("ASSETS:ASSET_BARCODES:VIEW"),
            "inspections" => $this->module("inspections") and $this->can("INSPECTIONS:VIEW"),
            "myMaintenance", "maintenanceOutstanding" => $this->module("maintenance") and $this->can("MAINTENANCE_JOBS:VIEW"),
            "payments" => $this->module("finance") and $this->can("PROJECTS:PROJECT_PAYMENTS:VIEW"),
            "inventoryTotal", "storageUsage" => $this->can("BUSINESS:BUSINESS_STATS:VIEW"),
            "userCount" => $this->can("BUSINESS:USERS:VIEW:LIST"),
            "links" => true,
            default => false,
        };
    }

    public function tileAllowed(string $id): bool
    {
        return match ($id) {
            "ongoing", "upcoming", "week", "overdue", "quotes", "out", "overdueReturns", "short" => $this->can("PROJECTS:VIEW"),
            "crew" => $this->module("crew") and $this->can("PROJECTS:VIEW"),
            "clashes" => $this->can("PROJECTS:VIEW") and $this->can("PROJECTS:RESOURCES:VIEW"),
            "inspections" => $this->allowed("inspections"),
            "maintenance" => $this->allowed("maintenanceOutstanding"),
            "payments" => $this->allowed("payments"),
            "assets", "storage" => $this->can("BUSINESS:BUSINESS_STATS:VIEW"),
            "users" => $this->allowed("userCount"),
            default => false,
        };
    }

    /** The tiles this user can have, with their settings */
    private function tileCatalogue(): array
    {
        if (isset($this->tileCatalogue)) return $this->tileCatalogue;
        $tiles = [];
        foreach (self::TILES as $id => [$title, $icon, $colour, $description]) {
            if ($this->tileAllowed($id)) $tiles[$id] = ["id" => $id, "title" => $title, "icon" => $icon, "description" => $description, "settings" => $this->tileSettings($id)];
        }
        return $this->tileCatalogue = $tiles;
    }
    private ?array $tileCatalogue = null;

    private function statuses(): array
    {
        global $DBLIB;
        if (isset($this->statuses)) return $this->statuses;
        $DBLIB->where("instances_id", $this->instanceId);
        $DBLIB->where("projectsStatuses_deleted", 0);
        $DBLIB->orderBy("projectsStatuses_rank", "ASC");
        return $this->statuses = $DBLIB->get("projectsStatuses", null, ["projectsStatuses_id", "projectsStatuses_name"]) ?: [];
    }
    private ?array $statuses = null;

    private function statusOptions(): array
    {
        return array_map(fn($status) => [(string) $status['projectsStatuses_id'], $status['projectsStatuses_name']], $this->statuses());
    }

    private function tileSettings(string $id): array
    {
        return match ($id) {
            "quotes" => ["statuses" => ["label" => "Statuses that count (none ticked: those with “Quote” in their name)", "type" => "multi", "options" => $this->statusOptions(), "default" => []]],
            "payments" => ["open" => ["label" => "Also count jobs that haven't finished yet", "type" => "check", "default" => false]],
            default => [],
        };
    }

    /** The tiles listed in a card's settings, or the default ones for a card nobody has changed */
    private static function tilesOf(array $card): array
    {
        $tiles = $card['settings']['tiles'] ?? null;
        if (!is_array($tiles)) return array_map(fn($id) => ["id" => $id, "settings" => []], self::DEFAULT_TILES);
        return array_values(array_filter($tiles, fn($tile) => isset(self::TILES[$tile['id'] ?? ""])));
    }

    /** The cards this user can have, with their settings, for the page's "Add card" list and settings dialogs */
    public function catalogue(): array
    {
        $cards = [];
        foreach (self::CARDS as $id => [$title, $icon, $description, $sizes, $size]) {
            if ($this->allowed($id)) $cards[$id] = ["id" => $id, "title" => $title, "icon" => $icon, "description" => $description, "sizes" => $sizes, "size" => $size, "settings" => $this->settings($id)];
        }
        if (isset($cards['glance'])) $cards['glance']['tiles'] = $this->tileCatalogue();
        return $cards;
    }

    /** A card's settings: name => [label, type (select, check or multi), options, default] */
    private function settings(string $id): array
    {
        $select = fn(string $label, array $options, $default) => ["label" => $label, "type" => "select", "options" => array_map(fn($value, $text) => [(string) $value, $text], array_keys($options), $options), "default" => (string) $default];
        $check = fn(string $label, bool $default) => ["label" => $label, "type" => "check", "default" => $default];
        $calendarView = fn() => $select("View", ["" => "As the business is set up", "dayGridMonth" => "Month", "timeGridWeek" => "Week", "timeGridDay" => "Day", "listYear" => "List"], "");
        switch ($id) {
            case "timeline":
                $settings = [
                    "days" => $select("Days in view", [7 => "7 days", 10 => "10 days", 14 => "14 days", 21 => "3 weeks", 30 => "30 days"], 10),
                    "mine" => $check("Only my jobs (managed by me or booked on)", false),
                    "statuses" => ["label" => "Only these statuses (none ticked: all)", "type" => "multi", "options" => $this->statusOptions(), "default" => []],
                    "changes" => $check("Mark status changes", true),
                ];
                if ($this->can("PROJECTS:RESOURCES:VIEW")) $settings["mode"] = $select("Rows", ["jobs" => "Jobs", "lanes" => $this->module("vehicles") ? "People & vehicles" : "People"], "jobs");
                return $settings;
            case "nextJobs": return ["count" => $select("How many", [3 => "3", 5 => "5", 10 => "10", 20 => "20"], 5)];
            case "attention": return ["days" => $select("Jobs going out within", [7 => "7 days", 14 => "14 days", 30 => "30 days"], 14), "mine" => $check("Only jobs I manage", false)];
            case "myMaintenance": return ["mine" => $check("Only mine (assigned to or watched by me)", true)];
            case "payments": return ["open" => $check("Also count jobs that haven't finished yet", false), "count" => $select("Jobs listed", [3 => "3", 5 => "5", 10 => "10"], 5)];
            case "calendar":
            case "myCalendar": return ["view" => $calendarView()];
            case "links": return ["pages" => ["label" => "Pages", "type" => "multi", "options" => array_map(fn($key, $link) => [(string) $key, $link[0]], array_keys($this->pages()), $this->pages()), "default" => array_slice(array_map('strval', array_keys($this->pages())), 0, 4)]];
            default: return [];
        }
    }

    /** The pages this user can put under Quick links: key => [name, path below the root, icon] */
    public function pages(): array
    {
        global $DBLIB;
        if (isset($this->pages)) return $this->pages;
        $pages = ["calendar" => ["Calendar", "/instances/calendar.php", "far fa-calendar-alt"]];
        $pages["assets"] = ["Assets", "/assets.php", "fas fa-boxes"];
        if ($this->module("scanning") and $this->can("ASSETS:ASSET_BARCODES:VIEW")) $pages["scanner"] = ["Barcode scanner", "/maintenance/barcode.php", "fas fa-barcode"];
        if ($this->can("CLIENTS:VIEW")) $pages["clients"] = ["Clients", "/clients.php", "fas fa-briefcase"];
        if ($this->can("LOCATIONS:VIEW")) $pages["locations"] = ["Locations", "/location/", "fas fa-map-marker-alt"];
        if ($this->module("maintenance") and $this->can("MAINTENANCE_JOBS:VIEW")) $pages["maintenance"] = ["Maintenance", "/maintenance/", "fas fa-wrench"];
        if ($this->module("inspections") and $this->can("INSPECTIONS:VIEW")) $pages["inspections"] = ["Inspections", "/inspections/", "fas fa-stethoscope"];
        if ($this->module("finance") and $this->can("FINANCE:PAYMENTS_LEDGER:VIEW")) $pages["payments"] = ["Payments", "/ledger.php", "fas fa-coins"];
        if ($this->module("vehicles") and $this->can("BUSINESS:VEHICLES:VIEW")) $pages["vehicles"] = ["Vehicles", "/vehicles.php", "fas fa-truck"];
        if ($this->module("crew") and ($this->can("PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES") or $this->can("PROJECTS:RESOURCES:VIEW"))) $pages["vacancies"] = ["Open crew places", "/project/crew/vacancies.php", "fas fa-notes-medical"];
        if ($this->module("training") and $this->can("TRAINING:VIEW")) $pages["training"] = ["Training", "/training/", "fas fa-graduation-cap"];
        if ($this->can("BUSINESS:USERS:VIEW:LIST")) $pages["users"] = ["Users", "/instances/users.php", "fas fa-users"];
        $pages["account"] = ["My account", "/user.php", "fas fa-user-cog"];
        if ($this->module("cmsPages")) {
            $DBLIB->where("instances_id", $this->instanceId);
            $DBLIB->where("cmsPages_deleted", 0);
            $DBLIB->where("cmsPages_archived", 0);
            $position = (int) ($this->auth->data['instance']['instancePositions_id'] ?? 0);
            if ($position) $DBLIB->where("(cmsPages_visibleToGroups IS NULL OR FIND_IN_SET(" . $position . ", cmsPages_visibleToGroups) > 0)");
            $DBLIB->orderBy("cmsPages_name", "ASC");
            foreach ($DBLIB->get("cmsPages", null, ["cmsPages_id", "cmsPages_name", "cmsPages_fontAwesome"]) as $page) $pages["page" . $page['cmsPages_id']] = [$page['cmsPages_name'], "/cms/?p=" . $page['cmsPages_id'], $page['cmsPages_fontAwesome'] ?: "far fa-newspaper"];
        }
        return $this->pages = $pages;
    }
    private ?array $pages = null;

    /** What a user who never arranged anything gets, by what their role can do */
    public function defaultLayout(): array
    {
        $manager = $this->can("PROJECTS:CREATE");
        // Project managers may change dispatch statuses too; a warehouse role also looks after the assets
        $warehouse = $this->can("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS", "PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN") && (!$manager || $this->can("ASSETS:EDIT"));
        $finance = $this->can("FINANCE:PAYMENTS_LEDGER:VIEW");

        $ids = $this->can("PROJECTS:VIEW") ? ["glance" => "l"] : [];
        if ($manager) $ids += ["timeline" => "l", "attention" => "m", "nextJobs" => "m"];
        if ($warehouse) $ids += ["warehouse" => "m", "scan" => "m"];
        $ids += ["nextJobs" => "m"];
        if ($warehouse and !$manager) $ids += ["myMaintenance" => "m", "inspections" => "m"];
        if ($finance) $ids += ["payments" => "m"];
        if ($manager and $warehouse) $ids += ["myMaintenance" => "m"]; // An administrator
        if ($this->can("BUSINESS:BUSINESS_STATS:VIEW")) $ids += ["inventoryTotal" => "s", "userCount" => "s", "maintenanceOutstanding" => "s", "storageUsage" => "s"];
        if ($manager or !$warehouse) $ids += ["calendar" => "l"];
        if (!array_filter(array_keys($ids), fn($id) => $this->allowed($id))) $ids += ["links" => "m"];
        return array_map(fn($id, $size) => ["key" => $id, "id" => $id, "size" => $size, "hidden" => false, "settings" => []], array_keys($ids), $ids);
    }

    /** The dashboard as it was before v2 step 12, without the widgets the user had taken off */
    private function legacyLayout(array $removed): array
    {
        $ids = ["glance" => "l", "timeline" => "l", "inventoryTotal" => "s", "userCount" => "s", "maintenanceOutstanding" => "s", "storageUsage" => "s", "myMaintenance" => "m", "myCalendar" => "l", "calendar" => "l"];
        return array_map(fn($id, $size) => ["key" => $id, "id" => $id, "size" => $size, "hidden" => in_array($id, $removed, true), "settings" => []], array_keys($ids), $ids);
    }

    private function stored(): ?array
    {
        global $DBLIB;
        $DBLIB->where("users_userid", $this->userId);
        $DBLIB->where("instances_id", $this->instanceId);
        $row = $DBLIB->getOne("usersDashboards", ["usersDashboards_data"]);
        return $row ? json_decode($row['usersDashboards_data'], true) : null;
    }

    /** The user's layout in this business, including cards they may not see at the moment */
    public function layout(): array
    {
        $stored = $this->stored();
        if (is_array($stored['cards'] ?? null)) {
            $cards = [];
            $keys = [];
            // Layouts saved before cards could be added twice have no keys
            foreach ($stored['cards'] as $card) if (isset(self::CARDS[$card['id'] ?? ""])) $cards[] = ["key" => self::key($card['id'], $card['key'] ?? null, $keys)] + $card;
            return $cards;
        }
        if ($stored === null) {
            $removed = array_values(array_intersect(explode(",", (string) $this->auth->data['users_widgets']), self::LEGACY_WIDGETS));
            if ($removed) return $this->legacyLayout($removed);
        }
        return $this->defaultLayout();
    }

    /** A key no other card has: the one asked for if it is this kind's and free, else the kind's name, numbered */
    private static function key(string $id, $wanted, array &$used): string
    {
        $key = (is_string($wanted) and preg_match('/^' . $id . '(-[0-9]{1,4})?$/D', $wanted) and !isset($used[$wanted])) ? $wanted : $id;
        for ($n = 2; isset($used[$key]); $n++) $key = $id . "-" . $n;
        $used[$key] = true;
        return $key;
    }

    private function write(array $data): bool
    {
        global $DBLIB;
        $json = json_encode($data);
        $DBLIB->onDuplicate(["usersDashboards_data"]);
        return (bool) $DBLIB->insert("usersDashboards", ["users_userid" => $this->userId, "instances_id" => $this->instanceId, "usersDashboards_data" => $json]);
    }

    /** Back to the default for the user's role, which then follows their role */
    public function reset(): bool
    {
        return $this->write(["default" => true]);
    }

    /**
     * Saves what the page sends: the user's cards in order. Unknown cards, sizes and settings are dropped. Cards the
     * user can't see at the moment (a module switched off, a role changed) keep what was saved for them
     */
    public function save(array $cards): bool
    {
        $catalogue = $this->catalogue();
        $previous = $this->layout();
        $before = array_column($previous, null, 'key');
        $clean = [];
        $keys = [];
        foreach ($cards as $card) {
            $id = is_array($card) ? ($card['id'] ?? null) : null;
            if (!is_string($id) or !isset($catalogue[$id]) or count($clean) >= self::MAX_CARDS) continue;
            $key = self::key($id, $card['key'] ?? null, $keys);
            $size = in_array($card['size'] ?? null, $catalogue[$id]['sizes'], true) ? $card['size'] : $catalogue[$id]['size'];
            $given = is_array($card['settings'] ?? null) ? $card['settings'] : [];
            $settings = self::cleanSettings($catalogue[$id]['settings'], $given);
            if ($id === "glance" and is_array($given['tiles'] ?? null)) $settings['tiles'] = $this->cleanTiles($given['tiles'], self::tilesOf($before[$key] ?? []));
            elseif ($id === "glance" and isset($before[$key]['settings']['tiles'])) $settings['tiles'] = $before[$key]['settings']['tiles'];
            $clean[] = ["key" => $key, "id" => $id, "size" => $size, "hidden" => !empty($card['hidden']), "settings" => $settings];
        }
        foreach ($previous as $card) if (!isset($catalogue[$card['id']])) $clean[] = ["key" => self::key($card['id'], $card['key'], $keys)] + $card;
        return $this->write(["cards" => $clean]);
    }

    private static function cleanSettings(array $known, array $given): array
    {
        $settings = [];
        foreach ($known as $name => $setting) {
            if (!array_key_exists($name, $given)) continue;
            $value = self::clean($setting, $given[$name]);
            if ($value !== null) $settings[$name] = $value;
        }
        return $settings;
    }

    /** Each tile once; tiles the user can't see at the moment are kept as they were */
    private function cleanTiles(array $tiles, array $previous): array
    {
        $catalogue = $this->tileCatalogue();
        $clean = [];
        foreach ($tiles as $tile) {
            $id = is_array($tile) ? ($tile['id'] ?? null) : null;
            if (!is_string($id) or !isset($catalogue[$id]) or isset($clean[$id])) continue;
            $clean[$id] = ["id" => $id, "settings" => self::cleanSettings($catalogue[$id]['settings'], is_array($tile['settings'] ?? null) ? $tile['settings'] : [])];
        }
        foreach ($previous as $tile) if (!isset($catalogue[$tile['id']]) and !isset($clean[$tile['id']])) $clean[$tile['id']] = $tile;
        return array_values($clean);
    }

    private static function clean(array $setting, $value)
    {
        if ($setting['type'] === "check") return (bool) $value;
        $options = array_column($setting['options'], 0);
        if ($setting['type'] === "select") return is_scalar($value) && in_array((string) $value, $options, true) ? (string) $value : null;
        if (!is_array($value)) return [];
        return array_values(array_intersect($options, array_map('strval', array_filter($value, 'is_scalar'))));
    }

    /** Which of the old widgets aren't on the dashboard, for the add and remove buttons on the statistics and custom pages */
    public function removedWidgets(): array
    {
        $shown = [];
        foreach ($this->layout() as $card) if (!$card['hidden']) $shown[] = $card['id'];
        return array_values(array_diff(self::LEGACY_WIDGETS, $shown));
    }

    /** Puts one kind of card on the dashboard, or takes every one of that kind off */
    public function toggle(string $id): bool
    {
        $cards = $this->layout();
        $matching = array_keys(array_filter($cards, fn($card) => $card['id'] === $id));
        $shown = array_filter($matching, fn($index) => !$cards[$index]['hidden']);
        if (!$matching) $cards[] = ["key" => $id, "id" => $id, "size" => self::CARDS[$id][4], "hidden" => false, "settings" => []];
        elseif ($shown) foreach ($shown as $index) $cards[$index]['hidden'] = true;
        else $cards[$matching[0]]['hidden'] = false;
        return $this->write(["cards" => $cards]);
    }

    /** The cards to draw, in order, each with its settings filled in and its data */
    public function cards(): array
    {
        $catalogue = $this->catalogue();
        $cards = [];
        $count = [];
        foreach ($this->layout() as $card) {
            if ($card['hidden'] or !isset($catalogue[$card['id']])) continue;
            $id = $card['id'];
            $settings = [];
            foreach ($catalogue[$id]['settings'] as $name => $setting) $settings[$name] = $card['settings'][$name] ?? $setting['default'];
            $size = in_array($card['size'], $catalogue[$id]['sizes'], true) ? $card['size'] : $catalogue[$id]['size'];
            $number = $count[$id] = ($count[$id] ?? 0) + 1;
            $data = $id === "glance" ? ["tiles" => $this->tiles(self::tilesOf($card))] : $this->data($id, $settings);
            $cards[] = ["key" => $card['key'], "id" => $id, "size" => $size, "settings" => $settings, "title" => $catalogue[$id]['title'] . ($number > 1 ? " " . $number : ""), "icon" => $catalogue[$id]['icon'], "data" => $data];
        }
        return $cards;
    }

    /** Everything the page needs to edit the layout: the saved state of each card the user can have */
    public function editorState(): array
    {
        $catalogue = $this->catalogue();
        $state = [];
        $keys = [];
        foreach ($this->layout() as $card) {
            $keys[$card['key']] = true;
            if (!isset($catalogue[$card['id']])) continue;
            $settings = $card['settings'];
            if ($card['id'] === "glance") {
                $tiles = array_filter(self::tilesOf($card), fn($tile) => isset($catalogue['glance']['tiles'][$tile['id']]));
                $settings['tiles'] = array_values(array_map(fn($tile) => ["id" => $tile['id'], "settings" => !empty($tile['settings']) ? $tile['settings'] : new stdClass()], $tiles));
            }
            $state[] = ["key" => $card['key'], "id" => $card['id'], "size" => $card['size'], "hidden" => (bool) $card['hidden'], "settings" => $settings ?: new stdClass()];
        }
        return $state;
    }

    private function data(string $id, array $settings): ?array
    {
        return match ($id) {
            "timeline" => $this->timeline($settings),
            "nextJobs" => $this->nextJobs((int) $settings['count']),
            "attention" => $this->attention((int) $settings['days'], (bool) $settings['mine']),
            "warehouse" => $this->warehouse(),
            "inspections" => $this->inspections(),
            "payments" => $this->payments((bool) $settings['open'], (int) $settings['count']),
            "links" => ["links" => array_values(array_intersect_key($this->pages(), array_flip($settings['pages'])))],
            default => null, // These get their data in their template
        };
    }

    /**
     * The tiles of one "At a glance" card, in its order: each a number and, behind it, either a page or the jobs it
     * counts. Only what is on a card is looked up
     */
    private function tiles(array $chosen): array
    {
        $chosen = array_filter($chosen, fn($tile) => isset($this->tileCatalogue()[$tile['id']]));
        $ids = array_column($chosen, 'id');
        $riderIds = array_values(array_intersect($ids, ["ongoing", "upcoming", "overdue", "maintenance", "crew", "clashes"]));
        $riders = $riderIds ? dashboardTimeline::riders($this->instanceId, $this->userId, $this->can("PROJECTS:RESOURCES:VIEW"), $this->can("MAINTENANCE_JOBS:VIEW"), 10, $riderIds) : [];
        $tiles = [];
        foreach ($chosen as $tile) {
            $id = $tile['id'];
            [$title, $icon, $colour] = self::TILES[$id];
            $base = ["id" => $id, "title" => $title, "icon" => $icon, "colour" => $colour, "value" => 0, "format" => null, "sub" => null, "items" => null, "href" => null, "more" => null];
            $data = match ($id) {
                "ongoing", "upcoming", "overdue", "clashes" => ["value" => $riders[$id]['value'], "items" => $riders[$id]['items']],
                "crew" => ["value" => $riders[$id]['value'], "items" => $riders[$id]['items'], "more" => isset($this->pages()['vacancies']) ? ["Open crew places", $this->pages()['vacancies'][1]] : null],
                "maintenance" => ["value" => $riders[$id]['value'], "href" => "/maintenance/"],
                "week" => $this->week(),
                "quotes" => $this->quotes($tile['settings']['statuses'] ?? []),
                "out" => $this->unitsOut(false),
                "overdueReturns" => $this->unitsOut(true),
                "short" => $this->shortLines(),
                "inspections" => $this->inspectionsTile(),
                "payments" => $this->paymentsTile(!empty($tile['settings']['open'])),
                "assets" => $this->assetCount(),
                "storage" => $this->storageTile(),
                "users" => $this->userTile(),
            };
            $tiles[] = array_merge($base, $data);
        }
        return $tiles;
    }

    private function jobs(string $where, array $params, callable $detail): array
    {
        global $DBLIB;
        $rows = $DBLIB->rawQuery("SELECT projects.projects_id, projects.projects_number, projects.projects_name, " . dashboardTimeline::SLOT_START . " AS slotStart, " . dashboardTimeline::SLOT_END . " AS slotEnd, projectsStatuses.projectsStatuses_name
            FROM projects LEFT JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id
            WHERE projects.instances_id = ? AND projects_deleted = 0 AND projects_archived = 0 AND " . $where . "
            ORDER BY slotStart IS NULL, slotStart, projects.projects_id LIMIT 500", array_merge([$this->instanceId], $params));
        return ["value" => count($rows), "items" => array_map(fn($job) => $job + ["detail" => $detail($job)], array_slice($rows, 0, 50))];
    }

    private function week(): array
    {
        $from = strtotime("monday this week midnight");
        return $this->jobs("(projectsStatuses.projectsStatuses_assetsReleased = 0 OR projects.projectsStatuses_id IS NULL) AND " . dashboardTimeline::SLOT_START . " < ? AND " . dashboardTimeline::SLOT_END . " > ?",
            [date("Y-m-d H:i:s", strtotime("+7 days", $from)), date("Y-m-d H:i:s", $from)],
            fn($job) => DateFormat::dayMonthTime($job['slotStart'], true)) + ["more" => ["Calendar", "/instances/calendar.php"]];
    }

    /** Jobs in the chosen statuses, or in those that are quotes by their name */
    private function quotes(array $statuses): array
    {
        $statuses = array_map('intval', $statuses);
        if (!$statuses) {
            foreach ($this->statuses() as $status) if (stripos($status['projectsStatuses_name'], "quot") !== false) $statuses[] = (int) $status['projectsStatuses_id'];
        }
        if (!$statuses) return ["value" => 0, "items" => [], "sub" => "No quote status chosen"];
        return $this->jobs("projects.projectsStatuses_id IN (" . implode(",", $statuses) . ")", [],
            fn($job) => $job['projectsStatuses_name'] . ($job['slotStart'] ? ", " . DateFormat::dayMonth($job['slotStart'], true) : ""));
    }

    /** Units checked out, by job; $overdue only those whose job has ended */
    private function unitsOut(bool $overdue): array
    {
        global $DBLIB;
        $rows = $DBLIB->rawQuery("SELECT projects.projects_id, projects.projects_number, projects.projects_name, projects_dates_deliver_end AS end, COUNT(*) AS units
            FROM assetsAssignments
            INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id
            INNER JOIN assetsAssignmentsStatus s ON s.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
            WHERE projects.instances_id = ? AND projects_deleted = 0 AND projects_archived = 0 AND assetsAssignments_deleted = 0 AND projectsLines_id IS NOT NULL
                AND assetsAssignments_missing IS NULL AND s.assetsAssignmentsStatus_step = 'out'" . ($overdue ? " AND projects_dates_deliver_end < ?" : "") . "
            GROUP BY projects.projects_id ORDER BY end IS NULL, end, projects.projects_id", $overdue ? [$this->instanceId, date("Y-m-d H:i:s")] : [$this->instanceId]);
        $items = array_map(fn($job) => $job + ["detail" => $job['units'] . ($job['units'] == 1 ? " unit" : " units") . ($job['end'] ? ", " . ($overdue ? "due " : "back ") . DateFormat::dayMonth($job['end'], true) : "")], array_slice($rows, 0, 50));
        return ["value" => (int) array_sum(array_column($rows, 'units')), "items" => $items];
    }

    /** Lines that are short, on the jobs going out in the next 14 days or out now */
    private function shortLines(): array
    {
        global $DBLIB;
        $now = date("Y-m-d H:i:s");
        $jobs = $DBLIB->rawQuery("SELECT projects.projects_id, projects.projects_number, projects.projects_name, projects_dates_deliver_start AS start
            FROM projects INNER JOIN projectsTypes ON projectsTypes.projectsTypes_id = projects.projectsTypes_id
            LEFT JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id
            WHERE projects.instances_id = ? AND projects_deleted = 0 AND projects_archived = 0 AND projectsTypes_config_assets = 1
                AND (projectsStatuses.projectsStatuses_assetsReleased = 0 OR projects.projectsStatuses_id IS NULL)
                AND projects_dates_deliver_start <= ? AND (projects_dates_deliver_end IS NULL OR projects_dates_deliver_end > ?)
                AND EXISTS (SELECT 1 FROM projectsLines WHERE projectsLines.projects_id = projects.projects_id AND projectsLines_deleted = 0 AND projectsLines_kind = 'type')
            ORDER BY start, projects.projects_id LIMIT 40", [$this->instanceId, date("Y-m-d H:i:s", strtotime("+14 days")), $now]);
        $value = 0;
        $items = [];
        foreach ($jobs as $job) {
            $lines = count($this->shortages((int) $job['projects_id']));
            if (!$lines) continue;
            $value += $lines;
            $items[] = $job + ["detail" => $lines . ($lines === 1 ? " line" : " lines") . ", " . DateFormat::dayMonth($job['start'], true)];
        }
        return ["value" => $value, "items" => $items];
    }

    /** A job's short lines, looked up once per page */
    private function shortages(int $projectId): array
    {
        require_once __DIR__ . '/../Booking/BookingAvailability.php';
        return $this->shortages[$projectId] ??= BookingAvailability::forProject($projectId);
    }
    private array $shortages = [];

    private function inspectionsTile(): array
    {
        $counts = $this->inspectionCounts ??= $this->inspections();
        return ["value" => $counts['overdue'], "sub" => $counts['soon'] . " more in 30 days", "href" => "/inspections/"];
    }
    private ?array $inspectionCounts = null;

    private function paymentsTile(bool $open): array
    {
        $payments = $this->payments($open, 50);
        return ["value" => $payments['total'], "format" => "money", "sub" => $payments['count'] . ($payments['count'] === 1 ? " job" : " jobs"),
            "items" => array_map(fn($job) => $job + ["detail" => (string) $job['clients_name'], "amount" => $job['outstanding']], $payments['jobs']),
            "more" => isset($this->pages()['payments']) ? ["Payments", $this->pages()['payments'][1]] : null];
    }

    private function assetCount(): array
    {
        global $DBLIB;
        $DBLIB->where("instances_id", $this->instanceId);
        $DBLIB->where("assets_deleted", 0);
        $DBLIB->where("(assets_endDate IS NULL OR assets_endDate >= CURRENT_TIMESTAMP())");
        return ["value" => (int) $DBLIB->getValue("assets", "COUNT(*)"), "href" => "/assets.php"];
    }

    private function storageTile(): array
    {
        global $DBLIB, $bCMS;
        $DBLIB->where("instances_id", $this->instanceId);
        $capacity = (int) $DBLIB->getValue("instances", "instances_storageLimit");
        return ["value" => $bCMS->s3StorageUsed($this->instanceId), "format" => "size", "capacity" => $capacity, "href" => "/instances/stats.php"];
    }

    private function userTile(): array
    {
        global $DBLIB;
        $DBLIB->join("instancePositions", "instancePositions.instancePositions_id=userInstances.instancePositions_id", "LEFT");
        $DBLIB->where("instancePositions.instances_id", $this->instanceId);
        $DBLIB->where("userInstances.userInstances_deleted", 0);
        $DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= ?)", [date("Y-m-d H:i:s")]);
        return ["value" => (int) $DBLIB->getValue("userInstances", "COUNT(*)"), "href" => "/instances/users.php"];
    }

    private function timeline(array $settings): array
    {
        $resources = $this->can("PROJECTS:RESOURCES:VIEW");
        $params = ["days" => (int) $settings['days']];
        if ($settings['mine']) $params['mine'] = 1;
        if ($settings['statuses']) $params['statuses'] = implode(",", $settings['statuses']);
        if (!$settings['changes']) $params['changes'] = 0;
        $filter = ["mine" => $settings['mine'] ? $this->userId : null, "statuses" => $settings['statuses']];
        return ["resources" => $resources, "params" => $params, "mode" => $resources ? ($settings['mode'] ?? "jobs") : "jobs",
            "timeline" => dashboardTimeline::timeline($this->instanceId, date("Y-m-01"), (int) date("t"), $resources, false, null, $filter, (bool) $settings['changes'])];
    }

    /** The jobs this user is booked on, from crew bookings and crew roles, soonest first */
    private function nextJobs(int $count): array
    {
        global $DBLIB;
        $now = date("Y-m-d H:i:s");
        $rows = $DBLIB->rawQuery("SELECT projects.projects_id, projects.projects_number, projects.projects_name, booked.start, booked.end, booked.role
            FROM (
                SELECT projectsResources.projects_id, COALESCE(slot.projectsResourcesPeriods_start, projectsResources.projectsResources_start) AS start,
                    COALESCE(slot.projectsResourcesPeriods_end, projectsResources.projectsResources_end) AS end,
                    COALESCE(crewRoles.crewRoles_name, NULLIF(projectsResources.projectsResources_title, ''), resourceTypes.resourceTypes_name) AS role
                FROM projectsResourcesPeople
                INNER JOIN projectsResources ON projectsResources.projectsResources_id = projectsResourcesPeople.projectsResources_id
                LEFT JOIN projectsResourcesPeriods AS slot ON slot.projectsResources_id = projectsResources.projectsResources_id
                LEFT JOIN crewRoles ON crewRoles.crewRoles_id = projectsResources.crewRoles_id
                LEFT JOIN resourceTypes ON resourceTypes.resourceTypes_id = projectsResources.resourceTypes_id
                WHERE projectsResourcesPeople.users_userid = ? AND projectsResources_deleted = 0 AND projectsResources_status != 'cancelled' AND COALESCE(slot.projectsResourcesPeriods_end, projectsResources.projectsResources_end) > ?
                UNION ALL
                SELECT crewAssignments.projects_id, " . dashboardTimeline::SLOT_START . ", " . dashboardTimeline::SLOT_END . ", crewAssignments.crewAssignments_role
                FROM crewAssignments INNER JOIN projects ON projects.projects_id = crewAssignments.projects_id
                WHERE crewAssignments.users_userid = ? AND crewAssignments_deleted = 0 AND (" . dashboardTimeline::SLOT_END . " > ? OR " . dashboardTimeline::SLOT_END . " IS NULL)
            ) AS booked
            INNER JOIN projects ON projects.projects_id = booked.projects_id
            LEFT JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id
            WHERE projects.instances_id = ? AND projects_deleted = 0 AND projects_archived = 0 AND (projectsStatuses_assetsReleased = 0 OR projects.projectsStatuses_id IS NULL)
            ORDER BY booked.start IS NULL, booked.start, projects.projects_id LIMIT 200",
            [$this->userId, $now, $this->userId, $now, $this->instanceId]);
        // One line per job: its first booking, with every role
        $jobs = [];
        foreach ($rows as $row) {
            $job = &$jobs[$row['projects_id']];
            $job ??= $row + ["roles" => []];
            if ($row['role'] !== null and $row['role'] !== '') $job['roles'][$row['role']] = $row['role'];
            unset($job);
        }
        return ["jobs" => array_slice(array_values($jobs), 0, $count), "total" => count($jobs), "link" => $this->can("PROJECTS:VIEW")];
    }

    /** As the job page's "Needs attention", for the jobs going out soon and those with units still out or missing */
    private function attention(int $days, bool $mine): array
    {
        global $DBLIB;
        $now = date("Y-m-d H:i:s");
        $sql = "SELECT * FROM (SELECT projects.projects_id, projects.projects_number, projects.projects_name, projects_dates_deliver_start AS start, projects_dates_deliver_end AS end,
                (projects_dates_deliver_start IS NOT NULL AND projects_dates_deliver_start <= ? AND (projects_dates_deliver_end IS NULL OR projects_dates_deliver_end > ?)) AS soon,
                EXISTS (SELECT 1 FROM assetsAssignments LEFT JOIN assetsAssignmentsStatus s ON s.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
                    WHERE assetsAssignments.projects_id = projects.projects_id AND assetsAssignments_deleted = 0 AND projectsLines_id IS NOT NULL AND s.assetsAssignmentsStatus_step = 'out' AND assetsAssignments_missing IS NULL) AS hasOut,
                EXISTS (SELECT 1 FROM assetsAssignments INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id
                    WHERE assetsAssignments.projects_id = projects.projects_id AND assetsAssignments_deleted = 0 AND assetsAssignments_missing IS NOT NULL AND (assets_endDate IS NULL OR assets_endDate > ?)) AS hasMissing
            FROM projects INNER JOIN projectsTypes ON projectsTypes.projectsTypes_id = projects.projectsTypes_id
            LEFT JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id
            WHERE projects.instances_id = ? AND projects_deleted = 0 AND projects_archived = 0 AND projectsTypes_config_assets = 1" . ($mine ? " AND projects.projects_manager = " . $this->userId : "") . "
            ) AS jobs WHERE soon = 1 OR hasMissing = 1 OR (hasOut = 1 AND end < ?) ORDER BY hasMissing DESC, start IS NULL, start LIMIT 40";
        $candidates = $DBLIB->rawQuery($sql, [date("Y-m-d H:i:s", strtotime("+" . $days . " days")), $now, $now, $this->instanceId, $now]);
        $jobs = [];
        foreach ($candidates as $job) {
            $id = (int) $job['projects_id'];
            $units = $DBLIB->rawQueryOne("SELECT SUM(s.assetsAssignmentsStatus_step IS NULL OR s.assetsAssignmentsStatus_step = 'pick') AS toPick,
                    SUM(s.assetsAssignmentsStatus_step = 'out' AND assetsAssignments_missing IS NULL) AS stillOut,
                    SUM(assetsAssignments_missing IS NOT NULL AND (assets.assets_endDate IS NULL OR assets.assets_endDate > ?)) AS missing
                FROM assetsAssignments INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id
                LEFT JOIN assetsAssignmentsStatus s ON s.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
                WHERE projects_id = ? AND assetsAssignments_deleted = 0 AND projectsLines_id IS NOT NULL", [$now, $id]);
            $counts = ["short" => 0, "choose" => 0, "pick" => 0, "out" => 0, "missing" => (int) $units['missing']];
            if ($job['soon']) {
                $counts['pick'] = (int) $units['toPick'];
                $counts['short'] = (int) array_sum(array_column($this->shortages($id), 'short'));
                $open = $DBLIB->rawQueryOne("SELECT SUM(GREATEST(0, projectsLines_quantity
                        - (SELECT COUNT(*) FROM assetsAssignments INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id WHERE assetsAssignments.projectsLines_id = projectsLines.projectsLines_id AND assetsAssignments_deleted = 0 AND assets_deleted = 0)
                        - (SELECT COALESCE(SUM(projectsSubHires_quantity), 0) FROM projectsSubHires WHERE projectsSubHires.projectsLines_id = projectsLines.projectsLines_id AND projectsSubHires_deleted = 0))) AS open
                    FROM projectsLines WHERE projects_id = ? AND projectsLines_deleted = 0 AND projectsLines_kind = 'type'", [$id]);
                $counts['choose'] = max(0, (int) $open['open'] - $counts['short']);
            }
            if ($job['end'] !== null and $job['end'] < $now) $counts['out'] = (int) $units['stillOut'];
            if (array_sum($counts)) $jobs[] = $job + ["counts" => $counts];
        }
        return ["jobs" => $jobs];
    }

    /** Units to pick and check out for the jobs going out by tonight, and those due back by tonight */
    private function warehouse(): array
    {
        global $DBLIB;
        $now = date("Y-m-d H:i:s");
        $tonight = date("Y-m-d 23:59:59");
        $base = "SELECT projects.projects_id, projects.projects_number, projects.projects_name, projects_dates_deliver_start AS start, projects_dates_deliver_end AS end, COUNT(*) AS units
            FROM assetsAssignments
            INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id
            LEFT JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id
            LEFT JOIN assetsAssignmentsStatus s ON s.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
            WHERE projects.instances_id = ? AND projects_deleted = 0 AND projects_archived = 0 AND assetsAssignments_deleted = 0 AND projectsLines_id IS NOT NULL AND assetsAssignments_missing IS NULL AND ";
        $going = "(projectsStatuses_stockEffect IS NULL OR projectsStatuses_stockEffect != 'release') AND projects_dates_deliver_start <= ? AND (projects_dates_deliver_end IS NULL OR projects_dates_deliver_end > ?) AND ";
        $group = " GROUP BY projects.projects_id ORDER BY start, projects.projects_id";
        $due = " GROUP BY projects.projects_id ORDER BY end, projects.projects_id";
        $lists = [
            "pick" => $DBLIB->rawQuery($base . $going . "(s.assetsAssignmentsStatus_step IS NULL OR s.assetsAssignmentsStatus_step = 'pick')" . $group, [$this->instanceId, $tonight, $now]),
            "out" => $DBLIB->rawQuery($base . $going . "s.assetsAssignmentsStatus_step = 'prepared'" . $group, [$this->instanceId, $tonight, $now]),
            "back" => $DBLIB->rawQuery($base . "s.assetsAssignmentsStatus_step = 'out' AND projects_dates_deliver_end <= ?" . $due, [$this->instanceId, $tonight]),
        ];
        return ["sections" => [
            ["key" => "pick", "label" => "To pick", "icon" => "fas fa-hand-pointer", "jobs" => $lists['pick'], "count" => array_sum(array_column($lists['pick'], 'units'))],
            ["key" => "out", "label" => "To check out", "icon" => "fas fa-truck-loading", "jobs" => $lists['out'], "count" => array_sum(array_column($lists['out'], 'units'))],
            ["key" => "back", "label" => "Due back", "icon" => "fas fa-undo", "jobs" => $lists['back'], "count" => array_sum(array_column($lists['back'], 'units'))],
        ], "scanner" => $this->module("scanning") && $this->can("ASSETS:ASSET_BARCODES:VIEW"), "now" => $now];
    }

    /** Counted as on the inspections page */
    private function inspections(): array
    {
        global $DBLIB;
        require_once __DIR__ . '/../Booking/Inspections.php';
        $rows = $DBLIB->rawQuery("SELECT assets.assets_id, inspectionTemplatesTypes.inspectionTemplates_id
            FROM assets INNER JOIN inspectionTemplatesTypes ON inspectionTemplatesTypes.assetTypes_id = assets.assetTypes_id
            INNER JOIN inspectionTemplates ON inspectionTemplates.inspectionTemplates_id = inspectionTemplatesTypes.inspectionTemplates_id AND inspectionTemplates.instances_id = assets.instances_id AND inspectionTemplates_deleted = 0
            WHERE assets.instances_id = ? AND assets.assets_deleted = 0 LIMIT 3000", [$this->instanceId]);
        $status = Inspections::status(array_column($rows, 'assets_id'));
        $counts = ["overdue" => 0, "soon" => 0, "failed" => 0];
        $soon = strtotime("+30 days");
        foreach ($rows as $row) {
            $state = $status[$row['assets_id']][$row['inspectionTemplates_id']] ?? null;
            if (!$state) continue;
            if ($state['failed']) $counts['failed']++;
            if ($state['overdue']) $counts['overdue']++;
            elseif ($state['nextDue'] !== null and strtotime($state['nextDue']) <= $soon) $counts['soon']++;
        }
        return $counts;
    }

    /**
     * Each job's own outstanding amount (without its sub-jobs, which count themselves). A job counts once it has
     * finished or waits for payment (a status that gives back the stock but isn't closed); $open counts every job
     * that isn't closed
     */
    private function payments(bool $open, int $count): array
    {
        global $DBLIB;
        $jobs = $DBLIB->rawQuery("SELECT projects.projects_id, projects.projects_number, projects.projects_name, clients.clients_name, projectsStatuses.projectsStatuses_name,
                cache.projectsFinanceCache_grandTotal - COALESCE(cache.projectsFinanceCache_subJobsTotal, 0) AS outstanding
            FROM projects
            INNER JOIN projectsTypes ON projectsTypes.projectsTypes_id = projects.projectsTypes_id
            INNER JOIN projectsFinanceCache cache ON cache.projectsFinanceCache_id = (SELECT c.projectsFinanceCache_id FROM projectsFinanceCache c WHERE c.projects_id = projects.projects_id ORDER BY c.projectsFinanceCache_timestamp DESC, c.projectsFinanceCache_id DESC LIMIT 1)
            LEFT JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id
            LEFT JOIN clients ON clients.clients_id = projects.clients_id
            WHERE projects.instances_id = ? AND projects_deleted = 0 AND projectsTypes_config_finance = 1
                AND (projectsStatuses.projectsStatuses_assetsReleased = 0 OR projects.projectsStatuses_id IS NULL)
                " . ($open ? "" : "AND (projectsStatuses.projectsStatuses_stockEffect = 'release' OR " . dashboardTimeline::SLOT_END . " < NOW())") . "
                AND cache.projectsFinanceCache_grandTotal - COALESCE(cache.projectsFinanceCache_subJobsTotal, 0) > 0
            ORDER BY outstanding DESC, projects.projects_id", [$this->instanceId]);
        return ["jobs" => array_slice($jobs, 0, $count), "count" => count($jobs), "total" => (int) array_sum(array_column($jobs, 'outstanding'))];
    }
}
