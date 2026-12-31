<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Training.php';

// The user starts a module over that has expired or soon will
if (!$AUTH->instancePermissionCheck("TRAINING:VIEW")) die("404");
$id = (int) (is_scalar($_POST['modules_id'] ?? null) ? $_POST['modules_id'] : 0);
$module = $id ? (Training::modules((int) $AUTH->data['instance']['instances_id'], true, $id)[$id] ?? null) : null;
$me = Training::me($AUTH->data);
if (!$module or ($me['positions'] and !Training::offeredTo($module, $me))) finish(false, ["code" => "PARAM-ERROR", "message" => "Module not found"]);
if (!Training::repeat($module, $me)) finish(false, ["message" => "This module does not have to be repeated yet"]);
finish(true);

/** @OA\Post(
 *     path="/training/repeat.php", 
 *     summary="Repeat Module", 
 *     description="Starts a training module over once it has expired or soon will  
Requires Instance Permission TRAINING:VIEW
", 
 *     operationId="repeatModule", 
 *     tags={"training"}, 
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
 *     @OA\Parameter(
 *         name="modules_id",
 *         in="query",
 *         description="Module ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */
