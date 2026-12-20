<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Custom job numbers (fork): a project can have its own job number, shown instead of its ID (the "Our Reference"
 * on documents, the project list, the sidebar). Empty means the ID is used, as before. Unique within a business.
 * Also gives PROJECTS:EDIT:JOB_NUMBER to every role that can rename projects, and makes the job number the sidebar
 * order: the new default, and for businesses still on the old default (delivery start date). Admins can change it
 * back in Business Settings.
 */
final class ProjectsJobNumber extends AbstractMigration
{
    public function up(): void
    {
        $this->table('projects')
            ->addColumn('projects_number', 'string', ['limit' => 50, 'null' => true, 'default' => null, 'after' => 'projects_name'])
            ->addIndex(['instances_id', 'projects_number'], ['unique' => true, 'name' => 'projects_instance_number'])
            ->update();
        $this->table('instances')->changeColumn('instances_projectsSidebarSort', 'string', ['null' => false, 'default' => 'jobNumber', 'limit' => 50, 'comment' => 'Order of the project list in the sidebar - a key of bCMS::projectsSorts()'])->update();
        $this->execute("UPDATE instances SET instances_projectsSidebarSort = 'jobNumber' WHERE instances_projectsSidebarSort = 'deliverStart'");
        $this->execute("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, ',PROJECTS:EDIT:JOB_NUMBER') WHERE FIND_IN_SET('PROJECTS:EDIT:NAME', REPLACE(instancePositions_actions, ' ', '')) AND NOT FIND_IN_SET('PROJECTS:EDIT:JOB_NUMBER', REPLACE(instancePositions_actions, ' ', ''))");
    }

    public function down(): void
    {
        $this->execute("UPDATE instancePositions SET instancePositions_actions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', REPLACE(instancePositions_actions, ' ', ''), ','), ',PROJECTS:EDIT:JOB_NUMBER,', ',')) WHERE FIND_IN_SET('PROJECTS:EDIT:JOB_NUMBER', REPLACE(instancePositions_actions, ' ', ''))");
        $this->execute("UPDATE instances SET instances_projectsSidebarSort = 'deliverStart' WHERE instances_projectsSidebarSort = 'jobNumber'");
        $this->table('instances')->changeColumn('instances_projectsSidebarSort', 'string', ['null' => false, 'default' => 'deliverStart', 'limit' => 50, 'comment' => 'Order of the project list in the sidebar - a key of bCMS::projectsSidebarSorts()'])->update();
        $this->table('projects')
            ->removeIndexByName('projects_instance_number')
            ->removeColumn('projects_number')
            ->update();
    }
}
