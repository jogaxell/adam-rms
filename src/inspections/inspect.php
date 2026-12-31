<?php
require_once __DIR__ . '/common.php';

if (!$AUTH->instancePermissionCheck("INSPECTIONS:INSPECT")) die($TWIG->render('404.twig', $PAGEDATA));
$PAGEDATA['pageConfig'] = ["TITLE" => "Inspect", "BREADCRUMB" => false];
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$assetId = (int) ($_GET['asset'] ?? 0);
$templateId = (int) ($_GET['template'] ?? 0);

$asset = $DBLIB->rawQueryOne("SELECT assets.assets_id, assets.assets_tag, assets.assetTypes_id, assetTypes.assetTypes_name FROM assets INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
    WHERE assets.assets_id = ? AND assets.instances_id = ? AND assets.assets_deleted = 0", [$assetId, $instanceId]);
$template = Inspections::templates($instanceId, $templateId)[0] ?? null;
$state = $asset ? (Inspections::status([$assetId])[$assetId][$templateId] ?? null) : null;
if (!$asset or !$template or !$state) die($TWIG->render('404.twig', $PAGEDATA)); // The template isn't used for this unit's type

// The record this one corrects, with its answers put back into the form's values
$prefill = [];
$corrects = isset($_GET['corrects']) ? Inspections::get((int) $_GET['corrects'], $instanceId) : null;
if ($corrects and ((int) $corrects['assets_id'] !== $assetId or (int) $corrects['inspectionTemplates_id'] !== $templateId)) $corrects = null;
if ($corrects) {
    $old = array_column($corrects['answers'], null, 'id');
    foreach ($template['checks'] as $check) {
        $answer = $old[$check['inspectionChecks_id']]['answer'] ?? null;
        if ($answer === null) continue;
        if ($check['inspectionChecks_kind'] === 'yesno') $answer = $answer === "N/A" ? "na" : strtolower($answer);
        elseif (in_array($check['inspectionChecks_kind'], ['choice', 'dropdown'], true)) $answer = (string) array_search($answer, array_column($check['choices'], 'label'), true);
        elseif ($check['inspectionChecks_kind'] === 'reading' and $check['inspectionChecks_unit'] and str_ends_with($answer, " " . $check['inspectionChecks_unit'])) $answer = substr($answer, 0, -strlen($check['inspectionChecks_unit']) - 1);
        if ($answer !== false and $answer !== "") $prefill[$check['inspectionChecks_id']] = $answer;
    }
}
// Opened from a maintenance job's "Inspect now": passing completes the unit there, failing stays on that job
$jobId = (int) ($_GET['job'] ?? 0);
$job = $jobId && $AUTH->instancePermissionCheck("MAINTENANCE_JOBS:VIEW") ? $DBLIB->rawQueryOne("SELECT maintenanceJobs.maintenanceJobs_id FROM maintenanceJobs
    LEFT JOIN maintenanceJobsStatuses ON maintenanceJobsStatuses.maintenanceJobsStatuses_id = maintenanceJobs.maintenanceJobsStatuses_id
    WHERE maintenanceJobs_id = ? AND maintenanceJobs.instances_id = ? AND maintenanceJobs_deleted = 0 AND FIND_IN_SET(?, maintenanceJobs_assets) > 0
    AND (maintenanceJobs.maintenanceJobsStatuses_id IS NULL OR maintenanceJobsStatuses_showJobInMainList = 1)", [$jobId, $instanceId, $assetId]) : null;

foreach ($template['checks'] as &$check) {
    foreach (["min", "max"] as $limit) $check[$limit . "Text"] = $check["inspectionChecks_" . $limit] === null ? null : rtrim(rtrim($check["inspectionChecks_" . $limit], '0'), '.');
}
unset($check);

$PAGEDATA['asset'] = $asset;
$PAGEDATA['template'] = $template;
$PAGEDATA['state'] = $state;
$PAGEDATA['corrects'] = $corrects;
$PAGEDATA['job'] = $job;
$PAGEDATA['prefillJson'] = json_encode((object) $prefill, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$PAGEDATA['filesOn'] = ($CONFIG['FILES_ENABLED'] == "Enabled" and $AUTH->data['instance']['instances_storageEnabled'] == 1);
echo $TWIG->render('inspections/inspect.twig', $PAGEDATA);
