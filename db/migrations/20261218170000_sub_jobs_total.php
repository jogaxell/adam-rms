<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Sub-jobs in the parent's finances (fork): a job's running totals get projectsFinanceCache_subJobsTotal, the sum of
 * its sub-jobs' totals (equipment after discounts, sales, staff, additional hires and transport - before payments
 * received), which counts towards its grand total like transport does. Only sub-jobs that aren't deleted and whose
 * type has finance switched on count. Existing parents get it worked out from their sub-jobs' latest totals.
 */
final class SubJobsTotal extends AbstractMigration
{
    // A cache row's contribution to its parent, as projectFinance::subJobContribution works it out
    public const CONTRIBUTION = "(c.projectsFinanceCache_equipmentSubTotal - c.projectsFinanceCache_equiptmentDiscounts + c.projectsFinanceCache_salesTotal + c.projectsFinanceCache_staffTotal + c.projectsFinanceCache_externalHiresTotal + c.projectsFinanceCache_transportTotal)";

    public function up(): void
    {
        $this->table('projectsFinanceCache')
            ->addColumn('projectsFinanceCache_subJobsTotal', 'biginteger', ['null' => false, 'default' => 0, 'after' => 'projectsFinanceCache_transportTotal', 'comment' => 'The sub-jobs\' totals before payments (fork)'])
            ->update();
        $this->execute("UPDATE projectsFinanceCache p JOIN (
                SELECT child.projects_parent_project_id AS parent, SUM(" . self::CONTRIBUTION . ") AS total
                FROM projects child
                JOIN projectsTypes t ON t.projectsTypes_id = child.projectsTypes_id AND t.projectsTypes_config_finance = 1
                JOIN projectsFinanceCache c ON c.projectsFinanceCache_id = (SELECT c2.projectsFinanceCache_id FROM projectsFinanceCache c2 WHERE c2.projects_id = child.projects_id ORDER BY c2.projectsFinanceCache_timestamp DESC, c2.projectsFinanceCache_id DESC LIMIT 1)
                WHERE child.projects_parent_project_id IS NOT NULL AND child.projects_deleted = 0
                GROUP BY child.projects_parent_project_id
            ) s ON s.parent = p.projects_id
            SET p.projectsFinanceCache_subJobsTotal = s.total, p.projectsFinanceCache_grandTotal = p.projectsFinanceCache_grandTotal + s.total");
    }

    public function down(): void
    {
        $this->execute("UPDATE projectsFinanceCache SET projectsFinanceCache_grandTotal = projectsFinanceCache_grandTotal - projectsFinanceCache_subJobsTotal");
        $this->table('projectsFinanceCache')->removeColumn('projectsFinanceCache_subJobsTotal')->update();
    }
}
