<?php
require_once __DIR__ . '/common.php';

/* Removes a sub-hire that isn't out */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
if (!is_numeric($_POST['projectsSubHires_id'] ?? null)) materialFail("Sub-hire not found");
materialChange(fn($job) => $job->removeSubHire((int) $_POST['projectsSubHires_id']));
