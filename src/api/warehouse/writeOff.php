<?php
require_once __DIR__ . '/common.php';

/* Retires a missing unit, optionally adding a line with its replacement value to the job */
if (!$AUTH->instancePermissionCheck("ASSETS:EDIT")) die("404");
$charge = ($_POST['charge'] ?? '0') === '1';
if ($charge and !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS")) warehouseFail("You can't add lines to jobs");
try {
    $line = Warehouse::writeOff(warehouseUnits()[0], $charge, (int) $AUTH->data['instance']['instances_id'], (int) $AUTH->data['users_userid']);
} catch (BookingException $error) {
    warehouseFail($error->getMessage());
}
finish(true, null, ["line" => $line]);
