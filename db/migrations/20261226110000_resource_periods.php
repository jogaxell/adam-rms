<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Feedback round 6: a crew or vehicle booking can be for several of the job's periods, not necessarily adjacent. Each
 * has its own row here, with the time the booking covers in it. The single projectsResources.projectsPeriods_id moves
 * here; the old column is kept, unused.
 */
final class ResourcePeriods extends AbstractMigration
{
    public function up(): void
    {
        $this->table('projectsResourcesPeriods', ['id' => 'projectsResourcesPeriods_id', 'collation' => 'utf8mb4_0900_ai_ci'])
            ->addColumn('projectsResources_id', 'integer', ['null' => false])
            ->addColumn('projectsPeriods_id', 'integer', ['null' => true, 'comment' => 'Null when the period was not copied with the job'])
            ->addColumn('projectsResourcesPeriods_start', 'datetime', ['null' => false])
            ->addColumn('projectsResourcesPeriods_end', 'datetime', ['null' => false])
            ->addIndex(['projectsResources_id', 'projectsPeriods_id'], ['unique' => true])
            ->create();
        $this->execute("INSERT INTO projectsResourcesPeriods (projectsResources_id, projectsPeriods_id, projectsResourcesPeriods_start, projectsResourcesPeriods_end)
            SELECT r.projectsResources_id, r.projectsPeriods_id, r.projectsResources_start, r.projectsResources_end FROM projectsResources AS r
            INNER JOIN projectsPeriods AS p ON p.projectsPeriods_id = r.projectsPeriods_id AND p.projects_id = r.projects_id AND p.projectsPeriods_deleted = 0");
    }

    public function down(): void
    {
        $this->table('projectsResourcesPeriods')->drop()->save();
    }
}
