<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * A vehicle's driver role (fork): the crew role a driver for it is booked in. Booking the vehicle as a resource can
 * then book a driver - a vacant crew booking in that role at the same times - in one go.
 */
final class VehicleDriverRole extends AbstractMigration
{
    public function up(): void
    {
        $this->table('vehicles')
            ->addColumn('crewRoles_id', 'integer', ['null' => true, 'signed' => true, 'after' => 'vehicles_pricePerKm', 'comment' => 'The crew role its driver is booked in'])
            ->addForeignKey('crewRoles_id', 'crewRoles', 'crewRoles_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->update();
    }

    public function down(): void
    {
        $this->table('vehicles')->dropForeignKey('crewRoles_id')->removeColumn('crewRoles_id')->update();
    }
}
