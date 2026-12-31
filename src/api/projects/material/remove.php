<?php
require_once __DIR__ . '/common.php';

/* Removes lines with their assets and what comes with them */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
$lines = materialIds('projectsLines_id');
materialChange(function ($job) use ($lines) {
    $job->removeLines($lines);
});
