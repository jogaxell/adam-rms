<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../../common/libs/Booking/MaterialCsv.php';

/* Books the rows of a CSV file ("csv"). "mode" = preview answers with what each row would do, without booking anything.
 * Rows are matched by type id, or else by the exact name of a type; those that can't be matched are listed and left out. */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
$csv = $_POST['csv'] ?? null;
if (!is_string($csv) or strlen($csv) > 500000) materialFail("Please choose a CSV file of up to 500 KB");
$DBLIB->where("projects_id", (int) $_POST['projects_id']);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
if (!$DBLIB->has("projects")) materialFail("Job not found");
$may = [
    "text" => $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS"),
    "comment" => $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMNET_COMMENT"),
    "price" => $AUTH->data['instance']['modules']['finance'] && $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:CUSTOM_PRICE"),
    "discount" => $AUTH->data['instance']['modules']['finance'] && $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:DISCOUNT"),
];
try {
    $rows = MaterialCsv::read($csv, (int) $AUTH->data['instance']['instances_id'], $may);
} catch (BookingException $error) {
    materialFail($error->getMessage());
}
if (($_POST['mode'] ?? '') === 'preview') finish(true, null, ["rows" => $rows]);
$book = array_values(array_filter($rows, fn($row) => $row['problem'] === null));
if (!$book) materialFail("No row of this file can be booked");
materialChange(function ($job) use ($book) {
    global $DBLIB, $AUTH;
    $sections = [];
    foreach ($DBLIB->rawQuery("SELECT projectsSections_id, projectsSections_name FROM projectsSections WHERE projects_id = ? AND projectsSections_deleted = 0 ORDER BY projectsSections_rank DESC", [(int) $_POST['projects_id']]) as $section) {
        $sections[mb_strtolower($section['projectsSections_name'])] = (int) $section['projectsSections_id'];
    }
    $job->bareCases = true; // Their contents are rows of the file
    foreach ($book as $row) {
        $section = null;
        if ($row['section'] !== null) {
            $key = mb_strtolower($row['section']);
            if (!isset($sections[$key]) and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS")) $sections[$key] = $job->saveSection(null, $row['section']);
            $section = $sections[$key] ?? null;
        }
        $price = $row['price'] === null ? null : materialValue("customPrice", $row['price']);
        if ($row['kind'] === "text") $job->addText($row['name'], (float) $row['quantity'], $price ?? 0, (float) ($row['discount'] ?? 0), $row['comment'], null, $section);
        else $job->addType($row['assetTypes_id'], (int) $row['quantity'], $section, null, [], [], $row['comment'], $price, $row['discount'] === null ? null : (float) $row['discount']);
    }
    return ["booked" => count($book)];
}, "imported");
