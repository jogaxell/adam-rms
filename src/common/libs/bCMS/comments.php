<?php

/**
 * Editing and deleting comments (fork): a project's quick comments (auditLog rows) and the messages of a maintenance
 * job. The author changes their own; others' can only be deleted, by whoever manages the project or the job.
 * Nothing is lost: each change leaves an audit log entry with the text as it was, and deleting only hides.
 */
class Comments
{
    public const MANAGE_PROJECT = "PROJECTS:EDIT:DESCRIPTION_AND_SUB_PROJECTS";
    public const MANAGE_JOB = "MAINTENANCE_JOBS:EDIT";
    /** auditLog_actionTable of the history entries, which keeps them out of the project's and the job's own log */
    public const PROJECT_HISTORY = "projectComments";
    public const JOB_HISTORY = "maintenanceJobsMessages";

    /** A live quick comment on a live project of this business, or null */
    public static function projectComment($id): ?array
    {
        global $DBLIB, $AUTH;
        $DBLIB->where("auditLog.auditLog_id", $id);
        $DBLIB->where("auditLog.auditLog_deleted", 0);
        $DBLIB->where("auditLog.auditLog_actionType", "QUICKCOMMENT");
        $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("projects.projects_deleted", 0);
        $DBLIB->join("projects", "auditLog.projects_id=projects.projects_id", "INNER");
        return $DBLIB->getOne("auditLog", ["auditLog.auditLog_id", "auditLog.users_userid", "auditLog.auditLog_actionData", "auditLog.projects_id"]);
    }

    /** A live message of a live maintenance job of this business, or null */
    public static function jobMessage($id): ?array
    {
        global $DBLIB, $AUTH;
        $DBLIB->where("maintenanceJobsMessages.maintenanceJobsMessages_id", $id);
        $DBLIB->where("maintenanceJobsMessages.maintenanceJobsMessages_deleted", 0);
        $DBLIB->where("maintenanceJobs.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
        $DBLIB->join("maintenanceJobs", "maintenanceJobsMessages.maintenanceJobs_id=maintenanceJobs.maintenanceJobs_id", "INNER");
        return $DBLIB->getOne("maintenanceJobsMessages", ["maintenanceJobsMessages.maintenanceJobsMessages_id", "maintenanceJobsMessages.users_userid", "maintenanceJobsMessages.maintenanceJobsMessages_text", "maintenanceJobsMessages.maintenanceJobs_id"]);
    }

    /** When each comment was last edited and by whom: id => ["at", "by"] */
    public static function edited(string $historyTable, array $ids): array
    {
        global $DBLIB;
        if (!$ids) return [];
        $DBLIB->where("auditLog.auditLog_actionTable", $historyTable);
        $DBLIB->where("auditLog.auditLog_actionType", "EDIT-COMMENT");
        $DBLIB->where("auditLog.auditLog_targetID", $ids, "IN");
        $DBLIB->join("users", "auditLog.users_userid=users.users_userid", "LEFT");
        $DBLIB->orderBy("auditLog.auditLog_id", "ASC");
        $edited = [];
        foreach ($DBLIB->get("auditLog", null, ["auditLog.auditLog_targetID", "auditLog.auditLog_timestamp", "users.users_name1", "users.users_name2"]) as $row) {
            $edited[$row['auditLog_targetID']] = ["at" => $row['auditLog_timestamp'], "by" => trim($row['users_name1'] . " " . $row['users_name2'])];
        }
        return $edited;
    }
}
