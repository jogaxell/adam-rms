<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../../common/libs/Booking/ResourcePeriods.php';

/*
 * Sets the job's periods (Aufbau, Show, Abbau ...): periods[] of {id (empty for new), name, start, end}, in order.
 * Periods left out are removed; bookings on them keep their times
 * (one only for that period loses it).
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$project = crewmailProject();
$periods = $_POST['periods'] ?? [];
if (!is_array($periods) or count($periods) > 60) crewmailFail("A job can have up to 60 periods");
$existing = array_column(Crewmail::periods((int) $project['projects_id']), null, 'projectsPeriods_id');
$clean = [];
foreach (array_values($periods) as $rank => $period) {
    if (!is_array($period)) crewmailFail("Periods are not in the right form");
    $name = trim((string) ($period['name'] ?? ''));
    if ($name === '' or mb_strlen($name) > 100) crewmailFail("Every period needs a name of up to 100 characters");
    $start = DateTime::createFromFormat('!Y-m-d H:i', substr(str_replace('T', ' ', (string) ($period['start'] ?? '')), 0, 16));
    $end = DateTime::createFromFormat('!Y-m-d H:i', substr(str_replace('T', ' ', (string) ($period['end'] ?? '')), 0, 16));
    $empty = trim((string) ($period['start'] ?? '')) === '' and trim((string) ($period['end'] ?? '')) === '';
    if (!$empty and (!$start or !$end)) crewmailFail("Give a period both a start and an end, or neither");
    if (!$empty and $end <= $start) crewmailFail("\"" . $name . "\" ends before it starts");
    $id = (string) ($period['id'] ?? '');
    if ($id !== '' and !isset($existing[$id])) crewmailFail("That period isn't on this job");
    $clean[] = ["id" => $id, "row" => ["projectsPeriods_name" => $name, "projectsPeriods_start" => $empty ? null : $start->format('Y-m-d H:i:s'), "projectsPeriods_end" => $empty ? null : $end->format('Y-m-d H:i:s'), "projectsPeriods_rank" => $rank]];
}
$DBLIB->startTransaction();
$kept = [];
foreach ($clean as $period) {
    if ($period['id'] !== '') {
        $DBLIB->where("projectsPeriods_id", $period['id']);
        $ok = $DBLIB->update("projectsPeriods", $period['row']);
        $kept[] = (int) $period['id'];
    } else $ok = $kept[] = $DBLIB->insert("projectsPeriods", $period['row'] + ["projects_id" => $project['projects_id']]);
    if (!$ok) {
        $DBLIB->rollback();
        crewmailFail("Could not save the periods");
    }
}
$gone = array_diff(array_map('intval', array_keys($existing)), $kept);
if ($gone) {
    $DBLIB->rawQuery("UPDATE projectsPeriods SET projectsPeriods_deleted = 1 WHERE projectsPeriods_id IN (" . implode(",", $gone) . ")");
    ResourcePeriods::periodsRemoved($gone);
}
Crewmail::changed((int) $project['projects_id']);
$DBLIB->commit();
$bCMS->auditLog("EDIT-PERIODS", "projects", "Periods: " . implode(", ", array_map(fn($p) => $p['row']['projectsPeriods_name'], $clean)), $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true, null, ["periods" => Crewmail::periods((int) $project['projects_id'])]);

/** @OA\Post(
 *     path="/projects/crewmail/periods.php",
 *     summary="Set a job's periods",
 *     description="Requires Instance Permission PROJECTS:RESOURCES:EDIT",
 *     operationId="crewmailPeriods",
 *     tags={"crewmail"},
 *     @OA\Response(response="200", description="periods"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="periods", in="query", description="Array of {id, name, start, end} (Y-m-d H:i, both empty while unknown), in order", required="false", @OA\Schema(type="array")),
 * )
 */
