<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Warehouse (v2 step 3): a permission to check assets in and mark them missing, given to every role that can set
 * asset statuses, and a main code per asset, which labels print. The first code of each asset becomes its main code.
 */
final class Warehouse extends AbstractMigration
{
    public function up(): void
    {
        $this->table('assetsBarcodes')->addColumn('assetsBarcodes_main', 'boolean', ['null' => false, 'default' => false, 'after' => 'assetsBarcodes_type'])->update();
        $this->execute("UPDATE assetsBarcodes INNER JOIN (SELECT MIN(assetsBarcodes_id) AS id FROM assetsBarcodes WHERE assetsBarcodes_deleted = 0 GROUP BY assets_id) AS first ON first.id = assetsBarcodes.assetsBarcodes_id SET assetsBarcodes_main = 1");
        $this->execute("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, ',PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN') WHERE FIND_IN_SET('PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS', REPLACE(instancePositions_actions, ' ', '')) AND NOT FIND_IN_SET('PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN', REPLACE(instancePositions_actions, ' ', ''))");
    }

    public function down(): void
    {
        $this->execute("UPDATE instancePositions SET instancePositions_actions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', REPLACE(instancePositions_actions, ' ', ''), ','), ',PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN,', ','))");
        $this->table('assetsBarcodes')->removeColumn('assetsBarcodes_main')->update();
    }
}
