<?php
require_once __DIR__ . '/../apiHeadSecure.php';

require_once __DIR__ . '/../../common/libs/Auth/EmailVerification.php';

if ($AUTH->data['users_emailVerified'] == 1) finish(false, ["code" => "VERIFIED", "message" => "Your email address is already verified."]);
$result = EmailVerification::resend($AUTH->data['users_userid']);
if (!$result['ok']) finish(false, ["code" => null, "message" => $result['message']]);
$bCMS->auditLog("UPDATE", "users", "RESEND VERIFICATION EMAIL", $AUTH->data['users_userid'], $AUTH->data['users_userid']);
finish(true);
/**
 *  @OA\Get(
 *      path="/account/reSendVerificationEmail.php",
 *      summary="Resend Verification Email", 
 *      description="Resend the verification email to the user", 
 *      operationId="resendVerificationEmail", 
 *      tags={"account"},
 *      @OA\Response(
 *          response="200",
 *          description="OK or Error",
 *          @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *      ),
 *  )
 */
