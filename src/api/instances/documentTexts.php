<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/*
 * Saves a business's own wording for its invoices, quotes and delivery notes (fork): texts is JSON
 * {documentType: {field: text}}. Only known types and fields are kept, tidied; empty means the default.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$submitted = json_decode((string) ($_POST['texts'] ?? ''), true);
if (!is_array($submitted)) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid document texts"]);
foreach ($submitted as $type => $fields) {
    if (!array_key_exists($type, bCMS::PROJECT_DOCUMENT_TYPES) or !is_array($fields)) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown document type"]);
    foreach ($fields as $field => $value) {
        if (!array_key_exists($field, bCMS::PROJECT_DOCUMENT_TEXTS) or !(is_string($value) or $value === null)) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown document text"]);
        if (is_string($value) and mb_strlen(trim($value)) > bCMS::PROJECT_DOCUMENT_TEXTS[$field][4]) finish(false, ["code" => "PARAM-ERROR", "message" => bCMS::PROJECT_DOCUMENT_TYPES[$type] . ": " . bCMS::PROJECT_DOCUMENT_TEXTS[$field][1] . " can be up to " . bCMS::PROJECT_DOCUMENT_TEXTS[$field][4] . " characters"]);
    }
}
// Types that weren't sent keep what they had
$current = $bCMS->projectDocumentTexts($AUTH->data['instance'], true);
foreach ($submitted as $type => $fields) $current[$type] = $fields;
$texts = $bCMS->projectDocumentTexts(["instances_documentTexts" => json_encode($current)], true);
$texts = array_filter($texts);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
if (!$DBLIB->update("instances", ["instances_documentTexts" => count($texts) ? json_encode($texts) : null])) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the document texts"]);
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
