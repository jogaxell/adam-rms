<?php
/* The job number format as submitted by the business settings (fork), for its preview and for saving it. */
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/jobNumbers.php';

function submittedJobNumberFormat(): array
{
    global $AUTH;
    foreach (["format", "reset", "subJobs", "next"] as $field) if (isset($_POST[$field]) and !is_string($_POST[$field])) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid " . $field]);
    $format = trim($_POST['format'] ?? "");
    $reset = $_POST['reset'] ?? "never";
    $subJobs = $_POST['subJobs'] ?? "own";
    if (!isset(JobNumbers::RESETS[$reset])) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown counter restart"]);
    if (!isset(JobNumbers::SUBJOBS[$subJobs])) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown sub-job numbering"]);
    if ($format !== "" and $error = JobNumbers::formatError($format, $reset)) finish(false, ["code" => "PARAM-ERROR", "message" => $error]);
    $next = trim($_POST['next'] ?? "");
    if ($next !== "" and (!ctype_digit($next) or strlen($next) > 9 or (int) $next < 1)) finish(false, ["code" => "PARAM-ERROR", "message" => "The next counter value has to be a whole number from 1"]);
    return [
        "settings" => ["instances_id" => $AUTH->data['instance']['instances_id'], "instances_jobNumberFormat" => $format !== "" ? $format : null, "instances_jobNumberReset" => $reset, "instances_jobNumberSubJobs" => $subJobs],
        "next" => $next !== "" ? (int) $next : null,
    ];
}
