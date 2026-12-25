<?php
require_once __DIR__ . '/common.php';

/* Creates or changes a template with its checks and asset types. Records keep the checks as they were */
if (!$AUTH->instancePermissionCheck("INSPECTIONS:TEMPLATES:EDIT")) die("404");
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$templateId = is_numeric($_POST['inspectionTemplates_id'] ?? null) ? (int) $_POST['inspectionTemplates_id'] : null;
if ($templateId and !Inspections::templates($instanceId, $templateId)) inspectionFail("Template not found");
$name = trim((string) ($_POST['name'] ?? ''));
if ($name === '' or mb_strlen($name) > 200) inspectionFail("A template needs a name of up to 200 characters");
$interval = trim((string) ($_POST['intervalMonths'] ?? ''));
if ($interval !== '' and (!ctype_digit($interval) or (int) $interval < 1 or (int) $interval > 240)) inspectionFail("The interval is 1 to 240 months, or empty for none");
$effect = ($_POST['dueEffect'] ?? 'warn') === 'block' ? 'block' : 'warn';
$checks = json_decode((string) ($_POST['checks'] ?? '[]'), true);
$types = json_decode((string) ($_POST['types'] ?? '[]'), true);
if (!is_array($checks) or count($checks) > 100 or !is_array($types) or count($types) > 2000) inspectionFail("Invalid checks or types");

$cleanChecks = [];
foreach ($checks as $check) {
    $label = trim((string) ($check['label'] ?? ''));
    $kind = $check['kind'] ?? '';
    if ($label === '' or mb_strlen($label) > 300) inspectionFail("Each check needs a text of up to 300 characters");
    if (!in_array($kind, Inspections::KINDS, true)) inspectionFail("Unknown kind of check: " . $label);
    $row = ["inspectionChecks_label" => $label, "inspectionChecks_kind" => $kind, "inspectionChecks_unit" => null, "inspectionChecks_min" => null, "inspectionChecks_max" => null, "inspectionChecks_choices" => null,
        "inspectionChecks_allowNa" => (int) ($kind === 'yesno' and filter_var($check['allowNa'] ?? false, FILTER_VALIDATE_BOOLEAN))];
    if ($kind === 'reading') {
        $row["inspectionChecks_unit"] = mb_substr(trim((string) ($check['unit'] ?? '')), 0, 20) ?: null;
        foreach (["min", "max"] as $limit) {
            $value = str_replace(',', '.', trim((string) ($check[$limit] ?? '')));
            if ($value === '') continue;
            if (!is_numeric($value)) inspectionFail("Invalid " . $limit . " for " . $label);
            $row["inspectionChecks_" . $limit] = $value;
        }
        if ($row["inspectionChecks_min"] !== null and $row["inspectionChecks_max"] !== null and (float) $row["inspectionChecks_min"] > (float) $row["inspectionChecks_max"]) inspectionFail("Min is above max for " . $label);
    }
    if ($kind === 'choice' or $kind === 'dropdown') {
        $choices = [];
        foreach ((array) ($check['choices'] ?? []) as $choice) {
            $text = trim((string) ($choice['label'] ?? ''));
            if ($text === '') continue;
            $choices[] = ["label" => mb_substr($text, 0, 100), "pass" => (bool) ($choice['pass'] ?? true)];
        }
        if ($kind === 'choice' and count($choices) < 2) inspectionFail("A choice needs at least two options: " . $label);
        if (!$choices) inspectionFail("A dropdown needs at least one option: " . $label);
        if (count($choices) > 500) inspectionFail("Up to 500 options: " . $label);
        if (!array_filter(array_column($choices, 'pass'))) inspectionFail("At least one option has to pass: " . $label);
        $row["inspectionChecks_choices"] = json_encode($choices, JSON_UNESCAPED_UNICODE);
    }
    $cleanChecks[] = $row;
}
$typeIds = array_values(array_unique(array_map('intval', $types)));
if ($typeIds) {
    $known = $DBLIB->rawQuery("SELECT assetTypes_id FROM assetTypes WHERE assetTypes_deleted = 0 AND (instances_id IS NULL OR instances_id = ?) AND assetTypes_id IN (" . implode(",", $typeIds) . ")", [$instanceId]);
    if (count($known) !== count($typeIds)) inspectionFail("An asset type wasn't found");
}

$values = ["inspectionTemplates_name" => $name, "inspectionTemplates_description" => trim((string) ($_POST['description'] ?? '')) ?: null,
    "inspectionTemplates_intervalMonths" => $interval === '' ? null : (int) $interval, "inspectionTemplates_dueEffect" => $effect];
$DBLIB->startTransaction();
if ($templateId) {
    $DBLIB->where("inspectionTemplates_id", $templateId);
    $saved = $DBLIB->update("inspectionTemplates", $values);
} else {
    $saved = $templateId = $DBLIB->insert("inspectionTemplates", $values + ["instances_id" => $instanceId]);
}
$DBLIB->where("inspectionTemplates_id", $templateId);
$DBLIB->update("inspectionChecks", ["inspectionChecks_deleted" => 1]);
foreach ($cleanChecks as $rank => $row) $saved = $saved && $DBLIB->insert("inspectionChecks", $row + ["inspectionTemplates_id" => $templateId, "inspectionChecks_rank" => $rank]);
$DBLIB->where("inspectionTemplates_id", $templateId);
$DBLIB->delete("inspectionTemplatesTypes");
foreach ($typeIds as $typeId) $saved = $saved && $DBLIB->insert("inspectionTemplatesTypes", ["inspectionTemplates_id" => $templateId, "assetTypes_id" => $typeId]) !== false;
if (!$saved) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-FAIL", "message" => "Could not save the template"]);
}
$DBLIB->commit();
$bCMS->auditLog("EDIT-INSPECTION-TEMPLATE", "inspectionTemplates", $name, $AUTH->data['users_userid']);
finish(true, null, ["inspectionTemplates_id" => (int) $templateId]);
