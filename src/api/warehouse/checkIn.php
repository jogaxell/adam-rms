<?php
require_once __DIR__ . '/common.php';

/* Checks a unit in from whichever job it is out on, by its barcode or tag */
if (!isset($_POST['text']) or !is_numeric($_POST['status'] ?? null)) warehouseFail("Scan a code and choose a status");
$result = Warehouse::checkIn((string) $_POST['text'], (int) $_POST['status'], (int) $AUTH->data['instance']['instances_id'], $AUTH->data['instance_ids'], (int) $AUTH->data['users_userid']);
$result['message'] = $bCMS->sanitizeString($result['message']);
if (isset($result['code'])) $result['code'] = $bCMS->sanitizeString($result['code']);
finish(true, null, $result);

/** @OA\Post(
 *     path="/warehouse/checkIn.php",
 *     summary="Check in an asset",
 *     description="Sets the chosen 'back' status on the job the asset is out on, and clears a missing mark. Nothing changes if it is out on more than one job, or on none.
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN",
 *     operationId="warehouseCheckIn",
 *     tags={"warehouse"},
 *     @OA\Response(response="200", description="outcome (done, already, unknown or problem), message, asset (unregistered: its id when the code is only its tag), project, undo (post it to undo.php) and contents (units on the job that come with it and aren't back)"),
 *     @OA\Parameter(name="text", in="query", description="Barcode or tag", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="status", in="query", description="An asset status whose step is back", required="true", @OA\Schema(type="number")),
 * )
 */
