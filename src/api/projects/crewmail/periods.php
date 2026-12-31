<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../../common/libs/Booking/ResourcePeriods.php';
require_once __DIR__ . '/../../../common/libs/Booking/JobTotals.php';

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
// Periods are part of the job: a new time has to be within its dates. One stored earlier can stay as it is
$dates = ResourcePeriods::jobSpan($DBLIB->rawQueryOne("SELECT projects_dates_use_start, projects_dates_use_end, projects_dates_deliver_start, projects_dates_deliver_end FROM projects WHERE projects_id = ?", [$project['projects_id']]));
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
    if (!$empty and $dates['start'] and $dates['end']) {
        [$from, $to] = [$start->format('Y-m-d H:i'), $end->format('Y-m-d H:i')];
        $asBefore = $id !== '' and substr((string) $existing[$id]['projectsPeriods_start'], 0, 16) === $from and substr((string) $existing[$id]['projectsPeriods_end'], 0, 16) === $to;
        if (!$asBefore and ($from < substr($dates['start'], 0, 16) or $to > substr($dates['end'], 0, 16))) {
            crewmailFail("\"" . $name . "\" is outside the job's dates (" . DateFormat::dateTime($dates['start'], true) . " - " . DateFormat::dateTime($dates['end'], true) . ")");
        }
    }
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
// Crew and vehicles booked for a period follow its new times, also a main or sub-job's
$followed = ResourcePeriods::periodsMoved($existing, array_column(Crewmail::periods((int) $project['projects_id']), null, 'projectsPeriods_id'));
if ($followed) JobTotals::refresh(...$followed);
foreach (array_unique([(int) $project['projects_id'], ...$followed]) as $job) Crewmail::changed($job);
$DBLIB->commit();
$bCMS->auditLog("EDIT-PERIODS", "projects", "Periods: " . implode(", ", array_map(fn($p) => $p['row']['projectsPeriods_name'], $clean)), $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true, null, ["periods" => Crewmail::periods((int) $project['projects_id']), "bookingsMoved" => (bool) $followed]);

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
