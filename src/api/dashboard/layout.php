<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/dashboard.php';

/*
 * The user's own dashboard in the current business (v2): the cards in order, or "reset" for their role's default.
 */
if (!$AUTH->data['instance']) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$dashboard = new Dashboard($AUTH);
if (!empty($_POST['reset'])) finish($dashboard->reset());

$json = $_POST['cards'] ?? null;
$cards = (is_string($json) and strlen($json) <= 50000) ? json_decode($json, true) : null;
if (!is_array($cards)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the cards of the dashboard"]);
finish($dashboard->save($cards));

/** @OA\Post(
 *     path="/dashboard/layout.php",
 *     summary="Save the dashboard layout",
 *     description="Saves the user's own dashboard in the current business, or resets it to their role's default",
 *     operationId="dashboardLayout",
 *     tags={"account"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="cards", in="query", description="JSON array of {key, id, size (s, m or l), hidden, settings} in order; the settings of 'glance' hold its tiles", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="reset", in="query", description="1 to go back to the default instead", required="false", @OA\Schema(type="number")),
 * )
 */
