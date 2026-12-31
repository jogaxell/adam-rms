<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** Each user chooses how dates and times are shown and picked (v2 step 15). Everyone starts with DD.MM.YYYY and 24 hours */
final class UserDateTimeFormat extends AbstractMigration
{
    public function change(): void
    {
        $this->table('users')
            ->addColumn('users_dateFormat', 'string', ['null' => false, 'default' => 'DD.MM.YYYY', 'limit' => 10, 'comment' => 'DD.MM.YYYY, DD/MM/YYYY, MM/DD/YYYY or YYYY-MM-DD'])
            ->addColumn('users_timeFormat', 'string', ['null' => false, 'default' => '24', 'limit' => 2, 'comment' => '24 or 12 (hour clock)'])
            ->update();
    }
}
