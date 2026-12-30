<?php
require_once __DIR__ . '/jobCommon.php';

/* Takes back what pen.php set, as long as nobody changed it since. Units it chose go off the job again */
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$undo = json_decode((string) ($_POST['undo'] ?? ''), true);
$back = ($_POST['mode'] ?? '') === 'checkin';
$permission = jobPermission($back);
if (!$AUTH->instancePermissionCheck($permission)) die("404");
if (!is_array($undo) or !is_numeric($undo['projects_id'] ?? null)) jobFail("Nothing to undo");
$_POST['projects_id'] = $undo['projects_id'];
$project = jobProject();
$done = $failed = 0;
foreach (array_slice((array) ($undo['units'] ?? []), 0, 1000) as $unit) {
    if (!is_array($unit) or !array_key_exists('from', $unit) or !is_numeric($unit['to'] ?? null) or ($unit['from'] !== null and !is_numeric($unit['from'])) or !is_array($unit['inside'] ?? [])) continue;
    // Marking a unit missing again is for those who check in
    if (!$AUTH->instancePermissionCheck(jobPermission(true))) {
        $unit['missing'] = null;
        foreach ($unit['inside'] ?? [] as $key => $inside) if (is_array($inside)) $unit['inside'][$key]['missing'] = null;
    }
    if (Warehouse::undo($unit, $instanceId, (int) $AUTH->data['users_userid'], "set by hand undone", $permission)) {
        $done++;
        scanRelease($unit, (int) $project['projects_id']);
    }
    else $failed++;
}
$fields = ["prepared", "out", "back"];
foreach (array_slice((array) ($undo['subHires'] ?? []), 0, 1000) as $subHire) {
    if (!is_array($subHire) or !is_numeric($subHire['projectsSubHires_id'] ?? null)) continue;
    $row = $DBLIB->rawQueryOne("SELECT projectsSubHires_quantity FROM projectsSubHires WHERE projectsSubHires_id = ? AND projects_id = ? AND projectsSubHires_deleted = 0", [(int) $subHire['projectsSubHires_id'], $project['projects_id']]);
    if (!$row) continue;
    $values = [];
    foreach ($fields as $field) {
        $from = $subHire['from'][$field] ?? null;
        if (!is_int($from) or $from < 0 or $from > $row['projectsSubHires_quantity'] or !is_int($subHire['to'][$field] ?? null)) continue 2;
        $values["projectsSubHires_" . $field] = $from;
    }
    $DBLIB->where("projectsSubHires_id", (int) $subHire['projectsSubHires_id']);
    foreach ($fields as $field) $DBLIB->where("projectsSubHires_" . $field, $subHire['to'][$field]);
    if ($DBLIB->update("projectsSubHires", $values, 1) and $DBLIB->count === 1) {
        $done++;
        $bCMS->auditLog("SUB-HIRE-STEPS", "projectsSubHires", json_encode($values), $AUTH->data['users_userid'], null, $project['projects_id'], (int) $subHire['projectsSubHires_id']);
    } else $failed++;
}
if (!$done) jobFail("It was changed again since, so nothing was undone.", "CONFLICT");
finish(true, null, ["failed" => $failed]);

/** @OA\Post(
 *     path="/warehouse/penUndo.php",
 *     summary="Undo setting units by hand",
 *     description="Requires the same permission as pen.php",
 *     operationId="warehousePenUndo",
 *     tags={"warehouse"},
 *     @OA\Response(response="200", description="failed: how many were changed again since and stay as they are"),
 *     @OA\Parameter(name="undo", in="query", description="The undo field of pen.php's response, as JSON", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="mode", in="query", description="checkin when the status set was a back one", required="false", @OA\Schema(type="string")),
 * )
 */
