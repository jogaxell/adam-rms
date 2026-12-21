<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/Inspections.php';

function inspectionFail(string $message): never
{
    global $bCMS;
    finish(false, ["code" => "PARAM-ERROR", "message" => $bCMS->sanitizeString($message)]);
}
