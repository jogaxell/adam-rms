<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/Booking/JobTotals.php';
require_once __DIR__ . '/people.common.php';
require_once __DIR__ . '/../../../common/libs/Booking/Crewmail.php';
require_once __DIR__ . '/../../../common/libs/Booking/Vacancies.php';
require_once __DIR__ . '/../../../common/libs/Booking/ResourcePeriods.php';
use Money\Currencies\ISOCurrencies;
use Money\Parser\DecimalMoneyParser;

/*
 * Books a resource on a project, or changes one when projectsResources_id is given (fork): a type from the business's
 * presets, its own start and end, and - depending on the type's kind - people, a vehicle or a place. A person or
 * vehicle that's booked elsewhere at an overlapping time is still saved; the clashes come back as "conflicts".
 *
 * Crew (fork): a role from the business's crew roles, a number of people and a day rate (from the role unless one is
 * given), priced at day rate x number x the days it spans, in the project's staff total. people[] are the people
 * filling it, up to the number: user ids ("12" or "u12") or external crew ("e5"); users_userid still works for one
 * person.
 *
 * Driver (fork): booking a vehicle (new, not cancelled) with bookDriver=1 also books a driver - a crew booking for one
 * person in the vehicle's driver role, at the same times and place, with nobody assigned yet - if the vehicle has a
 * driver role and the business a crew resource type. Its id comes back as driverResourceId, or why not as driverSkipped.
 *
 * Periods (v2): crew and vehicles can be booked for the job's periods, one or several (periods, ids in a list or
 * separated by commas; projectsPeriods_id still works for one). For one, its times are used unless a start and end are
 * given. For several - they needn't follow each other - the booking is there in each, starts with the first and ends
 * with the last, and is charged for the days they cover. "" clears them.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$instanceId = $AUTH->data['instance']['instances_id'];

$DBLIB->where("projects.instances_id", $instanceId);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id'] ?? 0);
$project = $DBLIB->getOne("projects", ["projects_id"]);
if (!$project) finish(false, ["code" => "NOT-FOUND", "message" => "Project not found"]);

$existing = null;
if (isset($_POST['projectsResources_id']) and $_POST['projectsResources_id'] !== '') {
    $DBLIB->where("projectsResources_id", $_POST['projectsResources_id']);
    $DBLIB->where("projects_id", $project['projects_id']);
    $DBLIB->where("projectsResources_deleted", 0);
    $existing = $DBLIB->getOne("projectsResources");
    if (!$existing) finish(false, ["code" => "NOT-FOUND", "message" => "Resource not found"]);
}

// The type: one of this business's. A deleted type can stay on a resource that already has it, but not be chosen anew
$DBLIB->where("instances_id", $instanceId);
$DBLIB->where("resourceTypes_id", $_POST['resourceTypes_id'] ?? 0);
$type = $DBLIB->getOne("resourceTypes", ["resourceTypes_id", "resourceTypes_name", "resourceTypes_kind", "resourceTypes_deleted", "resourceTypes_priceMethod", "resourceTypes_rate"]);
if (!$type or ($type['resourceTypes_deleted'] and (!$existing or $existing['resourceTypes_id'] != $type['resourceTypes_id']))) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose a resource type"]);

// Vehicles module off: no vehicle is booked, and a stored vehicle booking stays as it is
if (!$AUTH->data['instance']['modules']['vehicles']) {
    $wasVehicle = false;
    if ($existing) {
        $DBLIB->where("resourceTypes_id", $existing['resourceTypes_id']);
        $wasVehicle = $DBLIB->getValue("resourceTypes", "resourceTypes_kind") === 'vehicle';
    }
    if ($wasVehicle or $type['resourceTypes_kind'] === 'vehicle') finish(false, ["code" => "MODULE-OFF", "message" => "Vehicles are switched off"]);
}

$parseDate = function ($value) {
    $value = trim((string) $value);
    if ($value === '') return null;
    foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i', 'Y-m-d\TH:i:s'] as $format) {
        $date = DateTime::createFromFormat('!' . $format, $value);
        if ($date and $date->format($format) === $value) return $date->format('Y-m-d H:i:s');
    }
    return null;
};
$slots = [];
if (in_array($type['resourceTypes_kind'], ['crew', 'vehicle'], true)) {
    $chosen = array_key_exists('periods', $_POST) ? $_POST['periods'] : ($_POST['projectsPeriods_id'] ?? '');
    if (!is_array($chosen)) $chosen = explode(",", (string) $chosen);
    $chosen = array_values(array_filter($chosen, fn($value) => is_scalar($value) and trim((string) $value) !== ''));
    if (count($chosen) > 60) finish(false, ["code" => "PARAM-ERROR", "message" => "A booking can cover up to 60 periods"]);
    $slots = ResourcePeriods::choose((int) $project['projects_id'], $chosen, $existing ? (ResourcePeriods::slots([$existing['projectsResources_id']])[$existing['projectsResources_id']] ?? []) : []);
    if ($slots === null) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose periods of this job"]);
}
if (count($slots) > 1) {
    foreach ($slots as $slot) {
        if (!$slot['start']) finish(false, ["code" => "PARAM-ERROR", "message" => "Give the period \"" . $slot['name'] . "\" its times first"]);
    }
    $start = min(array_column($slots, 'start'));
    $end = max(array_column($slots, 'end'));
} else {
    $start = $parseDate($_POST['projectsResources_start'] ?? '') ?? ($slots[0]['start'] ?? null);
    $end = $parseDate($_POST['projectsResources_end'] ?? '') ?? ($slots[0]['end'] ?? null);
}
if (!$start or !$end) finish(false, ["code" => "PARAM-ERROR", "message" => "Please give a start and an end"]);
// One period: the booking's own times are its time in it
if (count($slots) === 1) $slots[0] = ["start" => $start, "end" => $end] + $slots[0];
if ($end <= $start) finish(false, ["code" => "PARAM-ERROR", "message" => "The end must be after the start"]);
if (strtotime($end) - strtotime($start) > 366 * 86400) finish(false, ["code" => "PARAM-ERROR", "message" => "A resource can be booked for a year at most"]);

$title = trim((string) ($_POST['projectsResources_title'] ?? ''));
if (mb_strlen($title) > 200) finish(false, ["code" => "PARAM-ERROR", "message" => "The title can be up to 200 characters"]);
$notes = trim((string) ($_POST['projectsResources_notes'] ?? ''));
if (mb_strlen($notes) > 2000) finish(false, ["code" => "PARAM-ERROR", "message" => "The notes can be up to 2000 characters"]);
// A meeting link or a contact (v2); a form without the field keeps it
$link = trim((string) ($_POST['projectsResources_link'] ?? ($existing['projectsResources_link'] ?? '')));
if (mb_strlen($link) > 500) finish(false, ["code" => "PARAM-ERROR", "message" => "The link or contact can be up to 500 characters"]);
$status = (string) ($_POST['projectsResources_status'] ?? 'planned');
if (!in_array($status, ['planned', 'confirmed', 'cancelled'], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose a status"]);

// What it's linked to, by the type's kind. Each must be this business's; the others are cleared
$people = [];
$vehicleId = null;
$locationId = null;
$roleId = null;
$quantity = 1;
$dayRate = null;
$currencyCode = $AUTH->data['instance']['instances_config_currency'];
if ($type['resourceTypes_kind'] === 'crew') {
    $quantity = trim((string) ($_POST['projectsResources_quantity'] ?? '1'));
    if ($quantity === '') $quantity = '1';
    if (!preg_match('/^\d{1,3}$/', $quantity) or (int) $quantity < 1 or (int) $quantity > 999) finish(false, ["code" => "PARAM-ERROR", "message" => "The number of people must be between 1 and 999"]);
    $quantity = (int) $quantity;

    // The role: one of this business's. A deleted role can stay on a booking that already has it
    if (isset($_POST['crewRoles_id']) and $_POST['crewRoles_id'] !== '') {
        $DBLIB->where("instances_id", $instanceId);
        $DBLIB->where("crewRoles_id", $_POST['crewRoles_id']);
        $role = $DBLIB->getOne("crewRoles", ["crewRoles_id", "crewRoles_dayRate", "crewRoles_deleted"]);
        if (!$role or ($role['crewRoles_deleted'] and (!$existing or $existing['crewRoles_id'] != $role['crewRoles_id']))) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose one of this business's crew roles"]);
        $roleId = (int) $role['crewRoles_id'];
    }

    // The day rate: as given, with or without a role. Empty: the role's. Not sent: the one it was booked at while the role stays or goes, else the role's.
    // It stays on the booking, so a later change of the role's rate doesn't touch it
    $rate = trim(str_replace(',', '.', (string) ($_POST['projectsResources_dayRate'] ?? '')));
    if ($rate !== '') {
        if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $rate)) finish(false, ["code" => "PARAM-ERROR", "message" => "The day rate must be an amount, e.g. 250 or 249.50"]);
        $dayRate = (int) (new DecimalMoneyParser(new ISOCurrencies()))->parse($rate, $currencyCode)->getAmount();
    } elseif (!isset($_POST['projectsResources_dayRate']) and $existing and $existing['projectsResources_dayRate'] !== null and (!$roleId or $existing['crewRoles_id'] == $roleId)) $dayRate = (int) $existing['projectsResources_dayRate'];
    elseif ($roleId) $dayRate = (int) $role['crewRoles_dayRate'];

    // people (a list, or ids separated by commas; empty clears), else users_userid (one person, as before), else
    // a booking keeps the people it has
    if (array_key_exists('people', $_POST)) $peopleInput = $_POST['people'];
    elseif (array_key_exists('users_userid', $_POST)) $peopleInput = $_POST['users_userid'] === '' ? [] : [$_POST['users_userid']];
    elseif ($existing) $peopleInput = resourcePeopleKept($existing['projectsResources_id'], $instanceId);
    else $peopleInput = [];
    $checkedPeople = resourcePeopleInput($peopleInput, $quantity, $instanceId);
    if (isset($checkedPeople['error'])) finish(false, ["code" => "PARAM-ERROR", "message" => $checkedPeople['error']]);
    $people = $checkedPeople['people'];
} elseif ($type['resourceTypes_kind'] === 'vehicle') {
    if (isset($_POST['vehicles_id']) and $_POST['vehicles_id'] !== '') {
        $DBLIB->where("instances_id", $instanceId);
        $DBLIB->where("vehicles_deleted", 0);
        $DBLIB->where("vehicles_id", $_POST['vehicles_id']);
        $vehicle = $DBLIB->getOne("vehicles", ["vehicles_id", "vehicles_name", "crewRoles_id", "vehicles_pricePerKm"]);
        if (!$vehicle) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose one of this business's vehicles"]);
        $vehicleId = (int) $vehicle['vehicles_id'];
    }
}
if (isset($_POST['locations_id']) and $_POST['locations_id'] !== '') {
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("locations_id", $_POST['locations_id']);
    $location = $DBLIB->getOne("locations", ["locations_id"]);
    if (!$location) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose one of this business's locations"]);
    $locationId = (int) $location['locations_id'];
}

// Price (v2), for anything but crew: as given, else what it was booked at while the type stays, else the type's
$priceMethod = null;
$rate = null;
$km = null;
if ($type['resourceTypes_kind'] !== 'crew') {
    $kept = ($existing and $existing['resourceTypes_id'] == $type['resourceTypes_id']) ? $existing : null;
    // Without the Finance module there are no prices to see or change
    $given = $AUTH->data['instance']['modules']['finance'] ? $_POST : [];
    $priceMethod = trim((string) ($given['projectsResources_priceMethod'] ?? ''));
    if ($priceMethod === '') $priceMethod = $kept ? ($kept['projectsResources_priceMethod'] ?? 'none') : $type['resourceTypes_priceMethod'];
    if (!array_key_exists($priceMethod, projectFinance::PRICE_METHODS)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose how it is priced"]);
    if ($priceMethod === 'km' and $type['resourceTypes_kind'] !== 'vehicle') finish(false, ["code" => "PARAM-ERROR", "message" => "Only vehicles are priced per km"]);
    $rateInput = trim(str_replace(',', '.', (string) ($given['projectsResources_rate'] ?? '')));
    if ($priceMethod !== 'none') {
        if ($rateInput !== '') {
            if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $rateInput)) finish(false, ["code" => "PARAM-ERROR", "message" => "The rate must be an amount, e.g. 40 or 0.85"]);
            $rate = (int) (new DecimalMoneyParser(new ISOCurrencies()))->parse($rateInput, $currencyCode)->getAmount();
        } elseif ($kept and $kept['projectsResources_priceMethod'] === $priceMethod and $kept['projectsResources_rate'] !== null and $kept['vehicles_id'] == $vehicleId) $rate = (int) $kept['projectsResources_rate'];
        elseif ($priceMethod === 'km' and $vehicleId and (int) $vehicle['vehicles_pricePerKm'] > 0) $rate = (int) $vehicle['vehicles_pricePerKm'];
        elseif ($type['resourceTypes_priceMethod'] === $priceMethod and $type['resourceTypes_rate'] !== null) $rate = (int) $type['resourceTypes_rate'];
        else finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the rate"]);
    }
    if ($priceMethod === 'km') {
        $kmInput = array_key_exists('projectsResources_km', $given) ? trim(str_replace(',', '.', (string) $given['projectsResources_km'])) : (string) ($kept['projectsResources_km'] ?? '');
        if ($kmInput !== '') {
            if (!preg_match('/^\d{1,6}(\.\d)?$/', $kmInput)) finish(false, ["code" => "PARAM-ERROR", "message" => "The distance must be in km, with at most one decimal"]);
            $km = $kmInput;
        }
    }
}

// What it costs the business (internal): only from people who may see costs, others leave it as it is
$cost = $existing['projectsResources_cost'] ?? null;
if (isset($_POST['projectsResources_cost']) and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_COSTS:VIEW")) {
    $costInput = trim(str_replace(',', '.', (string) $_POST['projectsResources_cost']));
    if ($costInput !== '' and !preg_match('/^\d{1,9}(\.\d{1,2})?$/', $costInput)) finish(false, ["code" => "PARAM-ERROR", "message" => "The cost must be an amount, e.g. 250 or 249.50"]);
    $cost = $costInput === '' ? null : (int) (new DecimalMoneyParser(new ISOCurrencies()))->parse($costInput, $currencyCode)->getAmount();
}

$data = [
    "projectsResources_cost" => $cost,
    "resourceTypes_id" => $type['resourceTypes_id'],
    "projectsResources_priceMethod" => $priceMethod,
    "projectsResources_rate" => $rate,
    "projectsResources_km" => $km,
    "projectsResources_title" => $title === '' ? null : $title,
    "projectsResources_start" => $start,
    "projectsResources_end" => $end,
    "users_userid" => null, // People are in projectsResourcesPeople
    "crewRoles_id" => $roleId,
    "projectsResources_quantity" => $quantity,
    "projectsResources_dayRate" => $dayRate,
    "vehicles_id" => $vehicleId,
    "locations_id" => $locationId,
    "projectsResources_notes" => $notes === '' ? null : $notes,
    "projectsResources_link" => ($link === '' or $type['resourceTypes_kind'] === 'crew') ? null : $link,
    "projectsResources_status" => $status,
];
$DBLIB->startTransaction();
if ($existing) {
    $DBLIB->where("projectsResources_id", $existing['projectsResources_id']);
    if (!$DBLIB->update("projectsResources", $data)) {
        $DBLIB->rollback();
        finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the resource"]);
    }
    $id = $existing['projectsResources_id'];
} else {
    $data['projects_id'] = $project['projects_id'];
    $data['instances_id'] = $instanceId;
    $data['projectsResources_createdBy'] = $AUTH->data['users_userid'];
    $id = $DBLIB->insert("projectsResources", $data);
    if (!$id) {
        $DBLIB->rollback();
        finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the resource"]);
    }
}
if (!ResourcePeriods::save((int) $id, $slots)) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the periods"]);
}
if (!resourcePeopleSave($id, $people)) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the people"]);
}
// The vehicle's driver (fork): a vacant crew booking in its driver role, at the same times
$driver = null;
$driverSkipped = null;
if (!$existing and $vehicleId and $status !== 'cancelled' and ($_POST['bookDriver'] ?? '') == '1') {
    $driverRole = null;
    if ($vehicle['crewRoles_id']) {
        $DBLIB->where("instances_id", $instanceId);
        $DBLIB->where("crewRoles_deleted", 0);
        $DBLIB->where("crewRoles_id", $vehicle['crewRoles_id']);
        $driverRole = $DBLIB->getOne("crewRoles", ["crewRoles_id", "crewRoles_dayRate"]);
    }
    $crewType = array_values(array_filter($bCMS->resourceTypes($instanceId), fn($t) => $t['resourceTypes_kind'] === 'crew'))[0] ?? null;
    if (!$driverRole) $driverSkipped = "The vehicle has no driver role - set one in its settings";
    elseif (!$crewType) $driverSkipped = "The business has no crew resource type to book a driver with";
    else {
        $driver = [
            "projects_id" => $project['projects_id'],
            "instances_id" => $instanceId,
            "resourceTypes_id" => $crewType['resourceTypes_id'],
            "projectsResources_title" => "Driver: " . $vehicle['vehicles_name'],
            "projectsResources_start" => $start,
            "projectsResources_end" => $end,
            "users_userid" => null,
            "crewRoles_id" => (int) $driverRole['crewRoles_id'],
            "projectsResources_quantity" => 1,
            "projectsResources_dayRate" => (int) $driverRole['crewRoles_dayRate'],
            "vehicles_id" => null,
            "locations_id" => $locationId,
            "projectsResources_notes" => null,
            "projectsResources_status" => $status,
            "projectsResources_createdBy" => $AUTH->data['users_userid'],
        ];
        $driver['projectsResources_id'] = $DBLIB->insert("projectsResources", $driver);
        if (!$driver['projectsResources_id'] or !ResourcePeriods::save((int) $driver['projectsResources_id'], $slots)) {
            $DBLIB->rollback();
            finish(false, ["code" => "SAVE-ERROR", "message" => "Could not book the driver"]);
        }
    }
}
JobTotals::refresh((int) $project['projects_id']);
if (in_array($type['resourceTypes_kind'], ['crew', 'vehicle'], true)) Crewmail::changed((int) $project['projects_id']);
Vacancies::release((int) $project['projects_id']);
$DBLIB->commit();
$bCMS->auditLog($existing ? "EDIT-RESOURCE" : "ADD-RESOURCE", "projectsResources", ($existing ? "Changed " : "Added ") . ($title !== '' ? $title : $type['resourceTypes_name']) . ": " . DateFormat::dateTime(strtotime($start), true, false, true) . " - " . DateFormat::dateTime(strtotime($end), true, false, true), $AUTH->data['users_userid'], null, $project['projects_id'], $id);

$times = $slots ?: [["start" => $start, "end" => $end]];
$conflicts = $status === 'cancelled' ? [] : $bCMS->resourceConflicts($instanceId, $people, $vehicleId, $times, $id);
if ($driver) $bCMS->auditLog("ADD-RESOURCE", "projectsResources", "Added " . $driver['projectsResources_title'] . ": " . DateFormat::dateTime(strtotime($start), true, false, true) . " - " . DateFormat::dateTime(strtotime($end), true, false, true), $AUTH->data['users_userid'], null, $project['projects_id'], $driver['projectsResources_id']);
finish(true, null, ["projectsResources_id" => (int) $id, "conflicts" => $conflicts, "price" => projectFinance::resourcePrice($data + ["slots" => $slots], $currencyCode)->getAmount(), "driverResourceId" => $driver ? (int) $driver['projectsResources_id'] : null, "driverSkipped" => $driverSkipped]);

/** @OA\Post(
 *     path="/projects/resources/save.php",
 *     summary="Save Project Resource",
 *     description="Book a resource on a project, or change one when projectsResources_id is given. Returns any other bookings of the same person or vehicle that overlap.
Requires Instance Permission PROJECTS:RESOURCES:EDIT
",
 *     operationId="saveProjectResource",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="projects_id", in="query", description="Project ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsResources_id", in="query", description="Resource to change", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="resourceTypes_id", in="query", description="Resource type", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="periods", in="query", description="The job's periods it is booked for, for crew and vehicles: ids, as a list or separated by commas", required="false", @OA\Schema(type="array", @OA\Items(type="number"))),
 *     @OA\Parameter(name="projectsPeriods_id", in="query", description="One period (periods takes several)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsResources_start", in="query", description="Start, Y-m-d H:i; the period's when empty", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsResources_end", in="query", description="End, Y-m-d H:i", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsResources_title", in="query", description="Title", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="users_userid", in="query", description="One person (crew types); people[] takes several", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="people", in="query", description="The people filling a crew booking, up to its number: user ids (12 or u12) or external crew (e5)", required="false", @OA\Schema(type="array", @OA\Items(type="number"))),
 *     @OA\Parameter(name="crewRoles_id", in="query", description="Crew role (crew types)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="bookDriver", in="query", description="1: when booking a vehicle, also book a vacant driver in its driver role", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsResources_quantity", in="query", description="Number of people (crew types)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsResources_dayRate", in="query", description="Price per person per day (crew types), instead of the role's; empty: the role's, or no price without one; not sent: as booked", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsResources_priceMethod", in="query", description="Not for crew: none, flat, hour, day or km (vehicles); empty: as booked, else the type's", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsResources_cost", in="query", description="What the whole booking costs the business; needs PROJECTS:PROJECT_COSTS:VIEW, empty for none", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsResources_rate", in="query", description="Amount for the price method; empty: as booked, else the vehicle's per km price or the type's", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsResources_km", in="query", description="Distance, when priced per km", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="vehicles_id", in="query", description="Vehicle (vehicle types)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="locations_id", in="query", description="Location", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsResources_link", in="query", description="Not for crew: a meeting link or contact", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsResources_notes", in="query", description="Notes", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsResources_status", in="query", description="planned, confirmed or cancelled", required="false", @OA\Schema(type="string")),
 * )
 */
