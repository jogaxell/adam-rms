<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** Each user chooses the weekday names shown: English (as before) or German short names (v2 step 20) */
final class UserWeekdayNames extends AbstractMigration
{
    public function change(): void
    {
        $this->table('users')
            ->addColumn('users_weekdayNames', 'string', ['null' => false, 'default' => 'en', 'limit' => 2, 'comment' => 'en (Mon, Tue) or de (Mo, Di)'])
            ->update();
    }
}
