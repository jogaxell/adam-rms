<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Resource management (fork), like easyjob: a project's resources each have their own date and time - crew, a
 * vehicle, an appointment, a material delivery slot - booked from the business's resource types (presets it can
 * add to). A person or vehicle booked twice at overlapping times is flagged, not refused.
 *
 * Every existing business gets the default types. PROJECTS:RESOURCES:VIEW goes to every role that can view
 * projects, PROJECTS:RESOURCES:EDIT to those that can change a project's dates, and BUSINESS:RESOURCE_TYPES:EDIT
 * to those that can edit the business settings.
 */
final class ProjectResources extends AbstractMigration
{
    public const DEFAULT_TYPES = [
        ["Crew", "crew", "fas fa-user", "#3498db", 480],
        ["Vehicle", "vehicle", "fas fa-truck", "#e67e22", 240],
        ["Appointment", "appointment", "far fa-calendar-check", "#9b59b6", 60],
        ["Material delivery", "delivery", "fas fa-dolly", "#16a085", 60],
        ["Pick-up", "delivery", "fas fa-truck-loading", "#2c3e50", 60],
    ];

    public function up(): void
    {
        $this->table('resourceTypes', ['id' => false, 'primary_key' => ['resourceTypes_id'], 'collation' => 'utf8mb4_0900_ai_ci', 'encoding' => 'utf8mb4'])
            ->addColumn('resourceTypes_id', 'integer', ['null' => false, 'identity' => true, 'signed' => true])
            ->addColumn('instances_id', 'integer', ['null' => false, 'signed' => true])
            ->addColumn('resourceTypes_name', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('resourceTypes_kind', 'enum', ['values' => ['crew', 'vehicle', 'appointment', 'delivery', 'other'], 'null' => false, 'default' => 'other', 'comment' => 'What it can be linked to: crew a person, vehicle a vehicle, the rest a location'])
            ->addColumn('resourceTypes_icon', 'string', ['limit' => 50, 'null' => false, 'default' => 'fas fa-circle'])
            ->addColumn('resourceTypes_colour', 'string', ['limit' => 7, 'null' => false, 'default' => '#6c757d'])
            ->addColumn('resourceTypes_defaultMinutes', 'integer', ['null' => false, 'default' => 60])
            ->addColumn('resourceTypes_rank', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('resourceTypes_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['instances_id'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        $this->table('projectsResources', ['id' => false, 'primary_key' => ['projectsResources_id'], 'collation' => 'utf8mb4_0900_ai_ci', 'encoding' => 'utf8mb4'])
            ->addColumn('projectsResources_id', 'integer', ['null' => false, 'identity' => true, 'signed' => true])
            ->addColumn('projects_id', 'integer', ['null' => false, 'signed' => true])
            ->addColumn('instances_id', 'integer', ['null' => false, 'signed' => true])
            ->addColumn('resourceTypes_id', 'integer', ['null' => false, 'signed' => true])
            ->addColumn('projectsResources_title', 'string', ['limit' => 200, 'null' => true])
            ->addColumn('projectsResources_start', 'datetime', ['null' => false])
            ->addColumn('projectsResources_end', 'datetime', ['null' => false])
            ->addColumn('users_userid', 'integer', ['null' => true, 'signed' => true])
            ->addColumn('vehicles_id', 'integer', ['null' => true, 'signed' => true])
            ->addColumn('locations_id', 'integer', ['null' => true, 'signed' => true])
            ->addColumn('projectsResources_notes', 'text', ['null' => true])
            ->addColumn('projectsResources_status', 'enum', ['values' => ['planned', 'confirmed', 'cancelled'], 'null' => false, 'default' => 'planned'])
            ->addColumn('projectsResources_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('projectsResources_createdBy', 'integer', ['null' => true, 'signed' => true])
            ->addColumn('projectsResources_created', 'timestamp', ['null' => true, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['projects_id'])
            ->addIndex(['instances_id', 'projectsResources_start', 'projectsResources_end'], ['name' => 'projectsResources_timeline'])
            ->addIndex(['users_userid'])
            ->addIndex(['vehicles_id'])
            ->addForeignKey('projects_id', 'projects', 'projects_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('resourceTypes_id', 'resourceTypes', 'resourceTypes_id', ['delete' => 'RESTRICT', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('vehicles_id', 'vehicles', 'vehicles_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('locations_id', 'locations', 'locations_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();

        foreach (self::DEFAULT_TYPES as $rank => [$name, $kind, $icon, $colour, $minutes]) {
            $this->execute("INSERT INTO resourceTypes (instances_id, resourceTypes_name, resourceTypes_kind, resourceTypes_icon, resourceTypes_colour, resourceTypes_defaultMinutes, resourceTypes_rank) SELECT instances_id, " . $this->getAdapter()->getConnection()->quote($name) . ", '" . $kind . "', '" . $icon . "', '" . $colour . "', " . (int) $minutes . ", " . (int) $rank . " FROM instances");
        }

        foreach (['PROJECTS:RESOURCES:VIEW' => 'PROJECTS:VIEW', 'PROJECTS:RESOURCES:EDIT' => 'PROJECTS:EDIT:DATES', 'BUSINESS:RESOURCE_TYPES:EDIT' => 'BUSINESS:BUSINESS_SETTINGS:EDIT'] as $permission => $like) {
            $this->execute("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, '," . $permission . "') WHERE FIND_IN_SET('" . $like . "', REPLACE(instancePositions_actions, ' ', '')) AND NOT FIND_IN_SET('" . $permission . "', REPLACE(instancePositions_actions, ' ', ''))");
        }
    }

    public function down(): void
    {
        foreach (['PROJECTS:RESOURCES:VIEW', 'PROJECTS:RESOURCES:EDIT', 'BUSINESS:RESOURCE_TYPES:EDIT'] as $permission) {
            $this->execute("UPDATE instancePositions SET instancePositions_actions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', REPLACE(instancePositions_actions, ' ', ''), ','), '," . $permission . ",', ',')) WHERE FIND_IN_SET('" . $permission . "', REPLACE(instancePositions_actions, ' ', ''))");
        }
        $this->table('projectsResources')->drop()->save();
        $this->table('resourceTypes')->drop()->save();
    }
}
