<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * v2 step 10: server positions and permission groups become one thing, the server role (table positions), which holds
 * its permissions itself. Each role gets everything its groups gave it, so nobody's permissions change.
 *
 * The table positionsGroups and the column positions.positions_positionsGroups are NOT USED any more. They are kept
 * so that no data is lost. Extra permissions per user (userPositions_extraPermissions) work as before.
 */
final class ServerRoles extends AbstractMigration
{
    public function up(): void
    {
        $this->table('positions')->addColumn('positions_actions', 'text', ['null' => true, 'after' => 'positions_displayName',
            'comment' => 'Server permission keys of this role, comma separated'])->update();

        $groups = [];
        foreach ($this->fetchAll("SELECT positionsGroups_id, positionsGroups_actions FROM positionsGroups") as $group) {
            $groups[(int) $group['positionsGroups_id']] = explode(",", (string) $group['positionsGroups_actions']);
        }
        foreach ($this->fetchAll("SELECT positions_id, positions_positionsGroups FROM positions") as $position) {
            $actions = [];
            foreach (explode(",", (string) $position['positions_positionsGroups']) as $id) $actions = array_merge($actions, $groups[(int) $id] ?? []);
            // Keys are taken exactly as stored (only empty entries and repeats go), as that is how they were checked
            $actions = implode(",", array_unique(array_filter($actions, fn($action) => $action !== "")));
            $this->execute("UPDATE positions SET positions_actions = " . $this->getAdapter()->getConnection()->quote($actions) . " WHERE positions_id = " . (int) $position['positions_id']);
        }
    }

    public function down(): void
    {
        $this->table('positions')->removeColumn('positions_actions')->update();
    }
}
