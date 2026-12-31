<?php
require_once __DIR__ . '/common.php';

/* Marks units as missing (missing=1) or found (missing=0) */
try {
    $changed = Warehouse::markMissing(warehouseUnits(), ($_POST['missing'] ?? '1') === '1', (int) $AUTH->data['instance']['instances_id'], (int) $AUTH->data['users_userid']);
} catch (BookingException $error) {
    warehouseFail($error->getMessage());
}
finish(true, null, ["changed" => $changed]);
