<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/* The sections new jobs start with (v2): "sections" is a JSON list of names, in order; empty for none */
if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) die("404");
$names = is_string($_POST['sections'] ?? null) ? json_decode($_POST['sections'], true) : null;
if (!is_array($names) or count($names) > 20) finish(false, ["code" => "PARAM-ERROR", "message" => "Please give up to 20 section names"]);
$sections = [];
foreach ($names as $name) {
    if (!is_string($name) or mb_strlen($name) > 100) finish(false, ["code" => "PARAM-ERROR", "message" => "A section name is up to 100 characters"]);
    if (trim($name) !== '') $sections[] = trim($name);
}
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
if (!$DBLIB->update("instances", ["instances_defaultSections" => $sections ? json_encode($sections) : null], 1)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the sections"]);
$bCMS->auditLog("EDIT", "instances", json_encode(["instances_defaultSections" => $sections]), $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/instances/editDefaultSections.php",
 *     summary="Edit Default Sections",
 *     description="The sections new jobs of the business start with.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT
",
 *     operationId="editDefaultSections",
 *     tags={"instances"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="sections", in="query", description="JSON list of names in order, [] for none", required="true", @OA\Schema(type="string")),
 * )
 */
