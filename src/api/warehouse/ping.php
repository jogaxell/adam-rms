<?php
/* Whether the server answers, for the scanner pages. No sign-in and no database: it says nothing else */
header("Content-Type: application/json");
header("Cache-Control: no-store");
echo '{"result":true}';

/** @OA\Get(
 *     path="/warehouse/ping.php",
 *     summary="Whether the server answers",
 *     operationId="warehousePing",
 *     tags={"warehouse"},
 *     @OA\Response(response="200", description="Always result: true"),
 * )
 */
