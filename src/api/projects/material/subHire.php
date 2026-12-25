<?php
require_once __DIR__ . '/common.php';

/* Sub-hires units for a line, or changes a sub-hire (projectsSubHires_id). The cost is only taken from people who may see costs */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
if (!is_numeric($_POST['projectsLines_id'] ?? null)) materialFail("Line not found");
$subHireId = is_numeric($_POST['projectsSubHires_id'] ?? null) ? (int) $_POST['projectsSubHires_id'] : null;
$quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1, "max_range" => 100000]]);
if ($quantity === false) materialFail("Sub-hire a whole number of units");
$supplier = is_numeric($_POST['clients_id'] ?? null) && $_POST['clients_id'] > 0 ? (int) $_POST['clients_id'] : null;
$values = ["quantity" => $quantity, "clients_id" => $supplier, "comment" => mb_substr((string) ($_POST['comment'] ?? ''), 0, 2000)];
// The dialog doesn't ask for these any more. Only what is sent changes, so what was entered before stays
foreach (["reference", "pickup", "return"] as $field) if (isset($_POST[$field])) $values[$field] = $_POST[$field];
if ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_COSTS:VIEW")) {
    $values['cost'] = (int) (materialValue("customPrice", $_POST['cost'] ?? '') ?? 0);
} elseif ($subHireId) {
    $existing = $DBLIB->rawQueryOne("SELECT projectsSubHires_cost FROM projectsSubHires WHERE projectsSubHires_id = ? AND projects_id = ?", [$subHireId, (int) $_POST['projects_id']]);
    $values['cost'] = (int) ($existing['projectsSubHires_cost'] ?? 0);
}
materialChange(fn($job) => $job->saveSubHire($subHireId, (int) $_POST['projectsLines_id'], $values), "projectsSubHires_id");

/** @OA\Post(
 *     path="/projects/material/subHire.php",
 *     summary="Sub-hire for a line",
 *     description="Covers units of a line from a supplier. The client still pays the line's price. Requires Instance Permission PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN; the cost needs PROJECTS:PROJECT_COSTS:VIEW",
 *     operationId="subHire",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="projectsSubHires_id, short, othersShort"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsLines_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsSubHires_id", in="query", description="To change one", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="quantity", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="clients_id", in="query", description="The supplier", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="reference", in="query", description="The supplier's reference. Kept as it is when not sent, as are pickup and return", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="pickup", in="query", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="return", in="query", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="cost", in="query", description="For the whole sub-hire", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="comment", in="query", required="false", @OA\Schema(type="string")),
 * )
 */
