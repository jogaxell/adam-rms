<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Crewmail (v2 step 7): a PDF for the crew with the job's details, text fields and everyone's times. Periods such as
 * Aufbau, Show and Abbau are set once per job; a crew or vehicle booking picks one. Each business can change the
 * Crewmail's texts, accent colour and logo. A job remembers when its crew bookings last changed, so the Crew tab can
 * say the last Crewmail is out of date.
 */
final class Crewmail extends AbstractMigration
{
    public function up(): void
    {
        $this->table('projectsPeriods', ['id' => 'projectsPeriods_id'])
            ->addColumn('projects_id', 'integer', ['null' => false])
            ->addColumn('projectsPeriods_name', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('projectsPeriods_start', 'datetime', ['null' => false])
            ->addColumn('projectsPeriods_end', 'datetime', ['null' => false])
            ->addColumn('projectsPeriods_rank', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('projectsPeriods_deleted', 'boolean', ['null' => false, 'default' => false])
            ->addIndex(['projects_id', 'projectsPeriods_deleted'])
            ->addForeignKey('projects_id', 'projects', 'projects_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->table('projectsResources')->addColumn('projectsPeriods_id', 'integer', ['null' => true, 'signed' => false, 'after' => 'projects_id'])->update();
        $this->table('projectsCrewmailFields', ['id' => 'projectsCrewmailFields_id'])
            ->addColumn('projects_id', 'integer', ['null' => false])
            ->addColumn('projectsCrewmailFields_title', 'string', ['limit' => 200, 'null' => false])
            ->addColumn('projectsCrewmailFields_body', 'text', ['null' => true, 'limit' => \Phinx\Db\Adapter\MysqlAdapter::TEXT_MEDIUM, 'comment' => 'Paragraphs, **bold**, # headings and - lists'])
            ->addColumn('projectsCrewmailFields_rank', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('projectsCrewmailFields_deleted', 'boolean', ['null' => false, 'default' => false])
            ->addIndex(['projects_id', 'projectsCrewmailFields_deleted'])
            ->addForeignKey('projects_id', 'projects', 'projects_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->table('projects')->addColumn('projects_crewChanged', 'timestamp', ['null' => true, 'comment' => 'When crew or vehicle bookings, periods or Crewmail texts last changed'])->update();
        $this->table('instances')->addColumn('instances_crewmailSettings', 'text', ['null' => true, 'comment' => 'JSON: texts and accent colour of the Crewmail'])->update();
    }

    public function down(): void
    {
        $this->table('instances')->removeColumn('instances_crewmailSettings')->update();
        $this->table('projects')->removeColumn('projects_crewChanged')->update();
        $this->table('projectsCrewmailFields')->drop()->save();
        $this->table('projectsResources')->removeColumn('projectsPeriods_id')->update();
        $this->table('projectsPeriods')->drop()->save();
    }
}
