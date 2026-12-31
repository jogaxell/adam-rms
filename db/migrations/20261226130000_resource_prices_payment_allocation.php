<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Two things on a job's money (v2 step 20):
 *
 * Resources other than crew can have a price: a resource type has a price method (none, flat, per hour, per day or
 * per km) and a rate, which a booking takes when it's made and can change. Priced vehicles count towards the job's
 * transport, everything else towards the new "services" total. Existing types and bookings have no price.
 *
 * What is paid on a main job beyond its own total counts as paid on its sub-jobs, oldest first:
 * projectsFinanceCache_allocated is what a sub-job was paid that way (negative on the main job: what it passed on).
 * Outstanding = own total - payments received - allocated. Worked out here for jobs that exist, and after that by
 * JobTotals whenever money on either changes.
 */
final class ResourcePricesPaymentAllocation extends AbstractMigration
{
    public function up(): void
    {
        $this->table('resourceTypes')
            ->addColumn('resourceTypes_priceMethod', 'enum', ['values' => ['none', 'flat', 'hour', 'day', 'km'], 'null' => false, 'default' => 'none'])
            ->addColumn('resourceTypes_rate', 'integer', ['null' => true, 'signed' => true, 'comment' => 'Minor units, per the price method'])
            ->update();
        $this->table('projectsResources')
            ->addColumn('projectsResources_priceMethod', 'enum', ['values' => ['none', 'flat', 'hour', 'day', 'km'], 'null' => true, 'default' => null, 'comment' => 'Not used by crew, which has a day rate'])
            ->addColumn('projectsResources_rate', 'integer', ['null' => true, 'signed' => true])
            ->addColumn('projectsResources_km', 'decimal', ['precision' => 8, 'scale' => 1, 'null' => true])
            ->addColumn('projectsResources_link', 'string', ['limit' => 500, 'null' => true, 'comment' => 'A meeting link, or who to contact'])
            ->update();
        $this->table('projectsFinanceCache')
            ->addColumn('projectsFinanceCache_servicesTotal', 'integer', ['null' => false, 'default' => 0, 'signed' => true])
            ->addColumn('projectsFinanceCache_allocated', 'integer', ['null' => false, 'default' => 0, 'signed' => true])
            ->update();

        // What was already paid on main jobs beyond their own total
        $latest = "SELECT c.* FROM projectsFinanceCache c WHERE c.projects_id = %d ORDER BY c.projectsFinanceCache_timestamp DESC, c.projectsFinanceCache_id DESC LIMIT 1";
        $own = fn(array $c) => (int) $c['projectsFinanceCache_equipmentSubTotal'] - (int) $c['projectsFinanceCache_equiptmentDiscounts'] + (int) $c['projectsFinanceCache_salesTotal']
            + (int) $c['projectsFinanceCache_staffTotal'] + (int) $c['projectsFinanceCache_externalHiresTotal'] + (int) $c['projectsFinanceCache_transportTotal'];
        foreach ($this->fetchAll("SELECT DISTINCT projects_parent_project_id AS id FROM projects WHERE projects_parent_project_id IS NOT NULL AND projects_deleted = 0") as $row) {
            $parent = $this->fetchRow(sprintf($latest, $row['id']));
            if (!$parent) continue;
            $surplus = (int) $parent['projectsFinanceCache_paymentsReceived'] - max(0, $own($parent));
            $passed = 0;
            foreach ($this->fetchAll("SELECT p.projects_id FROM projects p INNER JOIN projectsTypes t ON t.projectsTypes_id = p.projectsTypes_id AND t.projectsTypes_config_finance = 1
                    WHERE p.projects_parent_project_id = " . (int) $row['id'] . " AND p.projects_deleted = 0 ORDER BY p.projects_dates_deliver_start, p.projects_id") as $sub) {
                $cache = $this->fetchRow(sprintf($latest, $sub['projects_id']));
                if (!$cache) continue;
                $take = max(0, min($surplus - $passed, $own($cache) - (int) $cache['projectsFinanceCache_paymentsReceived']));
                if (!$take) continue;
                $passed += $take;
                $this->execute("UPDATE projectsFinanceCache SET projectsFinanceCache_allocated = " . $take . ", projectsFinanceCache_grandTotal = projectsFinanceCache_grandTotal - " . $take . " WHERE projectsFinanceCache_id = " . (int) $cache['projectsFinanceCache_id']);
            }
            // The main job's outstanding stays: its sub-jobs have less left to pay, and it has that much less to take off
            if ($passed) $this->execute("UPDATE projectsFinanceCache SET projectsFinanceCache_allocated = " . -$passed . ", projectsFinanceCache_subJobsTotal = projectsFinanceCache_subJobsTotal - " . $passed . " WHERE projectsFinanceCache_id = " . (int) $parent['projectsFinanceCache_id']);
        }
    }

    public function down(): void
    {
        $this->execute("UPDATE projectsFinanceCache SET projectsFinanceCache_grandTotal = projectsFinanceCache_grandTotal + projectsFinanceCache_allocated WHERE projectsFinanceCache_allocated > 0");
        $this->execute("UPDATE projectsFinanceCache SET projectsFinanceCache_subJobsTotal = projectsFinanceCache_subJobsTotal - projectsFinanceCache_allocated WHERE projectsFinanceCache_allocated < 0");
        $this->table('projectsFinanceCache')->removeColumn('projectsFinanceCache_servicesTotal')->removeColumn('projectsFinanceCache_allocated')->update();
        $this->table('projectsResources')->removeColumn('projectsResources_priceMethod')->removeColumn('projectsResources_rate')->removeColumn('projectsResources_km')->removeColumn('projectsResources_link')->update();
        $this->table('resourceTypes')->removeColumn('resourceTypes_priceMethod')->removeColumn('resourceTypes_rate')->update();
    }
}
