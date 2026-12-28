<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:EDIT:ASSOCIATE_UNNASOCIATED_BARCODES_WITH_ASSETS") or !is_numeric($_POST['labelTemplates_id'] ?? null)) die("404");
$DBLIB->where("labelTemplates_id", $_POST['labelTemplates_id']);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("labelTemplates_deleted", 0);
if (!$DBLIB->update("labelTemplates", ["labelTemplates_deleted" => 1], 1) or $DBLIB->count !== 1) finish(false, ["code" => "NOTFOUND", "message" => "Template not found"]);
$bCMS->auditLog("DELETE", "labelTemplates", $_POST['labelTemplates_id'], $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/labels/delete.php",
 *     summary="Delete label template",
 *     description="Delete a label template.
Requires Instance Permission ASSETS:ASSET_BARCODES:EDIT:ASSOCIATE_UNNASOCIATED_BARCODES_WITH_ASSETS
",
 *     operationId="deleteLabelTemplate",
 *     tags={"barcodes"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="labelTemplates_id", in="query", required=true, description="The template", @OA\Schema(type="number")),
 * )
 */
