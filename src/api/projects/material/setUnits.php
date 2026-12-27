<?php
require_once __DIR__ . '/common.php';

/* Changes which assets are chosen for a line: "release" lists bookings to take off, "choose" assets to put on */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
if (!is_numeric($_POST['projectsLines_id'] ?? null)) materialFail("Line not found");
materialChange(function ($job) {
    if (!empty($_POST['release'])) $job->releaseUnits(materialIds('release'));
    if (!empty($_POST['choose'])) $job->chooseUnits((int) $_POST['projectsLines_id'], materialIds('choose'), materialInCase());
});
