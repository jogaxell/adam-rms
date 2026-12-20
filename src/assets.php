<?php
require_once __DIR__ . '/common/headSecure.php';
require_once __DIR__ . '/common/libs/Booking/JobMaterialEditor.php';

$started = microtime(true);

// What was asked for
$strings = fn($key) => is_array($_GET[$key] ?? null) ? array_values(array_filter($_GET[$key], fn($value) => is_string($value) and $value !== '')) : [];
$ids = fn($key) => array_map('intval', array_filter($strings($key), 'ctype_digit'));
$instanceId = in_array($_GET['instance_id'] ?? null, $AUTH->data['instance_ids']) ? (int) $_GET['instance_id'] : (int) $AUTH->data['instance']['instances_id'];
$page = max(1, (int) ($_GET['page'] ?? 1));
$limit = min(100, max(1, (int) ($_GET['resultsperpage'] ?? 20)));
$showLinked = ($_GET['showlinked'] ?? 0) == 1;
$showArchived = ($_GET['showarchived'] ?? 0) == 1;
$hideImages = ($_GET['hideimages'] ?? 0) == 1;
$showGroups = ($_GET['showgroups'] ?? '1') == '1';
$groupFilter = $ids('group');
$categories = $ids('category');
$manufacturers = $ids('manufacturer');
$tags = $strings('tags');
$sort = $_GET['sort'] ?? 'alphabet-a';
$locationId = null;
if (isset($_GET['location'])) {
    if (!is_string($_GET['location']) or !ctype_digit($_GET['location'])) die($TWIG->render('404.twig', $PAGEDATA));
    $DBLIB->where("locations_id", (int) $_GET['location']);
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("locations_archived", 0);
    $location = $DBLIB->getOne("locations", ["locations_id", "locations_name"]);
    if (!$location) die($TWIG->render('404.twig', $PAGEDATA));
    $locationId = (int) $location['locations_id'];
}
// Whole words, as typed. Links from before the keyword box (keyword[]=...) are carried over into it
$keyword = trim((string) ($_GET['simple_keyword'] ?? ''));
if ($keyword === '') $keyword = trim(implode(' ', $strings('keyword')));
$terms = array_slice(array_map(fn($term) => mb_substr($term, 0, 100), preg_split('/\s+/u', $keyword, -1, PREG_SPLIT_NO_EMPTY) ?: []), 0, 10);

$DBLIB->where("instances_id", $instanceId);
$DBLIB->where("instances_deleted", 0);
$instance = $DBLIB->getOne("instances", ["instances_id", "instances_config_currency", "instances_hideWeekRates"]);
if (!$instance) die($TWIG->render('404.twig', $PAGEDATA));

// The job to book on, or else the dates to show stock for
$project = null;
$from = $to = null;
$canBook = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
if ($canBook and is_numeric($_GET['project'] ?? null)) {
    $DBLIB->where("projects_id", (int) $_GET['project']);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects_deleted", 0);
    $project = $DBLIB->getOne("projects", ["projects_id", "projects_name", "projects_dates_deliver_start", "projects_dates_deliver_end"]);
}
if ($project) {
    $from = $project['projects_dates_deliver_start'];
    $to = $project['projects_dates_deliver_end'];
} else {
    $dates = array_map('strtotime', explode(" - ", (string) ($_GET['dates'] ?? "")));
    if (count($dates) == 2 and $dates[0] and $dates[1] and $dates[1] > $dates[0]) [$from, $to] = [date('Y-m-d H:i:s', $dates[0]), date('Y-m-d H:i:s', $dates[1])];
}
$projectId = $project ? (int) $project['projects_id'] : null;

// The conditions every asset shown has to meet, for the table with this alias: [sql, values]
$assetFilter = function (string $a) use ($instanceId, $locationId, $showArchived, $showLinked, $groupFilter, $tags) {
    $sql = ["$a.instances_id = ?", "$a.assets_deleted = 0"];
    $values = [$instanceId];
    if ($locationId) [$sql[], $values[]] = ["$a.assets_storageLocation = ?", $locationId];
    if (!$showArchived) [$sql[], $values[]] = ["($a.assets_endDate IS NULL OR $a.assets_endDate >= ?)", date('Y-m-d H:i:s')];
    if (!$showLinked) $sql[] = "$a.assets_linkedTo IS NULL";
    if ($groupFilter) {
        $sql[] = "(" . implode(" OR ", array_fill(0, count($groupFilter), "FIND_IN_SET(?, $a.assets_assetGroups)")) . ")";
        array_push($values, ...$groupFilter);
    }
    if ($tags) {
        $sql[] = "(" . implode(" OR ", array_fill(0, count($tags), "$a.assets_tag LIKE ?")) . ")";
        array_push($values, ...array_map(fn($tag) => "%$tag%", $tags));
    }
    return [implode(" AND ", $sql), $values];
};

// The types on this page. Every term has to match the type, or the tag of one of its assets
$DBLIB->join("assetCategories", "assetCategories.assetCategories_id=assetTypes.assetCategories_id", "LEFT");
$DBLIB->join("assetCategoriesGroups", "assetCategoriesGroups.assetCategoriesGroups_id=assetCategories.assetCategoriesGroups_id", "LEFT");
$DBLIB->join("manufacturers", "manufacturers.manufacturers_id=assetTypes.manufacturers_id", "LEFT");
if ($categories) $DBLIB->where("assetTypes.assetCategories_id", $categories, "IN");
if ($manufacturers) $DBLIB->where("manufacturers.manufacturers_id", $manufacturers, "IN");
[$sql, $values] = $assetFilter("a");
$DBLIB->where("assetTypes.assetTypes_id IN (SELECT a.assetTypes_id FROM assets a WHERE $sql)", $values);
foreach ($terms as $term) {
    [$sql, $values] = $assetFilter("a2");
    $like = "%$term%";
    $DBLIB->where("(assetTypes.assetTypes_name LIKE ? OR assetTypes.assetTypes_description LIKE ? OR manufacturers.manufacturers_name LIKE ? OR assetCategories.assetCategories_name LIKE ? OR assetCategoriesGroups.assetCategoriesGroups_name LIKE ?
        OR EXISTS (SELECT 1 FROM assets a2 WHERE a2.assetTypes_id = assetTypes.assetTypes_id AND $sql AND a2.assets_tag LIKE ?))", [$like, $like, $like, $like, $like, ...$values, $like]);
}
$DBLIB->where("(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)", [$instanceId]);
[$sortBy, $sortDirection] = array_pad(explode("-", $sort), 2, "a");
$DBLIB->orderBy(["price" => "assetTypes.assetTypes_weekRate", "value" => "assetTypes.assetTypes_value", "mass" => "assetTypes.assetTypes_mass", "date" => "assetTypes.assetTypes_inserted"][$sortBy] ?? "assetTypes.assetTypes_name", $sortDirection == "d" ? "DESC" : "ASC");
$DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
$DBLIB->pageLimit = $limit;
$types = $DBLIB->arraybuilder()->paginate('assetTypes', $page, ["assetTypes.assetTypes_id", "assetTypes.assetTypes_name", "assetTypes.assetTypes_description", "assetTypes.assetTypes_definableFields", "assetTypes.assetTypes_mass", "assetTypes.assetTypes_value",
    "assetTypes.assetTypes_dayRate", "assetTypes.assetTypes_weekRate", "manufacturers.manufacturers_id", "manufacturers.manufacturers_name", "assetCategories.assetCategories_name", "assetCategories.assetCategories_fontAwesome", "assetCategoriesGroups.assetCategoriesGroups_name"]);
[$totalPages, $totalCount] = [$DBLIB->totalPages, $DBLIB->totalCount];
$typeIds = array_column($types, 'assetTypes_id');

// Their assets, all at once
const ASSET_COLUMNS = ["assets.assets_id", "assets.assetTypes_id", "assets.assets_tag", "assets.assets_notes", "assets.assets_dayRate", "assets.assets_weekRate", "assets.assets_value", "assets.assets_mass", "assets.assets_endDate", "assets.assets_assetGroups",
    "asset_definableFields_1", "asset_definableFields_2", "asset_definableFields_3", "asset_definableFields_4", "asset_definableFields_5", "asset_definableFields_6", "asset_definableFields_7", "asset_definableFields_8", "asset_definableFields_9", "asset_definableFields_10", "locations.locations_name"];
$joinLocations = fn() => $DBLIB->join("locations", "locations.locations_id=assets.assets_storageLocation AND locations.instances_id=assets.instances_id AND locations.locations_deleted=0 AND locations.locations_archived=0", "LEFT");
$assetsOfType = [];
if ($typeIds) {
    [$sql, $values] = $assetFilter("assets");
    $joinLocations();
    $DBLIB->where("assets.assetTypes_id", $typeIds, "IN");
    $DBLIB->where($sql, $values);
    $DBLIB->orderBy("assets.assets_tag", "ASC");
    foreach ($DBLIB->get("assets", null, ASSET_COLUMNS) as $asset) $assetsOfType[$asset['assetTypes_id']][] = $asset;
}

// Asset groups lead page 1 as cards of their own. They are only listed for the business whose groups the user is in
$groups = [];
$members = [];
if ($showGroups and !$locationId and $page == 1 and $instanceId == $AUTH->data['instance']['instances_id']) {
    $DBLIB->where("(assetGroups.users_userid IS NULL OR assetGroups.users_userid = ?)", [$AUTH->data['users_userid']]);
    $DBLIB->where("assetGroups.instances_id", $instanceId);
    $DBLIB->where("assetGroups.assetGroups_deleted", 0);
    if ($groupFilter) $DBLIB->where("assetGroups.assetGroups_id", $groupFilter, "IN"); // Names the groups, so the keyword isn't used
    foreach ($groupFilter ? [] : $terms as $term) {
        $like = "%$term%";
        $DBLIB->where("(assetGroups.assetGroups_name LIKE ? OR assetGroups.assetGroups_description LIKE ? OR EXISTS (SELECT 1 FROM assets a3
            LEFT JOIN assetTypes at3 ON a3.assetTypes_id = at3.assetTypes_id
            LEFT JOIN manufacturers m3 ON at3.manufacturers_id = m3.manufacturers_id
            LEFT JOIN assetCategories ac3 ON at3.assetCategories_id = ac3.assetCategories_id
            WHERE FIND_IN_SET(assetGroups.assetGroups_id, a3.assets_assetGroups) AND a3.instances_id = ? AND a3.assets_deleted = 0
            AND (at3.assetTypes_name LIKE ? OR at3.assetTypes_description LIKE ? OR m3.manufacturers_name LIKE ? OR ac3.assetCategories_name LIKE ? OR a3.assets_tag LIKE ?)))",
            [$like, $like, $instanceId, $like, $like, $like, $like, $like]);
    }
    $DBLIB->orderBy("assetGroups.assetGroups_name", "ASC");
    $groups = $DBLIB->get("assetGroups", 25, ["assetGroups_id", "assetGroups_name", "assetGroups_description", "users_userid"]);
    if ($groups) {
        $joinLocations();
        $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "INNER");
        $DBLIB->where("(" . implode(" OR ", array_fill(0, count($groups), "FIND_IN_SET(?, assets.assets_assetGroups)")) . ")", array_column($groups, 'assetGroups_id'));
        $DBLIB->where("assets.instances_id", $instanceId);
        $DBLIB->where("assets.assets_deleted", 0);
        $DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
        $DBLIB->orderBy("assets.assets_tag", "ASC");
        $members = $DBLIB->get("assets", 3000, [...ASSET_COLUMNS, "assetTypes.assetTypes_name", "assetTypes.assetTypes_dayRate", "assetTypes.assetTypes_weekRate"]);
    }
}

// What stops an asset from being chosen, for all of them at once
$assetIds = array_merge(array_column($members, 'assets_id'), ...array_map(fn($assets) => array_column($assets, 'assets_id'), $assetsOfType));
$marks = AssetInfo::marks($assetIds);
$why = [];
$onJob = [];
$stock = [];
$lines = [];
if ($from and $to) {
    $why = JobMaterialEditor::unavailable($assetIds, ["projects_id" => $projectId ?? 0, "projects_dates_deliver_start" => $from, "projects_dates_deliver_end" => $to]);
    $stock = BookingAvailability::forPeriod($typeIds, $instanceId, $from, $to, $projectId);
}
if ($projectId and $assetIds) {
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("assets_id", $assetIds, "IN");
    $DBLIB->where("assetsAssignments_deleted", 0);
    $onJob = array_flip(array_column($DBLIB->get("assetsAssignments", null, ["assets_id"]), 'assets_id'));
}
if ($projectId and $typeIds) {
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("assetTypes_id", $typeIds, "IN");
    $DBLIB->where("projectsLines_stockInstance", $instanceId);
    $DBLIB->where("projectsLines_kind", "type");
    $DBLIB->where("projectsLines_deleted", 0);
    $DBLIB->orderBy("projectsLines_rank", "ASC");
    foreach ($DBLIB->get("projectsLines", null, ["projectsLines_id", "assetTypes_id", "projectsLines_quantity", "projectsLines_parent"]) as $line) $lines[$line['assetTypes_id']][] = $line;
}
$describe = function (array $asset) use ($marks, $why, $onJob) {
    $id = $asset['assets_id'];
    return $asset + ["flagsblocks" => $marks[$id], "mine" => isset($onJob[$id]), "why" => $why[$id] ?? null];
};

$thumbnails = [];
if ($typeIds and !$hideImages and $CONFIG['FILES_ENABLED'] == "Enabled" and $AUTH->data['instance']['instances_storageEnabled'] == 1) {
    $DBLIB->where("s3files_meta_type", 2);
    $DBLIB->where("s3files_meta_subType", $typeIds, "IN");
    $DBLIB->where("(s3files_meta_deleteOn >= ? OR s3files_meta_deleteOn IS NULL)", [date("Y-m-d H:i:s")]);
    $DBLIB->where("s3files_meta_physicallyStored", 1);
    $DBLIB->orderBy("s3files_meta_uploaded", "DESC");
    foreach ($DBLIB->get("s3files", null, ["s3files_id", "s3files_meta_subType"]) as $file) $thumbnails[$file['s3files_meta_subType']] = $file['s3files_id']; // The oldest ends up here
}

$results = [];
foreach ($types as $type) {
    $id = $type['assetTypes_id'];
    // A term that only matches the tag of some assets narrows the type to those assets. One that matches the type itself leaves them all
    $typeText = implode("\n", [$type['assetTypes_name'], $type['assetTypes_description'], $type['manufacturers_name'], $type['assetCategories_name'], $type['assetCategoriesGroups_name']]);
    $assets = $assetsOfType[$id] ?? [];
    foreach ($terms as $term) if (mb_stripos($typeText, $term) === false) $assets = array_filter($assets, fn($asset) => mb_stripos($asset['assets_tag'], $term) !== false);
    if (!$assets) continue;
    $assets = array_map($describe, array_values($assets));
    $mine = array_filter($lines[$id] ?? [], fn($line) => $line['projectsLines_parent'] === null);
    $results[] = $type + [
        "assets" => $assets,
        "count" => count($assets),
        "blocked" => count(array_filter($assets, fn($asset) => $asset['flagsblocks']['COUNT']['BLOCK'])),
        "fields" => explode(",", $type['assetTypes_definableFields']),
        "thumbnail" => $thumbnails[$id] ?? null,
        "stock" => $stock[$id] ?? null,
        "onProject" => (int) array_sum(array_column($lines[$id] ?? [], 'projectsLines_quantity')),
        "ownLines" => array_map(fn($line) => [(int) $line['projectsLines_id'], (int) $line['projectsLines_quantity']], array_values($mine)), // What taking some off lowers
    ];
}
$cards = [];
foreach ($groups as $group) {
    $inGroup = array_values(array_filter($members, fn($member) => in_array($group['assetGroups_id'], explode(",", (string) $member['assets_assetGroups']))));
    if (!$inGroup) continue; // An empty group is not worth a card
    $units = array_map($describe, array_slice($inGroup, 0, 200));
    $cards[] = $group + [
        "isGroup" => true,
        "personal" => $group['users_userid'] != null,
        "count" => count($inGroup),
        "assets" => $units,
        "addable" => array_column(array_filter($units, fn($unit) => !$unit['mine'] and !$unit['why'] and !$unit['flagsblocks']['COUNT']['BLOCK']), 'assets_id'),
    ];
}

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_archived", 0);
$DBLIB->where("projects.projects_dates_deliver_start IS NOT NULL");
$DBLIB->where("projects.projects_dates_deliver_end IS NOT NULL");
$DBLIB->join("clients", "projects.clients_id=clients.clients_id", "LEFT");
$DBLIB->orderBy("projects.projects_dates_deliver_start", "ASC");
$DBLIB->orderBy("projects.projects_name", "ASC");
$PAGEDATA['searchOptions']['projects'] = $DBLIB->get("projects", null, ["projects_id", "projects_name", "clients_name"]);

// The names of what the filters hold, as the boxes load their choices when typing
$selected = ["GROUPS" => [], "MANUFACTURER" => [], "CATEGORY" => []];
if ($groupFilter) {
    $DBLIB->where("(users_userid IS NULL OR users_userid = ?)", [$AUTH->data['users_userid']]);
    $DBLIB->where("assetGroups_id", $groupFilter, "IN");
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("assetGroups_deleted", 0);
    $selected['GROUPS'] = $DBLIB->get('assetGroups', null, ["assetGroups_name", "assetGroups_id"]);
}
if ($manufacturers) {
    $DBLIB->where("manufacturers_id", $manufacturers, "IN");
    $DBLIB->where("(manufacturers.instances_id IS NULL OR manufacturers.instances_id = ?)", [$instanceId]);
    $selected['MANUFACTURER'] = $DBLIB->get('manufacturers', null, ["manufacturers.manufacturers_id", "manufacturers.manufacturers_name"]);
}
if ($categories) {
    $DBLIB->where("assetCategories_id", $categories, "IN");
    $DBLIB->where("assetCategories_deleted", 0);
    $DBLIB->where("(assetCategories.instances_id IS NULL OR assetCategories.instances_id = ?)", [$instanceId]);
    $DBLIB->join("assetCategoriesGroups", "assetCategoriesGroups.assetCategoriesGroups_id=assetCategories.assetCategoriesGroups_id", "LEFT");
    $selected['CATEGORY'] = $DBLIB->get('assetCategories', null, ["assetCategories_id", "assetCategories_name", "assetCategoriesGroups_name"]);
}

$PAGEDATA['searchResults'] = [
    "ASSETS" => [...$cards, ...$results],
    "GROUP_COUNT" => count($cards),
    "PAGINATION" => ["PAGE" => $page, "TOTAL-PAGES" => $totalPages, "COUNT" => $totalCount, "OFFSET" => $limit * ($page - 1)],
    "PROJECT" => $project ? ["ID" => $projectId, "NAME" => $project['projects_name'], "HAS_DATES" => $from and $to] : null,
    "BOOKABLE" => $project and $from and $to,
    "DATES" => !$project and $from ? ["START" => date('d M Y h:i A', strtotime($from)), "END" => date('d M Y h:i A', strtotime($to))] : null,
    "STOCK_INSTANCE" => $instanceId,
    "INSTANCE" => $instance,
    "SPEED" => microtime(true) - $started,
    "SEARCH" => [
        "INSTANCE_ID" => $instanceId, "LOCATION_ID" => $locationId, "LOCATION_NAME" => $location['locations_name'] ?? null, "PROJECT_ID" => $projectId, "PROJECT_REFERER" => $_GET['project_referer'] ?? null,
        "PAGE_LIMIT" => $limit, "KEYWORD" => $keyword, "SORT" => $sort, "TAGS" => $tags, "SELECTED" => $selected,
        "SHOWLINKED" => $showLinked, "SHOWARCHIVED" => $showArchived, "HIDEIMAGES" => $hideImages, "SHOWGROUPS" => $showGroups,
    ],
];
echo $TWIG->render('assets.twig', $PAGEDATA);
