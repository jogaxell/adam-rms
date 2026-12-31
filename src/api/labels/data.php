<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/LabelTemplates.php';

/* What is printed on the labels of these assets */
if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:VIEW")) die("404");
$list = fn($value) => is_string($value) && $value !== '' ? explode(",", $value) : [];
$ids = $list($_POST['ids'] ?? '');
$types = $list($_POST['types'] ?? '');
if (count($ids) > 5000) finish(false, ["code" => "PARAM-ERROR", "message" => "Up to 5000 assets at once"]);
$values = LabelTemplates::values($ids, $types, ($_POST['create'] ?? '') === '1', $AUTH->data['instance'], (int) $AUTH->data['users_userid']);
finish(true, null, ["labels" => $values]);

/** @OA\Post(
 *     path="/labels/data.php",
 *     summary="Label data",
 *     description="The fields and codes printed on the labels of these assets.
Requires Instance Permission ASSETS:ASSET_BARCODES:VIEW
",
 *     operationId="labelData",
 *     tags={"barcodes"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="ids", in="query", description="Asset ids, separated by commas", @OA\Schema(type="string")),
 *     @OA\Parameter(name="types", in="query", description="Code types on the label, separated by commas", @OA\Schema(type="string")),
 *     @OA\Parameter(name="create", in="query", description="1 to give assets without a code of a type one", @OA\Schema(type="number")),
 * )
 */
