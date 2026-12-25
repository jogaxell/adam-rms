<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * What each chosen unit brought onto its job (v2 feedback round 3): its case contents and linked items, so that they
 * leave again when the unit is swapped, unchosen or removed. What units already on jobs brought is worked out from the
 * lines below theirs; only this new table is written.
 */
final class UnitContents extends AbstractMigration
{
    public function up(): void
    {
        $this->table('projectsUnitContents', ['id' => 'projectsUnitContents_id'])
            ->addColumn('projects_id', 'integer', ['null' => false])
            ->addColumn('assetsAssignments_id', 'integer', ['null' => true, 'comment' => 'The unit they came with; null when waiting or left behind'])
            ->addColumn('projectsUnitContents_for', 'integer', ['null' => true, 'signed' => false, 'comment' => 'On a copied job: the line whose next chosen unit they belong to'])
            ->addColumn('projectsLines_id', 'integer', ['null' => false, 'signed' => false, 'comment' => 'The line they are on'])
            ->addColumn('projectsUnitContents_quantity', 'integer', ['null' => false])
            ->addColumn('assets_id', 'integer', ['null' => true, 'comment' => 'For a unit out of the case'])
            ->addIndex(['projects_id'])
            ->addIndex(['assetsAssignments_id'])
            ->addIndex(['projectsLines_id'])
            ->addForeignKey('projects_id', 'projects', 'projects_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        // Units that are in another unit on the job, on a line below that unit's line
        $this->execute("INSERT INTO projectsUnitContents (projects_id, assetsAssignments_id, projectsLines_id, projectsUnitContents_quantity, assets_id)
            SELECT content.projects_id, MIN(carrier.assetsAssignments_id), line.projectsLines_id, 1, content.assets_id
            FROM assetsAssignments AS content
            INNER JOIN projectsLines AS line ON line.projectsLines_id = content.projectsLines_id AND line.projectsLines_deleted = 0
            INNER JOIN assets ON assets.assets_id = content.assets_id
            INNER JOIN assetsAssignments AS carrier ON carrier.assets_id = assets.assets_linkedTo AND carrier.projects_id = content.projects_id
                AND carrier.projectsLines_id = line.projectsLines_parent AND carrier.assetsAssignments_deleted = 0
            WHERE content.assetsAssignments_deleted = 0
            GROUP BY content.assetsAssignments_id, content.projects_id, line.projectsLines_id, content.assets_id");

        // Items linked to a unit by type. Left alone where the type has them as reference items too, as those are booked anyway
        $carriers = $this->fetchAll("SELECT carrier.assetsAssignments_id AS id, carrier.projects_id AS project, carrier.projectsLines_id AS line, linked.assetTypes_id AS type, linked.assetsLinkedTypes_quantity AS quantity
            FROM assetsAssignments AS carrier
            INNER JOIN assetsLinkedTypes AS linked ON linked.assets_id = carrier.assets_id AND linked.assetsLinkedTypes_deleted = 0
            INNER JOIN projects ON projects.projects_id = carrier.projects_id AND projects.instances_id = linked.instances_id
            INNER JOIN projectsLines ON projectsLines.projectsLines_id = carrier.projectsLines_id AND projectsLines.projectsLines_deleted = 0
            WHERE carrier.assetsAssignments_deleted = 0 AND NOT EXISTS (SELECT 1 FROM assetTypesLinkedTypes AS reference WHERE reference.assetTypes_id = projectsLines.assetTypes_id
                AND reference.linkedAssetTypes_id = linked.assetTypes_id AND reference.instances_id = linked.instances_id AND reference.assetTypesLinkedTypes_deleted = 0)
            ORDER BY carrier.assetsAssignments_id");
        foreach ($carriers as $carrier) {
            $child = $this->fetchRow("SELECT projectsLines_id, projectsLines_quantity - (SELECT COALESCE(SUM(projectsUnitContents_quantity), 0) FROM projectsUnitContents WHERE projectsUnitContents.projectsLines_id = projectsLines.projectsLines_id) AS spare
                FROM projectsLines WHERE projectsLines_parent = " . (int) $carrier['line'] . " AND assetTypes_id = " . (int) $carrier['type'] . " AND projectsLines_deleted = 0 HAVING spare >= 1 ORDER BY projectsLines_id LIMIT 1");
            if (!$child) continue;
            $this->execute("INSERT INTO projectsUnitContents (projects_id, assetsAssignments_id, projectsLines_id, projectsUnitContents_quantity) VALUES ("
                . (int) $carrier['project'] . ", " . (int) $carrier['id'] . ", " . (int) $child['projectsLines_id'] . ", " . (int) min($carrier['quantity'], $child['spare']) . ")");
        }
    }

    public function down(): void
    {
        $this->table('projectsUnitContents')->drop()->save();
    }
}
