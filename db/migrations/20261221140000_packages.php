<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Packages (v2 step 4): an offer of types and quantities, such as "Small PA", booked as one line with its contents
 * below. It costs the sum of its contents, or its own day and week rate. Packages replace asset groups: every group
 * becomes a package with the same types and quantities, and a personal group a package only its owner sees.
 * The groups and their memberships stay in the database, untouched.
 */
final class Packages extends AbstractMigration
{
    public function up(): void
    {
        $this->table('packages', ['id' => 'packages_id'])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('packages_name', 'string', ['limit' => 200, 'null' => false])
            ->addColumn('packages_description', 'text', ['null' => true])
            ->addColumn('packages_dayRate', 'biginteger', ['null' => true, 'comment' => 'Own price per day; with both rates null the contents are charged'])
            ->addColumn('packages_weekRate', 'biginteger', ['null' => true])
            ->addColumn('packages_barcode', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('users_userid', 'integer', ['null' => true, 'comment' => 'Set for a personal package only this user sees'])
            ->addColumn('assetGroups_id', 'integer', ['null' => true, 'comment' => 'The asset group it was converted from'])
            ->addColumn('packages_added', 'timestamp', ['null' => true, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('packages_deleted', 'boolean', ['null' => false, 'default' => false])
            ->addIndex(['instances_id', 'packages_deleted'])
            ->addIndex(['instances_id', 'packages_barcode'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->table('packagesItems', ['id' => 'packagesItems_id'])
            ->addColumn('packages_id', 'integer', ['null' => false, 'signed' => false])
            ->addColumn('assetTypes_id', 'integer', ['null' => false])
            ->addColumn('packagesItems_quantity', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('packagesItems_rank', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('packagesItems_deleted', 'boolean', ['null' => false, 'default' => false])
            ->addIndex(['packages_id', 'packagesItems_deleted'])
            ->addForeignKey('packages_id', 'packages', 'packages_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('assetTypes_id', 'assetTypes', 'assetTypes_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->execute("ALTER TABLE projectsLines MODIFY projectsLines_kind ENUM('type','text','package','case') NOT NULL DEFAULT 'type'");
        $this->table('projectsLines')->addColumn('packages_id', 'integer', ['null' => true, 'signed' => false, 'after' => 'assetTypes_id'])->update();

        // Every group, by the types and number of its assets that still exist
        $this->execute("INSERT INTO packages (instances_id, packages_name, packages_description, users_userid, assetGroups_id)
            SELECT instances_id, assetGroups_name, assetGroups_description, users_userid, assetGroups_id FROM assetGroups WHERE assetGroups_deleted = 0 ORDER BY assetGroups_id");
        $this->execute("INSERT INTO packagesItems (packages_id, assetTypes_id, packagesItems_quantity, packagesItems_rank)
            SELECT packages.packages_id, assets.assetTypes_id, COUNT(*), MIN(assets.assets_id)
            FROM packages INNER JOIN assets ON FIND_IN_SET(packages.assetGroups_id, assets.assets_assetGroups) AND assets.instances_id = packages.instances_id AND assets.assets_deleted = 0
            WHERE packages.assetGroups_id IS NOT NULL GROUP BY packages.packages_id, assets.assetTypes_id");

        // Who could manage groups can manage packages
        $this->execute("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, ',ASSETS:PACKAGES:EDIT')
            WHERE (FIND_IN_SET('ASSETS:ASSET_GROUPS:CREATE', REPLACE(instancePositions_actions, ' ', '')) OR FIND_IN_SET('ASSETS:ASSET_GROUPS:EDIT', REPLACE(instancePositions_actions, ' ', '')))
            AND NOT FIND_IN_SET('ASSETS:PACKAGES:EDIT', REPLACE(instancePositions_actions, ' ', ''))");
    }

    public function down(): void
    {
        $this->execute("UPDATE instancePositions SET instancePositions_actions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', REPLACE(instancePositions_actions, ' ', ''), ','), ',ASSETS:PACKAGES:EDIT,', ','))");
        $this->execute("DELETE FROM projectsLines WHERE projectsLines_kind IN ('package', 'case')");
        $this->table('projectsLines')->removeColumn('packages_id')->update();
        $this->execute("ALTER TABLE projectsLines MODIFY projectsLines_kind ENUM('type','text') NOT NULL DEFAULT 'type'");
        $this->table('packagesItems')->drop()->save();
        $this->table('packages')->drop()->save();
    }
}
