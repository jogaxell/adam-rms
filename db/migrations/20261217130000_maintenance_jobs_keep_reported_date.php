<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * maintenanceJobs_timestamp_added was declared ON UPDATE CURRENT_TIMESTAMP, so every edit to a job (status, title,
 * flag, a message...) reset its "Reported" date to now. Stop that, and put back each job's real report date from
 * the "INSERT" entry of its activity log. (The auto-update wrote the database's clock, often UTC, while the app writes
 * local time - so a wrong date can be earlier or later than the real one.) Rolling back restores the auto-update but
 * not the overwritten dates.
 */
final class MaintenanceJobsKeepReportedDate extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("ALTER TABLE maintenanceJobs MODIFY maintenanceJobs_timestamp_added TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP");
        $this->execute("
            UPDATE maintenanceJobs
            INNER JOIN (
                SELECT auditLog_targetID, MIN(auditLog_timestamp) AS reported
                FROM auditLog
                WHERE auditLog_actionTable = 'maintenanceJobs' AND auditLog_actionType = 'INSERT' AND auditLog_targetID IS NOT NULL
                GROUP BY auditLog_targetID
            ) AS created ON created.auditLog_targetID = maintenanceJobs.maintenanceJobs_id
            SET maintenanceJobs.maintenanceJobs_timestamp_added = created.reported
        ");
    }

    public function down(): void
    {
        $this->execute("ALTER TABLE maintenanceJobs MODIFY maintenanceJobs_timestamp_added TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");
    }
}
