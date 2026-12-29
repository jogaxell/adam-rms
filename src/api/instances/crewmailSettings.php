<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/JobMaterialEditor.php';
require_once __DIR__ . '/../../common/libs/Booking/Crewmail.php';

/*
 * Saves how the business's Crewmail looks (v2): texts[key] (empty means the default), logo (the id of an image
 * uploaded as a Crewmail logo, file type 28; empty for the business logo) and, if sent, accent (#RRGGBB or empty),
 * the accent colour of all the business's documents.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$texts = $_POST['texts'] ?? [];
if (!is_array($texts)) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid texts"]);
$showLogo = isset($_POST['showLogo']) ? in_array($_POST['showLogo'], ['1', 'true'], true) : Crewmail::settings($AUTH->data['instance'])['showLogo'];
try {
    if (isset($_POST['accent'])) $accent = DocumentSettings::encode($AUTH->data['instance'], ["accent" => $_POST['accent']]);
    Crewmail::saveSettings((int) $AUTH->data['instance']['instances_id'], $texts, $showLogo);
    if (isset($_POST['accent'])) {
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->update("instances", ["instances_documentSettings" => $accent]);
    }
} catch (BookingException | InvalidArgumentException $e) {
    finish(false, ["code" => "PARAM-ERROR", "message" => $e->getMessage()]);
}
$instance = $DBLIB->rawQueryOne("SELECT instances_crewmailSettings, instances_documentSettings FROM instances WHERE instances_id = ?", [$AUTH->data['instance']['instances_id']]);
$bCMS->auditLog("EDIT-INSTANCE", "instances", json_encode(["instances_crewmailSettings" => $instance['instances_crewmailSettings']]), $AUTH->data['users_userid'], null, $AUTH->data['instance']['instances_id']);
finish(true, null, ["settings" => Crewmail::settings($instance)]);

/** @OA\Post(
 *     path="/instances/crewmailSettings.php",
 *     summary="Save the Crewmail's look",
 *     description="Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT",
 *     operationId="saveCrewmailSettings",
 *     tags={"instances"},
 *     @OA\Response(response="200", description="settings"),
 *     @OA\Parameter(name="texts", in="query", description="Array of key => text", required="false", @OA\Schema(type="array")),
 *     @OA\Parameter(name="accent", in="query", description="#RRGGBB", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="logo", in="query", description="File id of an uploaded Crewmail logo (type 28), empty for the business logo", required="false", @OA\Schema(type="number")),
 * )
 */
