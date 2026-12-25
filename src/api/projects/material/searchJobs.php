<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

/* Jobs of this business with material, for "Copy from job": "term" is looked for in the name, number and client; "exclude" leaves a job out */
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW")) die("404");
$term = is_string($_POST['term'] ?? null) ? trim($_POST['term']) : "";
$like = "%" . addcslashes(mb_substr($term, 0, 100), '%_\\') . "%";
$jobs = $DBLIB->rawQuery("SELECT projects.projects_id, projects.projects_name, projects.projects_number, clients.clients_name, COALESCE(projects.projects_dates_deliver_start, projects.projects_dates_use_start) AS start
    FROM projects LEFT JOIN clients ON clients.clients_id = projects.clients_id
    WHERE projects.instances_id = ? AND projects.projects_deleted = 0 AND projects.projects_id != ?
    AND (projects.projects_name LIKE ? OR COALESCE(projects.projects_number, projects.projects_id) LIKE ? OR clients.clients_name LIKE ?)
    AND EXISTS (SELECT 1 FROM projectsLines WHERE projectsLines.projects_id = projects.projects_id AND projectsLines_deleted = 0)
    ORDER BY start DESC, projects.projects_id DESC LIMIT 20", [$AUTH->data['instance']['instances_id'], (int) ($_POST['exclude'] ?? 0), $like, $like, $like]);
finish(true, null, array_map(fn($job) => [
    "projects_id" => $job['projects_id'],
    "projects_name" => $job['projects_name'],
    "number" => (string) ($job['projects_number'] ?? $job['projects_id']),
    "secondary" => implode(" · ", array_filter([$job['clients_name'], $job['start'] ? date("j M Y", strtotime($job['start'])) : null])),
], $jobs));
