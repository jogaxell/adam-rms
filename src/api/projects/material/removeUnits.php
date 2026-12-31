<?php
require_once __DIR__ . '/common.php';

/* Takes particular assets ("assets_id" list) off the job and lowers the quantity of their lines by as many, so the lines don't book units nobody chose */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
$assets = materialIds('assets_id');
materialChange(function ($job) use ($assets) {
    global $DBLIB;
    $DBLIB->where("assetsAssignments.projects_id", (int) $_POST['projects_id']);
    $DBLIB->where("assetsAssignments.assets_id", $assets, "IN");
    $DBLIB->where("assetsAssignments_deleted", 0);
    $units = $DBLIB->get("assetsAssignments", null, ["assetsAssignments_id", "assetsAssignments.projectsLines_id"]);
    if (count($units) < count($assets)) throw new BookingException("An asset isn't on the job any more. Please reload the page.");
    $perLine = [];
    foreach ($units as $unit) {
        $perLine[$unit['projectsLines_id']]['count'] = ($perLine[$unit['projectsLines_id']]['count'] ?? 0) + 1;
    }
    $job->releaseUnits(array_column($units, 'assetsAssignments_id'), array_keys($perLine));
    foreach ($perLine as $line => $values) {
        // Read again, as what came with another unit may have left this line already
        $now = $DBLIB->rawQueryOne("SELECT projectsLines_quantity FROM projectsLines WHERE projectsLines_id = ? AND projectsLines_deleted = 0", [$line]);
        if (!$now) continue;
        if ($now['projectsLines_quantity'] > $values['count']) $job->setQuantity($line, $now['projectsLines_quantity'] - $values['count']);
        else $job->removeLines([$line]);
    }
    return array_keys($perLine);
});
