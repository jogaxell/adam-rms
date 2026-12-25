<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/JobMaterialEditor.php';
require_once __DIR__ . '/../../common/libs/bCMS/documentSettings.php';

/*
 * Saves the document settings page (fork). Only what is sent changes, see DocumentSettings::fromForm()
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
try {
    $changes = DocumentSettings::fromForm($AUTH->data['instance'], $_POST);
} catch (BookingException | InvalidArgumentException $e) {
    finish(false, ["code" => "PARAM-ERROR", "message" => $e->getMessage()]);
}
if ($changes) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    if (!$DBLIB->update("instances", $changes)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the settings"]);
    $bCMS->auditLog("EDIT-INSTANCE", "instances", json_encode($changes), $AUTH->data['users_userid'], null, $AUTH->data['instance']['instances_id']);
}
finish(true);

/** @OA\Post(
 *     path="/instances/documentSettings.php",
 *     summary="Save Document Settings",
 *     description="Business details on documents, look, footers, texts, what is printed by default and the Crewmail. Only what is sent changes.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT
",
 *     operationId="saveDocumentSettings",
 *     tags={"instances"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="business", in="query", description="name, address, email, phone, website", required="false", @OA\Schema(type="object")),
 *     @OA\Parameter(name="details", in="query", description="vatId, taxNumber, managingDirector, register, bankHolder, bankName, iban, bic, taxNote, accent, paymentDays, quoteDays, invoiceNumber", required="false", @OA\Schema(type="object")),
 *     @OA\Parameter(name="terms", in="query", description="invoice, quote", required="false", @OA\Schema(type="object")),
 *     @OA\Parameter(name="texts", in="query", description="JSON {documentType: {field: text}}", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="defaults", in="query", description="JSON {documentType: {option: true|false}}", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewmail", in="query", description="texts, logo", required="false", @OA\Schema(type="object")),
 * )
 */
