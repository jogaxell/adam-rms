<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Booking groups and free text lines are sections and lines now (20261220130000), so their own tables can go. Everything is
 * booked by quantity now, so the setting for it and the mark for assets only picked as placeholders go too.
 */
final class DropBookingGroupsAndFreeLines extends AbstractMigration
{
    public function up(): void
    {
        $this->table('assetsAssignments')->dropForeignKey('projectsBookingGroups_id')->removeColumn('projectsBookingGroups_id')->update();
        $this->table('projectsFreeLines')->drop()->save();
        $this->table('projectsBookingGroups')->drop()->save();
        // Placeholders that got no line because their asset was deleted
        $this->execute("UPDATE assetsAssignments SET assetsAssignments_deleted = 1 WHERE assetsAssignments_bound = 0");
        $this->table('assetsAssignments')->removeColumn('assetsAssignments_bound')->update();
        $this->table('assetTypes')->removeColumn('assetTypes_quantityBooking')->update();
    }

    public function down(): void
    {
        throw new \Phinx\Migration\IrreversibleMigrationException("Restore the backup made before the upgrade instead.");
    }
}
