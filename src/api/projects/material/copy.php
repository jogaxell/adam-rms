<?php
require_once __DIR__ . '/common.php';

/* Copies the material list of another job of this business ("from") onto this one */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
$DBLIB->where("projects_id", $_POST['from'] ?? 0);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
if (!$DBLIB->has("projects")) materialFail("Job not found");
materialChange(fn($job) => $job->copyFrom((int) $_POST['from']), "copied");
