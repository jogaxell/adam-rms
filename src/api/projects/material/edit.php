<?php
require_once __DIR__ . '/common.php';

/* Saves fields typed into the list: "changes" is a JSON list of {"id": line, field: value, ...}. All are saved, or none */
materialRequire("PROJECTS:VIEW");
$changes = is_string($_POST['changes'] ?? null) ? json_decode($_POST['changes'], true) : null;
if (!is_array($changes) or !array_is_list($changes) or !$changes or count($changes) > 2000) materialFail("No changes to save");
$permissions = ["comment" => "PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMNET_COMMENT", "customPrice" => "PROJECTS:PROJECT_ASSETS:EDIT:CUSTOM_PRICE", "discount" => "PROJECTS:PROJECT_ASSETS:EDIT:DISCOUNT",
    "quantity" => "PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN", "bufferHours" => "PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN", "name" => "PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS", "dispatch" => "PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS", "mass" => "PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS"];
$lines = [];
foreach ($changes as $change) {
    if (!is_array($change) or !is_numeric($change['id'] ?? null)) materialFail("Invalid line in changes");
    foreach (array_intersect_key($change, $permissions) as $field => $value) {
        if (!$AUTH->instancePermissionCheck($permissions[$field])) finish(false, ["code" => "AUTH-ERROR", "message" => "You don't have the permission to change this"]);
        $lines[(int) $change['id']][$field] = materialValue($field, $value);
    }
}
materialChange(function ($job) use ($lines) {
    foreach ($lines as $id => $values) {
        if (array_key_exists('quantity', $values)) $job->setQuantity($id, $values['quantity'] ?? 0);
        unset($values['quantity']);
        $job->editLine($id, $values);
    }
    return count($lines);
}, "saved");
