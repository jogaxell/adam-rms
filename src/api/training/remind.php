<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Training.php';

// Emails people the required training they are missing
if (!$AUTH->instancePermissionCheck("TRAINING:VIEW:USER_PROGRESS_IN_MODULES")) die("404");
$users = array_map('intval', array_filter(is_array($_POST['userids'] ?? null) ? $_POST['userids'] : [], 'is_scalar'));
if (!$users) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose who to remind"]);
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$crew = array_intersect_key(Training::crew($instanceId), array_flip($users));
$modules = Training::modules($instanceId);
$sent = 0;
foreach (Training::progress($modules, $crew) as $userId => $progress) {
    $missing = [];
    foreach ($progress as $moduleId => $state) if ($state['todo']) $missing[] = ["module" => $modules[$moduleId], "progress" => $state];
    if (!$missing) continue;
    usort($missing, fn($a, $b) => [$a['progress']['due'] ?? '9999', $a['module']['modules_name']] <=> [$b['progress']['due'] ?? '9999', $b['module']['modules_name']]);
    if (notify(50, $userId, $instanceId, "Required training at " . $AUTH->data['instance']['instances_name'], false, "api/training/remind-EmailTemplate.twig", ["missing" => $missing])) $sent++;
}
$bCMS->auditLog("REMIND", "modules", json_encode(["users" => array_keys($crew), "sent" => $sent]), $AUTH->data['users_userid']);
finish(true, null, ["sent" => $sent]);

/** @OA\Post(
 *     path="/training/remind.php", 
 *     summary="Remind Of Required Training", 
 *     description="Emails people the required training modules they are missing  
Requires Instance Permission TRAINING:VIEW:USER_PROGRESS_IN_MODULES
", 
 *     operationId="remindTraining", 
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
 *         name="userids[]",
 *         in="query",
 *         description="User IDs",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */
