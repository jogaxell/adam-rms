<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class LocationsIsWarehouse extends AbstractMigration
{
    public function change(): void
    {
        $this->table('locations')
            ->addColumn('locations_isWarehouse', 'boolean', [
                'null' => false,
                'default' => 0,
                'comment' => 'Where assets are stored - its sub-locations (shelves, bays) count as storage too',
                'after' => 'locations_archived',
            ])
            ->update();
    }
}
