<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/Warehouse.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN")) die("404");

function warehouseFail(string $message): never
{
    global $bCMS;
    finish(false, ["code" => "PARAM-ERROR", "message" => $bCMS->sanitizeString($message)]);
}

/** The posted assignment ids */
function warehouseUnits(): array
{
    $ids = $_POST['assignments'] ?? [];
    if (!is_array($ids)) $ids = explode(",", (string) $ids);
    $ids = array_filter($ids, fn($id) => is_numeric($id) and (int) $id > 0);
    if (!$ids) warehouseFail("No assets given");
    return array_map('intval', $ids);
}
