<?php

/**
 * When each project's status changed, and by whom (v2). Every change of projects.projectsStatuses_id is written
 * with record(); older changes were recovered from the audit log by migration 20261225100000.
 */
class ProjectStatusHistory
{
    /**
     * @param ?int $from the status before, null when the project is new
     * @param ?int $userId who did it, null for the system
     * @param bool $created the entry for the project's creation
     */
    static function record(int $projectId, int $instanceId, $from, $to, $userId, bool $created = false, ?string $timestamp = null): void
    {
        global $DBLIB;
        if (!$created and (int) $from === (int) $to) return; // Choosing the status it already has changes nothing
        if (!$DBLIB->insert("projectsStatusChanges", [
            "projects_id" => $projectId,
            "instances_id" => $instanceId,
            "projectsStatusChanges_from" => $from ?: null,
            "projectsStatusChanges_to" => $to ?: null,
            "users_userid" => $userId ?: null,
            "projectsStatusChanges_created" => (int) $created,
            "projectsStatusChanges_timestamp" => $timestamp ?? date("Y-m-d H:i:s"),
        ])) throw new RuntimeException("Could not record the status change of project " . $projectId . ": " . $DBLIB->getLastError());
    }

    /**
     * The changes of some of a business's projects, oldest first, in one query. A status is given by its current
     * name and colours; one only known by name from the audit log has no colours
     * @param int[] $projectIds
     */
    static function changes(array $projectIds, int $instanceId, ?string $from = null, ?string $to = null): array
    {
        global $DBLIB;
        if (!$projectIds) return [];
        $where = "";
        $params = [$instanceId, ...array_map('intval', $projectIds)];
        if ($from !== null) {
            $where = " AND c.projectsStatusChanges_timestamp >= ? AND c.projectsStatusChanges_timestamp < ?";
            array_push($params, $from, $to);
        }
        $rows = $DBLIB->rawQuery("SELECT c.projects_id, c.projectsStatusChanges_timestamp AS at, c.projectsStatusChanges_created AS created,
                COALESCE(f.projectsStatuses_name, c.projectsStatusChanges_fromName) AS fromName, f.projectsStatuses_backgroundColour AS fromBackground, f.projectsStatuses_foregroundColour AS fromForeground,
                COALESCE(t.projectsStatuses_name, c.projectsStatusChanges_toName) AS toName, t.projectsStatuses_backgroundColour AS toBackground, t.projectsStatuses_foregroundColour AS toForeground,
                users.users_name1, users.users_name2
            FROM projectsStatusChanges c
            LEFT JOIN projectsStatuses f ON f.projectsStatuses_id = c.projectsStatusChanges_from AND f.instances_id = c.instances_id
            LEFT JOIN projectsStatuses t ON t.projectsStatuses_id = c.projectsStatusChanges_to AND t.instances_id = c.instances_id
            LEFT JOIN users ON users.users_userid = c.users_userid
            WHERE c.instances_id = ? AND c.projects_id IN (" . implode(",", array_fill(0, count($projectIds), "?")) . ")" . $where . "
            ORDER BY c.projectsStatusChanges_timestamp, c.projectsStatusChanges_id", $params) ?: [];
        foreach ($rows as $index => $row) {
            $rows[$index]['who'] = trim($row['users_name1'] . " " . $row['users_name2']) ?: null;
            unset($rows[$index]['users_name1'], $rows[$index]['users_name2']);
        }
        return $rows;
    }
}
