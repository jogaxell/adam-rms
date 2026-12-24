<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_CATEGORIES:EDIT")) die("404");

$array = [];
foreach ($_POST['formData'] as $item) {
    $array[$item['name']] = $item['value'];
}
$array = array_intersect_key($array, array_flip(["assetCategories_id", "assetCategories_name", "assetCategories_fontAwesome", "assetCategoriesGroups_id", "assetCategories_deleted"]));
if (strlen($array['assetCategories_id'] ?? "") < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
if (isset($array['assetCategories_name']) and trim($array['assetCategories_name']) === "") finish(false, ["code" => "PARAM-ERROR", "message" => "The name can't be empty"]);

$instanceId = (int) $AUTH->data['instance']['instances_id'];
// A server admin may change a shared category for every business; anyone else changes it for their own only
$everyBusiness = !empty($_POST['everyBusiness']);
if ($everyBusiness) {
    if (!$AUTH->serverPermissionCheck("ASSETS:EDIT:ANY_ASSET_TYPE")) finish(false, ["code" => "AUTH-ERROR", "message" => "Only server admins can change shared categories"]);
    $DBLIB->where("assetCategories_deleted", 0);
    $DBLIB->where("assetCategories_id", $array['assetCategories_id']);
    $DBLIB->where("(instances_id IS NULL OR instances_id = ?)", [$instanceId]);
    $category = $DBLIB->getOne("assetCategories");
} else $category = SharedLists::find("assetCategories", $instanceId, $array['assetCategories_id']);
if (!$category) finish(false, ["code" => "PARAM-ERROR", "message" => "Category not found"]);
$id = (int) $category['assetCategories_id'];
$shared = $category['instances_id'] === null;
$array['assetCategories_id'] = $id;

if (isset($array['assetCategoriesGroups_id'])) {
    if ($shared and $everyBusiness) { // a shared category stays in a shared group
        $groupId = SharedLists::originalOf("assetCategoriesGroups", $instanceId, (int) $array['assetCategoriesGroups_id']) ?? $array['assetCategoriesGroups_id'];
        $DBLIB->where("instances_id IS NULL");
        $DBLIB->where("assetCategoriesGroups_deleted", 0);
        $DBLIB->where("assetCategoriesGroups_id", $groupId);
        $group = $DBLIB->getOne("assetCategoriesGroups", ["assetCategoriesGroups_id"]);
    } else $group = SharedLists::find("assetCategoriesGroups", $instanceId, $array['assetCategoriesGroups_id']);
    if (!$group) finish(false, ["code" => "PARAM-ERROR", "message" => "Category group not found"]);
    $array['assetCategoriesGroups_id'] = $group['assetCategoriesGroups_id'];
}

if ($shared and !$everyBusiness) {
    if (!empty($array['assetCategories_deleted'])) {
        if (SharedLists::usedBy("assetCategories", $id, $instanceId)) finish(false, ["code" => "IN-USE", "message" => "Asset types still use this category. Move them to another category first."]);
        if (!SharedLists::hide("assetCategories", $id, $instanceId)) finish(false);
    } else SharedLists::copy("assetCategories", $category, $array, $instanceId);
} else {
    // The business's copy of a shared category is the same category to its users, so it is protected the same way
    if (!empty($array['assetCategories_deleted']) and SharedLists::originalOf("assetCategories", $instanceId, $id) !== null and SharedLists::usedBy("assetCategories", $id, $instanceId)) finish(false, ["code" => "IN-USE", "message" => "Asset types still use this category. Move them to another category first."]);
    if (!empty($array['assetCategories_deleted']) and $shared) { // business ones may be deleted while in use, as before
        $DBLIB->where("assetCategories_id", $id);
        $DBLIB->where("assetTypes_deleted", 0);
        if ($DBLIB->getValue("assetTypes", "count(*)") > 0) finish(false, ["code" => "IN-USE", "message" => "Asset types still use this category. Move them to another category first."]);
    }
    $DBLIB->where("assetCategories_id", $id);
    if (!$DBLIB->update("assetCategories", $array)) finish(false);
}

$bCMS->auditLog("EDIT", "assetCategories", json_encode($array), $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/categories/edit.php", 
 *     summary="Edit Asset Category", 
 *     description="Edit a category
", 
 *     operationId="editCategory", 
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
 *         description="The category data",
 *         required="true", 
 *         @OA\Schema(
 *             type="object", 
 *             @OA\Property(
 *                 property="assetCategories_id", 
 *                 type="integer", 
 *                 description="The ID of the category",
 *             ),
 *             @OA\Property(
 *                 property="assetCategories_name", 
 *                 type="string", 
 *                 description="The name of the category",
 *             ),
 *             @OA\Property(
 *                 property="assetCategories_fontAwesome", 
 *                 type="string", 
 *                 description="The font awesome icon for the category",
 *             ),
 *             @OA\Property(
 *                 property="assetCategoriesGroups_id", 
 *                 type="integer", 
 *                 description="The ID of the category group",
 *             ),
 *         ),
 *     ), 
 * )
 */