<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Inspections (v2 step 15): a record keeps the names it was made with (business, unit, type, template, tester), as its
 * PDF is now made from the record whenever it is wanted. A failed inspection now blocks the unit by its record, until a
 * later one passes, so the maintenance jobs that failures opened no longer need their own block. A yes/no check can
 * also allow "not applicable".
 */
final class InspectionRecordDetails extends AbstractMigration
{
    public function up(): void
    {
        $this->table('inspectionChecks')
            ->addColumn('inspectionChecks_allowNa', 'boolean', ['null' => false, 'default' => false, 'comment' => 'A yes/no check also offers "not applicable"', 'after' => 'inspectionChecks_kind'])
            ->update();
        $this->table('inspectionRecords')
            ->addColumn('inspectionRecords_details', 'text', ['null' => true, 'comment' => 'JSON: names as they were when the record was made', 'after' => 'inspectionRecords_answers'])
            ->update();
        $this->execute("UPDATE inspectionRecords r
            INNER JOIN instances i ON i.instances_id = r.instances_id
            INNER JOIN assets a ON a.assets_id = r.assets_id
            INNER JOIN assetTypes ty ON ty.assetTypes_id = a.assetTypes_id
            INNER JOIN inspectionTemplates t ON t.inspectionTemplates_id = r.inspectionTemplates_id
            LEFT JOIN users u ON u.users_userid = r.users_userid
            SET r.inspectionRecords_details = JSON_OBJECT('business', i.instances_name, 'tag', a.assets_tag, 'type', ty.assetTypes_name, 'template', t.inspectionTemplates_name,
                'tester', TRIM(CONCAT(COALESCE(u.users_name1, ''), ' ', COALESCE(u.users_name2, ''))))");
        $this->execute("UPDATE maintenanceJobs SET maintenanceJobs_blockAssets = 0
            WHERE maintenanceJobs_id IN (SELECT maintenanceJobs_id FROM inspectionRecords WHERE maintenanceJobs_id IS NOT NULL)");
    }

    public function down(): void
    {
        $this->table('inspectionRecords')->removeColumn('inspectionRecords_details')->update();
        $this->table('inspectionChecks')->removeColumn('inspectionChecks_allowNa')->update();
    }
}
