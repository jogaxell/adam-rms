<?php
require_once __DIR__ . '/common.php';

/* Replaces a chosen asset with another of the same type */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
if (!is_numeric($_POST['assetsAssignments_id'] ?? null) or !is_numeric($_POST['assets_id'] ?? null)) materialFail("Asset not found");
materialChange(function ($job) {
    $job->swapUnit((int) $_POST['assetsAssignments_id'], (int) $_POST['assets_id']);
});
