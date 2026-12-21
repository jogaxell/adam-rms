<?php

use Phinx\Seed\AbstractSeed;

class PositionsSeeder extends AbstractSeed
{
    /**
     * Run Method.
     *
     * Write your database seeder using this method.
     *
     * More information on writing seeders is available here:
     * https://book.cakephp.org/phinx/0/en/seeding.html
     */
    public function run(): void
    {
        require_once __DIR__ . '/../../src/common/libs/Auth/serverActions.php';
        $positionGroups = [
            [
                "positionsGroups_id" => 1,
                "positionsGroups_name" => "Administrator",
                "positionsGroups_actions" => implode(",", array_keys($serverActions))
            ],
            // v2: support staff and read-only access
            ["positionsGroups_id" => 2, "positionsGroups_name" => "Support", "positionsGroups_actions" => "USERS:VIEW,USERS:VIEW:OWN_POSITIONS,USERS:VIEW:MAILINGS,USERS:VIEW_SITE_AS,INSTANCES:VIEW,PERMISSIONS:VIEW,VIEW-AUDIT-LOG"],
            ["positionsGroups_id" => 3, "positionsGroups_name" => "Read only", "positionsGroups_actions" => "USERS:VIEW,INSTANCES:VIEW,PERMISSIONS:VIEW,VIEW-AUDIT-LOG,VIEW-ANALYTICS"],
        ];

        $positions = [
            [
                "positions_id" => 1,
                "positions_displayName" => "Super-admin",
                "positions_positionsGroups" => "1",
                "positions_rank" => 1
            ],
            ["positions_id" => 2, "positions_displayName" => "Support", "positions_positionsGroups" => "2", "positions_rank" => 2],
            ["positions_id" => 3, "positions_displayName" => "Read only", "positions_positionsGroups" => "3", "positions_rank" => 3],
        ];

        $count = $this->fetchRow('SELECT COUNT(*) AS count FROM positions');
        if ($count['count'] > 0) {
            return;
        }
        $count = $this->fetchRow('SELECT COUNT(*) AS count FROM positionsGroups');
        if ($count['count'] > 0) {
            return;
        }
        $count = $this->fetchRow('SELECT COUNT(*) AS count FROM instances');
        if ($count['count'] > 0) {
            return;
        }


        $positionsTable = $this->table('positions');
        $positionsGroupsTable = $this->table('positionsGroups');

        $positionsGroupsTable->insert($positionGroups)
            ->saveData();
        $positionsTable->insert($positions)
            ->saveData();
    }
}
