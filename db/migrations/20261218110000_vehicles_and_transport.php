<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Vehicles and transport costs (fork).
 *
 * vehicles: a business's vans and trucks, kept apart from assets, with a licence plate, make, model, payload and a
 * price per km. A project's Finance tab charges a distance driven with one of them as a "Transport" line: a
 * payments row of type 5 with the vehicle, the km and the price per km copied at the time (payments_amount), so a
 * later price change on the vehicle doesn't change old invoices. Its total goes into projectsFinanceCache's new
 * transportTotal and the grand total.
 *
 * BUSINESS:VEHICLES:VIEW goes to every role that can view locations, BUSINESS:VEHICLES:EDIT to those that can
 * edit them.
 */
final class VehiclesAndTransport extends AbstractMigration
{
    public function up(): void
    {
        // Signed int IDs, like the rest of the schema, so payments can point at them
        $this->table('vehicles', ['id' => false, 'primary_key' => ['vehicles_id'], 'collation' => 'utf8mb4_0900_ai_ci', 'encoding' => 'utf8mb4'])
            ->addColumn('vehicles_id', 'integer', ['null' => false, 'identity' => true, 'signed' => true])
            ->addColumn('instances_id', 'integer', ['null' => false, 'signed' => true])
            ->addColumn('vehicles_name', 'string', ['limit' => 200, 'null' => false])
            ->addColumn('vehicles_licensePlate', 'string', ['limit' => 20, 'null' => true])
            ->addColumn('vehicles_brand', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('vehicles_model', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('vehicles_payloadKg', 'decimal', ['precision' => 10, 'scale' => 1, 'null' => true, 'comment' => 'Carrying capacity in kg'])
            ->addColumn('vehicles_pricePerKm', 'biginteger', ['null' => false, 'default' => 0, 'comment' => 'Price per km in minor units of the business currency'])
            ->addColumn('vehicles_notes', 'text', ['null' => true])
            ->addColumn('vehicles_archived', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('vehicles_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('vehicles_created', 'timestamp', ['null' => true, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['instances_id'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        $this->table('payments')
            ->addColumn('payments_vehicles_id', 'integer', ['null' => true, 'default' => null, 'comment' => 'Transport lines (type 5): the vehicle'])
            ->addColumn('payments_distanceKm', 'decimal', ['precision' => 10, 'scale' => 1, 'null' => true, 'default' => null, 'comment' => 'Transport lines (type 5): km driven; payments_amount is the price per km'])
            ->addForeignKey('payments_vehicles_id', 'vehicles', 'vehicles_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->update();

        $this->table('projectsFinanceCache')
            ->addColumn('projectsFinanceCache_transportTotal', 'biginteger', ['null' => true, 'default' => 0, 'after' => 'projectsFinanceCache_externalHiresTotal'])
            ->update();

        foreach (['BUSINESS:VEHICLES:VIEW' => 'LOCATIONS:VIEW', 'BUSINESS:VEHICLES:EDIT' => 'LOCATIONS:EDIT'] as $permission => $like) {
            $this->execute("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, '," . $permission . "') WHERE FIND_IN_SET('" . $like . "', REPLACE(instancePositions_actions, ' ', '')) AND NOT FIND_IN_SET('" . $permission . "', REPLACE(instancePositions_actions, ' ', ''))");
        }
    }

    public function down(): void
    {
        foreach (['BUSINESS:VEHICLES:VIEW', 'BUSINESS:VEHICLES:EDIT'] as $permission) {
            $this->execute("UPDATE instancePositions SET instancePositions_actions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', REPLACE(instancePositions_actions, ' ', ''), ','), '," . $permission . ",', ',')) WHERE FIND_IN_SET('" . $permission . "', REPLACE(instancePositions_actions, ' ', ''))");
        }
        // Transport lines can't be kept without their columns
        $this->execute("DELETE FROM payments WHERE payments_type = 5");
        $this->table('projectsFinanceCache')->removeColumn('projectsFinanceCache_transportTotal')->update();
        $this->table('payments')
            ->dropForeignKey('payments_vehicles_id')
            ->removeColumn('payments_vehicles_id')
            ->removeColumn('payments_distanceKm')
            ->update();
        $this->table('vehicles')->drop()->save();
    }
}
