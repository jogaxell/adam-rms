<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Training.php';

if (!$AUTH->instancePermissionCheck("TRAINING:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Training", "BREADCRUMB" => false];

$instanceId = (int) $AUTH->data['instance']['instances_id'];
$canCrew = $AUTH->instancePermissionCheck("TRAINING:VIEW:USER_PROGRESS_IN_MODULES");
$drafts = ($AUTH->instancePermissionCheck("TRAINING:VIEW:DRAFT_MODULES") and isset($_GET['drafts']));
$show = (!$drafts and in_array($_GET['show'] ?? '', ['todo', 'done'], true)) ? $_GET['show'] : 'all';

$me = Training::me($AUTH->data);
$modules = Training::modules($instanceId, !$drafts);
$progress = Training::progress($modules, [$me['users_userid'] => $me])[$me['users_userid']] ?? [];
// Those who look after modules see all of them, others what is offered to them. Without a role in the business: server admins
$seesAll = (!$me['positions'] or $canCrew or $AUTH->instancePermissionCheck("TRAINING:EDIT"));
$rows = [];
$counts = ["all" => 0, "todo" => 0, "done" => 0];
foreach ($modules as $id => $module) {
    $mine = $progress[$id];
    if (!$seesAll and !$mine['offered']) continue;
    $is = $mine['state'] === 'done' ? "done" : ($mine['offered'] ? "todo" : null);
    $counts['all']++;
    if ($is) $counts[$is]++;
    if ($show === 'all' or $show === $is) $rows[] = ["module" => $module, "progress" => $mine];
}
usort($rows, fn($a, $b) => [Training::rank($a['progress']), $a['progress']['due'] ?? '9999', mb_strtolower($a['module']['modules_name'])] <=> [Training::rank($b['progress']), $b['progress']['due'] ?? '9999', mb_strtolower($b['module']['modules_name'])]);

$PAGEDATA += ["ROWS" => $rows, "SHOW" => $show, "DRAFTS" => $drafts, "COUNTS" => $counts, "CAN_CREW" => $canCrew, "TYPES" => Training::TYPES];
// The names of the roles a module is limited to
$PAGEDATA['ROLES'] = array_column($DBLIB->rawQuery("SELECT instancePositions_id, instancePositions_displayName FROM instancePositions WHERE instances_id = ? AND instancePositions_deleted = 0", [$instanceId]), 'instancePositions_displayName', 'instancePositions_id');
echo $TWIG->render('training/training_modules.twig', $PAGEDATA);
?>
