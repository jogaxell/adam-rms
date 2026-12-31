<?php
require_once __DIR__ . '/common.php';

/* A unit's own interval for a template, or back to the template's (empty months) */
if (!$AUTH->instancePermissionCheck("INSPECTIONS:TEMPLATES:EDIT")) die("404");
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$assetId = (int) ($_POST['assets_id'] ?? 0);
$templateId = (int) ($_POST['inspectionTemplates_id'] ?? 0);
if (!$DBLIB->rawQueryOne("SELECT assets_id FROM assets WHERE assets_id = ? AND instances_id = ? AND assets_deleted = 0", [$assetId, $instanceId])) inspectionFail("Asset not found");
if (!Inspections::templates($instanceId, $templateId)) inspectionFail("Template not found");
$months = trim((string) ($_POST['months'] ?? ''));
$DBLIB->where("inspectionTemplates_id", $templateId);
$DBLIB->where("assets_id", $assetId);
$DBLIB->delete("inspectionIntervals");
if ($months !== '') {
    if (!ctype_digit($months) or (int) $months < 1 or (int) $months > 240) inspectionFail("The interval is 1 to 240 months");
    if (!$DBLIB->insert("inspectionIntervals", ["inspectionTemplates_id" => $templateId, "assets_id" => $assetId, "inspectionIntervals_months" => (int) $months])) finish(false, ["code" => "SAVE-FAIL", "message" => "Could not save"]);
}
$bCMS->auditLog("EDIT-INSPECTION-INTERVAL", "assets", $months === '' ? "template interval" : $months . " months", $AUTH->data['users_userid'], null, null, $assetId);
finish(true);
