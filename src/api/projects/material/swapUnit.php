<?php
require_once __DIR__ . '/common.php';

/* Replaces a chosen asset with another of the same type */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
if (!is_numeric($_POST['assetsAssignments_id'] ?? null) or !is_numeric($_POST['assets_id'] ?? null)) materialFail("Asset not found");
require_once __DIR__ . '/../../../common/libs/Booking/Warehouse.php';
// The swapped unit's status moves to the other one, so another business's asset needs the right to change that there
$unit = $DBLIB->rawQueryOne("SELECT assets.instances_id FROM assetsAssignments INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id
    WHERE assetsAssignments_id = ? AND assetsAssignments.projects_id = ? AND projects.instances_id = ? AND assetsAssignmentsStatus_id IS NOT NULL",
    [(int) $_POST['assetsAssignments_id'], (int) $_POST['projects_id'], $AUTH->data['instance']['instances_id']]);
if ($unit and !Warehouse::mayHandle((int) $unit['instances_id'])) materialFail(Warehouse::refusal((int) $unit['instances_id']));
materialChange(function ($job) {
    $job->swapUnit((int) $_POST['assetsAssignments_id'], (int) $_POST['assets_id'], materialInCase());
});
