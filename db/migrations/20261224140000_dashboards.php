<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * v2 step 12: each user's dashboard layout in each business, and their choice of calendar look.
 *
 * users_widgets (the names of the widgets a user took off their dashboard) stays: while a user has no layout in a
 * business, their dashboard there is still built from it (see Dashboard::layout()).
 */
final class Dashboards extends AbstractMigration
{
    public function change(): void
    {
        $this->table('usersDashboards', ['id' => 'usersDashboards_id'])
            ->addColumn('users_userid', 'integer', ['null' => false])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('usersDashboards_data', 'text', ['null' => false, 'comment' => 'JSON {"cards": [{"id", "size", "hidden", "settings"}]} or {"default": true}'])
            ->addIndex(['users_userid', 'instances_id'], ['unique' => true])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->table('users')
            ->addColumn('users_calendarStyle', 'string', ['limit' => 10, 'null' => false, 'default' => 'timeline', 'comment' => 'timeline or classic'])
            ->update();
    }
}
