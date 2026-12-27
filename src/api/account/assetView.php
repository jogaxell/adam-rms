<?php
require_once __DIR__ . '/../apiHeadSecure.php';

$view = $_POST['view'] ?? null;
if (!in_array($view, ["grid", "list"], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose grid or list"]);
$DBLIB->where("users_userid", $AUTH->data['users_userid']);
if ($DBLIB->update("users", ["users_assetView" => $view], 1)) finish(true);
else finish(false, ["code" => null, "message" => "Update error"]);

/** @OA\Post(
 *     path="/account/assetView.php",
 *     summary="Asset list view",
 *     description="Set whether the current user's asset list shows cards or a table",
 *     operationId="setAssetView",
 *     tags={"account"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="view", in="query", description="grid or list", required="true", @OA\Schema(type="string")),
 * )
 */
