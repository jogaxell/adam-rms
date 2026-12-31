<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/* Deletes a package. Jobs that booked it keep their lines */
if (!$AUTH->instancePermissionCheck("ASSETS:PACKAGES:EDIT")) die("404");
if (!is_numeric($_POST['packages_id'] ?? null)) finish(false, ["code" => "PARAM-ERROR", "message" => "Package not found"]);
$DBLIB->where("packages_id", (int) $_POST['packages_id']);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("packages_deleted", 0);
$DBLIB->where("(users_userid IS NULL OR users_userid = ?)", [$AUTH->data['users_userid']]);
$package = $DBLIB->getOne("packages", ["packages_id", "packages_name"]);
if (!$package) finish(false, ["code" => "PARAM-ERROR", "message" => "Package not found"]);
$DBLIB->where("packages_id", $package['packages_id']);
if (!$DBLIB->update("packages", ["packages_deleted" => 1])) finish(false, ["code" => "SAVE-FAIL", "message" => "Could not delete the package"]);
$bCMS->auditLog("DELETE-PACKAGE", "packages", $package['packages_name'], $AUTH->data['users_userid'], null, null, $package['packages_id']);
finish(true);
