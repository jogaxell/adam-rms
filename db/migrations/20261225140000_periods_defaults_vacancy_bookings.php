<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Feedback round 3: a business can name the periods every new job starts with, so a period may not have its times yet;
 * periods are now shown in the order they were put in; a crew vacancy can belong to a crew booking or a period, and an
 * accepted application remembers the booking it put the person on.
 */
final class PeriodsDefaultsVacancyBookings extends AbstractMigration
{
    public function up(): void
    {
        // They were listed by time until now: keep that order as their rank
        $this->execute("UPDATE projectsPeriods INNER JOIN (
                SELECT projectsPeriods_id, ROW_NUMBER() OVER (PARTITION BY projects_id ORDER BY projectsPeriods_start, projectsPeriods_rank, projectsPeriods_id) - 1 AS place FROM projectsPeriods
            ) AS ordered ON ordered.projectsPeriods_id = projectsPeriods.projectsPeriods_id SET projectsPeriods_rank = ordered.place");
        $this->table('projectsPeriods')
            ->changeColumn('projectsPeriods_start', 'datetime', ['null' => true])
            ->changeColumn('projectsPeriods_end', 'datetime', ['null' => true])->update();
        $this->table('instances')->addColumn('instances_defaultPeriods', 'text', ['null' => true, 'comment' => 'JSON: names of the periods new jobs start with'])->update();
        $this->table('projectsVacantRoles')
            ->addColumn('projectsResources_id', 'integer', ['null' => true, 'comment' => 'The crew booking accepted people are put on'])
            ->addColumn('projectsPeriods_id', 'integer', ['null' => true, 'comment' => 'Or the period they are booked for'])->update();
        $this->table('projectsVacantRolesApplications')->addColumn('projectsResources_id', 'integer', ['null' => true, 'comment' => 'The crew booking accepting it put the person on'])->update();
    }

    public function down(): void
    {
        $this->table('projectsVacantRolesApplications')->removeColumn('projectsResources_id')->update();
        $this->table('projectsVacantRoles')->removeColumn('projectsResources_id')->removeColumn('projectsPeriods_id')->update();
        $this->table('instances')->removeColumn('instances_defaultPeriods')->update();
        $this->execute("DELETE FROM projectsPeriods WHERE projectsPeriods_start IS NULL OR projectsPeriods_end IS NULL");
        $this->table('projectsPeriods')
            ->changeColumn('projectsPeriods_start', 'datetime', ['null' => false])
            ->changeColumn('projectsPeriods_end', 'datetime', ['null' => false])->update();
    }
}
