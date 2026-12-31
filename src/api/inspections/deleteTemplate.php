<?php
require_once __DIR__ . '/common.php';

/* Deletes a template. Its records stay with the units */
if (!$AUTH->instancePermissionCheck("INSPECTIONS:TEMPLATES:EDIT")) die("404");
$templateId = (int) ($_POST['inspectionTemplates_id'] ?? 0);
if (!Inspections::templates((int) $AUTH->data['instance']['instances_id'], $templateId)) inspectionFail("Template not found");
$DBLIB->where("inspectionTemplates_id", $templateId);
if (!$DBLIB->update("inspectionTemplates", ["inspectionTemplates_deleted" => 1])) finish(false, ["code" => "SAVE-FAIL", "message" => "Could not delete"]);
$bCMS->auditLog("DELETE-INSPECTION-TEMPLATE", "inspectionTemplates", (string) $templateId, $AUTH->data['users_userid']);
finish(true);
