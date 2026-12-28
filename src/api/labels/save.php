<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/LabelTemplates.php';

/* Creates or changes a label template. A new one can start from a layout and a size instead of a design */
if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:LABEL_TEMPLATES:EDIT")) die("404");
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$fail = fn(string $message) => finish(false, ["code" => "PARAM-ERROR", "message" => $bCMS->sanitizeString($message)]);

$id = is_numeric($_POST['labelTemplates_id'] ?? null) ? (int) $_POST['labelTemplates_id'] : null;
if ($id and !LabelTemplates::one($id, $instanceId)) $fail("Template not found");
$name = trim((string) ($_POST['name'] ?? ''));
if ($name === '' or mb_strlen($name) > 100) $fail("A template needs a name of up to 100 characters");
try {
    if (!$id and isset($_POST['layout'])) {
        $sheet = is_numeric($_POST['sheet'] ?? null) ? (LabelTemplates::SHEETS[(int) $_POST['sheet']] ?? null) : null;
        [$w, $h] = $sheet ? [$sheet[3], $sheet[4]] : [(float) ($_POST['w'] ?? 0), (float) ($_POST['h'] ?? 0)];
        if ($w < 5 or $h < 5 or $w > 1000 or $h > 1000) $fail("Width and height have to be between 5 and 1000 mm");
        $design = LabelTemplates::layout(array_key_exists($_POST['layout'], LabelTemplates::LAYOUTS) ? $_POST['layout'] : "empty", $w, $h, $sheet);
        if (is_numeric($_POST['dpi'] ?? null)) $design['dpi'] = (int) $_POST['dpi'];
    } else $design = json_decode((string) ($_POST['design'] ?? ''), true);
    $design = LabelTemplates::clean($design);
} catch (InvalidArgumentException $error) {
    $fail($error->getMessage());
}
if (LabelTemplates::hasNewImage($design, $instanceId) and $why = LabelTemplates::noImages($AUTH->data['instance'])) $fail($why);
$values = ["labelTemplates_name" => $name, "labelTemplates_design" => json_encode($design, JSON_UNESCAPED_UNICODE)];
if ($id) {
    $DBLIB->where("labelTemplates_id", $id);
    $DBLIB->where("instances_id", $instanceId);
    if (!$DBLIB->update("labelTemplates", $values, 1)) $fail("The template could not be saved");
} else {
    $id = $DBLIB->insert("labelTemplates", $values + ["instances_id" => $instanceId]);
    if (!$id) $fail("The template could not be saved");
}
$bCMS->auditLog("SAVE", "labelTemplates", $name, $AUTH->data['users_userid'], null, null, $id);
finish(true, null, ["labelTemplates_id" => $id]);

/** @OA\Post(
 *     path="/labels/save.php",
 *     summary="Save label template",
 *     description="Create or change a label template.
Requires Instance Permission ASSETS:ASSET_BARCODES:LABEL_TEMPLATES:EDIT
",
 *     operationId="saveLabelTemplate",
 *     tags={"barcodes"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="labelTemplates_id", in="query", description="The template, or none for a new one", @OA\Schema(type="number")),
 *     @OA\Parameter(name="name", in="query", required=true, description="Name", @OA\Schema(type="string")),
 *     @OA\Parameter(name="design", in="query", description="The design as JSON", @OA\Schema(type="string")),
 * )
 */
