<?php
require_once __DIR__ . '/common.php';

/* Stores the PDF the browser made of a record, as the record's file of type 26 */
if (!$AUTH->instancePermissionCheck("INSPECTIONS:INSPECT") or $CONFIG['FILES_ENABLED'] !== "Enabled" or $AUTH->data['instance']['instances_storageEnabled'] != 1) finish(false);
$recordId = (int) ($_POST['id'] ?? 0);
if (!Inspections::get($recordId, (int) $AUTH->data['instance']['instances_id'])) inspectionFail("Record not found");
if (!isset($_FILES['file']) or $_FILES['file']['error'] !== UPLOAD_ERR_OK or $_FILES['file']['size'] > 10 * 1024 * 1024) inspectionFail("The PDF could not be uploaded");
$header = file_get_contents($_FILES['file']['tmp_name'], false, null, 0, 5);
if ($header !== "%PDF-") inspectionFail("That is not a PDF");

$s3Path = "uploads/INSPECTION_RECORDS";
$filename = "inspection-" . $recordId . "-" . time() . "-" . bin2hex(random_bytes(4));
$storage = FileStorage::configured();
if (!$storage->put($s3Path . "/" . $filename . ".pdf", $_FILES['file']['tmp_name'], "application/pdf")) finish(false, ["code" => "SAVE-FAIL", "message" => "Could not store the file"]);
$id = $DBLIB->insert("s3files", ["s3files_extension" => "pdf", "s3files_path" => $s3Path, "s3files_storage" => $storage->name(), "s3files_meta_size" => $_FILES['file']['size'], "s3files_meta_type" => 26,
    "s3files_meta_subType" => $recordId, "users_userid" => $AUTH->data['users_userid'], "s3files_original_name" => "inspection-record.pdf", "s3files_filename" => $filename,
    "s3files_name" => "Inspection record " . $recordId, "s3files_meta_public" => 0, "instances_id" => $AUTH->data['instance']['instances_id']]);
if (!$id) finish(false, ["code" => "SAVE-FAIL", "message" => "Could not save the file"]);
finish(true, null, ["id" => $id]);

/** @OA\Post(
 *     path="/inspections/uploadPdf.php",
 *     summary="Store the PDF of an inspection record",
 *     description="Requires Instance Permission INSPECTIONS:INSPECT and file storage",
 *     operationId="uploadInspectionPdf",
 *     tags={"inspections"},
 *     @OA\Response(response="200", description="id of the file"),
 *     @OA\Parameter(name="id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="file", in="files", required="true"),
 * )
 */
