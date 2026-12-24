<?php
	require_once __DIR__ . '/../apiHead.php';

	header('Content-Type:text/plain');
	if (!isset($_GET['code'])) {
        header('Location: ' . $CONFIG['ROOTURL']);
        exit;
	}

	require_once __DIR__ . '/../../common/libs/Auth/EmailVerification.php';
	$DBLIB->where('emailVerificationCodes_code', $bCMS->sanitizeString($_GET['code']));
	$DBLIB->where('emailVerificationCodes_valid', 1);
	$code = $DBLIB->getOne('emailVerificationCodes');
	if ($code) {
		if (EmailVerification::expired($code)) {
			//Code has expired - send another
            if (EmailVerification::send($code['users_userid'])) die("Sorry - Your code has expired - we've sent you another one instead");
            else die("Sorry - Your code has expired - please try to create another code or contact the support team");
        }
		EmailVerification::markVerified($code);
	}
	// An unknown or used code too: we may as well just assume they have clicked it a second time
	header('Location: ' . $CONFIG['ROOTURL']);
	exit;

/** @OA\Post(
 *     path="/account/verifyEmail.php", 
 *     summary="Verify Email", 
 *     description="Verify an email address", 
 *     operationId="verifyEmail", 
 *     tags={"account"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Error",
 *         @OA\MediaType(
 *             mediaType="text/plain", 
 *             @OA\Schema( 
 *                 type="string", 
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="308", 
 *         description="Success",
 *     ), 
 *     @OA\Parameter(
 *         name="code",
 *         in="query",
 *         description="undefined",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"
 * 		   ), 
 *     ), 
 * )
 */
