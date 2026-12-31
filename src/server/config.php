<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/ServerSettings.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Server settings", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) die($TWIG->render('404.twig', $PAGEDATA));

// One page per section (v2). Addresses of sections that moved elsewhere still lead there
$section = is_string($_GET['section'] ?? null) ? $_GET['section'] : null;
if ($section !== null and isset(ServerSettings::MOVED[$section])) {
	header("Location: " . $CONFIG['ROOTURL'] . "/" . ServerSettings::MOVED[$section]);
	exit;
}
$PAGEDATA['SECTIONCHOSEN'] = isset(ServerSettings::SECTIONS[$section]);
if (!$PAGEDATA['SECTIONCHOSEN']) $section = "general";

$PAGEDATA['pageConfig']['TITLE'] = ServerSettings::SECTIONS[$section] . " - server settings";
$PAGEDATA['SETTINGSFORM'] = ServerSettings::form($CONFIGCLASS, $section, $CONFIG['ROOTURL'], "server/config.php?section=" . $section);
$PAGEDATA['MOVED'] = array_map(fn($page) => $CONFIG['ROOTURL'] . "/" . $page, ServerSettings::MOVED);
foreach (ServerSettings::SECTIONS as $id => $name) if ($id !== $section) $PAGEDATA['MOVED'][$id] = $CONFIG['ROOTURL'] . "/server/config.php?section=" . $id;

echo $TWIG->render('server/config.twig', $PAGEDATA);
