<?php
require_once __DIR__ . '/common.php';

/* Moves lines to a section, or out of all sections without one */
materialRequire("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS");
$lines = materialIds('projectsLines_id');
materialChange(function ($job) use ($lines) {
    $job->moveLines($lines, materialSection());
});
