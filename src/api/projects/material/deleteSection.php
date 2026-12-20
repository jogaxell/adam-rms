<?php
require_once __DIR__ . '/common.php';

/* Removes a section; what is in it stays on the job */
materialRequire("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS");
if (materialSection() === null) materialFail("Section not found");
materialChange(function ($job) {
    $job->deleteSection(materialSection());
});
