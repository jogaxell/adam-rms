<?php
require_once __DIR__ . '/common.php';

/* Copies some sections of another job of this business ("from", "sections[]"; 0 = its lines in no section) onto this one */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
materialRequire("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS");
materialRequire("PROJECTS:VIEW");
$DBLIB->where("projects_id", (int) ($_POST['from'] ?? 0));
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
if (!$DBLIB->has("projects")) materialFail("Job not found");
$sections = array_values(array_unique(array_map('intval', array_filter((array) ($_POST['sections'] ?? []), 'is_numeric'))));
if (!$sections or count($sections) > 200) materialFail("Please choose what to copy");
materialChange(fn($job) => $job->copyFrom((int) $_POST['from'], $sections), "copied");
