<?php
require_once __DIR__ . '/common.php';

/*
 * Stores a Crewmail the browser made as the next numbered version in the job's files (file type 27). The browser
 * makes the PDF from data.php, so what is stored is what was previewed.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if ($CONFIG['FILES_ENABLED'] !== "Enabled") crewmailFail("File uploads are turned off on this server, so the Crewmail can only be downloaded");
$project = crewmailProject();
if (!isset($_FILES['file']) or !is_string($_FILES['file']['tmp_name'] ?? null) or $_FILES['file']['error'] !== UPLOAD_ERR_OK or !is_uploaded_file($_FILES['file']['tmp_name']) or $_FILES['file']['size'] > 20 * 1024 * 1024) crewmailFail("The PDF could not be uploaded");
if (file_get_contents($_FILES['file']['tmp_name'], false, null, 0, 5) !== "%PDF-") crewmailFail("That is not a PDF");

$instanceId = (int) $AUTH->data['instance']['instances_id'];
$storageCapacity = $DBLIB->rawQueryOne("SELECT instances_storageLimit FROM instances WHERE instances_id = ?", [$instanceId])['instances_storageLimit'] ?? 0;
if ($storageCapacity > 0 and $storageCapacity < $bCMS->s3StorageUsed($instanceId) + $_FILES['file']['size']) crewmailFail("The business's storage is full");

$version = 1 + (int) $DBLIB->rawQueryOne("SELECT COUNT(*) AS versions FROM s3files WHERE s3files_meta_type = 27 AND s3files_meta_subType = ? AND instances_id = ?", [$project['projects_id'], $instanceId])['versions'];
$fileName = Crewmail::fileName((string) $AUTH->data['instance']['instances_name'], (string) ($project['projects_number'] ?: $project['projects_id']), $project['projects_name']);
$path = "uploads/CREWMAIL";
$stored = time() . "-" . random_int(1000000000, 9999999999);
$storage = FileStorage::configured();
if (!$storage->put($path . "/" . $stored . ".pdf", $_FILES['file']['tmp_name'], "application/pdf")) crewmailFail("Could not store the file");
$id = $DBLIB->insert("s3files", ["s3files_extension" => "pdf", "s3files_path" => $path, "s3files_storage" => $storage->name(), "s3files_meta_size" => $_FILES['file']['size'],
    "s3files_meta_type" => 27, "s3files_meta_subType" => $project['projects_id'], "users_userid" => $AUTH->data['users_userid'], "s3files_original_name" => $fileName,
    "s3files_filename" => $stored, "s3files_name" => pathinfo($fileName, PATHINFO_FILENAME) . " v" . $version, "s3files_meta_public" => 0, "instances_id" => $instanceId]);
if (!$id) crewmailFail("Could not save the file");
$bCMS->auditLog("CREWMAIL", "projects", "Crewmail v" . $version, $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true, null, ["id" => $id, "version" => $version, "name" => $fileName]);

/** @OA\Post(
 *     path="/projects/crewmail/save.php",
 *     summary="Store a Crewmail version",
 *     description="Requires Instance Permission PROJECTS:RESOURCES:EDIT and file uploads",
 *     operationId="crewmailSave",
 *     tags={"crewmail"},
 *     @OA\Response(response="200", description="id, version, name"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="file", in="files", required="true"),
 * )
 */
