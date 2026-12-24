<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Automatic job numbers (fork): a format per business (src/common/libs/bCMS/jobNumbers.php) and the counters it
 * counts with. No format, as every business has after the upgrade, keeps the project ID as the number; no project changes.
 */
final class JobNumberFormat extends AbstractMigration
{
    public function change(): void
    {
        $this->table('instances')
            ->addColumn('instances_jobNumberFormat', 'string', ['limit' => 40, 'null' => true, 'default' => null, 'comment' => 'e.g. DV-{YY}{NNN}; NULL: the project ID'])
            ->addColumn('instances_jobNumberReset', 'string', ['limit' => 5, 'null' => false, 'default' => 'never', 'comment' => 'never, year or month'])
            ->addColumn('instances_jobNumberSubJobs', 'string', ['limit' => 7, 'null' => false, 'default' => 'own', 'comment' => 'own, letters or numbers'])
            ->update();
        $this->table('jobNumberCounters', ['id' => false, 'primary_key' => ['instances_id', 'jobNumberCounters_period']])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('jobNumberCounters_period', 'string', ['limit' => 7, 'null' => false, 'comment' => "'' when never restarting, else 2026 or 2026-12"])
            ->addColumn('jobNumberCounters_next', 'integer', ['null' => false, 'default' => 1])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
    }
}
