<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Sub-hire, margin and documents (v2 step 5): sub-hired units cover a shortage on a line, from a supplier (a client
 * with the supplier mark), with your cost and the dates they are picked up and returned. They go through the same
 * warehouse steps by quantity. Costs and margin need their own permission, given to whoever sees payments.
 * A job remembers when its material, dates or prices last changed, so a quote made before shows it is out of date.
 */
final class SubHire extends AbstractMigration
{
    public function up(): void
    {
        $this->table('clients')->addColumn('clients_supplier', 'boolean', ['null' => false, 'default' => false])->update();
        $this->table('projects')->addColumn('projects_changed', 'timestamp', ['null' => true, 'comment' => 'When the material, dates or prices last changed'])->update();
        $this->table('projectsSubHires', ['id' => 'projectsSubHires_id'])
            ->addColumn('projects_id', 'integer', ['null' => false])
            ->addColumn('projectsLines_id', 'integer', ['null' => false, 'signed' => false])
            ->addColumn('clients_id', 'integer', ['null' => true, 'comment' => 'The supplier'])
            ->addColumn('projectsSubHires_quantity', 'integer', ['null' => false])
            ->addColumn('projectsSubHires_reference', 'string', ['limit' => 200, 'null' => true])
            ->addColumn('projectsSubHires_pickup', 'datetime', ['null' => true])
            ->addColumn('projectsSubHires_return', 'datetime', ['null' => true])
            ->addColumn('projectsSubHires_cost', 'biginteger', ['null' => false, 'default' => 0, 'comment' => 'For the whole sub-hire, in minor units'])
            ->addColumn('projectsSubHires_prepared', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('projectsSubHires_out', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('projectsSubHires_back', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('projectsSubHires_returned', 'datetime', ['null' => true, 'comment' => 'When it went back to the supplier'])
            ->addColumn('projectsSubHires_comment', 'text', ['null' => true])
            ->addColumn('users_userid', 'integer', ['null' => true])
            ->addColumn('projectsSubHires_added', 'timestamp', ['null' => true, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('projectsSubHires_deleted', 'boolean', ['null' => false, 'default' => false])
            ->addIndex(['projects_id', 'projectsSubHires_deleted'])
            ->addIndex(['projectsLines_id'])
            ->addForeignKey('projects_id', 'projects', 'projects_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->execute("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, ',PROJECTS:PROJECT_COSTS:VIEW')
            WHERE FIND_IN_SET('PROJECTS:PROJECT_PAYMENTS:VIEW', REPLACE(instancePositions_actions, ' ', '')) AND NOT FIND_IN_SET('PROJECTS:PROJECT_COSTS:VIEW', REPLACE(instancePositions_actions, ' ', ''))");
    }

    public function down(): void
    {
        $this->execute("UPDATE instancePositions SET instancePositions_actions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', REPLACE(instancePositions_actions, ' ', ''), ','), ',PROJECTS:PROJECT_COSTS:VIEW,', ','))");
        $this->table('projectsSubHires')->drop()->save();
        $this->table('projects')->removeColumn('projects_changed')->update();
        $this->table('clients')->removeColumn('clients_supplier')->update();
    }
}
