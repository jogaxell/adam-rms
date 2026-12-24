<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Auth/EmailVerification.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' or !isset($_POST['code']) or !is_string($_POST['code'])) finish(false, ["code" => null, "message" => "Enter the 6 digits from the email."]);
// Already verified, e.g. with the link on another device
if ($AUTH->data['users_emailVerified'] == 1) finish(true);

$result = EmailVerification::checkPin($AUTH->data['users_userid'], $_POST['code']);
if (!$result['ok']) finish(false, ["code" => null, "message" => $result['message']]);
finish(true);

/** @OA\Post(
 *     path="/account/verifyEmailCode.php",
 *     summary="Verify Email with a code",
 *     description="Verify the signed in user's email address with the 6-digit code emailed to them",
 *     operationId="verifyEmailCode",
 *     tags={"account"},
 *     @OA\Response(
 *         response="200",
 *         description="OK or Error",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ),
 *     @OA\Parameter(
 *         name="code",
 *         in="query",
 *         description="The 6 digits",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *     ),
 * )
 */
