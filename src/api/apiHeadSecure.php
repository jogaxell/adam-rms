<?php
require_once __DIR__ . '/apiHead.php';

if (!$GLOBALS['AUTH']->login) {
    if ($CONFIG['DEV']) finish(false,["code" => "AUTH", "message"=>"AUTH FAIL - " . $GLOBALS['AUTH']->debug]);
    else finish(false,["code" => "AUTH", "message"=>"AUTH FAIL"]);
}
// Cross-site request forgery: every endpoint also accepts GET, so a link or form on another website could
// make a logged-in browser change things. A request signed in with the browser session cookie must come from
// a page of this server (#868). App logins send a JWT instead and are not affected. The exceptions are
// endpoints another site legitimately sends the browser to.
if (!isset($_POST['jwt']) and apiRequestIsCrossSite()) {
    $apiPath = substr(realpath($_SERVER['SCRIPT_FILENAME']), strlen(__DIR__) + 1);
    if (!preg_match('#^(account/oauth-link/(google|microsoft)\.php|file/avatarGen\.php)$#', str_replace("\\", "/", $apiPath))) {
        http_response_code(403);
        finish(false, ["code" => "CROSS-SITE", "message" => "This request came from another website, so it was blocked. Please use " . $CONFIG['PROJECT_NAME'] . " directly."]);
    }
}
if (!$CONFIG['DEV']) {
    Sentry\configureScope(function (Sentry\State\Scope $scope): void {
        $scope->setUser(['username' => $GLOBALS['AUTH']->data['users_username'],"id"=> $GLOBALS['AUTH']->data['users_userid']]);
        if ($GLOBALS['AUTH']->data['instance']) $scope->setExtra('instances_id', $AUTH->data['instance']['instances_id']);
    });
} elseif (!$AUTH->serverPermissionCheck("USE-DEV") and !$GLOBALS['AUTH']->data['viewSiteAs']) finish(false,["message"=>"Can't use dev site"]);

// As headSecure.php does for pages, refuse a suspended business everything except what the suspension page and the server admin pages need
if ($AUTH->data['instance'] and $AUTH->data['instance']['instances_suspended'] == 1) {
    $apiPath = substr(realpath($_SERVER['SCRIPT_FILENAME']), strlen(__DIR__) + 1);
    if (!preg_match('#^(account/|server/|instances/(list|switch|addUserFromCode|addUserFromTrustedDomain|editInstanceServerAdmin|delete|unDelete|permanentlyDelete)\.php$|permissions/permissionsEditor\.php$|file/avatarGen\.php$)#', $apiPath)) {
        finish(false, ["code" => "INSTANCE-SUSPENDED", "message" => "This business is suspended"]);
    }
}

$PAGEDATA['AUTH'] = $GLOBALS['AUTH'];
$PAGEDATA['USERDATA'] = $GLOBALS['AUTH']->data;
$PAGEDATA['USERDATA']['users_email_md5'] = md5($PAGEDATA['USERDATA']['users_email']);

$analyticsPayload = $bCMS->sanitizeLoggedPayload($_POST);
if ($CONFIGCLASS->get("ANALYTICS_ENABLED") !== "Disabled") $DBLIB->insert("analyticsEvents", [
    "analyticsEvents_timestamp" => date ("Y-m-d H:i:s"),
    "users_userid" => $AUTH->data['users_userid'],
    "adminUser_users_userid" => $AUTH->data['viewSiteAs'] ? $AUTH->data['viewSiteAs']['users_userid'] : null,
    "authTokens_id" => $AUTH->data['authTokens_id'],
    "instances_id" => $AUTH->data['instance'] ?  $AUTH->data['instance']['instances_id'] : null,
    "analyticsEvents_path" => strtok($_SERVER["REQUEST_URI"], '?'),
    "analyticsEvents_action" => "API-CALL",
    "analyticsEvents_payload" => ($analyticsPayload !== null && strlen($analyticsPayload) > 65535) ? null : $analyticsPayload,
]);
if (mt_rand(1, 1000) === 1) $bCMS->pruneAnalyticsEvents(); // Every so often, clear out a batch of events older than the retention period so the table can't grow without limit
