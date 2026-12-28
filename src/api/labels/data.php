<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/LabelTemplates.php';

/* What is printed on the labels of these assets, and new codes for labels without an asset */
if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:VIEW")) die("404");
$list = fn($value) => is_string($value) && $value !== '' ? explode(",", $value) : [];
$ids = $list($_POST['ids'] ?? '');
$types = $list($_POST['types'] ?? '');
$blanks = filter_var($_POST['blanks'] ?? 0, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0, "max_range" => 500]]);
if (count($ids) > 5000 or $blanks === false) finish(false, ["code" => "PARAM-ERROR", "message" => "Up to 5000 assets and 500 blank labels at once"]);
$values = LabelTemplates::values($ids, $types, ($_POST['create'] ?? '') === '1', $AUTH->data['instance'], (int) $AUTH->data['users_userid']);
finish(true, null, ["labels" => array_merge($values, LabelTemplates::blanks($blanks, $types, $AUTH->data['instance']))]);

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
 *     @OA\Parameter(name="blanks", in="query", description="How many unused codes to add", @OA\Schema(type="number")),
 * )
 */
