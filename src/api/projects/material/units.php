<?php
require_once __DIR__ . '/common.php';

/* The assets a line could use: which are chosen, free, or why not */
materialRequire("PROJECTS:VIEW");
$DBLIB->join("projects", "projectsLines.projects_id=projects.projects_id", "INNER");
$DBLIB->where("projectsLines_id", $_POST['projectsLines_id'] ?? 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id']);
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
$DBLIB->where("projectsLines_deleted", 0);
$DBLIB->where("projectsLines_kind", "type");
$line = $DBLIB->getOne("projectsLines", ["projects.projects_id", "projects_dates_deliver_start", "projects_dates_deliver_end", "projectsLines_id", "assetTypes_id", "projectsLines_stockInstance", "projectsLines_quantity"]);
if (!$line) materialFail("Line not found");
$DBLIB->join("locations", "assets.assets_storageLocation=locations.locations_id AND locations.locations_deleted=0", "LEFT");
$DBLIB->join("assetsAssignments", "assetsAssignments.assets_id=assets.assets_id AND assetsAssignments_deleted=0 AND assetsAssignments.projectsLines_id=" . (int) $line['projectsLines_id'], "LEFT");
$DBLIB->where("assets.assetTypes_id", $line['assetTypes_id']);
$DBLIB->where("assets.instances_id", $line['projectsLines_stockInstance']);
$DBLIB->where("assets.assets_deleted", 0);
// Someone outside the business whose stock the line books sees only what is chosen, not the rest of it
if (!in_array((int) $line['projectsLines_stockInstance'], array_map('intval', $AUTH->data['instance_ids']), true)) $DBLIB->where("assetsAssignments.assetsAssignments_id IS NOT NULL");
$DBLIB->orderBy("assets.assets_tag", "ASC");
$assets = $DBLIB->get("assets", null, ["assets.assets_id", "assets.assets_tag", "assets.assets_notes", "locations.locations_name", "assetsAssignments.assetsAssignments_id"]);
$reasons = JobMaterialEditor::unavailable(array_column($assets, 'assets_id'), $line);
require_once __DIR__ . '/../../../common/libs/Booking/Cases.php';
$lacking = Cases::lacking(array_column($assets, 'assets_id'), $line);
finish(true, null, ["quantity" => (int) $line['projectsLines_quantity'], "units" => array_map(fn($asset) => [
    "assets_id" => (int) $asset['assets_id'], "tag" => $bCMS->aTag($asset['assets_tag']), "notes" => $asset['assets_notes'], "storage" => $asset['locations_name'],
    "assetsAssignments_id" => $asset['assetsAssignments_id'], "reason" => $asset['assetsAssignments_id'] ? null : ($reasons[$asset['assets_id']] ?? null),
    "warning" => isset($lacking[$asset['assets_id']]) ? Cases::lackingText($lacking[$asset['assets_id']]) : null,
], $assets)]);
