<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/Booking/JobMaterialEditor.php';
require_once __DIR__ . '/../../../common/libs/Booking/Crewmail.php';

/** The job being worked on, if it's this business's */
function crewmailProject(): array
{
    global $DBLIB, $AUTH;
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects_deleted", 0);
    $DBLIB->where("projects_id", $_POST['projects_id'] ?? 0);
    $project = $DBLIB->getOne("projects", ["projects_id", "projects_name", "projects_number"]);
    if (!$project) finish(false, ["code" => "NOT-FOUND", "message" => "Job not found"]);
    return $project;
}
function crewmailFail(string $message): void
{
    finish(false, ["code" => "PARAM-ERROR", "message" => $message]);
}
