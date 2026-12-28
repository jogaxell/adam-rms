<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/JobMaterialEditor.php';
require_once __DIR__ . '/../../common/libs/bCMS/jobNumbers.php';
require_once __DIR__ . '/../../common/libs/bCMS/projectStatusHistory.php';

/*
 * Duplicate a project for a repeat job (#949): its details, material list, crew roles and sales items / hires / staff costs are
 * copied, with every date moved by the same amount. What isn't free on the new dates is on the list too, marked as short.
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
$copyResources = (($_POST['copyResources'] ?? '1') == '1') && $AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT");

// Read before the transaction, which has to start with taking the job number (fork)
$manager = $bCMS->userIsInInstance($source['projects_manager'], $AUTH->data['instance']['instances_id']) ? $source['projects_manager'] : $AUTH->data['users_userid'];
$parent = null;
if ($source['projects_parent_project_id']) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects_id", $source['projects_parent_project_id']);
    $parent = $DBLIB->getOne("projects", ["projects_id", "projects_number"]);
}

$DBLIB->startTransaction(); // Rolled back by MysqliDb's shutdown handler if anything below finishes early
$number = JobNumbers::reserve($AUTH->data['instance'], $parent);
$projectId = $DBLIB->insert("projects", [
    "projects_name" => $name,
    "projects_number" => $number,
    "instances_id" => $source['instances_id'],
    "projects_manager" => $manager,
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
ProjectStatusHistory::record($projectId, $source['instances_id'], null, $firstStatus['projectsStatuses_id'] ?? null, $AUTH->data['users_userid'], true);
$bCMS->auditLog("INSERT", "projects", "Duplicated from project " . $source['projects_id'], $AUTH->data['users_userid'], null, $projectId);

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
        $paymentsCopied++;
    }
}

// Crewmail (v2): its text fields always come along; its periods are moved like every other date
foreach ($DBLIB->rawQuery("SELECT projectsCrewmailFields_title, projectsCrewmailFields_body, projectsCrewmailFields_rank FROM projectsCrewmailFields WHERE projects_id = ? AND projectsCrewmailFields_deleted = 0", [$source['projects_id']]) as $field) {
    if (!$DBLIB->insert("projectsCrewmailFields", $field + ["projects_id" => $projectId])) finish(false, ["code" => "CREWMAIL-FAIL", "message" => "Could not copy the Crewmail texts"]);
}
$periodIds = [];
foreach ($DBLIB->rawQuery("SELECT * FROM projectsPeriods WHERE projects_id = ? AND projectsPeriods_deleted = 0", [$source['projects_id']]) as $period) {
    $periodIds[$period['projectsPeriods_id']] = $DBLIB->insert("projectsPeriods", ["projects_id" => $projectId, "projectsPeriods_name" => $period['projectsPeriods_name'],
        "projectsPeriods_start" => $shift($period['projectsPeriods_start']), "projectsPeriods_end" => $shift($period['projectsPeriods_end']), "projectsPeriods_rank" => $period['projectsPeriods_rank']]);
    if (!$periodIds[$period['projectsPeriods_id']]) finish(false, ["code" => "CREWMAIL-FAIL", "message" => "Could not copy the periods"]);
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
    // With the Vehicles module off, hidden vehicle bookings aren't copied
    if (!$AUTH->data['instance']['modules']['vehicles']) $DBLIB->where("projectsResources.resourceTypes_id NOT IN (SELECT resourceTypes_id FROM resourceTypes WHERE resourceTypes_kind = 'vehicle')");
    $DBLIB->orderBy("projectsResources.projectsResources_id", "ASC");
    $resources = $DBLIB->get("projectsResources", null, ["projectsResources.*", "vehicles.vehicles_id AS keptVehicle"]);
    require_once __DIR__ . '/../../common/libs/Booking/ResourcePeriods.php';
    $resourceSlots = ResourcePeriods::slots(array_column($resources, 'projectsResources_id'));
    $resourcePeople = $copyCrewPeople ? $bCMS->resourcePeople(array_column($resources, 'projectsResources_id')) : [];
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
            "projectsResources_priceMethod" => $resource['projectsResources_priceMethod'],
            "projectsResources_rate" => $resource['projectsResources_rate'],
            "projectsResources_km" => $resource['projectsResources_km'],
            "projectsResources_cost" => $resource['projectsResources_cost'],
            "projectsResources_link" => $resource['projectsResources_link'],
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
        $copySlots = array_map(fn($slot) => ["periodId" => $slot['periodId'] ? ($periodIds[$slot['periodId']] ?? null) : null, "start" => $shift($slot['start']), "end" => $shift($slot['end'])], $resourceSlots[$resource['projectsResources_id']] ?? []);
        if (count($copySlots) === 1 and !$copySlots[0]['periodId']) $copySlots = [];
        if (!ResourcePeriods::save((int) $insert, $copySlots)) finish(false, ["code" => "RESOURCE-FAIL", "message" => "Could not copy the resources' periods"]);
        foreach ($resourcePeople[$resource['projectsResources_id']] ?? [] as $person) {
            // Users still in the business, external crew it hasn't deleted
            if ($person['external']) {
                $DBLIB->where("crewExternal_id", $person['crewExternal_id']);
                $DBLIB->where("crewExternal_deleted", 0);
                if ($DBLIB->getValue("crewExternal", "COUNT(*)") < 1) continue;
            } elseif (!$bCMS->userIsInInstance($person['users_userid'], $AUTH->data['instance']['instances_id'])) continue;
            if (!$DBLIB->insert("projectsResourcesPeople", ["projectsResources_id" => $insert, "users_userid" => $person['users_userid'], "crewExternal_id" => $person['crewExternal_id']])) finish(false, ["code" => "RESOURCE-FAIL", "message" => "Could not copy the resources' people"]);
        }
        $resourcesCopied++;
    }
}

JobTotals::refresh($projectId);
$DBLIB->commit();

// The material last and on its own: if the business doesn't allow overbooking and it isn't free, there is still the job to add other material to
$linesCopied = 0;
$short = 0;
$materialError = null;
if ($copyAssets and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN")) {
    try {
        $copied = JobMaterialEditor::run($projectId, fn($job) => $job->copyFrom((int) $source['projects_id']));
        $linesCopied = $copied['result'];
        $short = array_sum($copied['short']);
    } catch (BookingException $error) {
        $materialError = $bCMS->sanitizeString($error->getMessage());
    }
}
finish(true, null, ["projects_id" => $projectId, "projects_number" => $number, "crewCopied" => $crewCopied, "paymentsCopied" => $paymentsCopied, "resourcesCopied" => $resourcesCopied, "linesCopied" => $linesCopied, "short" => $short, "materialError" => $materialError]);

/** @OA\Post(
 *     path="/projects/clone.php",
 *     summary="Duplicate Project",
 *     description="Creates a copy of a project with every date moved so it starts at newStart. Copies crew roles (and the people with copyCrewPeople=1) and sales items, hires and staff costs (copyPayments). Copies the material list (copyAssets). Answers with the new job and how much of it is short.
Requires Instance Permission PROJECTS:CREATE
",
 *     operationId="cloneProject",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success: projects_id, crewCopied, paymentsCopied, resourcesCopied, linesCopied, short (units that are not free), materialError"),
 *     @OA\Parameter(name="projects_id", in="query", description="The project to duplicate", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projects_name", in="query", description="Name of the new project (default: Copy of ...)", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="newStart", in="query", description="New start (delivery start, or use start) - all dates move by the same amount", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="copyCrew", in="query", description="1 (default) to copy crew roles", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="copyCrewPeople", in="query", description="1 to also keep the people in those roles", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="copyPayments", in="query", description="1 (default) to copy sales items, hires and staff costs", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="copyResources", in="query", description="1 (default) to copy resources (needs PROJECTS:RESOURCES:EDIT), moved like the dates", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="copyAssets", in="query", description="1 (default) to copy the material list", required="false", @OA\Schema(type="number")),
 * )
 */
