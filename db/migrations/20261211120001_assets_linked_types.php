<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Links an asset to a number of a by-quantity asset type ("this case comes with 2x XLR 5m") instead of to individual
 * assets of that type: whenever the asset is booked, that many of the type are booked with it as unbound placeholders,
 * and whichever ones are scanned become the project's.
 *
 * Existing links from assets of by-quantity types are turned into type links (one per parent and type, counting the
 * linked assets) and the assets themselves are unlinked. Rolling back drops the table but can't restore those
 * individual links.
 *
 * First released as 20261211120000, the version upstream gave its RemoveStripeBilling. Phinx only compares versions, so a
 * database that ran either of them would skip the other: both were renumbered, and each does nothing where it already ran.
 */
final class AssetsLinkedTypes extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('assetsLinkedTypes')) return; // Already ran as 20261211120000

        $this->table('assetsLinkedTypes', ['id' => 'assetsLinkedTypes_id'])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('assets_id', 'integer', ['null' => false, 'comment' => 'The asset the type comes with'])
            ->addColumn('assetTypes_id', 'integer', ['null' => false, 'comment' => 'A type booked by quantity'])
            ->addColumn('assetsLinkedTypes_quantity', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('assetsLinkedTypes_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['assets_id'])
            ->addIndex(['assetTypes_id'])
            ->addForeignKey('assets_id', 'assets', 'assets_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('assetTypes_id', 'assetTypes', 'assetTypes_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        $this->execute("
            INSERT INTO assetsLinkedTypes (instances_id, assets_id, assetTypes_id, assetsLinkedTypes_quantity)
            SELECT parent.instances_id, child.assets_linkedTo, child.assetTypes_id, COUNT(*)
            FROM assets AS child
            INNER JOIN assetTypes ON assetTypes.assetTypes_id = child.assetTypes_id
            INNER JOIN assets AS parent ON parent.assets_id = child.assets_linkedTo
            WHERE assetTypes.assetTypes_quantityBooking = 1
              AND child.assets_deleted = 0
              AND parent.assets_deleted = 0
            GROUP BY parent.instances_id, child.assets_linkedTo, child.assetTypes_id
        ");
        $this->execute("
            UPDATE assets AS child
            INNER JOIN assetTypes ON assetTypes.assetTypes_id = child.assetTypes_id
            SET child.assets_linkedTo = NULL
            WHERE assetTypes.assetTypes_quantityBooking = 1
              AND child.assets_linkedTo IS NOT NULL
        ");
    }

    public function down(): void
    {
        $this->table('assetsLinkedTypes')->drop()->save();
    }
}
