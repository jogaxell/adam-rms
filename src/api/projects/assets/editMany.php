<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectFinance.php';

use Money\Currency;
use Money\Money;
use Money\Currencies\ISOCurrencies;
use Money\Parser\DecimalMoneyParser;

/*
 * Saves the comment, custom price and discount of many assets on one project in one go (fork): the fields in a
 * project's asset list are edited in place and sent here together. Only the fields that are sent change, each needs
 * its own permission (the same ones as setComment.php, setPrice.php and setDiscount.php), and nothing is saved
 * unless every change is valid. The finance cache is adjusted by the difference each change makes, as those do.
 */

$canComment = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMNET_COMMENT");
$canPrice = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:CUSTOM_PRICE");
$canDiscount = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:DISCOUNT");
if (!$canComment and !$canPrice and !$canDiscount) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$changes = isset($_POST['changes']) && is_string($_POST['changes']) ? json_decode($_POST['changes'], true) : null;
if (!is_array($changes) or count($changes) < 1 or !array_is_list($changes)) finish(false, ["code" => "PARAM-ERROR", "message" => "No changes to save"]);
if (count($changes) > 2000) finish(false, ["code" => "PARAM-ERROR", "message" => "Too many changes at once"]);

$currency = $AUTH->data['instance']['instances_config_currency'];
$moneyParser = new DecimalMoneyParser(new ISOCurrencies());
$wanted = []; // assetsAssignments_id => [column => new value]
foreach ($changes as $change) {
    if (!is_array($change) or !isset($change['id']) or !is_numeric($change['id']) or intval($change['id']) < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid asset in changes"]);
    $id = intval($change['id']);
    if (isset($wanted[$id])) finish(false, ["code" => "PARAM-ERROR", "message" => "An asset is in the changes twice"]);
    $set = [];
    if (array_key_exists('comment', $change)) {
        if (!$canComment) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change comments"]);
        if ($change['comment'] !== null and !is_string($change['comment'])) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid comment"]);
        $comment = trim((string) $change['comment']);
        if (mb_strlen($comment) > 500) finish(false, ["code" => "PARAM-ERROR", "message" => "A comment is longer than 500 characters"]);
        $set['assetsAssignments_comment'] = ($comment === '' ? null : $comment);
    }
    if (array_key_exists('customPrice', $change)) {
        if (!$canPrice) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change prices"]);
        $price = trim(str_replace(',', '.', (string) $change['customPrice']));
        if ($price === '') $set['assetsAssignments_customPrice'] = 0; // 0 = no custom price, priced by the project's length
        else {
            if (!preg_match('/^\d{1,9}(\.\d{1,4})?$/', $price)) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid price: " . $bCMS->sanitizeString($price)]);
            try {
                $amount = (int) $moneyParser->parse($price, $currency)->getAmount();
            } catch (Exception $e) {
                finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid price: " . $bCMS->sanitizeString($price)]);
            }
            if ($amount < 0 or $amount > 2147483647) finish(false, ["code" => "PARAM-ERROR", "message" => "Price out of range"]);
            $set['assetsAssignments_customPrice'] = $amount;
        }
    }
    if (array_key_exists('discount', $change)) {
        if (!$canDiscount) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change discounts"]);
        $discount = trim(str_replace(',', '.', (string) $change['discount']));
        if ($discount === '') $discount = '0';
        if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $discount) or floatval($discount) > 100) finish(false, ["code" => "PARAM-ERROR", "message" => "A discount must be between 0 and 100%"]);
        $set['assetsAssignments_discount'] = round(floatval($discount), 2);
    }
    $wanted[$id] = $set;
}

// The assignments, only on this business's projects; all of them on one project
$DBLIB->where("assetsAssignments.assetsAssignments_id", array_keys($wanted), "IN");
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
$DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "LEFT");
$DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "LEFT");
$DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
$assignments = $DBLIB->get("assetsAssignments", null, ["assetsAssignments.assetsAssignments_id", "assetsAssignments.projects_id", "assetsAssignments.assetsAssignments_comment", "assetsAssignments.assetsAssignments_customPrice", "assetsAssignments.assetsAssignments_discount", "assets.assets_dayRate", "assets.assets_weekRate", "assetTypes.assetTypes_dayRate", "assetTypes.assetTypes_weekRate"]);
if (!$assignments or count($assignments) != count($wanted)) finish(false, ["code" => "NOT-FOUND", "message" => "Some of these assets are no longer on the project - reload the page"]);
$projectId = $assignments[0]['projects_id'];
foreach ($assignments as $assignment) {
    if ($assignment['projects_id'] != $projectId) finish(false, ["code" => "PARAM-ERROR", "message" => "Changes must all be on one project"]);
}

$projectFinanceHelper = new projectFinance();
$priceMaths = $projectFinanceHelper->durationMaths($projectId);
// The price data.php works out for an assignment (custom price, or day and week rates over the project's length)
$priceOf = function ($assignment, $customPrice) use ($priceMaths, $currency) {
    if ($customPrice > 0) return new Money($customPrice, new Currency($currency));
    $price = new Money(null, new Currency($currency));
    $price = $price->add((new Money(($assignment['assets_dayRate'] !== null ? $assignment['assets_dayRate'] : $assignment['assetTypes_dayRate']), new Currency($currency)))->multiply($priceMaths['days']));
    return $price->add((new Money(($assignment['assets_weekRate'] !== null ? $assignment['assets_weekRate'] : $assignment['assetTypes_weekRate']), new Currency($currency)))->multiply($priceMaths['weeks']));
};
$discountOf = function (Money $price, $discount) {
    if ($discount > 0) return $price->subtract($price->multiply(1 - ($discount / 100)));
    return null;
};

$DBLIB->startTransaction();
$projectFinanceCacher = new projectFinanceCacher($projectId);
$saved = 0;
foreach ($assignments as $assignment) {
    $update = [];
    foreach ($wanted[$assignment['assetsAssignments_id']] as $column => $value) {
        $current = $assignment[$column];
        $same = ($column == 'assetsAssignments_comment') ? ((string) $current === (string) $value) : (floatval($current) == floatval($value));
        if (!$same) $update[$column] = $value;
    }
    if (count($update) < 1) continue;

    $DBLIB->where("assetsAssignments_id", $assignment['assetsAssignments_id']);
    if (!$DBLIB->update("assetsAssignments", $update)) {
        $DBLIB->rollback();
        finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the changes"]);
    }
    $saved++;

    if (array_key_exists('assetsAssignments_customPrice', $update) or array_key_exists('assetsAssignments_discount', $update)) {
        $newCustomPrice = $update['assetsAssignments_customPrice'] ?? $assignment['assetsAssignments_customPrice'];
        $newDiscount = $update['assetsAssignments_discount'] ?? $assignment['assetsAssignments_discount'];
        $oldPrice = $priceOf($assignment, $assignment['assetsAssignments_customPrice']);
        $newPrice = $priceOf($assignment, $newCustomPrice);
        if (!$oldPrice->equals($newPrice)) {
            $projectFinanceCacher->adjust('projectsFinanceCache_equipmentSubTotal', $oldPrice, true);
            $projectFinanceCacher->adjust('projectsFinanceCache_equipmentSubTotal', $newPrice, false);
        }
        $oldDiscount = $discountOf($oldPrice, $assignment['assetsAssignments_discount']);
        $newDiscountAmount = $discountOf($newPrice, $newDiscount);
        if ($oldDiscount !== null) $projectFinanceCacher->adjust('projectsFinanceCache_equiptmentDiscounts', $oldDiscount, true);
        if ($newDiscountAmount !== null) $projectFinanceCacher->adjust('projectsFinanceCache_equiptmentDiscounts', $newDiscountAmount, false);
    }
    if (array_key_exists('assetsAssignments_comment', $update)) $bCMS->auditLog("EDIT-COMMENT", "assetsAssignments", $update['assetsAssignments_comment'], $AUTH->data['users_userid'], null, $projectId, $assignment['assetsAssignments_id']);
    if (array_key_exists('assetsAssignments_customPrice', $update)) $bCMS->auditLog("EDIT-PRICE", "assetsAssignments", $update['assetsAssignments_customPrice'], $AUTH->data['users_userid'], null, $projectId, $assignment['assetsAssignments_id']);
    if (array_key_exists('assetsAssignments_discount', $update)) $bCMS->auditLog("EDIT-DISCOUNT", "assetsAssignments", $update['assetsAssignments_discount'], $AUTH->data['users_userid'], null, $projectId, $assignment['assetsAssignments_id']);
}
if ($saved > 0 and !$projectFinanceCacher->save()) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-ERROR", "message" => "Could not update the project's totals"]);
}
$DBLIB->commit();
finish(true, null, ["saved" => $saved]);

/** @OA\Post(
 *     path="/projects/assets/editMany.php",
 *     summary="Edit Asset Assignments",
 *     description="Set the comment, custom price and/or discount of several asset assignments on one project at once. Only the fields given for an assignment change; nothing is saved unless every change is valid.
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMNET_COMMENT for comments, PROJECTS:PROJECT_ASSETS:EDIT:CUSTOM_PRICE for prices and PROJECTS:PROJECT_ASSETS:EDIT:DISCOUNT for discounts
",
 *     operationId="editAssetAssignments",
 *     tags={"project_assets"},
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
 *                     type="object",
 *                     @OA\Property(property="saved", type="number", description="How many assignments changed"),
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Parameter(
 *         name="changes",
 *         in="query",
 *         description="JSON array of {id: assetsAssignments_id, comment?: string, customPrice?: decimal string ('' for none), discount?: percentage ('' or 0 for none)}",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
