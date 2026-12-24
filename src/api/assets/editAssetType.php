<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/JobTotals.php';
use Money\Currencies\ISOCurrencies;
use Money\Parser\DecimalMoneyParser;
if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_TYPES:EDIT")) die("Sorry - you can't access this page");

$array = [];
foreach ($_POST['formData'] as $item) {
    if ($item['value'] == '') $item['value'] = null;
    $array[$item['name']] = $item['value'];
}
if (strlen($array['assetTypes_id']) <1) finish(false, ["code" => "PARAM-ERROR", "message"=> "No data for action"]);
if (mb_strlen($array['assetTypes_name'] ?? '') > 500) finish(false, ["code" => "PARAM-ERROR", "message"=> "Name must be 500 characters or fewer"]);
if (mb_strlen($array['assetTypes_description'] ?? '') > 1000) finish(false, ["code" => "PARAM-ERROR", "message"=> "Description must be 1000 characters or fewer"]);
if (mb_strlen($array['assetTypes_productLink'] ?? '') > 500) finish(false, ["code" => "PARAM-ERROR", "message"=> "Product link must be 500 characters or fewer"]);
$currencies = new ISOCurrencies();
$moneyParser = new DecimalMoneyParser($currencies);
$array['assetTypes_value'] = $moneyParser->parse(($array['assetTypes_value'] ?? "0.00"), $AUTH->data['instance']['instances_config_currency'])->getAmount();
$array['assetTypes_dayRate'] = $moneyParser->parse(($array['assetTypes_dayRate'] ?? '0.00'), $AUTH->data['instance']['instances_config_currency'])->getAmount();
$array['assetTypes_weekRate'] = $moneyParser->parse(($array['assetTypes_weekRate'] ?? '0.00'), $AUTH->data['instance']['instances_config_currency'])->getAmount();
if (array_key_exists('assetTypes_bufferHours', $array)) {
    $array['assetTypes_bufferHours'] = filter_var($array['assetTypes_bufferHours'] ?? 0, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0, "max_range" => 8760]]);
    if ($array['assetTypes_bufferHours'] === false) finish(false, ["code" => "PARAM-ERROR", "message" => "Hours needed after a return must be a whole number from 0 to 8760"]);
}

if (!$AUTH->serverPermissionCheck("ASSETS:EDIT:ANY_ASSET_TYPE")) {
    $DBLIB->where("(instances_id IS NOT NULL)");
    $DBLIB->where("instances_id",$AUTH->data['instance']["instances_id"]);
}
$DBLIB->where("assetTypes_id", $array['assetTypes_id']);
$assetType = $DBLIB->getone("assetTypes", ['assetTypes.instances_id','assetTypes.manufacturers_id','assetTypes.assetCategories_id','assetTypes.assetTypes_mass','assetTypes.assetTypes_value',"assetTypes.assetTypes_dayRate","assetTypes.assetTypes_weekRate"]);
if (!$assetType) finish(false);
//Server admins can edit other businesses' types, so references must belong to the type's own business (or the current one for shared types)
$typeInstanceId = $assetType['instances_id'] ?? $AUTH->data['instance']['instances_id'];
foreach (["manufacturers" => ["manufacturers_id", "Manufacturer not found"], "assetCategories" => ["assetCategories_id", "Category not found"]] as $table => [$column, $message]) {
    if (!isset($array[$column]) or $array[$column] == $assetType[$column]) continue; // Kept as it is
    // The form of a shared type shows the business's copy of a shared row: the shared type keeps the shared row
    if ($assetType['instances_id'] === null and $assetType[$column] !== null and $array[$column] == SharedLists::current($table, (int) $typeInstanceId, [$assetType[$column]])[0]) {
        $array[$column] = $assetType[$column];
        continue;
    }
    $row = SharedLists::find($table, (int) $typeInstanceId, $array[$column]);
    if (!$row) finish(false, ["code" => "PARAM-ERROR", "message" => $message]);
    $array[$column] = $row[$column];
}

$DBLIB->where("assetTypes_id",$array['assetTypes_id']);
$result = $DBLIB->update("assetTypes", array_intersect_key( $array, array_flip( ['assetTypes_name','assetCategories_id','assetTypes_productLink','manufacturers_id','assetTypes_description','assetTypes_definableFields','assetTypes_mass','assetTypes_inserted',"assetTypes_dayRate","assetTypes_weekRate","assetTypes_value","assetTypes_bufferHours"] ) ));
if (!$result) finish(false, ["code" => "UPDATE-FAIL", "message"=> "Could not update asset type"]);
else {
    // Jobs keep the price they were booked at, but weigh and are worth what the type is now
    JobTotals::refresh(...JobTotals::projectsWithType((int) $array['assetTypes_id']));
    finish(true);
}

/** @OA\Post(
 *     path="/assets/editAssetType.php", 
 *     summary="Edit an Asset Type", 
 *     description="Edits an asset type's data  
Requires Instance Permission ASSETS:ASSET_TYPES:EDIT
formData may include assetTypes_bufferHours (whole number of hours, empty is 0) - how long a unit should rest after a return. Only a hint when booking.
", 
 *     operationId="editAssetType", 
 *     tags={"assets"}, 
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
 *                     type="null", 
 *                     description="an empty array",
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
 *         description="The data to update the asset type with",
 *         required="true", 
 *         @OA\Schema(
 *             type="object", 
 *             @OA\Property(
 *                 property="assetTypes_id", 
 *                 type="integer", 
 *                 description="The ID of the asset type to update",
 *             ),
 *             @OA\Property(
 *                 property="assetTypes_name", 
 *                 type="string", 
 *                 description="The name of the asset type",
 *             ),
 *             @OA\Property(
 *                 property="assetCategories_id", 
 *                 type="integer", 
 *                 description="The ID of the asset category",
 *             ),
 *             @OA\Property(
 *                 property="assetTypes_productLink", 
 *                 type="string", 
 *                 description="Link to the website of the asset type",
 *             ),
 *             @OA\Property(
 *                 property="manufacturers_id", 
 *                 type="integer", 
 *                 description="The ID of the manufacturer",
 *             ),
 *             @OA\Property(
 *                 property="assetTypes_description", 
 *                 type="string", 
 *                 description="The description of the asset type",
 *             ),
 *             @OA\Property(
 *                 property="assetTypes_definableFields", 
 *                 type="string", 
 *                 description="A comma-separated list of 10 definable field names",
 *             ),
 *             @OA\Property(
 *                 property="assetTypes_mass", 
 *                 type="number", 
 *                 description="The weight of the asset type",
 *             ),
 *             @OA\Property(
 *                 property="assetTypes_inserted", 
 *                 type="string", 
 *                 description="The date the asset type was inserted",
 *             ),
 *             @OA\Property(
 *                 property="assetTypes_value", 
 *                 type="string", 
 *                 description="The value of the asset type",
 *             ),
 *             @OA\Property(
 *                 property="assetTypes_dayRate", 
 *                 type="number", 
 *                 description="The day rate of the asset type",
 *             ),
 *             @OA\Property(
 *                 property="assetTypes_weekRate", 
 *                 type="number", 
 *                 description="The week rate of the asset type",
 *             ),
 *         ),
 *     ), 
 * )
 */