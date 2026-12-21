<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_CATEGORIES:EDIT")) die("404");

$array = [];
foreach ($_POST['formData'] as $item) {
    $array[$item['name']] = $item['value'];
}
$array = array_intersect_key($array, array_flip(["assetCategoriesGroups_id", "assetCategoriesGroups_name", "assetCategoriesGroups_fontAwesome", "assetCategoriesGroups_deleted"]));
if (strlen($array['assetCategoriesGroups_id'] ?? "") < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
if (isset($array['assetCategoriesGroups_name']) and trim($array['assetCategoriesGroups_name']) === "") finish(false, ["code" => "PARAM-ERROR", "message" => "The name can't be empty"]);

$DBLIB->where("assetCategoriesGroups_deleted", 0);
$DBLIB->where("assetCategoriesGroups_id", $array['assetCategoriesGroups_id']);
$group = $DBLIB->getOne("assetCategoriesGroups", ["instances_id"]);
if (!$group) finish(false, ["code" => "PARAM-ERROR", "message" => "Group not found"]);
if ($group['instances_id'] === null) {
    if (!$AUTH->serverPermissionCheck("ASSETS:EDIT:ANY_ASSET_TYPE")) finish(false, ["code" => "AUTH-ERROR", "message" => "Only server admins can change shared groups"]);
} elseif ($group['instances_id'] != $AUTH->data['instance']['instances_id']) finish(false, ["code" => "PARAM-ERROR", "message" => "Group not found"]);

if (!empty($array['assetCategoriesGroups_deleted']) and $group['instances_id'] === null) {
    $DBLIB->join("assetCategories", "assetCategories.assetCategories_id = assetTypes.assetCategories_id");
    $DBLIB->where("assetCategories.assetCategoriesGroups_id", $array['assetCategoriesGroups_id']);
    $DBLIB->where("assetCategories_deleted", 0);
    $DBLIB->where("assetTypes_deleted", 0);
    if ($DBLIB->getValue("assetTypes", "count(*)") > 0) finish(false, ["code" => "IN-USE", "message" => "Asset types still use categories in this group. Move them first."]);
}

$DBLIB->where("assetCategoriesGroups_id", $array['assetCategoriesGroups_id']);
if (!$DBLIB->update("assetCategoriesGroups", $array)) finish(false);

$bCMS->auditLog("EDIT", "assetCategoriesGroups", json_encode($array), $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/categories/groups/edit.php", 
 *     summary="Edit Asset Category Group", 
 *     description="Edit an Asset Category Group (Parent)", 
 *     operationId="editCategoryGroup", 
 *     tags={"categories"}, 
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
 *                 @OA\Property(
 *                     property="response", 
 *                     type="array", 
 *                     description="A null Array",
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
 *                 @OA\Property(
 *                     property="error", 
 *                     type="array", 
 *                     description="An Array containing an error code and a message",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="formData",
 *         in="query",
 *         description="The category group data",
 *         required="true", 
 *         @OA\Schema(
 *             type="object", 
 *             @OA\Property(
 *                 property="assetCategoriesGroups_id", 
 *                 type="integer", 
 *                 description="The ID of the category group",
 *             ),
 *             @OA\Property(
 *                 property="assetCategoriesGroups_name", 
 *                 type="string", 
 *                 description="The new name of the category group",
 *             ),
 *             @OA\Property(
 *                 property="assetCategoriesGroups_fontAwesome", 
 *                 type="string", 
 *                 description="The font awesome icon for the category group",
 *             ),
 *         ),
 *     ), 
 * )
 */
