<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Training.php';

if (!$AUTH->instancePermissionCheck("TRAINING:CREATE")) die("404");

$input = Training::input(is_array($_POST['formData'] ?? null) ? $_POST['formData'] : [], (int) $AUTH->data['instance']['instances_id'], null);
if (isset($input['error']) or !isset($input['values']['modules_name'])) finish(false, ["code" => "PARAM-ERROR", "message"=> $input['error'] ?? "No data for action"]);
$array = ["modules_deleted" => 0] + $input['values'] + ["modules_type" => Training::ONLINE];
$array['instances_id'] = $AUTH->data['instance']['instances_id'];
$array['modules_id'] = null;
$array['users_userid'] = $AUTH->data['users_userid'];
$insert = $DBLIB->insert("modules", $array);
if (!$insert) finish(false, ["message" => "Could not add the module"]);

// With learning objectives, a first step that tells them
if (!empty($array['modules_learningObjectives'])) $DBLIB->insert("modulesSteps", [
    "modules_id" => $insert,
    "modulesSteps_show" => 1,
    "modulesSteps_name" => "Introduction",
    "modulesSteps_order" => 0,
    "modulesSteps_internalNotes" => "Use this step to introduce the learning objectives and the module, but don't use it to cover any content",
    "modulesSteps_content" => $bCMS->cleanString("Welcome to this module. The learning objectives are:<br/><br/>" . str_replace("\n","<br/>",htmlspecialchars((string)$array['modules_learningObjectives']))),
    "modulesSteps_type" => 1,
    "modulesSteps_locked" => 1
]);

$bCMS->auditLog("INSERT", "modules", json_encode($array), $AUTH->data['users_userid']);
finish(true, null, ["modules_id" => $insert]);

/** @OA\Post(
 *     path="/modules/new.php", 
 *     summary="New Module", 
 *     description="Create a new module  
Requires Instance Permission TRAINING:CREATE
", 
 *     operationId="newModule", 
 *     tags={"modules"}, 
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
 *         response="default", 
 *         description="Error",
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
 *     @OA\Parameter(
 *         name="formData",
 *         in="query",
 *         description="undefined",
 *         required="true", 
 *         @OA\Schema(
 *             type="object", 
 *             @OA\Property(
 *                 property="modules_name", 
 *                 type="string", 
 *                 description="Module Name",
 *             ),
 *             @OA\Property(
 *                 property="modules_description", 
 *                 type="string", 
 *                 description="Module Description",
 *             ),
 *             @OA\Property(
 *                 property="modules_learningObjectives", 
 *                 type="string", 
 *                 description="LOs",
 *             ),
 *             @OA\Property(
 *                 property="modules_show", 
 *                 type="boolean", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="modules_thumbnail", 
 *                 type="number", 
 *                 description="Thumbnail ID",
 *             ),
 *             @OA\Property(
 *                 property="modules_type", 
 *                 type="number", 
 *                 description="undefined",
 *             ),
 *         ),
 *     ), 
 * )
 */