<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/JobMaterialEditor.php';
require_once __DIR__ . '/../../common/libs/bCMS/documentSettings.php';
require_once __DIR__ . '/../../common/libs/bCMS/documentSample.php';
require_once __DIR__ . '/../../project/documentPrepare.php';

/*
 * The live preview of the document settings (fork): the document definition of a sample job, or of one of the business's
 * jobs, as it would be with the settings as they are in the form. Nothing is saved. type=crewmail answers with its settings.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$type = (string) ($_POST['type'] ?? '');
if ($type !== "crewmail" and !array_key_exists($type, bCMS::PROJECT_DOCUMENT_TYPES)) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown document type"]);
if (!$AUTH->data['instance']['modules']['finance'] and ($type == "invoice" or $type == "quote")) finish(false, ["code" => "PARAM-ERROR", "message" => "Invoices and quotes are switched off"]);
try {
    $changes = DocumentSettings::fromForm($AUTH->data['instance'], $_POST);
} catch (BookingException | InvalidArgumentException $e) {
    finish(false, ["code" => "PARAM-ERROR", "message" => $e->getMessage()]);
}
// The form's values stand in for the stored ones while this request builds the document
$AUTH->data['instance'] = array_merge($AUTH->data['instance'], $changes);
$PAGEDATA['USERDATA']['instance'] = $AUTH->data['instance'];
// The Crewmail is laid out in the browser (crewmail.js), so it only needs its settings and logo
if ($type === "crewmail") finish(true, null, ["settings" => Crewmail::settings($AUTH->data['instance']), "logo" => Crewmail::logoDataUri($AUTH->data['instance'])]);

$jobId = (int) ($_POST['job'] ?? 0);
if ($jobId) {
    if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
    $_GET['id'] = $_POST['id'] = $jobId;
    $PAGEDATA['USE_TWIG_404'] = false;
    require_once __DIR__ . '/../projects/data.php';
} else sampleDocumentData($AUTH->data['instance']);

// Printed as ticked by default, with the settings as they are now
$PAGEDATA['GET'] = ["generate" => true] + array_map(fn() => "on", array_filter($bCMS->projectDocumentDefaults($AUTH->data['instance'])[$type]));
$PAGEDATA['GET'] += ["instancelogo" => null];
prepareProjectDocument($type, 1);

finish(true, null, ["definition" => $TWIG->render('project/pdf/definition.twig', $PAGEDATA)]);

/** @OA\Post(
 *     path="/instances/documentPreview.php",
 *     summary="Preview a document with unsaved settings",
 *     description="Returns the pdfmake document definition (JavaScript). Takes the same fields as documentSettings.php.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:VIEW
",
 *     operationId="documentPreview",
 *     tags={"instances"},
 *     @OA\Response(response="200", description="definition"),
 *     @OA\Parameter(name="type", in="query", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="job", in="query", description="A job's ID; without it a sample job", required="false", @OA\Schema(type="number")),
 * )
 */
