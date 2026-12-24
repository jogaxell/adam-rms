<?php

/**
 * Proving that a user owns their email address. Each email holds a link and a 6-digit code, both stored in one
 * emailVerificationCodes row: whichever is used first verifies the address, and a newer email replaces both.
 *
 * The link is long and random. The digits can be guessed, so they are only accepted from the signed in user
 * (api/account/verifyEmailCode.php), a few times per email and a limited number of times per day - without the
 * daily limit, asking for new codes would give unlimited guesses.
 */
class EmailVerification
{
    const LIFETIME = 48 * 60 * 60;
    const MAX_ATTEMPTS = 5;
    const MAX_ATTEMPTS_PER_DAY = 25;
    const RESEND_WAIT = 30;

    /** Emails a new link and code, replacing any earlier ones. False if there is nothing to verify or no email could be sent */
    public static function send($userid): bool
    {
        global $DBLIB, $CONFIG;
        $userid = intval($userid);

        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("users_emailVerified", 0);
        $DBLIB->where("users_email IS NOT NULL");
        if ($DBLIB->getValue("users", "count(*)") != 1) return false;

        $DBLIB->where("users_userid", $userid);
        $DBLIB->update("emailVerificationCodes", ["emailVerificationCodes_valid" => "0"]);

        $code = bin2hex(random_bytes(32));
        $pin = str_pad((string) random_int(0, 999999), 6, "0", STR_PAD_LEFT);
        if (!$DBLIB->insert("emailVerificationCodes", [
            "users_userid" => $userid,
            "emailVerificationCodes_timestamp" => date("Y-m-d H:i:s"),
            "emailVerificationCodes_code" => $code,
            "emailVerificationCodes_pin" => $pin,
        ])) throw new Exception("Fatal Error verifiying E-Mail");

        require_once __DIR__ . '/../../../api/notifications/main.php';
        $link = $CONFIG['ROOTURL'] . '/api/account/verifyEmail.php?code=' . $code;
        return notify(3, $userid, false, "Verify your E-Mail", '<h1 style="margin: 0 0 10px 0; font-family: sans-serif; font-size: 25px; line-height: 30px; color: #333333; font-weight: normal;">Verify your E-Mail address</h1>'
            . '<p style="margin: 0 0 8px 0;">Enter this code where you signed up or logged in:</p>'
            . '<p style="margin: 0 0 16px 0; font-family: monospace; font-size: 32px; line-height: 40px; letter-spacing: 6px; color: #111111; font-weight: bold;">' . $pin . '</p>'
            . '<p style="margin: 0;">Or <a href="' . $link . '">verify your E-Mail address for ' . $CONFIG['PROJECT_NAME'] . '</a> with this link.</p><br/>'
            . '<i>The code and the link work for 48 hours. If you did not create an account, ignore this email.</i>') ? true : false;
    }

    /**
     * send(), but not again within a few seconds of the last one
     * @return array{ok: bool, message: ?string}
     */
    public static function resend($userid): array
    {
        global $DBLIB;
        $DBLIB->where("users_userid", intval($userid));
        $DBLIB->orderBy("emailVerificationCodes_id", "DESC");
        $last = $DBLIB->getOne("emailVerificationCodes", ["emailVerificationCodes_timestamp"]);
        $wait = $last ? strtotime($last['emailVerificationCodes_timestamp']) + self::RESEND_WAIT - time() : 0;
        if ($wait > 0 and $wait <= self::RESEND_WAIT) return ["ok" => false, "message" => "An email has just been sent. Please wait " . $wait . " seconds before asking for another one."];
        if (self::send($userid)) return ["ok" => true, "message" => null];
        return ["ok" => false, "message" => "We couldn't send the email. Please try again, or contact support."];
    }

    /** The user's unused, unexpired email with a code in it */
    public static function currentCode($userid): ?array
    {
        global $DBLIB;
        $DBLIB->where("users_userid", intval($userid));
        $DBLIB->where("emailVerificationCodes_valid", 1);
        $DBLIB->where("emailVerificationCodes_pin IS NOT NULL");
        $DBLIB->orderBy("emailVerificationCodes_id", "DESC");
        $code = $DBLIB->getOne("emailVerificationCodes");
        if (!$code or self::expired($code)) return null;
        return $code;
    }

    public static function expired(array $code): bool
    {
        return strtotime($code['emailVerificationCodes_timestamp']) < time() - self::LIFETIME;
    }

    /**
     * Checks the digits a signed in user typed, and verifies their address if they are right
     * @return array{ok: bool, message: ?string}
     */
    public static function checkPin($userid, string $input): array
    {
        global $DBLIB;
        $userid = intval($userid);
        $input = preg_replace('/[\s-]+/', '', $input);
        if (!preg_match('/^[0-9]{6}$/', $input)) return ["ok" => false, "message" => "Enter the 6 digits from the email."];

        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("emailVerificationCodes_timestamp", date("Y-m-d H:i:s", time() - 24 * 60 * 60), ">");
        if (intval($DBLIB->getValue("emailVerificationCodes", "SUM(emailVerificationCodes_attempts)")) >= self::MAX_ATTEMPTS_PER_DAY) {
            return ["ok" => false, "message" => "Too many wrong codes today. Use the link in the email instead, or try again tomorrow."];
        }

        $code = self::currentCode($userid);
        if (!$code) return ["ok" => false, "message" => "This code has expired. Press \"Resend email\" to get a new one."];
        $locked = "That was " . self::MAX_ATTEMPTS . " wrong codes, so this one no longer works. Press \"Resend email\" to get a new one.";

        // Counted before comparing, in one statement, so that requests sent at once can't get extra guesses
        $DBLIB->where("emailVerificationCodes_id", $code['emailVerificationCodes_id']);
        $DBLIB->where("emailVerificationCodes_valid", 1);
        $DBLIB->where("emailVerificationCodes_attempts", self::MAX_ATTEMPTS, "<");
        $DBLIB->update("emailVerificationCodes", ["emailVerificationCodes_attempts" => $DBLIB->inc(1)]);
        if ($DBLIB->count !== 1) return ["ok" => false, "message" => $locked];

        if (!hash_equals($code['emailVerificationCodes_pin'], $input)) {
            $left = self::MAX_ATTEMPTS - $code['emailVerificationCodes_attempts'] - 1;
            if ($left < 1) return ["ok" => false, "message" => $locked];
            return ["ok" => false, "message" => "That code isn't right. " . $left . ($left === 1 ? " try" : " tries") . " left."];
        }
        self::markVerified($code);
        return ["ok" => true, "message" => null];
    }

    /** What the link and the code do once they have been checked */
    public static function markVerified(array $code): void
    {
        global $DBLIB, $CONFIG, $bCMS;
        $DBLIB->where("users_userid", $code['users_userid']);
        $DBLIB->update("users", ["users_emailVerified" => "1"]);

        $DBLIB->where("emailVerificationCodes_id", $code['emailVerificationCodes_id']);
        $DBLIB->update("emailVerificationCodes", ["emailVerificationCodes_valid" => "0", "emailVerificationCodes_used" => "1"]);

        require_once __DIR__ . '/../../../api/notifications/main.php';
        notify(3, $code['users_userid'], false, "Email address verified for " . $CONFIG['PROJECT_NAME'], '
				<h1 style="margin: 0 0 10px 0; font-family: sans-serif; font-size: 25px; line-height: 30px; color: #333333; font-weight: normal;">Thanks for verifying your email address</h1>
				<h2 style="margin: 0 0 10px 0; font-family: sans-serif; font-size: 18px; line-height: 22px; color: #333333; font-weight: bold;">Welcome to ' . $CONFIG['PROJECT_NAME'] . ' - We are delighted to have you onboard!</h2>
			');
        $bCMS->auditLog("UPDATE", "users", "VERIFY EMAIL", $code['users_userid'], $code['users_userid']);
    }
}
