<?php
require_once __DIR__ . '/common.php';

/* Takes chosen assets off their lines; the lines still book the same number */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
$units = materialIds('assetsAssignments_id');
materialChange(function ($job) use ($units) {
    $job->releaseUnits($units);
});
