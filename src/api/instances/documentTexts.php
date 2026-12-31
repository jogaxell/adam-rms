<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/documentSettings.php';

/*
 * Saves a business's own wording for its invoices, quotes and delivery notes (fork): texts is JSON
 * {documentType: {field: text}}. Only known types and fields are kept, tidied; empty means the default.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
try {
    $encoded = DocumentSettings::texts($AUTH->data['instance'], json_decode((string) ($_POST['texts'] ?? ''), true));
} catch (InvalidArgumentException $e) {
    finish(false, ["code" => "PARAM-ERROR", "message" => $e->getMessage()]);
}
$texts = json_decode($encoded ?? '[]', true);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
if (!$DBLIB->update("instances", ["instances_documentTexts" => $encoded])) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the document texts"]);
$bCMS->auditLog("EDIT-INSTANCE", "instances", json_encode(["instances_documentTexts" => $texts]), $AUTH->data['users_userid'], null, $AUTH->data['instance']['instances_id']);
finish(true, null, ["texts" => $texts]);

/** @OA\Post(
 *     path="/instances/documentTexts.php",
 *     summary="Save Document Texts",
 *     description="Save the business's own texts for invoices, quotes and delivery notes. Empty means the default; a single - means nothing.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT
",
 *     operationId="saveDocumentTexts",
 *     tags={"instances"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="texts", in="query", description="JSON {documentType: {field: text}}", required="true", @OA\Schema(type="string")),
 * )
 */
