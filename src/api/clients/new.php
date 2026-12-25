<?php
require_once __DIR__ . '/../apiHeadSecure.php';

require_once __DIR__ . '/../../common/libs/Clients.php';

$input = Clients::input($_POST);
if (!$AUTH->instancePermissionCheck("CLIENTS:CREATE") or !isset($input['clients_name'])) die("404");

[$fields, $error] = Clients::read($input);
if ($error) finish(false, ["code" => "PARAM-ERROR", "message" => $error]);

$client = $DBLIB->insert("clients", $fields + ["instances_id" => $AUTH->data['instance']['instances_id']]);
if (!$client) finish(false, ["code" => "CREATE-CLIENT-FAIL", "message"=> "Could not create new client"]);

$bCMS->auditLog("INSERT", "clients",null, $AUTH->data['users_userid'],null, $client);
finish(true, null, ["clients_id" => $client]);

/** @OA\Post(
 *     path="/clients/new.php", 
 *     summary="Create Client", 
 *     description="Create a client  
Requires Instance Permission CLIENTS:CREATE", 
 *     operationId="createClient", 
 *     tags={"clients"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="400", 
 *         description="Error",
 *     ), 
 *     @OA\Response(
 *         response="default", 
 *         description="Error",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *                 @OA\Property(
 *                     property="error", 
 *                     type="array", 
 *                     description="An Array containing an error code and a message",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="clients_name",
 *         in="query",
 *         description="The name of the client",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="clients_address",
 *         in="query",
 *         description="Address",
 *         @OA\Schema(type="string"),
 *     ),
 *     @OA\Parameter(
 *         name="clients_website",
 *         in="query",
 *         description="Website",
 *         @OA\Schema(type="string"),
 *     ),
 *     @OA\Parameter(
 *         name="clients_email",
 *         in="query",
 *         description="Email address",
 *         @OA\Schema(type="string"),
 *     ),
 *     @OA\Parameter(
 *         name="clients_phone",
 *         in="query",
 *         description="Phone number",
 *         @OA\Schema(type="string"),
 *     ),
 *     @OA\Parameter(
 *         name="clients_notes",
 *         in="query",
 *         description="Notes",
 *         @OA\Schema(type="string"),
 *     ),
 *     @OA\Parameter(
 *         name="clients_supplier",
 *         in="query",
 *         description="1 when jobs can sub-hire from them",
 *         @OA\Schema(type="integer"),
 *     ),
 * )
 */