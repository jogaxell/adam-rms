<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** What a crew, vehicle or other resource booking costs the business, such as a freelancer or a rented van. Internal, for the margin */
final class ResourceCosts extends AbstractMigration
{
    public function change(): void
    {
        $this->table('projectsResources')
            ->addColumn('projectsResources_cost', 'biginteger', ['null' => true, 'after' => 'projectsResources_km', 'comment' => 'For the whole booking, in minor units; null: none entered'])
            ->update();
    }
}
