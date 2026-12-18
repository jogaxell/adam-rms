<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Booking groups and free text lines (fork), like easyjob: a project's material list can be split into its own
 * groups (e.g. "Stage", "FOH"), and can have free text lines - an item that isn't an asset, with its own quantity,
 * unit price, discount and comment - that count towards the equipment totals like assets do.
 *
 * PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS goes to every role that can assign assets.
 */
final class BookingGroupsAndFreeLines extends AbstractMigration
{
    public function up(): void
    {
        $this->table('projectsBookingGroups', ['id' => false, 'primary_key' => ['projectsBookingGroups_id'], 'collation' => 'utf8mb4_0900_ai_ci', 'encoding' => 'utf8mb4'])
            ->addColumn('projectsBookingGroups_id', 'integer', ['null' => false, 'identity' => true, 'signed' => true])
            ->addColumn('projects_id', 'integer', ['null' => false, 'signed' => true])
            ->addColumn('instances_id', 'integer', ['null' => false, 'signed' => true])
            ->addColumn('projectsBookingGroups_name', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('projectsBookingGroups_rank', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('projectsBookingGroups_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('projectsBookingGroups_created', 'timestamp', ['null' => true, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['projects_id'])
            ->addForeignKey('projects_id', 'projects', 'projects_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        $this->table('projectsFreeLines', ['id' => false, 'primary_key' => ['projectsFreeLines_id'], 'collation' => 'utf8mb4_0900_ai_ci', 'encoding' => 'utf8mb4'])
            ->addColumn('projectsFreeLines_id', 'integer', ['null' => false, 'identity' => true, 'signed' => true])
            ->addColumn('projects_id', 'integer', ['null' => false, 'signed' => true])
            ->addColumn('instances_id', 'integer', ['null' => false, 'signed' => true])
            ->addColumn('projectsBookingGroups_id', 'integer', ['null' => true, 'signed' => true])
            ->addColumn('projectsFreeLines_name', 'string', ['limit' => 200, 'null' => false])
            ->addColumn('projectsFreeLines_quantity', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => false, 'default' => 1])
            ->addColumn('projectsFreeLines_unitPrice', 'biginteger', ['null' => false, 'default' => 0, 'comment' => 'Minor units, for the whole project'])
            ->addColumn('projectsFreeLines_discount', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false, 'default' => 0, 'comment' => 'Percent'])
            ->addColumn('projectsFreeLines_comment', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('projectsFreeLines_mass', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => true, 'comment' => 'kg per unit'])
            ->addColumn('projectsFreeLines_rank', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('projectsFreeLines_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('projectsFreeLines_created', 'timestamp', ['null' => true, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['projects_id'])
            ->addForeignKey('projects_id', 'projects', 'projects_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('projectsBookingGroups_id', 'projectsBookingGroups', 'projectsBookingGroups_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();

        $this->table('assetsAssignments')
            ->addColumn('projectsBookingGroups_id', 'integer', ['null' => true, 'signed' => true, 'after' => 'projects_id'])
            ->addForeignKey('projectsBookingGroups_id', 'projectsBookingGroups', 'projectsBookingGroups_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->update();

        $this->execute("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, ',PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS') WHERE FIND_IN_SET('PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN', REPLACE(instancePositions_actions, ' ', '')) AND NOT FIND_IN_SET('PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS', REPLACE(instancePositions_actions, ' ', ''))");
    }

    public function down(): void
    {
        $this->execute("UPDATE instancePositions SET instancePositions_actions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', REPLACE(instancePositions_actions, ' ', ''), ','), ',PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS,', ',')) WHERE FIND_IN_SET('PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS', REPLACE(instancePositions_actions, ' ', ''))");
        // The finance cache counted free lines in the equipment totals; take them out again
        $this->execute("UPDATE projectsFinanceCache c JOIN (SELECT projects_id, SUM(ROUND(projectsFreeLines_unitPrice * projectsFreeLines_quantity)) sub, SUM(ROUND(projectsFreeLines_unitPrice * projectsFreeLines_quantity) - ROUND(ROUND(projectsFreeLines_unitPrice * projectsFreeLines_quantity) * (100 - projectsFreeLines_discount) / 100)) disc, SUM(COALESCE(ROUND(projectsFreeLines_mass * projectsFreeLines_quantity, 2), 0)) mass FROM projectsFreeLines WHERE projectsFreeLines_deleted = 0 GROUP BY projects_id) f ON f.projects_id = c.projects_id SET c.projectsFinanceCache_mass = c.projectsFinanceCache_mass - f.mass, c.projectsFinanceCache_equipmentSubTotal = c.projectsFinanceCache_equipmentSubTotal - f.sub, c.projectsFinanceCache_equiptmentDiscounts = c.projectsFinanceCache_equiptmentDiscounts - f.disc, c.projectsFinanceCache_equiptmentTotal = c.projectsFinanceCache_equiptmentTotal - (f.sub - f.disc), c.projectsFinanceCache_grandTotal = c.projectsFinanceCache_grandTotal - (f.sub - f.disc)");
        $this->table('assetsAssignments')->dropForeignKey('projectsBookingGroups_id')->removeColumn('projectsBookingGroups_id')->update();
        $this->table('projectsFreeLines')->drop()->save();
        $this->table('projectsBookingGroups')->drop()->save();
    }
}
