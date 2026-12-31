<?php
require_once __DIR__ . '/../common/head.php';

use \Firebase\JWT\JWT;

$PAGEDATA['pageConfig'] = ["TITLE" => "Login"];
$PAGEDATA['signupEnabled'] = $CONFIGCLASS->get("AUTH_SIGNUP_ENABLED") == 'Enabled';
$PAGEDATA['googleAuthAvailable'] = $CONFIGCLASS->get("AUTH_PROVIDERS_GOOGLE_KEYS_ID") != false and $CONFIGCLASS->get("AUTH_PROVIDERS_GOOGLE_KEYS_SECRET") != false;
$PAGEDATA['microsoftAuthAvailable'] = $CONFIGCLASS->get("AUTH_PROVIDERS_MICROSOFT_APP_ID") != false and $CONFIGCLASS->get("AUTH_PROVIDERS_MICROSOFT_KEYS_SECRET") != false;


// Where the "your session has ended" dialog came from (session.js): only ever a page of this site
$returnTo = $_GET['return'] ?? null;
if (!is_string($returnTo) or !str_starts_with($returnTo, rtrim($CONFIG['ROOTURL'], '/') . '/') or preg_match('/[\x00-\x20\\\\"<>]/', $returnTo)) $returnTo = null;
if ($returnTo !== null) $_SESSION['return'] = $returnTo;

if (isset($_GET['app-oauth'])) {
	$_SESSION['return'] = false;
	// Always the app's own scheme - the token must never go to a host named in the link
	$_SESSION['app-oauth'] = "com.bstudios.adamrms://";
	if ($GLOBALS['AUTH']->login) {
		$AUTH->logout();
	}
} elseif (isset($_GET['logout'])) {
	$AUTH->logout();
	header("Location: " . $CONFIG['ROOTURL'] . "/");
	die('<meta http-equiv="refresh" content="0; url="' . $CONFIG['ROOTURL'] . "/" . '" />');
} elseif ($GLOBALS['AUTH']->login and !isset($_GET['app-magiclink'])) {
	//If they're logged in, take them back to root - this fixes a loop redirect issue. Signed in again in another tab: back to where they were
	$destination = $returnTo ?? $CONFIG['ROOTURL'] . "/";
	header("Location: " . $destination);
	die('<meta http-equiv="refresh" content="0; url=' . htmlspecialchars($destination) . '" />');
} 

if ($PAGEDATA['signupEnabled'] && isset($_GET['signup'])) echo $TWIG->render('login/signup.twig', $PAGEDATA);
elseif (isset($_GET['app-magiclink']) and (in_array($_GET['app-magiclink'], $GLOBALS['AUTH']->VALIDMAGICLINKREDIRECTS) or $CONFIG['DEV'])) {
	if (isset($_GET['magic-token'])) {
		$url = $_GET['app-magiclink'] . "?token=" . $_GET['magic-token'] . "&referer=" . urlencode($CONFIG['ROOTURL']);
		header("Location: " . $url);
		die('<meta http-equiv="refresh" content="0; url="' . $url . '" />');
	}
	$PAGEDATA['MAGICLINKURL'] = $_GET['app-magiclink'];
	echo $TWIG->render('login/magicLink.twig', $PAGEDATA);
} else {
	echo $TWIG->render('login/login.twig', $PAGEDATA);
}
