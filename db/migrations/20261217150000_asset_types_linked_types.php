<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Links a by-quantity asset type to another by-quantity type ("every Generic Display comes with 1x Generic Power
 * Brick"): whenever one of the type is booked, that many of the linked type are booked with it as unpicked
 * placeholders, linked to its booking.
 *
 * Links from a single asset of a by-quantity type (assetsLinkedTypes) never did anything - a quantity booking takes
 * whichever asset is free - so they are dropped (marked deleted). Rolling back drops the new table but leaves those
 * links deleted.
 */
final class AssetTypesLinkedTypes extends AbstractMigration
{
    public function up(): void
    {
        $this->table('assetTypesLinkedTypes', ['id' => 'assetTypesLinkedTypes_id'])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('assetTypes_id', 'integer', ['null' => false, 'comment' => 'The by-quantity type that comes with the linked type'])
            ->addColumn('linkedAssetTypes_id', 'integer', ['null' => false, 'comment' => 'A by-quantity type booked with it'])
            ->addColumn('assetTypesLinkedTypes_quantity', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('assetTypesLinkedTypes_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['assetTypes_id'])
            ->addIndex(['linkedAssetTypes_id'])
            ->addForeignKey('assetTypes_id', 'assetTypes', 'assetTypes_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('linkedAssetTypes_id', 'assetTypes', 'assetTypes_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        $this->execute("
            UPDATE assetsLinkedTypes
            INNER JOIN assets ON assets.assets_id = assetsLinkedTypes.assets_id
            INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
            SET assetsLinkedTypes.assetsLinkedTypes_deleted = 1
            WHERE assetTypes.assetTypes_quantityBooking = 1
              AND assetsLinkedTypes.assetsLinkedTypes_deleted = 0
        ");
    }

    public function down(): void
    {
        $this->table('assetTypesLinkedTypes')->drop()->save();
    }
}
