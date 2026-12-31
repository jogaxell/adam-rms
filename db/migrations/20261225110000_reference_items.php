<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Reference items (v2 feedback round 2): the three kinds of accessories become one setting, whether an item is ticked
 * when its type is booked. Also the types that can be booked instead of a type that is short.
 */
final class ReferenceItems extends AbstractMigration
{
    public function up(): void
    {
        $this->table('assetTypesLinkedTypes')
            ->addColumn('assetTypesLinkedTypes_preTicked', 'boolean', ['null' => false, 'default' => true, 'after' => 'assetTypesLinkedTypes_quantity'])
            ->update();
        // "Included, can be left out" and "always included" were both added by themselves, an optional extra wasn't
        $this->execute("UPDATE assetTypesLinkedTypes SET assetTypesLinkedTypes_preTicked = 0 WHERE assetTypesLinkedTypes_kind = 'optional'");
        // Kept so nothing is lost, but nothing reads or writes it any more
        $this->execute("ALTER TABLE assetTypesLinkedTypes MODIFY assetTypesLinkedTypes_kind ENUM('always','default','optional') NOT NULL DEFAULT 'always' COMMENT 'Unused since assetTypesLinkedTypes_preTicked'");

        $this->table('assetTypesAlternatives', ['id' => 'assetTypesAlternatives_id'])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('assetTypes_id', 'integer', ['null' => false])
            ->addColumn('alternativeAssetTypes_id', 'integer', ['null' => false])
            ->addColumn('assetTypesAlternatives_deleted', 'boolean', ['null' => false, 'default' => false])
            ->addIndex(['instances_id', 'assetTypes_id'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('assetTypes_id', 'assetTypes', 'assetTypes_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('alternativeAssetTypes_id', 'assetTypes', 'assetTypes_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
    }

    public function down(): void
    {
        $this->table('assetTypesAlternatives')->drop()->save();
        $this->table('assetTypesLinkedTypes')->removeColumn('assetTypesLinkedTypes_preTicked')->update();
    }
}
