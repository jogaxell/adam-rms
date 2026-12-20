<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/BookingAvailability.php';
require_once __DIR__ . '/../../common/libs/bCMS/projectFinance.php';
use Money\Currency;
use Money\Money;

/*
 * Duplicate a project for a repeat job (#949): its details, crew roles and sales items / hires / staff costs are
 * copied here, with every date moved by the same amount. The kit list is NOT booked here - the response lists it
 * and the page books it through projects/assets/assign.php, so availability, linked assets, quantity booking and
 * finances work exactly as when booking by hand, and whatever isn't free on the new dates is reported.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:CREATE") or !isset($_POST['projects_id'])) die("404");
if (!$bCMS->instanceHasProjectCapacity($AUTH->data['instance']['instances_id'])) finish(false, ["code" => "PROJECT-LIMIT-REACHED", "message" => $bCMS->instanceLimitReachedMessage($AUTH->data['instance']['instances_id'], "project")]);

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id']);
$source = $DBLIB->getOne("projects");
if (!$source) finish(false, ["code" => "NOT-FOUND", "message" => "Project not found"]);

$name = trim((string) ($_POST['projects_name'] ?? ''));
if ($name === '') $name = "Copy of " . $source['projects_name'];
if (mb_strlen($name) > 500) finish(false, ["code" => "PARAM-ERROR", "message" => "The name is too long"]);

// Every date moves by the same amount: from the source's first date to the chosen new start
$sourceStart = $source['projects_dates_deliver_start'] ?: $source['projects_dates_use_start'];
$offset = 0;
if ($sourceStart and isset($_POST['newStart']) and $_POST['newStart'] !== '') {
    $newStart = strtotime($_POST['newStart']);
    if ($newStart === false) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose a valid start date"]);
    $offset = $newStart - strtotime($sourceStart);
}
$shift = function ($date) use ($offset) {
    return $date ? date("Y-m-d H:i:s", strtotime($date) + $offset) : null;
};

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsStatuses_deleted", 0);
$DBLIB->orderBy("projectsStatuses_rank", "ASC");
$firstStatus = $DBLIB->getOne("projectsStatuses", ["projectsStatuses_id", "projectsStatuses_stockEffect"]);

$copyCrew = (($_POST['copyCrew'] ?? '1') == '1');
$copyCrewPeople = (($_POST['copyCrewPeople'] ?? '0') == '1');
$copyPayments = (($_POST['copyPayments'] ?? '1') == '1');
$copyAssets = (($_POST['copyAssets'] ?? '1') == '1');
$copyResources = (($_POST['copyResources'] ?? '1') == '1') and $AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT");

$DBLIB->startTransaction(); // Rolled back by MysqliDb's shutdown handler if anything below finishes early
$projectId = $DBLIB->insert("projects", [
    "projects_name" => $name,
    "instances_id" => $source['instances_id'],
    "projects_manager" => $bCMS->userIsInInstance($source['projects_manager'], $AUTH->data['instance']['instances_id']) ? $source['projects_manager'] : $AUTH->data['users_userid'],
    "projects_description" => $source['projects_description'],
    "projects_created" => date('Y-m-d H:i:s'),
    "clients_id" => $source['clients_id'],
    "projects_dates_use_start" => $shift($source['projects_dates_use_start']),
    "projects_dates_use_end" => $shift($source['projects_dates_use_end']),
    "projects_dates_deliver_start" => $shift($source['projects_dates_deliver_start']),
    "projects_dates_deliver_end" => $shift($source['projects_dates_deliver_end']),
    "projects_dates_finances_days" => $source['projects_dates_finances_days'],
    "projects_dates_finances_weeks" => $source['projects_dates_finances_weeks'],
    "projectsStatuses_id" => $firstStatus['projectsStatuses_id'],
    "projects_booked" => BookingAvailability::bookedSince(null, null, $firstStatus['projectsStatuses_stockEffect']),
    "locations_id" => $source['locations_id'],
    "projects_invoiceNotes" => $source['projects_invoiceNotes'],
    "projects_deliveryNotes" => $source['projects_deliveryNotes'],
    "projects_defaultDiscount" => $source['projects_defaultDiscount'],
    "projectsTypes_id" => $source['projectsTypes_id'],
    "projects_parent_project_id" => $source['projects_parent_project_id'],
    "projects_status_follow_parent" => $source['projects_status_follow_parent'],
]);
if (!$projectId) finish(false, ["code" => "CREATE-PROJECT-FAIL", "message" => "Could not create the new project"]);
$bCMS->auditLog("INSERT", "projects", "Duplicated from project " . $source['projects_id'], $AUTH->data['users_userid'], null, $projectId);
// An empty finance cache for the new project, so the copied lines and bookings below can be added to it
// (projects/data.php would otherwise only create it on the first visit)
$cacheZeroes = ["projects_id" => $projectId, "projectsFinanceCache_timestamp" => date("Y-m-d H:i:s"), "projectsFinanceCache_timestampUpdated" => date("Y-m-d H:i:s"), "projectsFinanceCache_mass" => 0];
foreach (["equipmentSubTotal", "equiptmentDiscounts", "equiptmentTotal", "salesTotal", "staffTotal", "externalHiresTotal", "transportTotal", "paymentsReceived", "grandTotal", "value"] as $cacheField) $cacheZeroes["projectsFinanceCache_" . $cacheField] = 0;
if (!$DBLIB->insert("projectsFinanceCache", $cacheZeroes)) finish(false, ["code" => "CREATE-PROJECT-FAIL", "message" => "Could not set up the new project's finances"]);

$crewCopied = 0;
if ($copyCrew) {
    $DBLIB->where("projects_id", $source['projects_id']);
    $DBLIB->where("crewAssignments_deleted", 0);
    $DBLIB->orderBy("crewAssignments_rank", "ASC");
    foreach ($DBLIB->get("crewAssignments") as $crew) {
        // Roles always; the people only when asked, and only if they're still in the business
        $userId = ($copyCrewPeople and $crew['users_userid'] and $bCMS->userIsInInstance($crew['users_userid'], $AUTH->data['instance']['instances_id'])) ? $crew['users_userid'] : null;
        $insert = $DBLIB->insert("crewAssignments", [
            "projects_id" => $projectId,
            "users_userid" => $userId,
            "crewAssignments_personName" => $userId ? null : ($copyCrewPeople ? $crew['crewAssignments_personName'] : null),
            "crewAssignments_role" => $crew['crewAssignments_role'],
            "crewAssignments_comment" => $crew['crewAssignments_comment'],
            "crewAssignments_rank" => $crew['crewAssignments_rank'],
        ]);
        if (!$insert) finish(false, ["code" => "CREW-FAIL", "message" => "Could not copy the crew"]);
        $crewCopied++;
    }
}

$paymentsCopied = 0;
if ($copyPayments and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE")) {
    // Sales items, additional hires, staff costs and transport (fork) - not payments received, which belong to the old job
    $projectFinanceCacher = new projectFinanceCacher($projectId);
    $DBLIB->where("projects_id", $source['projects_id']);
    $DBLIB->where("payments_deleted", 0);
    $DBLIB->where("payments_type", [2, 3, 4, 5], "IN");
    foreach ($DBLIB->get("payments") as $payment) {
        $insert = $DBLIB->insert("payments", [
            "payments_amount" => $payment['payments_amount'],
            "payments_quantity" => $payment['payments_quantity'],
            "payments_type" => $payment['payments_type'],
            "payments_reference" => $payment['payments_reference'],
            "payments_date" => date("Y-m-d H:i:s"),
            "payments_supplier" => $payment['payments_supplier'],
            "payments_method" => $payment['payments_method'],
            "payments_comment" => $payment['payments_comment'],
            "payments_vehicles_id" => $payment['payments_vehicles_id'],
            "payments_distanceKm" => $payment['payments_distanceKm'],
            "projects_id" => $projectId,
        ]);
        if (!$insert) finish(false, ["code" => "PAYMENT-FAIL", "message" => "Could not copy the sales items"]);
        $amount = projectFinance::paymentTotal($payment, $AUTH->data['instance']['instances_config_currency']);
        $projectFinanceCacher->adjustPayment($payment['payments_type'], $amount, false);
        $paymentsCopied++;
    }
    if (!$projectFinanceCacher->save()) finish(false, ["code" => "PAYMENT-FAIL", "message" => "Could not update the project's finances"]);
}

// Resources (fork), moved by the same amount as every other date. People stay only with copyCrewPeople (and only
// if still in the business), vehicles only if not deleted. Cancelled ones aren't copied; the rest start as planned.
// Crew keeps its role, number and day rate, so its price comes along into the staff total
$resourcesCopied = 0;
if ($copyResources) {
    $DBLIB->where("projectsResources.projects_id", $source['projects_id']);
    $DBLIB->where("projectsResources.projectsResources_deleted", 0);
    $DBLIB->where("projectsResources.projectsResources_status", "cancelled", "!=");
    $DBLIB->join("vehicles", "projectsResources.vehicles_id=vehicles.vehicles_id AND vehicles.vehicles_deleted=0", "LEFT");
    $DBLIB->orderBy("projectsResources.projectsResources_id", "ASC");
    $resources = $DBLIB->get("projectsResources", null, ["projectsResources.*", "vehicles.vehicles_id AS keptVehicle"]);
    $resourcePeople = $copyCrewPeople ? $bCMS->resourcePeople(array_column($resources, 'projectsResources_id')) : [];
    $resourceCacher = new projectFinanceCacher($projectId);
    foreach ($resources as $resource) {
        $copy = [
            "projects_id" => $projectId,
            "instances_id" => $AUTH->data['instance']['instances_id'],
            "resourceTypes_id" => $resource['resourceTypes_id'],
            "projectsResources_title" => $resource['projectsResources_title'],
            "projectsResources_start" => $shift($resource['projectsResources_start']),
            "projectsResources_end" => $shift($resource['projectsResources_end']),
            "users_userid" => null,
            "crewRoles_id" => $resource['crewRoles_id'],
            "projectsResources_quantity" => $resource['projectsResources_quantity'],
            "projectsResources_dayRate" => $resource['projectsResources_dayRate'],
            "vehicles_id" => $resource['keptVehicle'],
            "locations_id" => $resource['locations_id'],
            "projectsResources_notes" => $resource['projectsResources_notes'],
            "projectsResources_status" => "planned",
            "projectsResources_createdBy" => $AUTH->data['users_userid'],
        ];
        $insert = $DBLIB->insert("projectsResources", $copy);
        if (!$insert) finish(false, ["code" => "RESOURCE-FAIL", "message" => "Could not copy the resources"]);
        foreach ($resourcePeople[$resource['projectsResources_id']] ?? [] as $person) {
            // Users still in the business, external crew it hasn't deleted
            if ($person['external']) {
                $DBLIB->where("crewExternal_id", $person['crewExternal_id']);
                $DBLIB->where("crewExternal_deleted", 0);
                if ($DBLIB->getValue("crewExternal", "COUNT(*)") < 1) continue;
            } elseif (!$bCMS->userIsInInstance($person['users_userid'], $AUTH->data['instance']['instances_id'])) continue;
            if (!$DBLIB->insert("projectsResourcesPeople", ["projectsResources_id" => $insert, "users_userid" => $person['users_userid'], "crewExternal_id" => $person['crewExternal_id']])) finish(false, ["code" => "RESOURCE-FAIL", "message" => "Could not copy the resources' people"]);
        }
        $resourceCacher->adjust('projectsFinanceCache_staffTotal', projectFinance::crewResourcePrice($copy, $AUTH->data['instance']['instances_config_currency']));
        $resourcesCopied++;
    }
    if (!$resourceCacher->save()) finish(false, ["code" => "RESOURCE-FAIL", "message" => "Could not update the project's finances"]);
}

// Booking groups and free text lines (fork), with the kit list. The assets the caller books afterwards are put
// back into their groups by projects/bookingGroups/copyFromProject.php
$bookingGroupsCopied = 0;
$freeLinesCopied = 0;
if ($copyAssets) {
    $groupMap = [];
    $DBLIB->where("projects_id", $source['projects_id']);
    $DBLIB->where("projectsBookingGroups_deleted", 0);
    $DBLIB->orderBy("projectsBookingGroups_rank", "ASC");
    $DBLIB->orderBy("projectsBookingGroups_id", "ASC");
    foreach ($DBLIB->get("projectsBookingGroups") as $group) {
        $newGroup = $DBLIB->insert("projectsBookingGroups", ["projects_id" => $projectId, "instances_id" => $AUTH->data['instance']['instances_id'], "projectsBookingGroups_name" => $group['projectsBookingGroups_name'], "projectsBookingGroups_rank" => $group['projectsBookingGroups_rank']]);
        if (!$newGroup) finish(false, ["code" => "GROUP-FAIL", "message" => "Could not copy the booking groups"]);
        $groupMap[$group['projectsBookingGroups_id']] = $newGroup;
        $bookingGroupsCopied++;
    }
    $freeLineCacher = new projectFinanceCacher($projectId);
    $DBLIB->where("projects_id", $source['projects_id']);
    $DBLIB->where("projectsFreeLines_deleted", 0);
    $DBLIB->orderBy("projectsFreeLines_rank", "ASC");
    $DBLIB->orderBy("projectsFreeLines_id", "ASC");
    foreach ($DBLIB->get("projectsFreeLines") as $line) {
        $copy = $line;
        unset($copy['projectsFreeLines_id'], $copy['projectsFreeLines_created']);
        $copy['projects_id'] = $projectId;
        $copy['instances_id'] = $AUTH->data['instance']['instances_id'];
        $copy['projectsBookingGroups_id'] = $line['projectsBookingGroups_id'] ? ($groupMap[$line['projectsBookingGroups_id']] ?? null) : null;
        if (!$DBLIB->insert("projectsFreeLines", $copy)) finish(false, ["code" => "FREE-LINE-FAIL", "message" => "Could not copy the free text lines"]);
        $totals = projectFinance::freeLineTotals($line, $AUTH->data['instance']['instances_config_currency']);
        $freeLineCacher->adjust('projectsFinanceCache_equipmentSubTotal', $totals['price']);
        $freeLineCacher->adjust('projectsFinanceCache_equiptmentDiscounts', $totals['price']->subtract($totals['discountPrice']));
        $freeLineCacher->adjust('projectsFinanceCache_mass', $line['projectsFreeLines_mass'] === null ? 0.0 : round((float) $line['projectsFreeLines_mass'] * (float) $line['projectsFreeLines_quantity'], 2));
        $freeLinesCopied++;
    }
    if ($freeLinesCopied > 0 and !$freeLineCacher->save()) finish(false, ["code" => "FREE-LINE-FAIL", "message" => "Could not update the project's finances"]);
}
$DBLIB->commit();

// The kit list for the page to book: single assets (linked assets follow their parent by themselves) and, for
// types booked by quantity, how many - only from this business's assets, as assign.php books for this business
$assets = [];
$quantities = [];
if ($copyAssets) {
    $DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "LEFT");
    $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
    $DBLIB->where("assetsAssignments.projects_id", $source['projects_id']);
    $DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
    $DBLIB->where("assetsAssignments.assetsAssignments_linkedTo", null, "IS");
    $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
    foreach ($DBLIB->get("assetsAssignments", null, ["assets.assets_id", "assets.assetTypes_id", "assetTypes.assetTypes_quantityBooking"]) as $row) {
        if ($row['assetTypes_quantityBooking'] == 1) $quantities[$row['assetTypes_id']] = ($quantities[$row['assetTypes_id']] ?? 0) + 1;
        else $assets[] = (int) $row['assets_id'];
    }
}
$quantityList = [];
foreach ($quantities as $typeId => $quantity) $quantityList[] = ["assetTypes_id" => $typeId, "quantity" => $quantity];

finish(true, null, ["projects_id" => $projectId, "crewCopied" => $crewCopied, "paymentsCopied" => $paymentsCopied, "resourcesCopied" => $resourcesCopied, "bookingGroupsCopied" => $bookingGroupsCopied, "freeLinesCopied" => $freeLinesCopied, "assets" => $assets, "quantities" => $quantityList]);

/** @OA\Post(
 *     path="/projects/clone.php",
 *     summary="Duplicate Project",
 *     description="Creates a copy of a project with every date moved so it starts at newStart. Copies crew roles (and the people with copyCrewPeople=1) and sales items, hires and staff costs (copyPayments). Returns the kit list (assets, and quantities for types booked by quantity) for the caller to book with projects/assets/assign.php.
Requires Instance Permission PROJECTS:CREATE
",
 *     operationId="cloneProject",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success: projects_id, crewCopied, paymentsCopied, assets (array of assets_id), quantities (array of assetTypes_id + quantity)"),
 *     @OA\Parameter(name="projects_id", in="query", description="The project to duplicate", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projects_name", in="query", description="Name of the new project (default: Copy of ...)", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="newStart", in="query", description="New start (delivery start, or use start) - all dates move by the same amount", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="copyCrew", in="query", description="1 (default) to copy crew roles", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="copyCrewPeople", in="query", description="1 to also keep the people in those roles", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="copyPayments", in="query", description="1 (default) to copy sales items, hires and staff costs", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="copyResources", in="query", description="1 (default) to copy resources (needs PROJECTS:RESOURCES:EDIT), moved like the dates", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="copyAssets", in="query", description="1 (default) to return the kit list", required="false", @OA\Schema(type="number")),
 * )
 */
