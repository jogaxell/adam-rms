<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Training modules can be required for roles and people, with days to do them in and how long they stay valid.
 * userModules gets the date everything was done, and a marker on rows that began a repeat, so earlier ones are kept.
 */
final class TrainingRequired extends AbstractMigration
{
    public function change(): void
    {
        $this->table('modules')
            ->addColumn('modules_requiredGroups', 'string', ['null' => true, 'default' => null, 'limit' => 1000, 'comment' => 'instancePositions_ids that have to do it, comma separated'])
            ->addColumn('modules_requiredUsers', 'text', ['null' => true, 'default' => null, 'comment' => 'users_userids that have to do it, comma separated'])
            ->addColumn('modules_requiredSince', 'datetime', ['null' => true, 'default' => null, 'comment' => 'When it became required: the days to do it in count from here'])
            ->addColumn('modules_dueDays', 'integer', ['null' => true, 'default' => null, 'comment' => 'Days to do it in. NULL: no date'])
            ->addColumn('modules_validMonths', 'integer', ['null' => true, 'default' => null, 'comment' => 'Months until it has to be repeated. NULL: never'])
            ->update();
        $this->table('userModules')
            ->addColumn('userModules_completed', 'datetime', ['null' => true, 'default' => null, 'comment' => 'When every step was done. NULL on older rows: userModules_updated'])
            ->addColumn('userModules_repeat', 'boolean', ['null' => false, 'default' => false, 'comment' => 'Started over: earlier rows no longer count as progress'])
            ->update();
    }
}
