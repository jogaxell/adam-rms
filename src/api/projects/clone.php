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
foreach (["equipmentSubTotal", "equiptmentDiscounts", "equiptmentTotal", "salesTotal", "staffTotal", "externalHiresTotal", "paymentsReceived", "grandTotal", "value"] as $cacheField) $cacheZeroes["projectsFinanceCache_" . $cacheField] = 0;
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
    // Sales items, additional hires and staff costs - not payments received, which belong to the old job
    $projectFinanceCacher = new projectFinanceCacher($projectId);
    $DBLIB->where("projects_id", $source['projects_id']);
    $DBLIB->where("payments_deleted", 0);
    $DBLIB->where("payments_type", [2, 3, 4], "IN");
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
            "projects_id" => $projectId,
        ]);
        if (!$insert) finish(false, ["code" => "PAYMENT-FAIL", "message" => "Could not copy the sales items"]);
        $amount = (new Money($payment['payments_amount'], new Currency($AUTH->data['instance']['instances_config_currency'])))->multiply($payment['payments_quantity']);
        $projectFinanceCacher->adjustPayment($payment['payments_type'], $amount, false);
        $paymentsCopied++;
    }
    if (!$projectFinanceCacher->save()) finish(false, ["code" => "PAYMENT-FAIL", "message" => "Could not update the project's finances"]);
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

finish(true, null, ["projects_id" => $projectId, "crewCopied" => $crewCopied, "paymentsCopied" => $paymentsCopied, "assets" => $assets, "quantities" => $quantityList]);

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
 *     @OA\Parameter(name="copyAssets", in="query", description="1 (default) to return the kit list", required="false", @OA\Schema(type="number")),
 * )
 */
