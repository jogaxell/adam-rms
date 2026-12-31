<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!isset($_POST['widgetName'])) finish(false, ["code" => null, "message"=> "Attribute error"]);
$widgetName = $bCMS->sanitizeString($_POST['widgetName']);
$currentWidgets = array_values(array_filter(explode(",", (string) $AUTH->data['users_widgets'])));

// A widget that is a dashboard card goes on or off the dashboard in this business; users_widgets follows it
require_once __DIR__ . '/../../common/libs/bCMS/dashboard.php';
$removed = !in_array($widgetName, $currentWidgets, true);
if ($AUTH->data['instance'] and in_array($widgetName, Dashboard::LEGACY_WIDGETS, true)) {
    $dashboard = new Dashboard($AUTH);
    $removed = !in_array($widgetName, $dashboard->removedWidgets(), true);
    if (!$dashboard->toggle($widgetName)) finish(false, ["code" => null, "message"=> "Update error"]);
}
$currentWidgets = array_values(array_diff($currentWidgets, [$widgetName]));
if ($removed) $currentWidgets[] = $widgetName;
$DBLIB->where ('users_userid', $AUTH->data['users_userid']);
if ($DBLIB->update ('users', ["users_widgets" => implode(",", $currentWidgets)])) finish(true);
else finish(false, ["code" => null, "message"=> "Update error"]);

/**
 *  @OA\Post(
 *      path="/account/widgetToggle.php",
 *      summary="Toggle Widget",
 *      description="Toggle the visibility of a widget on the dashboard",
 *      operationId="widgetToggle",
 *      tags={"account"},
 *      @OA\Response(
 *          response="200",
 *          description="Success",
 *          @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *      ),
 *      @OA\Parameter(
 *          name="widgetName",
 *          in="query",
 *          description="Name of the Widget to toggle",
 *          required="true",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *  )
 */
