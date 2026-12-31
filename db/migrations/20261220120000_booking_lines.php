<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * The tables and settings of the v2 booking (tasks/v2.md). A job's material list becomes lines ("20x XLR
 * 10m") in sections; assetsAssignments stays and says which unit is on which line. Nothing is removed here: the next
 * migration fills the lines from the existing assignments.
 */
final class BookingLines extends AbstractMigration
{
    private const ID = ['null' => false, 'signed' => true];
    private const CASCADE = ['delete' => 'CASCADE', 'update' => 'CASCADE'];
    private const SET_NULL = ['delete' => 'SET_NULL', 'update' => 'CASCADE'];

    private function newTable(string $name): \Phinx\Db\Table
    {
        return $this->table($name, ['id' => false, 'primary_key' => [$name . '_id'], 'encoding' => 'utf8mb4', 'collation' => 'utf8mb4_0900_ai_ci'])
            ->addColumn($name . '_id', 'integer', self::ID + ['identity' => true]);
    }

    public function up(): void
    {
        $this->newTable('projectsSections')
            ->addColumn('projects_id', 'integer', self::ID)
            ->addColumn('projectsSections_name', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('projectsSections_rank', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('projectsSections_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addForeignKey('projects_id', 'projects', 'projects_id', self::CASCADE)
            ->create();

        $this->newTable('projectsLines')
            ->addColumn('projects_id', 'integer', self::ID)
            ->addColumn('projectsSections_id', 'integer', ['null' => true, 'signed' => true])
            ->addColumn('projectsLines_parent', 'integer', ['null' => true, 'signed' => true, 'comment' => 'The line this one comes with, e.g. an accessory'])
            ->addColumn('projectsLines_kind', 'enum', ['values' => ['type', 'text'], 'null' => false, 'default' => 'type', 'comment' => 'type = a number of an asset type, text = free text'])
            ->addColumn('assetTypes_id', 'integer', ['null' => true, 'signed' => true])
            ->addColumn('projectsLines_stockInstance', 'integer', ['null' => true, 'signed' => true, 'comment' => 'The business whose units are booked: the job\'s own, or another one sharing its stock'])
            ->addColumn('projectsLines_name', 'string', ['limit' => 200, 'null' => true, 'comment' => 'Free text lines only'])
            ->addColumn('projectsLines_quantity', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => false, 'default' => 1, 'comment' => 'Whole numbers, except on free text lines'])
            ->addColumn('projectsLines_dayRate', 'biginteger', ['null' => true, 'comment' => 'Per unit, copied when the line was added'])
            ->addColumn('projectsLines_weekRate', 'biginteger', ['null' => true, 'comment' => 'Per unit, copied when the line was added'])
            ->addColumn('projectsLines_customPrice', 'biginteger', ['null' => true, 'comment' => 'Per unit for the whole job, instead of the rates'])
            ->addColumn('projectsLines_discount', 'double', ['null' => false, 'default' => 0, 'comment' => 'Percent'])
            ->addColumn('projectsLines_mass', 'decimal', ['precision' => 55, 'scale' => 5, 'null' => true, 'comment' => 'kg per unit, free text lines only'])
            ->addColumn('projectsLines_bufferHours', 'integer', ['null' => true, 'comment' => 'Instead of the type\'s buffer after a return; 0 ignores it'])
            ->addColumn('projectsLines_comment', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('projectsLines_rank', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('projectsLines_added', 'timestamp', ['null' => true, 'default' => null])
            ->addColumn('projectsLines_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['assetTypes_id', 'projectsLines_stockInstance'])
            ->addForeignKey('projects_id', 'projects', 'projects_id', self::CASCADE)
            ->addForeignKey('projectsSections_id', 'projectsSections', 'projectsSections_id', self::SET_NULL)
            ->addForeignKey('projectsLines_parent', 'projectsLines', 'projectsLines_id', self::SET_NULL)
            ->addForeignKey('assetTypes_id', 'assetTypes', 'assetTypes_id', self::CASCADE)
            ->addForeignKey('projectsLines_stockInstance', 'instances', 'instances_id', self::CASCADE)
            ->create();

        $this->table('assetsAssignments')
            ->addColumn('projectsLines_id', 'integer', ['null' => true, 'signed' => true, 'default' => null, 'after' => 'projects_id', 'comment' => 'The line this unit is on'])
            ->addColumn('assetsAssignments_missing', 'timestamp', ['null' => true, 'default' => null, 'comment' => 'When the unit was marked as not having come back; it can\'t be booked until this is cleared'])
            ->addForeignKey('projectsLines_id', 'projectsLines', 'projectsLines_id', self::SET_NULL)
            ->update();

        // What a job status does to the stock. Not the same as projectsStatuses_assetsReleased, which also leaves the
        // job out of a client's totals: a closed job gives its stock back but still counts for the client
        $this->table('projectsStatuses')
            ->addColumn('projectsStatuses_stockEffect', 'enum', ['values' => ['hold', 'book', 'release'], 'null' => false, 'default' => 'book', 'after' => 'projectsStatuses_assetsReleased', 'comment' => 'hold = others can still book the stock, book = it is taken, release = it is free'])
            ->update();
        $this->execute("UPDATE projectsStatuses SET projectsStatuses_stockEffect = IF(projectsStatuses_assetsReleased = 1, 'release', 'book')");

        $this->table('assetsAssignmentsStatus')
            ->addColumn('assetsAssignmentsStatus_step', 'enum', ['values' => ['pick', 'prepared', 'out', 'back'], 'null' => true, 'default' => null, 'after' => 'assetsAssignmentsStatus_name', 'comment' => 'Where a unit with this status is. NULL = not decided yet'])
            ->update();

        $this->table('assetTypes')
            ->addColumn('assetTypes_bufferHours', 'integer', ['null' => false, 'default' => 0, 'comment' => 'Hours a unit should rest after coming back. Only a hint when booking'])
            ->update();
        $this->table('instances')
            ->addColumn('instances_blockOverbooking', 'boolean', ['null' => false, 'default' => 0, 'comment' => '1 refuses a booking that is short of stock, instead of showing the shortage'])
            ->update();

        // projects_created was declared ON UPDATE CURRENT_TIMESTAMP, so every edit of a job overwrote when it was created
        $this->execute("ALTER TABLE projects MODIFY projects_created TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP");
        $this->table('projects')
            ->addColumn('projects_booked', 'timestamp', ['null' => true, 'default' => null, 'after' => 'projects_created', 'comment' => 'Since when its status books stock. If stock runs short, the job booked first keeps it'])
            ->update();
        $this->execute("UPDATE projects INNER JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id
            SET projects.projects_booked = projects.projects_created WHERE projectsStatuses.projectsStatuses_stockEffect = 'book'");
    }

    /** Takes the v2 tables away again. The assignments are as they were; lines changed since then are lost. */
    public function down(): void
    {
        $this->table('projects')->removeColumn('projects_booked')->update();
        $this->execute("ALTER TABLE projects MODIFY projects_created TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");
        $this->table('instances')->removeColumn('instances_blockOverbooking')->update();
        $this->table('assetTypes')->removeColumn('assetTypes_bufferHours')->update();
        $this->table('assetsAssignmentsStatus')->removeColumn('assetsAssignmentsStatus_step')->update();
        $this->table('projectsStatuses')->removeColumn('projectsStatuses_stockEffect')->update();
        $this->table('assetsAssignments')->dropForeignKey('projectsLines_id')->update();
        $this->table('assetsAssignments')->removeColumn('projectsLines_id')->removeColumn('assetsAssignments_missing')->update();
        $this->table('projectsLines')->drop()->save();
        $this->table('projectsSections')->drop()->save();
    }
}
