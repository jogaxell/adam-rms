<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Feedback round 6, sub-jobs: payments received on a sub-job count towards its main job, so
 * projectsFinanceCache_subJobsTotal becomes what the sub-jobs still have outstanding (their totals less what was paid on
 * them) - existing main jobs are worked out again. A sub-job can use its main job's periods; existing ones don't.
 */
final class SubJobPaymentsPeriods extends AbstractMigration
{
    private const CONTRIBUTION = "(c.projectsFinanceCache_equipmentSubTotal - c.projectsFinanceCache_equiptmentDiscounts + c.projectsFinanceCache_salesTotal + c.projectsFinanceCache_staffTotal + c.projectsFinanceCache_externalHiresTotal + c.projectsFinanceCache_transportTotal)";

    public function up(): void
    {
        $this->table('projects')
            ->addColumn('projects_useParentPeriods', 'boolean', ['null' => false, 'default' => false, 'comment' => 'A sub-job whose bookings can use the main job\'s periods'])
            ->update();
        $this->outstanding(self::CONTRIBUTION . " - c.projectsFinanceCache_paymentsReceived");
    }

    public function down(): void
    {
        $this->outstanding(self::CONTRIBUTION);
        $this->table('projects')->removeColumn('projects_useParentPeriods')->update();
    }

    /** Sets each main job's sub-jobs amount to the sum of this over its sub-jobs, moving its grand total with it */
    private function outstanding(string $amount): void
    {
        // MySQL assigns from left to right: the grand total moves while the old amount is still there
        $this->execute("UPDATE projectsFinanceCache p JOIN (
                SELECT child.projects_parent_project_id AS parent, SUM(" . $amount . ") AS total
                FROM projects child
                JOIN projectsTypes t ON t.projectsTypes_id = child.projectsTypes_id AND t.projectsTypes_config_finance = 1
                JOIN projectsFinanceCache c ON c.projectsFinanceCache_id = (SELECT c2.projectsFinanceCache_id FROM projectsFinanceCache c2 WHERE c2.projects_id = child.projects_id ORDER BY c2.projectsFinanceCache_timestamp DESC, c2.projectsFinanceCache_id DESC LIMIT 1)
                WHERE child.projects_parent_project_id IS NOT NULL AND child.projects_deleted = 0
                GROUP BY child.projects_parent_project_id
            ) s ON s.parent = p.projects_id
            SET p.projectsFinanceCache_grandTotal = p.projectsFinanceCache_grandTotal - p.projectsFinanceCache_subJobsTotal + s.total, p.projectsFinanceCache_subJobsTotal = s.total");
    }
}
