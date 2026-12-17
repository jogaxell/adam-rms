<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class MaintenanceJobsAssetsResolved extends AbstractMigration
{
    public function change(): void
    {
        $this->table('maintenanceJobs')
            ->addColumn('maintenanceJobs_assetsResolved', 'string', [
                'limit' => 500,
                'null' => true,
                'default' => null,
                'comment' => 'Comma-separated ids of the assets on the job that are fixed: the job no longer flags or blocks them',
                'after' => 'maintenanceJobs_assets',
            ])
            ->update();
    }
}
