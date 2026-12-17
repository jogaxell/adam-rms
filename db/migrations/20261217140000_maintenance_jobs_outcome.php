<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class MaintenanceJobsOutcome extends AbstractMigration
{
    public function change(): void
    {
        $this->table('maintenanceJobs')
            ->addColumn('maintenanceJobs_outcome', 'string', [
                'limit' => 200,
                'null' => true,
                'default' => null,
                'comment' => 'How the job ended, given when it was closed (e.g. "Fixed", "Beyond repair") - cleared if it is reopened',
                'after' => 'maintenanceJobs_assetsResolved',
            ])
            ->update();
    }
}
