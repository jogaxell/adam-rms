<?php
require_once __DIR__ . '/../../../apiHeadSecure.php';
require_once __DIR__ . '/../../../../common/libs/Booking/Vacancies.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT:CREW_RECRUITMENT")) die("404");

$array = [];
$array['projectsVacantRoles_visibleToGroups'] = [];
$array['projectsVacantRoles_applicationVisibleToUsers'] = [];
foreach ($_POST['formData'] as $item) {
    if ($item['value'] == '') $item['value'] = null;

    if ($item['name'] == 'projectsVacantRoles_visibleToGroups') array_push($array['projectsVacantRoles_visibleToGroups'],$item['value']);
    else if ($item['name'] == 'projectsVacantRoles_applicationVisibleToUsers') array_push($array['projectsVacantRoles_applicationVisibleToUsers'],$item['value']);
    else $array[$item['name']] = $item['value'];
}

$checkboxes = ['projectsVacantRoles_open','projectsVacantRoles_firstComeFirstServed','projectsVacantRoles_fileUploads','projectsVacantRoles_collectPhone','projectsVacantRoles_privateToPM','projectsVacantRoles_showPublic'];
foreach ($checkboxes as $checkbox) {
    if (isset($array[$checkbox]) and $array[$checkbox] == "on") $array[$checkbox] = 1;
    else $array[$checkbox] = 0;
}

if ($array['projectsVacantRoles_visibleToGroups'] == []){
    $array['projectsVacantRoles_visibleToGroups'] = null;
} else {
    $array['projectsVacantRoles_visibleToGroups'] = implode(",",$array['projectsVacantRoles_visibleToGroups']);
    //Visible to specified groups so can't be public
    $array['projectsVacantRoles_showPublic'] = 0;
} 

if ($array['projectsVacantRoles_applicationVisibleToUsers'] == []) $array['projectsVacantRoles_applicationVisibleToUsers'] = null;
else $array['projectsVacantRoles_applicationVisibleToUsers'] = implode(",",$array['projectsVacantRoles_applicationVisibleToUsers']);

if ($array['projectsVacantRoles_deadline']) $array['projectsVacantRoles_deadline'] = date("Y-m-d H:i:s",strtotime($array['projectsVacantRoles_deadline']));

if (strlen($array['projectsVacantRoles_id']) <1 and $array['projectsVacantRoles_id'] != "NEW") finish(false, ["code" => "PARAM-ERROR", "message"=> "No data for action"]);

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_id", $array['projects_id']);
$project = $DBLIB->getone("projects",["projects_id","projects_manager"]);
if (!$project) finish(false, ["code" => "PARAM-ERROR", "message"=> "No project for action"]);

// Where accepted people are booked: "r12" a crew booking of this job, "p3" one of its periods, "" the earlier crew list
unset($array['projectsResources_id'], $array['projectsPeriods_id'], $array['projectsVacantRoles_slotsFilled']);
if (array_key_exists('bookInto', $array)) {
    $into = (string) $array['bookInto'];
    unset($array['bookInto']);
    $array['projectsResources_id'] = null;
    $array['projectsPeriods_id'] = null;
    if (preg_match('/^r(\d{1,10})$/', $into, $m)) {
        if (!Vacancies::booking((int) $project['projects_id'], $m[1])) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose one of this job's crew bookings"]);
        $array['projectsResources_id'] = (int) $m[1];
    } elseif (preg_match('/^p(\d{1,10})$/', $into, $m)) {
        if (!in_array((int) $m[1], array_map('intval', array_column(Crewmail::periods((int) $project['projects_id']), 'projectsPeriods_id')), true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose one of this job's periods"]);
        $array['projectsPeriods_id'] = (int) $m[1];
    } elseif ($into !== "") finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose where accepted people are booked"]);
}
// With crew applications switched off their settings aren't on the form: an existing vacancy keeps them, a new one gets the form's defaults
if (!Vacancies::applicationsOn($AUTH->data['instance'])) {
    $settings = ['projectsVacantRoles_firstComeFirstServed' => 0, 'projectsVacantRoles_fileUploads' => 1, 'projectsVacantRoles_collectPhone' => 1, 'projectsVacantRoles_privateToPM' => 1];
    if ($array['projectsVacantRoles_id'] == "NEW") $array = array_merge($array, $settings);
    else $array = array_diff_key($array, $settings + ['projectsVacantRoles_applicationVisibleToUsers' => null, 'projectsVacantRoles_questions' => null]);
}

if ($array['projectsVacantRoles_id'] == "NEW") {
    $array['projectsVacantRoles_id'] = null;
    $array['projectsVacantRoles_added'] = date("Y-m-d H:i:s");
    $insert = $DBLIB->insert("projectsVacantRoles", $array);
    if (!$insert) finish(false);
    $bCMS->auditLog("INSERT", "projectsVacantRoles", json_encode($array), $AUTH->data['users_userid']);
    finish(true);
} else {
    unset($array['projects_id']); //Don't allow them to change project for a role
    if ($project['projects_manager'] != $AUTH->data["users_userid"]) {
        // Only the PM can edit these settings
        unset($array['projectsVacantRoles_visibleToGroups']);
        unset($array['projectsVacantRoles_privateToPM']);
    }
 
    $DBLIB->where("projectsVacantRoles_deleted", 0);
    $DBLIB->where("projectsVacantRoles_id",$array['projectsVacantRoles_id']);
    $DBLIB->where("projects_id", $project['projects_id']); //The role must be on the project checked above
    $update = $DBLIB->update("projectsVacantRoles", $array,1);
    if (!$update) finish(false);

    $bCMS->auditLog("UPDATE", "projectsVacantRoles", json_encode($array), $AUTH->data['users_userid']);
    finish(true);
}

/** @OA\Post(
 *     path="/projects/crew/crewRoles/edit.php", 
 *     summary="Edit Vacant Role", 
 *     description="Edit a vacant role  
Requires Instance Permission PROJECTS:PROJECT_CREW:EDIT:CREW_RECRUITMENT
", 
 *     operationId="editVacantRole", 
 *     tags={"recruitment"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="404", 
 *         description="Permission Error",
 *     ), 
 *     @OA\Parameter(
 *         name="formData",
 *         in="query",
 *         description="Form Data",
 *         required="true", 
 *         @OA\Schema(
 *             type="object", 
 *             @OA\Property(
 *                 property="projectsVacantRoles_id", 
 *                 type="number", 
 *                 description="undefined",
 *             ),
 *         ),
 *     ), 
 * )
 */