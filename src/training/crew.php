<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Training.php';

if (!$AUTH->instancePermissionCheck("TRAINING:VIEW:USER_PROGRESS_IN_MODULES")) die($TWIG->render('404.twig', $PAGEDATA));

/*
 * Who of the crew has done what: people down, published modules across
 */
$PAGEDATA['pageConfig'] = ["TITLE" => "Crew training", "BREADCRUMB" => false];
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$modules = Training::modules($instanceId);
$crew = Training::crew($instanceId);
$roles = [];
foreach ($DBLIB->rawQuery("SELECT instancePositions_id, instancePositions_displayName FROM instancePositions WHERE instances_id = ? AND instancePositions_deleted = 0 ORDER BY instancePositions_rank", [$instanceId]) as $role) $roles[(int) $role['instancePositions_id']] = $role['instancePositions_displayName'];

$onlyRequired = isset($_GET['required']);
$onlyMissing = isset($_GET['missing']);
$roleId = (int) (is_scalar($_GET['role'] ?? null) ? $_GET['role'] : 0);
if ($onlyRequired) $modules = array_filter($modules, fn($module) => $module['requiredGroups'] or $module['requiredUsers']);
if (isset($roles[$roleId])) $crew = array_filter($crew, fn($person) => in_array($roleId, $person['positions'], true));
else $roleId = 0;

$progress = Training::progress($modules, $crew);
$rows = [];
$done = array_fill_keys(array_keys($modules), 0);
$asked = $done;
foreach ($crew as $userId => $person) {
    $cells = $progress[$userId] ?? [];
    $required = count(array_filter($cells, fn($cell) => $cell['required']));
    $missing = count(array_filter($cells, fn($cell) => $cell['todo']));
    if ($onlyMissing and !$missing) continue;
    foreach ($cells as $moduleId => $cell) {
        if ($cell['state'] === 'done') $done[$moduleId]++;
        if ($cell['offered'] or $cell['state'] === 'done') $asked[$moduleId]++;
    }
    $rows[] = ["person" => $person, "cells" => $cells, "required" => $required, "missing" => $missing];
}
$PAGEDATA += ["MODULES" => $modules, "ROWS" => $rows, "DONE" => $done, "ASKED" => $asked, "ROLES" => $roles, "ROLE" => $roleId, "ONLY_REQUIRED" => $onlyRequired, "ONLY_MISSING" => $onlyMissing,
    "REMIND" => array_values(array_map(fn($row) => $row['person']['users_userid'], array_filter($rows, fn($row) => $row['missing'] > 0 and $row['person']['users_userid'] != $AUTH->data['users_userid'])))];
echo $TWIG->render('training/training_crew.twig', $PAGEDATA);
?>
