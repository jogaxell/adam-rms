<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Training.php';

if (!$AUTH->instancePermissionCheck("TRAINING:EDIT")) die("404");

$formData = is_array($_POST['formData'] ?? null) ? $_POST['formData'] : [];
$id = 0;
foreach ($formData as $item) if (($item['name'] ?? '') === 'modules_id' and is_scalar($item['value'] ?? null)) $id = (int) $item['value'];
if (!$id) finish(false, ["code" => "PARAM-ERROR", "message"=> "No data for action"]);
$current = Training::modules((int) $AUTH->data['instance']['instances_id'], null, $id)[$id] ?? null;
if (!$current) finish(false);

$input = Training::input($formData, (int) $AUTH->data['instance']['instances_id'], $current);
if (isset($input['error'])) finish(false, ["message" => $input['error']]);
$array = $input['values'];
if (!empty($array['modules_deleted'])) $array = ["modules_deleted" => 1]; //Deleting changes nothing else

$DBLIB->where("modules.modules_deleted", 0);
$DBLIB->where("modules.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("modules.modules_id", $id);
$update = $DBLIB->update("modules", $array,1);
if (!$update) finish(false);

$bCMS->auditLog("UPDATE", "modules", json_encode(["modules_id" => $id] + $array), $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/modules/edit.php", 
 *     summary="Edit Module", 
 *     description="Edit a module  
Requires Instance Permission TRAINING:EDIT
", 
 *     operationId="editModule", 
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
 *                 property="modules_id", 
 *                 type="number", 
 *                 description="Module ID",
 *             ),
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