<?php
/**
 * Demo data for trying out every feature by hand: one new business, "Demo Veranstaltungstechnik", with a handful of
 * each thing. Run it on a set up (migrated and seeded) installation with the web server's environment:
 *
 *   php bin/demo-data.php
 *   Get-Content bin/demo-data.php -Raw | docker compose exec -T app php      (not in the image, so piped in)
 *
 * It only ever adds. If the business exists already, nothing is changed. Test installations only: the demo users
 * have a well known password.
 *
 * Kept plain ASCII on purpose (umlauts as \u{..} escapes), as PowerShell mangles other characters when piping.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// As on the web server (common/head.php): the database class warns about queries without a table
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED & ~E_USER_DEPRECATED);

const DEMO_BUSINESS = "Demo Veranstaltungstechnik";
const ADMIN_EMAIL = "test@example.com";

function stop(string $message, int $code = 1): void
{
    fwrite($code ? STDERR : STDOUT, $message . "\n");
    exit($code);
}

// Piped into PHP there is no file to start from, so look for the application
$root = null;
foreach ([dirname(__DIR__), getcwd(), '/var/www/html'] as $candidate) {
    if (is_dir($candidate . '/src/common/libs')) {
        $root = $candidate;
        break;
    }
}
if (!$root) stop("Could not find the application. Run this from the folder that contains src/.");

require_once $root . '/vendor/autoload.php';
require_once $root . '/src/common/libs/Config/Config.php';

$DBLIB = new MysqliDb(['host' => getenv('DB_HOSTNAME'), 'username' => getenv('DB_USERNAME'), 'password' => getenv('DB_PASSWORD'), 'db' => getenv('DB_DATABASE'),
    'port' => getenv('DB_PORT') ?: 3306, 'charset' => 'utf8mb4']);
if (!$DBLIB->rawQuery("SHOW TABLES LIKE 'inspectionTemplates'")) stop("The database isn't set up (or not migrated to v2) yet.");
$CONFIGCLASS = new Config;
$CONFIG = $CONFIGCLASS->getConfigArray();
date_default_timezone_set(($CONFIG['TIMEZONE'] ?? null) ?: 'Europe/Berlin');

require_once $root . '/src/common/libs/bCMS/bCMS.php';
require $root . '/src/common/libs/Auth/instanceActions.php';
require_once $root . '/src/common/libs/Auth/DefaultRoles.php';
require_once $root . '/src/common/libs/Auth/Modules.php';
require_once $root . '/src/common/libs/Instances/Defaults.php';
require_once $root . '/src/common/libs/SharedLists.php';
require_once $root . '/src/common/libs/bCMS/projectStatusHistory.php';
foreach (['JobMaterialEditor', 'JobPlan', 'JobTotals', 'Inspections', 'AssetBarcodes', 'Crewmail'] as $class) require_once $root . '/src/common/libs/Booking/' . $class . '.php';
$bCMS = new bCMS;

$admin = $DBLIB->rawQueryOne("SELECT users_userid FROM users WHERE users_email = ? AND users_deleted = 0", [ADMIN_EMAIL]);
if (!$admin) stop("There is no user " . ADMIN_EMAIL . ". Finish the installation first (the seeders create this user).");
$adminId = (int) $admin['users_userid'];
if ($DBLIB->rawQueryOne("SELECT instances_id FROM instances WHERE instances_name = ? AND instances_deleted = 0", [DEMO_BUSINESS])) {
    stop("The business \"" . DEMO_BUSINESS . "\" exists already. Nothing was changed.", 0);
}

/** Inserts a row, or stops everything with the database's reason */
function add(string $table, array $row): int
{
    global $DBLIB;
    $id = $DBLIB->insert($table, $row);
    if (!$id) throw new RuntimeException("Could not add to " . $table . ": " . $DBLIB->getLastError());
    return (int) $id;
}

function change(string $table, string $column, $value, array $row): void
{
    global $DBLIB;
    $DBLIB->where($column, $value);
    if (!$DBLIB->update($table, $row)) throw new RuntimeException("Could not change " . $table . ": " . $DBLIB->getLastError());
}

/** A moment a number of days from today */
function at(int $days, string $time = "09:00"): string
{
    return date("Y-m-d", strtotime(($days < 0 ? $days : "+" . $days) . " days")) . " " . $time . ":00";
}

$instanceId = null;
try {
    // ---- The business, as src/api/instances/new.php creates one ----
    $instanceId = add("instances", [
        "instances_name" => DEMO_BUSINESS, "instances_address" => "Industriestra\u{00df}e 12, 30823 Garbsen",
        "instances_website" => "https://example.com", "instances_email" => "info@example.com", "instances_phone" => "+49 5131 000000",
        "instances_config_currency" => "EUR", "instances_storageLimit" => 0, "instances_storageEnabled" => 1, "instances_suspended" => 0,
        "instances_calendarConfig" => '{"showProjectStatus":true,"showSubProjects":true,"useCustomWeekNumbers":true,"defaultView":"dayGridMonth"}',
        "instances_modules" => json_encode(array_fill_keys(array_keys(Modules::MODULES), true)),
    ]);
    $positions = ["Administrator" => add("instancePositions", ["instances_id" => $instanceId, "instancePositions_displayName" => "Administrator",
        "instancePositions_rank" => 1, "instancePositions_actions" => implode(",", array_keys($instanceActions))])];
    $positions += DefaultRoles::addTo($instanceId, $instanceActions);

    // The standard project types, statuses, asset statuses and crew roles, as new.php adds them
    Defaults::addProjectTypes($instanceId);
    Defaults::addProjectStatuses($instanceId);
    Defaults::addAssetStatuses($instanceId);
    Defaults::addCrewRoles($instanceId);
    $ids = function (string $table) use ($instanceId): array {
        global $DBLIB;
        return array_column($DBLIB->rawQuery("SELECT " . $table . "_id AS id, " . $table . "_name AS name FROM " . $table . " WHERE instances_id = ?", [$instanceId]), 'id', 'name');
    };
    $statuses = $ids("projectsStatuses");
    $warehouse = $ids("assetsAssignmentsStatus");
    $projectTypes = $ids("projectsTypes");
    $fullService = (int) $projectTypes["Full Service"];
    $dryHire = (int) $projectTypes["Dry Hire"];
    $resourceTypes = [];
    foreach ($bCMS->resourceTypes($instanceId) as $type) $resourceTypes[$type['resourceTypes_kind']] ??= (int) $type['resourceTypes_id'];
    Inspections::addSample($instanceId);

    // ---- People ----
    add("userInstances", ["users_userid" => $adminId, "instancePositions_id" => $positions['Administrator'], "userInstances_label" => "Gesch\u{00e4}ftsf\u{00fc}hrung"]);
    change("users", "users_userid", $adminId, ["users_selectedInstanceIDLast" => $instanceId]);

    $devPosition = null;
    if (getenv('DEV_MODE') == "true") { // A development server lets nobody in without the USE-DEV permission
        $devPosition = $DBLIB->rawQueryOne("SELECT positions_id FROM positions WHERE positions_displayName = 'Demo dev access'")['positions_id'] ?? null;
        if (!$devPosition) {
            $devPosition = add("positions", ["positions_displayName" => "Demo dev access", "positions_actions" => "USE-DEV", "positions_rank" => 99]);
        }
    }
    $users = [];
    $logins = [];
    foreach ([
        "pm" => ["Project manager", "Petra", "Planer", "demo.pm@example.com"],
        "warehouse" => ["Warehouse", "Lars", "Lagerist", "demo.lager@example.com"],
        "tech" => ["Technician", "Tom", "Techniker", "demo.technik@example.com"],
        "finance" => ["Finance", "Frieda", "Finanzen", "demo.finanzen@example.com"],
        "viewer" => ["Viewer", "Viktor", "Gast", "demo.gast@example.com"],
    ] as $key => [$role, $first, $last, $email]) {
        if (!isset($positions[$role])) continue; // A server administrator renamed this standard role
        $user = $DBLIB->rawQueryOne("SELECT users_userid FROM users WHERE users_email = ? AND users_deleted = 0", [$email]);
        if ($user) $users[$key] = (int) $user['users_userid'];
        else {
            // The password is "password!", as in e2e/setup/seed.php
            $users[$key] = add("users", ["users_username" => strstr($email, "@", true), "users_name1" => $first, "users_name2" => $last, "users_email" => $email,
                "users_created" => date("Y-m-d H:i:s"), "users_salty1" => "8smqAFD9", "users_password" => "fa5a51baef12914c7f2e0e1176a030bf086d26edae298c25d5f84c90bc72ecd7",
                "users_salty2" => "uOhfrOCW", "users_hash" => "sha256", "users_emailVerified" => 1, "users_changepass" => 0]);
        }
        add("userInstances", ["users_userid" => $users[$key], "instancePositions_id" => $positions[$role], "userInstances_label" => $role]);
        change("users", "users_userid", $users[$key], ["users_selectedInstanceIDLast" => $instanceId]);
        if ($devPosition and !$DBLIB->rawQueryOne("SELECT userPositions_id FROM userPositions WHERE users_userid = ?", [$users[$key]])) {
            add("userPositions", ["users_userid" => $users[$key], "positions_id" => $devPosition, "userPositions_show" => 1]);
        }
        $logins[$role] = $email . ($user ? " (existed already, password unchanged)" : "");
    }
    foreach (["pm", "warehouse", "tech"] as $key) $users[$key] ??= $adminId;

    // What the app's booking classes read about who is logged in
    $AUTH = new class {
        public array $data = [];
    };
    $instance = $DBLIB->rawQueryOne("SELECT * FROM instances WHERE instances_id = ?", [$instanceId]);
    $instance['modules'] = Modules::enabled($instance);
    $AUTH->data = ["users_userid" => $adminId, "instance" => $instance, "instance_ids" => [$instanceId]];

    // ---- Clients, locations, vehicle, crew ----
    $clients = [];
    foreach ([
        "nordlicht" => ["Nordlicht Eventagentur GmbH", "Hafenweg 3, 30159 Hannover", 0],
        "stadt" => ["Stadt Musterstadt - Kulturamt", "Rathausplatz 1, 30823 Garbsen", 0],
        "theater" => ["Theaterverein B\u{00fc}hnenreif e.V.", "Schulstra\u{00df}e 8, 30823 Garbsen", 0],
        "supplier" => ["Lichtverleih S\u{00fc}d KG", "Werkstra\u{00df}e 21, 30519 Hannover", 1],
    ] as $key => [$name, $address, $supplier]) {
        $clients[$key] = add("clients", ["instances_id" => $instanceId, "clients_name" => $name, "clients_address" => $address,
            "clients_email" => $key . "@example.com", "clients_phone" => "+49 511 000000", "clients_supplier" => $supplier]);
    }
    $location = function (string $name, array $row = []) use ($instanceId, $adminId): int {
        $id = add("locations", ["instances_id" => $instanceId, "locations_name" => $name] + $row);
        add("locationsBarcodes", ["locationsBarcodes_value" => "L" . $id, "locationsBarcodes_type" => "QR_CODE", "locations_id" => $id,
            "users_userid" => $adminId, "locationsBarcodes_added" => date("Y-m-d H:i:s")]);
        return $id;
    };
    $lager = $location("Lager Garbsen", ["locations_address" => "Industriestra\u{00df}e 12, 30823 Garbsen", "locations_isWarehouse" => 1]);
    $shelf = $location("Regal A (Licht)", ["locations_subOf" => $lager, "locations_isWarehouse" => 1]);
    $hall = $location("Stadthalle Musterstadt", ["locations_address" => "Marktplatz 5, 30823 Garbsen", "clients_id" => $clients['stadt']]);
    $stage = $location("Gro\u{00df}er Saal", ["locations_subOf" => $hall, "clients_id" => $clients['stadt']]);

    // Day rates for the standard crew roles the demo jobs book
    $roles = [];
    $roleIds = $ids("crewRoles");
    foreach (["technik" => ["Lighting technician", 28000], "helfer" => ["Stagehand", 16000], "fahrer" => ["Driver", 18000]] as $key => [$name, $rate]) {
        $roles[$key] = ["id" => (int) $roleIds[$name], "rate" => $rate];
        change("crewRoles", "crewRoles_id", $roles[$key]['id'], ["crewRoles_dayRate" => $rate]);
    }
    $external = add("crewExternal", ["instances_id" => $instanceId, "crewExternal_name1" => "Erik", "crewExternal_name2" => "Extern",
        "crewExternal_company" => "Freelancer", "crewExternal_email" => "erik@example.com", "crewExternal_phone" => "+49 170 0000000"]);
    $vehicle = add("vehicles", ["instances_id" => $instanceId, "vehicles_name" => "Sprinter Koffer", "vehicles_licensePlate" => "H-DV 100", "vehicles_brand" => "Mercedes-Benz",
        "vehicles_model" => "Sprinter 316", "vehicles_payloadKg" => 950, "vehicles_pricePerKm" => 85, "crewRoles_id" => $roles['fahrer']['id']]);

    // ---- Asset types and assets ----
    $manufacturer = function (string $name) use ($instanceId): int {
        global $DBLIB;
        $row = $DBLIB->rawQueryOne("SELECT manufacturers_id FROM manufacturers WHERE manufacturers_name = ? AND (instances_id IS NULL OR instances_id = ?) LIMIT 1", [$name, $instanceId]);
        return $row ? (int) $row['manufacturers_id'] : add("manufacturers", ["instances_id" => $instanceId, "manufacturers_name" => $name]);
    };
    $category = function (string $name) use ($instanceId): int {
        global $DBLIB;
        $row = $DBLIB->rawQueryOne("SELECT assetCategories_id FROM assetCategories WHERE assetCategories_name = ? AND (instances_id IS NULL OR instances_id = ?) AND assetCategories_deleted = 0 LIMIT 1", [$name, $instanceId]);
        if ($row) return (int) $row['assetCategories_id'];
        $group = add("assetCategoriesGroups", ["instances_id" => $instanceId, "assetCategoriesGroups_name" => $name, "assetCategoriesGroups_order" => 99]);
        return add("assetCategories", ["instances_id" => $instanceId, "assetCategories_name" => $name, "assetCategoriesGroups_id" => $group, "assetCategories_rank" => 99]);
    };
    $types = [];
    $assets = [];
    $createdTag = date("Y-m-d H:i:s");
    // key => name, manufacturer, category, tag prefix, how many, kg, value, day rate, week rate (money in cents)
    foreach ([
        "head" => ["Pointe Moving Head", "Robe", "Moving Lights", "MH", 8, 15.0, 450000, 6500, 19500],
        "par" => ["LED PAR 64 RGBW", "Cameo", "LEDs", "PAR", 12, 3.2, 18000, 1200, 3600],
        "speaker" => ["Y10P Lautsprecher", "d&b audiotechnik", "Speakers", "Y10", 6, 19.0, 320000, 4500, 13500],
        "mixer" => ["SQ-5 Digitalmischpult", "Allen & Heath", "Mixing Desks", "SQ5", 2, 10.5, 300000, 9000, 27000],
        "receiver" => ["EW-D Funkempf\u{00e4}nger", "Sennheiser", "Microphones & DI", "FUNK", 3, 1.0, 60000, 2500, 7500],
        "case" => ["Funkstrecken-Case 19\"", "Thon", "Cases, Boxes and Trolleys", "CASE", 1, 12.0, 25000, 1000, 3000],
        "xlr" => ["XLR-Kabel 10 m", "Cordial", "Cables", "XLR", 30, 0.6, 2000, 100, 300],
        "schuko" => ["Schuko-Verl\u{00e4}ngerung 5 m", "Brennenstuhl", "Cables", "SCH", 20, 0.8, 1000, 80, 240],
        "dmx" => ["DMX-Kabel 5 m", "Cordial", "Cables", "DMX", 20, 0.3, 1500, 100, 300],
        "safety" => ["Safety-Fangseil", "Doughty", "Rigging", "SAFE", 24, 0.2, 800, 0, 0],
        "clamp" => ["Omega-B\u{00fc}gel", "Doughty", "Rigging", "OMG", 24, 0.5, 1800, 0, 0],
        "weight" => ["B\u{00fc}hnengewicht 15 kg", "Doughty", "Rigging", "GEW", 16, 15.0, 3000, 200, 600],
    ] as $key => [$name, $maker, $categoryName, $prefix, $count, $mass, $value, $day, $week]) {
        $types[$key] = add("assetTypes", ["instances_id" => $instanceId, "assetTypes_name" => $name, "manufacturers_id" => $manufacturer($maker),
            "assetCategories_id" => $category($categoryName), "assetTypes_description" => "Demo: " . $name, "assetTypes_definableFields" => $key === "speaker" ? "Seriennummer,,,,,,,,," : ",,,,,,,,,",
            "assetTypes_mass" => $mass, "assetTypes_value" => $value, "assetTypes_dayRate" => $day, "assetTypes_weekRate" => $week, "assetTypes_inserted" => $createdTag]);
        for ($number = 1; $number <= $count; $number++) {
            $tag = sprintf("%s-%02d", $prefix, $number);
            $asset = add("assets", ["instances_id" => $instanceId, "assetTypes_id" => $types[$key], "assets_tag" => $tag, "assets_inserted" => $createdTag,
                "assets_storageLocation" => in_array($key, ["head", "par"]) ? $shelf : $lager] + ($key === "speaker" ? ["asset_definableFields_1" => "Y10P-24" . str_pad((string) $number, 4, "0", STR_PAD_LEFT)] : []));
            // Assets of different businesses may share a tag, but the barcode table is searched across them
            $code = $tag;
            while ($DBLIB->rawQueryOne("SELECT assetsBarcodes_id FROM assetsBarcodes WHERE assetsBarcodes_value = ? AND assetsBarcodes_deleted = 0", [$code])) $code = $tag . "-" . mt_rand(1000, 9999);
            add("assetsBarcodes", ["assetsBarcodes_value" => $code, "assetsBarcodes_type" => "QR_CODE", "assets_id" => $asset, "users_userid" => $adminId,
                "assetsBarcodes_added" => $createdTag, "assetsBarcodes_main" => 1]);
            $assets[$key][] = $asset;
        }
    }
    // The case type holds two receivers: they are in the case, the third is booked on its own
    add("assetTypesCases", ["instances_id" => $instanceId, "assetTypes_id" => $types['case']]);
    add("assetTypesCaseContents", ["instances_id" => $instanceId, "assetTypes_id" => $types['case'], "contentType_id" => $types['receiver'], "assetTypesCaseContents_quantity" => 2]);
    change("assets", "assets_id", $assets['case'][0], ["assets_isCase" => 1]);
    foreach (array_slice($assets['receiver'], 0, 2) as $receiver) change("assets", "assets_id", $receiver, ["assets_linkedTo" => $assets['case'][0], "assets_caseFixed" => 1]);

    foreach ([["safety", 1, 1], ["clamp", 2, 1], ["dmx", 1, 0]] as [$key, $quantity, $preTicked]) {
        add("assetTypesLinkedTypes", ["instances_id" => $instanceId, "assetTypes_id" => $types['head'], "linkedAssetTypes_id" => $types[$key],
            "assetTypesLinkedTypes_quantity" => $quantity, "assetTypesLinkedTypes_preTicked" => $preTicked]);
    }
    $package = add("packages", ["instances_id" => $instanceId, "packages_name" => "Kleine PA", "packages_description" => "2 Lautsprecher, Mischpult, Kabel",
        "packages_barcode" => "DEMO-PA-" . $instanceId]);
    foreach (["speaker" => 2, "mixer" => 1, "xlr" => 4] as $key => $quantity) {
        add("packagesItems", ["packages_id" => $package, "assetTypes_id" => $types[$key], "packagesItems_quantity" => $quantity]);
    }

    // ---- Inspections: the sample template, yearly, for what plugs into the mains ----
    $template = (int) $DBLIB->rawQueryOne("SELECT inspectionTemplates_id FROM inspectionTemplates WHERE instances_id = ?", [$instanceId])['inspectionTemplates_id'];
    change("inspectionTemplates", "inspectionTemplates_id", $template, ["inspectionTemplates_intervalMonths" => 12]);
    Inspections::setTypeTemplates($types['speaker'], [$template], $instanceId);
    $answers = [];
    foreach (Inspections::templates($instanceId, $template)[0]['checks'] as $check) {
        $answers[$check['inspectionChecks_id']] = ["yesno" => "yes", "choice" => "0", "reading" => "0.2", "text" => "Benning ST 725, SN 12345"][$check['inspectionChecks_kind']];
    }
    // Speakers 1 and 2 are fine, 3 is due in two weeks, 4 is overdue, 5 and 6 were never inspected (so due)
    foreach ([0 => null, 1 => null, 2 => 14, 3 => -30] as $unit => $dueIn) {
        $record = Inspections::record($assets['speaker'][$unit], $template, $answers, $unit === 0 ? "Demo-Pr\u{00fc}fung" : null, null, $instance, $adminId);
        if ($dueIn !== null) change("inspectionRecords", "inspectionRecords_id", $record['inspectionRecords_id'], [
            "inspectionRecords_timestamp" => date("Y-m-d H:i:s", strtotime("-1 year", strtotime(at($dueIn)))), "inspectionRecords_nextDue" => at($dueIn)]);
    }

    // ---- Maintenance: one blocked PAR ----
    $maintenance = add("maintenanceJobs", ["instances_id" => $instanceId, "maintenanceJobs_assets" => (string) $assets['par'][11], "maintenanceJobs_title" => "PAR ohne Funktion",
        "maintenanceJobs_faultDescription" => "Geht nicht mehr an, vermutlich Netzteil.", "maintenanceJobs_user_creator" => $users['warehouse'],
        "maintenanceJobs_user_assignedTo" => $users['tech'], "maintenanceJobs_timestamp_added" => at(-3), "maintenanceJobs_timestamp_due" => at(7),
        "maintenanceJobs_priority" => 3, "maintenanceJobs_blockAssets" => 1, "maintenanceJobs_flagAssets" => 0]);
    add("maintenanceJobsMessages", ["maintenanceJobs_id" => $maintenance, "users_userid" => $users['tech'], "maintenanceJobsMessages_text" => "Ersatznetzteil ist bestellt.",
        "maintenanceJobsMessages_timestamp" => at(-2)]);

    // ---- Jobs ----
    $job = function (string $name, string $number, string $client, ?int $venue, int $type, array $deliver, array $use, int $manager, ?int $parent = null) use ($instanceId, $statuses, $clients, $adminId): int {
        global $bCMS;
        $id = add("projects", ["instances_id" => $instanceId, "projects_name" => $name, "projects_description" => "Demo-Auftrag", "projects_created" => date('Y-m-d H:i:s'),
            "projects_manager" => $manager, "projectsTypes_id" => $type, "projectsStatuses_id" => $statuses["Added to RMS"], "clients_id" => $clients[$client], "locations_id" => $venue,
            "projects_parent_project_id" => $parent, "projects_dates_deliver_start" => $deliver[0], "projects_dates_deliver_end" => $deliver[1],
            "projects_dates_use_start" => $use[0], "projects_dates_use_end" => $use[1]]);
        $cache = ["projects_id" => $id, "projectsFinanceCache_timestamp" => date("Y-m-d H:i:s"), "projectsFinanceCache_timestampUpdated" => date("Y-m-d H:i:s"), "projectsFinanceCache_mass" => 0];
        foreach (["equipmentSubTotal", "equiptmentDiscounts", "equiptmentTotal", "salesTotal", "staffTotal", "externalHiresTotal", "transportTotal", "subJobsTotal", "paymentsReceived", "grandTotal", "value"] as $field) $cache["projectsFinanceCache_" . $field] = 0;
        add("projectsFinanceCache", $cache);
        $checked = $bCMS->validateJobNumber($number, $instanceId, $id);
        if (isset($checked['number'])) $bCMS->saveJobNumber($id, $checked);
        $bCMS->auditLog("INSERT", "projects", null, $adminId, null, $id);
        ProjectStatusHistory::record($id, $instanceId, null, $statuses["Added to RMS"], $adminId, true, at(-60, "10:15"));
        return $id;
    };
    /** Chooses units for every line of a job that still has some to choose, or for the first $limit of them */
    $chooseUnits = function (int $projectId, ?int $limit = null): void {
        JobMaterialEditor::run($projectId, function (JobMaterialEditor $editor) use ($projectId, $limit) {
            global $DBLIB;
            $project = $DBLIB->rawQueryOne("SELECT * FROM projects WHERE projects_id = ?", [$projectId]);
            $chosen = 0;
            foreach ($DBLIB->rawQuery("SELECT projectsLines_id, assetTypes_id, projectsLines_quantity, (SELECT COUNT(*) FROM assetsAssignments WHERE assetsAssignments.projectsLines_id = projectsLines.projectsLines_id AND assetsAssignments_deleted = 0) AS chosen
                FROM projectsLines WHERE projects_id = ? AND projectsLines_kind = 'type' AND projectsLines_deleted = 0 ORDER BY projectsLines_rank", [$projectId]) as $line) {
                $open = (int) $line['projectsLines_quantity'] - (int) $line['chosen'];
                if ($limit !== null) $open = min($open, $limit - $chosen);
                if ($open < 1) continue;
                $ids = array_map('intval', array_column($DBLIB->rawQuery("SELECT assets_id FROM assets WHERE instances_id = ? AND assetTypes_id = ? AND assets_deleted = 0 AND assets_caseFixed = 0 ORDER BY assets_id",
                    [$project['instances_id'], $line['assetTypes_id']]), 'assets_id'));
                $ids = array_slice(array_values(array_diff($ids, array_keys(JobMaterialEditor::unavailable($ids, $project)))), 0, $open);
                if (!$ids) continue;
                $editor->chooseUnits((int) $line['projectsLines_id'], $ids);
                $chosen += count($ids);
            }
        });
    };
    /** $when dates the change in the job's status history, so the demo has one to show */
    $setStatus = function (int $projectId, string $name, string $when) use ($statuses): void {
        global $DBLIB;
        JobPlan::change([$projectId => ["projectsStatuses_id" => $statuses[$name]]], true);
        $DBLIB->rawQuery("UPDATE projectsStatusChanges SET projectsStatusChanges_timestamp = ? WHERE projects_id = ? ORDER BY projectsStatusChanges_id DESC LIMIT 1", [$when, $projectId]);
    };
    $today = fn(int $minutes) => date("Y-m-d H:i:s", max(strtotime("today"), time() - $minutes * 60)); // Earlier today, so the timeline has it
    $unitStatus = function (int $projectId, string $name) use ($warehouse): void {
        change("assetsAssignments", "projects_id", $projectId, ["assetsAssignmentsStatus_id" => $warehouse[$name]]);
    };

    // Finished last month
    $first = date("Y-m-d", strtotime("first day of last month"));
    $day = fn(int $plus, string $time) => date("Y-m-d", strtotime("+" . $plus . " days", strtotime($first))) . " " . $time . ":00";
    $finished = $job("Firmenfeier Nordlicht", "DV-001", "nordlicht", $stage, $fullService, [$day(11, "10:00"), $day(13, "12:00")], [$day(12, "17:00"), $day(12, "23:30")], $users['pm']);
    JobMaterialEditor::run($finished, function (JobMaterialEditor $editor) use ($types, $package) {
        $editor->addPackage($package, 1);
        $editor->addType($types['par'], 6);
        $editor->addType($types['schuko'], 4);
    });
    $chooseUnits($finished);
    $setStatus($finished, "Completed", $day(15, "11:00"));
    $unitStatus($finished, "Back");

    // Running now, checked out
    $running = $job("Weihnachtsgala Stadthalle", "DV-002", "stadt", $stage, $fullService, [at(-1, "08:00"), at(3, "18:00")], [at(0, "18:00"), at(2, "23:00")], $adminId);
    JobMaterialEditor::run($running, function (JobMaterialEditor $editor) use ($types, $assets) {
        $light = $editor->saveSection(null, "Licht");
        $sound = $editor->saveSection(null, "Ton");
        $editor->addType($types['head'], 4, $light, null, [$types['dmx']]);
        $editor->addType($types['speaker'], 4, $sound);
        $editor->addType($types['mixer'], 1, $sound);
        $editor->addType($types['xlr'], 8, $sound);
        $editor->addUnits([$assets['case'][0]], $sound);
    });
    $chooseUnits($running);
    $setStatus($running, "Confirmed", at(-9, "14:20"));
    $setStatus($running, "Checked out", $today(150));
    $unitStatus($running, "Dispatched");

    // Coming up: short of speakers, and of moving heads which are sub-hired
    $next = $job("Neujahrsempfang Rathaus", "DV-003", "stadt", $hall, $fullService, [at(9, "07:00"), at(11, "14:00")], [at(10, "17:00"), at(10, "23:00")], $adminId);
    JobMaterialEditor::run($next, function (JobMaterialEditor $editor) use ($types, $clients) {
        $light = $editor->saveSection(null, "Licht");
        $sound = $editor->saveSection(null, "Ton");
        $heads = $editor->addType($types['head'], 10, $light);
        $editor->addType($types['par'], 8, $light);
        $editor->addType($types['speaker'], 8, $sound);
        $editor->addType($types['xlr'], 12, $sound);
        $editor->addType($types['weight'], 8, $light);
        $editor->addText("Gaffa und Kleinmaterial", 1, 3500, 0, "Pauschale");
        $editor->saveSubHire(null, $heads, ["quantity" => 2, "clients_id" => $clients['supplier'], "reference" => "LS-4711", "pickup" => at(8, "15:00"), "return" => at(12, "10:00"),
            "cost" => 9000, "comment" => "Abholung durch uns"]);
    });
    $setStatus($next, "Quote sent", at(-6, "16:05"));
    $setStatus($next, "Confirmed", $today(60));
    $chooseUnits($next, 6);
    $DBLIB->rawQuery("UPDATE assetsAssignments SET assetsAssignmentsStatus_id = ? WHERE projects_id = ? AND assetsAssignments_deleted = 0 ORDER BY assetsAssignments_id LIMIT 3", [$warehouse["Prepping"], $next]);

    // Later, still a quote, with a sub-job
    $later = $job("Theaterpremiere Faust", "DV-004", "theater", $stage, $fullService, [at(20, "09:00"), at(23, "16:00")], [at(21, "19:00"), at(22, "22:30")], $users['pm']);
    JobMaterialEditor::run($later, function (JobMaterialEditor $editor) use ($types, $package) {
        $editor->addType($types['par'], 10);
        $editor->addPackage($package, 1);
    });
    $foyer = $job("Faust - Premierenfeier Foyer", "DV-004-F", "theater", $hall, $dryHire, [at(21, "12:00"), at(22, "12:00")], [at(21, "22:00"), at(22, "02:00")], $users['pm'], $later);
    JobMaterialEditor::run($foyer, function (JobMaterialEditor $editor) use ($types) {
        $editor->addType($types['speaker'], 2);
        $editor->addType($types['xlr'], 2);
    });
    $setStatus($later, "Quote sent", at(-3, "11:30"));
    $setStatus($foyer, "Quote sent", $today(30));

    // ---- Periods, crew, vehicle, Crewmail ----
    $book = function (int $projectId, string $kind, array $row, array $people = []) use ($instanceId, $adminId, $resourceTypes): void {
        $periodRows = $row['periods'] ?? (isset($row['projectsPeriods_id']) ? [$row] : []);
        unset($row['periods'], $row['projectsPeriods_id']);
        $id = add("projectsResources", $row + ["projects_id" => $projectId, "instances_id" => $instanceId, "resourceTypes_id" => $resourceTypes[$kind],
            "projectsResources_quantity" => 1, "projectsResources_status" => "confirmed", "projectsResources_createdBy" => $adminId]);
        foreach ($periodRows as $period) {
            add("projectsResourcesPeriods", ["projectsResources_id" => $id, "projectsPeriods_id" => $period['projectsPeriods_id'],
                "projectsResourcesPeriods_start" => $period['projectsResources_start'], "projectsResourcesPeriods_end" => $period['projectsResources_end']]);
        }
        foreach ($people as $person) {
            add("projectsResourcesPeople", ["projectsResources_id" => $id, "users_userid" => $person[0] === "u" ? substr($person, 1) : null,
                "crewExternal_id" => $person[0] === "e" ? substr($person, 1) : null]);
        }
    };
    $crew = fn(string $role, int $quantity = 1) => ["crewRoles_id" => $roles[$role]['id'], "projectsResources_dayRate" => $roles[$role]['rate'], "projectsResources_quantity" => $quantity];
    foreach ([$running => -1, $next => 9] as $projectId => $start) {
        $periods = [];
        foreach ([["Aufbau", $start, "08:00", "16:00"], ["Show", $start + 1, "16:00", "23:30"], ["Abbau", $start + 2, "09:00", "13:00"]] as $rank => [$name, $offset, $from, $to]) {
            $row = ["projectsPeriods_start" => at($offset, $from), "projectsPeriods_end" => at($offset, $to)];
            $id = add("projectsPeriods", $row + ["projects_id" => $projectId, "projectsPeriods_name" => $name, "projectsPeriods_rank" => $rank]);
            $periods[$name] = ["projectsPeriods_id" => $id, "projectsResources_start" => $row['projectsPeriods_start'], "projectsResources_end" => $row['projectsPeriods_end']];
        }
        $book($projectId, "crew", $periods['Aufbau'] + $crew('technik', 2) + ["projectsResources_title" => "Aufbau Licht und Ton"], ["u" . $users['tech'], "e" . $external]);
        $book($projectId, "crew", $periods['Show'] + $crew('technik') + ["projectsResources_title" => "Showbetreuung"], ["u" . $users['tech']]);
        $book($projectId, "crew", $periods['Abbau'] + $crew('helfer', 3) + ["projectsResources_title" => "Abbau"], ["u" . $users['warehouse']]); // Two places open
        $book($projectId, "vehicle", $periods['Aufbau'] + ["projectsResources_title" => "Materialtransport", "vehicles_id" => $vehicle, "locations_id" => $hall]);
        $book($projectId, "crew", $periods['Aufbau'] + $crew('fahrer') + ["projectsResources_title" => "Driver: Sprinter Koffer"], ["u" . $users['warehouse']]);
        // A stagehand there to load in and out only
        $book($projectId, "crew", ["periods" => [$periods['Aufbau'], $periods['Abbau']], "projectsResources_start" => $periods['Aufbau']['projectsResources_start'], "projectsResources_end" => $periods['Abbau']['projectsResources_end']]
            + $crew('helfer') + ["projectsResources_title" => "Stagehand: Auf- und Abbau"], ["u" . $users['pm']]);
        foreach ([
            "Anfahrt und Parken" => "Laderampe an der **R\u{00fc}ckseite**, Einfahrt \u{00fc}ber den Hof.\n\n- Parkkarte beim Hausmeister\n- Bitte Schrittgeschwindigkeit",
            "Verpflegung und Kleidung" => "# Catering\nWarmes Essen ab 18:00 Uhr.\n\nSchwarze Arbeitskleidung und Sicherheitsschuhe.",
        ] as $title => $body) {
            add("projectsCrewmailFields", ["projects_id" => $projectId, "projectsCrewmailFields_title" => $title, "projectsCrewmailFields_body" => $body,
                "projectsCrewmailFields_rank" => str_starts_with($title, "A") ? 0 : 1]);
        }
        Crewmail::changed($projectId);
    }
    // The premiere and its sub-job: the parent's schedule and Crewmail show both
    $times = fn(int $day, string $from, string $to) => ["projectsResources_start" => at($day, $from), "projectsResources_end" => at($day, $to)];
    $book($later, "crew", $times(20, "09:00", "18:00") + $crew('technik', 2) + ["projectsResources_title" => "Aufbau"], ["u" . $users['tech']]);
    $book($later, "crew", $times(21, "17:00", "23:00") + $crew('technik') + ["projectsResources_title" => "Premiere"], ["u" . $users['tech']]);
    $book($foyer, "crew", $times(21, "21:00", "23:59") + $crew('helfer', 2) + ["projectsResources_title" => "Foyer"], ["u" . $users['warehouse']]);
    add("projectsVacantRoles", ["projects_id" => $later, "projectsVacantRoles_name" => "Followspot-Operator", "projectsVacantRoles_description" => "Verfolger f\u{00fc}r beide Vorstellungen.",
        "projectsVacantRoles_slots" => 2, "projectsVacantRoles_slotsFilled" => 0, "projectsVacantRoles_open" => 1, "projectsVacantRoles_privateToPM" => 0, "projectsVacantRoles_added" => date("Y-m-d H:i:s")]);

    // ---- Notes, payments, transport ----
    add("projectsNotes", ["projects_id" => $next, "projectsNotes_userid" => $adminId, "projectsNotes_title" => "Absprache mit dem Kulturamt",
        "projectsNotes_text" => "Strom: 2x CEE 32 A hinter der B\u{00fc}hne. Ansprechpartnerin vor Ort ist Frau Meyer."]);
    $pay = function (int $projectId, int $type, int $amount, array $row = []): void {
        add("payments", $row + ["projects_id" => $projectId, "payments_type" => $type, "payments_amount" => $amount, "payments_quantity" => 1, "payments_date" => date("Y-m-d H:i:s")]);
    };
    $pay($finished, 2, 450, ["payments_quantity" => 4, "payments_comment" => "Batterien AA (Verkauf)"]);
    foreach ([$finished, $next] as $projectId) {
        $pay($projectId, 5, 85, ["payments_distanceKm" => "42.0", "payments_vehicles_id" => $vehicle, "payments_supplier" => "Sprinter Koffer"]);
    }
    $pay($next, 3, 7500, ["payments_supplier" => "Traversen-Service", "payments_comment" => "Traverse inkl. Statik"]);
    JobTotals::refresh($finished, $running, $next, $later, $foyer);
    $total = fn(int $projectId) => (int) projectFinance::latestCache($projectId)['projectsFinanceCache_grandTotal'];
    $pay($finished, 1, $total($finished), ["payments_method" => "\u{00dc}berweisung", "payments_reference" => "RE-DV-001", "payments_date" => $day(20, "10:00")]);
    $pay($next, 1, intdiv($total($next), 3), ["payments_method" => "\u{00dc}berweisung", "payments_reference" => "Anzahlung"]);
    JobTotals::refresh($finished, $next);

    // ---- Training and a page ----
    $module = add("modules", ["instances_id" => $instanceId, "users_userid" => $adminId, "modules_name" => "Sicherheit beim Aufbau", "modules_description" => "Die wichtigsten Regeln f\u{00fc}r Rigging und Strom.",
        "modules_learningObjectives" => "Sicher arbeiten auf und hinter der B\u{00fc}hne.", "modules_show" => 1, "modules_type" => 1]);
    add("modulesSteps", ["modules_id" => $module, "modulesSteps_name" => "Grundregeln", "modulesSteps_type" => 1, "modulesSteps_show" => 1, "modulesSteps_order" => 1,
        "modulesSteps_completionTime" => 5, "modulesSteps_content" => "<p>Jeder h\u{00e4}ngende Scheinwerfer bekommt ein Safety. Keine besch\u{00e4}digten Kabel verwenden.</p>"]);
    add("userModulesCertifications", ["modules_id" => $module, "users_userid" => $users['tech'], "userModulesCertifications_approvedBy" => $adminId,
        "userModulesCertifications_approvedComment" => "Unterweisung vor Ort", "userModulesCertifications_timestamp" => date("Y-m-d H:i:s")]);

    $page = add("cmsPages", ["instances_id" => $instanceId, "cmsPages_name" => "Lagerordnung", "cmsPages_description" => "So halten wir das Lager in Ordnung", "cmsPages_showNav" => 1,
        "cmsPages_navOrder" => 1, "cmsPages_added" => date("Y-m-d H:i:s")]);
    add("cmsPagesDrafts", ["cmsPages_id" => $page, "users_userid" => $adminId, "cmsPagesDrafts_timestamp" => date("Y-m-d H:i:s"), "cmsPagesDrafts_revisionID" => 1,
        "cmsPagesDrafts_changelog" => "Demo", "cmsPagesDrafts_data" => json_encode(["cards" => [["width" => 12, "type" => "custom", "title" => "Regeln im Lager", "color" => "primary",
            "outline" => "true", "content" => "<ul><li>Kabel nach L\u{00e4}nge sortiert ins Fach legen</li><li>Defekte Ger\u{00e4}te sofort als Wartungsauftrag melden</li></ul>"]]])]);
} catch (Throwable $error) {
    // The booking classes commit as they go, so a half made business is deleted (hidden) rather than rolled back
    if ($instanceId) {
        $DBLIB->rawQuery("UPDATE instances SET instances_deleted = 1 WHERE instances_id = ?", [$instanceId]);
    }
    stop("Failed, the half made business was deleted again: " . $error->getMessage() . "\n" . $error->getFile() . ":" . $error->getLine());
}

echo "Created the business \"" . DEMO_BUSINESS . "\" with:\n";
foreach ([
    "4 clients (one supplier), 4 locations with barcodes (warehouse with a shelf, hall with a stage)",
    "12 asset types, " . array_sum(array_map('count', $assets)) . " assets with barcodes, reference items on the moving head, a case holding 2 receivers",
    "the package \"Kleine PA\", the sample DGUV V3 inspection with 4 records, 1 maintenance job (blocks PAR-12)",
    "jobs: DV-001 finished and paid, DV-002 running and checked out, DV-003 confirmed (short of speakers, moving heads sub-hired),",
    "      DV-004 quote with the sub-job DV-004-F",
    "crew roles, periods, crew and vehicle bookings, external crew, a vacancy, Crewmail texts, a note, payments",
    "a training module with a certification and the page \"Lagerordnung\"; every module is on",
] as $line) echo "  " . $line . "\n";
echo "\nLogins:\n  Administrator: " . ADMIN_EMAIL . " (your own password)\n";
foreach ($logins as $role => $email) echo "  " . $role . ": " . $email . "\n";
echo "  Password of the demo users: password!\n";
