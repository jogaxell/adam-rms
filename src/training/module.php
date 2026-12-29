<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Training.php';

if (!$AUTH->instancePermissionCheck("TRAINING:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

/*
 * One training module: working through it, and for those who look after it the crew (users), the steps and the settings
 */
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$id = (int) (is_scalar($_GET['id'] ?? null) ? $_GET['id'] : 0);
$canEdit = $AUTH->instancePermissionCheck("TRAINING:EDIT");
$canCrew = $AUTH->instancePermissionCheck("TRAINING:VIEW:USER_PROGRESS_IN_MODULES");
$view = match (true) {
    isset($_GET['users']) and $canCrew => "users",
    isset($_GET['steps']) and $canEdit => "steps",
    isset($_GET['settings']) and $canEdit => "settings",
    default => "module",
};
$module = $id ? (Training::modules($instanceId, $AUTH->instancePermissionCheck("TRAINING:VIEW:DRAFT_MODULES") ? null : true, $id)[$id] ?? null) : null;
$me = Training::me($AUTH->data);
// Offered to their role, required, or theirs to look after. Without a role in the business: server admins
if (!$module or ($me['positions'] and !$canEdit and !$canCrew and !Training::offeredTo($module, $me))) die($TWIG->render('404.twig', $PAGEDATA));
if ($view === "steps" and $module['modules_type'] == Training::IN_PERSON) die($TWIG->render('404.twig', $PAGEDATA));

$DBLIB->where("modulesSteps_deleted", 0);
$DBLIB->where("modules_id", $id);
$DBLIB->orderBy("modulesSteps_order", "ASC");
$DBLIB->orderBy("modulesSteps_id", "ASC");
if ($view !== "steps") $DBLIB->where("modulesSteps_show", 1);
$module['steps'] = $DBLIB->get("modulesSteps");
$PAGEDATA['module'] = $module;
$PAGEDATA['TYPES'] = Training::TYPES;
$PAGEDATA['pageConfig'] = ["TITLE" => $module['modules_name'], "BREADCRUMB" => false];

$forProgress = ["steps" => array_column($module['steps'], 'modulesSteps_completionTime', 'modulesSteps_id')] + $module;
if ($view === "users") {
    $crew = Training::crew($instanceId);
    $progress = Training::progress([$id => $forProgress], $crew);
    $show = in_array($_GET['show'] ?? '', ['open', 'done'], true) ? $_GET['show'] : 'all';
    $required = isset($_GET['required']);
    $search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    $rows = [];
    $counts = ["all" => 0, "open" => 0, "done" => 0];
    foreach ($crew as $userId => $person) {
        $state = $progress[$userId][$id];
        // Everyone it is for, and whoever has been at it anyway
        if (!$state['offered'] and $state['state'] === 'none' and !$state['certifications']) continue;
        if ($required and !$state['required']) continue;
        if ($search !== '' and mb_stripos($person['name'] . " " . $person['role'], $search) === false) continue;
        $is = $state['state'] === 'done' ? 'done' : 'open';
        $counts['all']++;
        $counts[$is]++;
        if ($show === 'all' or $show === $is) $rows[] = ["person" => $person, "progress" => $state];
    }
    usort($rows, fn($a, $b) => [Training::rank($a['progress']), mb_strtolower($a['person']['name'])] <=> [Training::rank($b['progress']), mb_strtolower($b['person']['name'])]);
    $PAGEDATA += ["ROWS" => $rows, "SHOW" => $show, "REQUIRED" => $required, "COUNTS" => $counts, "search" => $search];
    echo $TWIG->render('training/training_users.twig', $PAGEDATA);
} elseif ($view === "steps") {
    echo $TWIG->render('training/training_steps.twig', $PAGEDATA);
} elseif ($view === "settings") {
    $DBLIB->orderBy("instancePositions_rank", "ASC");
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("instancePositions_deleted", 0);
    $PAGEDATA['positions'] = $DBLIB->get("instancePositions", null, ["instancePositions_id", "instancePositions_displayName"]);
    $PAGEDATA['people'] = array_map(fn($person) => ["id" => $person['users_userid'], "text" => $person['name'], "secondary" => $person['role']], array_values(Training::crew($instanceId)));
    echo $TWIG->render('training/training_settings.twig', $PAGEDATA);
} else {
    $PAGEDATA['PROGRESS'] = Training::progress([$id => $forProgress], [$me['users_userid'] => $me])[$me['users_userid']][$id];
    echo $TWIG->render('training/training_progress.twig', $PAGEDATA);
}
?>
