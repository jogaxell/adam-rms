<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Config", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) die($TWIG->render('404.twig', $PAGEDATA));

if (isset($_POST['changingConfigUsingConfigFormTwig']) and $_POST['changingConfigUsingConfigFormTwig'] == "true") {
	$update = $CONFIGCLASS->formArrayProcess($_POST);
	if (!is_array($update)) {
		header("Location: " . "?");
		exit;
	}
}

// The settings' groups, shown together under one entry of the side menu
$sections = [
	"general" => ["General & branding", "fa-sliders-h", ["General", "Customisation"]],
	"accounts" => ["Accounts & security", "fa-user-shield", ["Authentication", "Security & Login", "Businesses"]],
	"email" => ["Email", "fa-envelope", ["Email"]],
	"files" => ["Files", "fa-folder-open", ["File Storage"]],
	"privacy" => ["Privacy & telemetry", "fa-user-secret", ["Telemetry", "Error Handling"]],
	"backups" => ["Backups & updates", "fa-life-ring", ["Backups & updates"]],
];
$secretName = '/SECRET|PASSWORD|PRIVATEKEY|APIKEY|JWT|SENTRY|TOKEN|^AWS_S3_KEY$/i';
$groupOf = [];
foreach ($sections as $id => $section) foreach ($section[2] as $group) $groupOf[$group] = $id;

$PAGEDATA["errors"] = is_array($update ?? null) ? $update : [];
$PAGEDATA["sections"] = [];
foreach ($sections as $id => $section) $PAGEDATA["sections"][$id] = ["name" => $section[0], "icon" => $section[1], "groups" => []];
foreach ($CONFIGCLASS->formArrayBuild() as $key => $field) {
	if (!empty($field["form"]["hidden"])) continue;
	$field["key"] = $key;
	$field["secret"] = $field["form"]["type"] == "secret" || preg_match($secretName, $key);
	$id = $groupOf[$field["form"]["group"]] ?? "general";
	if (isset($PAGEDATA["errors"][$key])) $PAGEDATA["sections"][$id]["hasErrors"] = true;
	$PAGEDATA["sections"][$id]["groups"][$field["form"]["group"]][$key] = $field;
}

echo $TWIG->render('server/config.twig', $PAGEDATA);
