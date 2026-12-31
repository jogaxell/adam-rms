<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * v2 step 8: modules per business, the roles new businesses start with (kept server-wide), more server permission
 * groups, and permissions nothing uses any more taken off roles.
 */
final class ModulesAndRoles extends AbstractMigration
{
    private const REMOVED = ["ASSETS:ASSET_GROUPS:CREATE", "ASSETS:ASSET_GROUPS:DELETE:ASSETS_WITHIN_GROUP", "ASSETS:ASSET_GROUPS:EDIT", "ASSETS:ASSET_GROUPS:EDIT:ASSETS_WITHIN_GROUP",
        "ASSETS:ASSET_BARCODES:VIEW:SCAN_IN_APP", "PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_ALL_BUSINESS_ASSETS"];

    public function up(): void
    {
        // Existing businesses keep every module on (NULL); new ones get Modules::forNewBusiness()
        $this->table('instances')->addColumn('instances_modules', 'text', ['null' => true, 'comment' => 'JSON {module: bool}; missing means on'])->update();

        $this->table('defaultInstancePositions', ['id' => 'defaultInstancePositions_id'])
            ->addColumn('defaultInstancePositions_name', 'string', ['limit' => 200, 'null' => false])
            ->addColumn('defaultInstancePositions_rank', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('defaultInstancePositions_actions', 'text', ['null' => false, 'comment' => 'Permission keys, or * for all'])
            ->addColumn('defaultInstancePositions_deleted', 'boolean', ['null' => false, 'default' => false])
            ->create();
        $instanceActions = (function () {
            require __DIR__ . '/../../src/common/libs/Auth/instanceActions.php';
            return $instanceActions;
        })();
        require_once __DIR__ . '/../../src/common/libs/Auth/DefaultRoles.php';
        $rank = 0;
        $rows = [];
        foreach (DefaultRoles::shipped($instanceActions) as $name => $actions) {
            $rows[] = ["defaultInstancePositions_name" => $name, "defaultInstancePositions_rank" => ++$rank, "defaultInstancePositions_actions" => is_array($actions) ? implode(",", $actions) : $actions];
        }
        $this->table('defaultInstancePositions')->insert($rows)->saveData();

        // Server permission groups beyond Administrator: support staff and read-only access
        $groups = [
            "Support" => "USERS:VIEW,USERS:VIEW:OWN_POSITIONS,USERS:VIEW:MAILINGS,USERS:VIEW_SITE_AS,INSTANCES:VIEW,PERMISSIONS:VIEW,VIEW-AUDIT-LOG",
            "Read only" => "USERS:VIEW,INSTANCES:VIEW,PERMISSIONS:VIEW,VIEW-AUDIT-LOG,VIEW-ANALYTICS",
        ];
        // Only on a server that is set up: a fresh install gets its Administrator group (id 1) from PositionsSeeder,
        // which also adds these two after it
        if ((int) $this->fetchRow("SELECT COUNT(*) AS c FROM positionsGroups")['c'] === 0) $groups = [];
        foreach ($groups as $name => $actions) {
            $exists = $this->fetchRow("SELECT positionsGroups_id FROM positionsGroups WHERE positionsGroups_name = " . $this->getAdapter()->getConnection()->quote($name));
            if (!$exists) $this->table('positionsGroups')->insert(["positionsGroups_name" => $name, "positionsGroups_actions" => $actions])->saveData();
            $group = $this->fetchRow("SELECT positionsGroups_id FROM positionsGroups WHERE positionsGroups_name = " . $this->getAdapter()->getConnection()->quote($name));
            $position = $this->fetchRow("SELECT positions_id FROM positions WHERE positions_displayName = " . $this->getAdapter()->getConnection()->quote($name));
            $maxRank = (int) ($this->fetchRow("SELECT MAX(positions_rank) AS r FROM positions")['r'] ?? 0);
            if (!$position) $this->table('positions')->insert(["positions_displayName" => $name, "positions_positionsGroups" => (string) $group['positionsGroups_id'], "positions_rank" => $maxRank + 1])->saveData();
        }

        foreach (self::REMOVED as $action) {
            $this->execute("UPDATE instancePositions SET instancePositions_actions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', REPLACE(instancePositions_actions, ' ', ''), ','), '," . $action . ",', ','))");
            $this->execute("UPDATE userInstances SET userInstances_extraPermissions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', REPLACE(userInstances_extraPermissions, ' ', ''), ','), '," . $action . ",', ',')) WHERE userInstances_extraPermissions IS NOT NULL");
        }
    }

    public function down(): void
    {
        $this->table('defaultInstancePositions')->drop()->save();
        $this->table('instances')->removeColumn('instances_modules')->update();
    }
}
