<?php
require_once __DIR__ . '/common.php';

/* Undoes a check-in, as long as nobody changed the unit since */
$undo = json_decode((string) ($_POST['undo'] ?? ''), true);
if (!is_array($undo) or !array_key_exists('from', $undo)) warehouseFail("Nothing to undo");
if (!Warehouse::undo($undo, (int) $AUTH->data['instance']['instances_id'], (int) $AUTH->data['users_userid'])) warehouseFail("This can't be undone any more: the asset was changed since.");
finish(true);
