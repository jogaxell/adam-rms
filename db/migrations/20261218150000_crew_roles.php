<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Crew roles (fork): the business's roles (e.g. Sound engineer, Stagehand), each with a day rate. Crew is booked as
 * a resource: a role and a number of people, priced at the day rate x the number x the calendar days the resource
 * spans, which counts towards the project's staff total. People are then assigned to the booking, up to the number.
 *
 * - crewRoles: the business's roles
 * - projectsResources: the role, the number and the day rate it was booked at (kept, so changing a role's rate
 *   later doesn't change jobs already priced)
 * - projectsResourcesPeople: who fills a crew booking. The one person a resource could have so far moves there
 *
 * BUSINESS:CREW_ROLES:EDIT goes to the roles that can edit the resource types.
 */
final class CrewRoles extends AbstractMigration
{
    public function up(): void
    {
        $this->table('crewRoles', ['id' => false, 'primary_key' => ['crewRoles_id'], 'collation' => 'utf8mb4_0900_ai_ci', 'encoding' => 'utf8mb4'])
            ->addColumn('crewRoles_id', 'integer', ['null' => false, 'identity' => true, 'signed' => true])
            ->addColumn('instances_id', 'integer', ['null' => false, 'signed' => true])
            ->addColumn('crewRoles_name', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('crewRoles_dayRate', 'biginteger', ['null' => false, 'default' => 0, 'comment' => 'Price per person per day, in the currency\'s minor unit'])
            ->addColumn('crewRoles_rank', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('crewRoles_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['instances_id'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        $this->table('projectsResources')
            ->addColumn('crewRoles_id', 'integer', ['null' => true, 'signed' => true, 'after' => 'users_userid'])
            ->addColumn('projectsResources_quantity', 'integer', ['null' => false, 'default' => 1, 'after' => 'crewRoles_id', 'comment' => 'Crew: how many people'])
            ->addColumn('projectsResources_dayRate', 'biginteger', ['null' => true, 'after' => 'projectsResources_quantity', 'comment' => 'Crew: price per person per day it was booked at'])
            ->addForeignKey('crewRoles_id', 'crewRoles', 'crewRoles_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->update();

        $this->table('projectsResourcesPeople', ['id' => false, 'primary_key' => ['projectsResourcesPeople_id'], 'collation' => 'utf8mb4_0900_ai_ci', 'encoding' => 'utf8mb4'])
            ->addColumn('projectsResourcesPeople_id', 'integer', ['null' => false, 'identity' => true, 'signed' => true])
            ->addColumn('projectsResources_id', 'integer', ['null' => false, 'signed' => true])
            ->addColumn('users_userid', 'integer', ['null' => false, 'signed' => true])
            ->addColumn('projectsResourcesPeople_created', 'timestamp', ['null' => true, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['projectsResources_id', 'users_userid'], ['unique' => true])
            ->addIndex(['users_userid'])
            ->addForeignKey('projectsResources_id', 'projectsResources', 'projectsResources_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->execute("INSERT INTO projectsResourcesPeople (projectsResources_id, users_userid) SELECT projectsResources_id, users_userid FROM projectsResources WHERE users_userid IS NOT NULL");
        $this->execute("UPDATE projectsResources SET users_userid = NULL WHERE users_userid IS NOT NULL");

        $this->execute("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, ',BUSINESS:CREW_ROLES:EDIT') WHERE FIND_IN_SET('BUSINESS:RESOURCE_TYPES:EDIT', REPLACE(instancePositions_actions, ' ', '')) AND NOT FIND_IN_SET('BUSINESS:CREW_ROLES:EDIT', REPLACE(instancePositions_actions, ' ', ''))");
    }

    public function down(): void
    {
        $this->execute("UPDATE instancePositions SET instancePositions_actions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', REPLACE(instancePositions_actions, ' ', ''), ','), ',BUSINESS:CREW_ROLES:EDIT,', ',')) WHERE FIND_IN_SET('BUSINESS:CREW_ROLES:EDIT', REPLACE(instancePositions_actions, ' ', ''))");

        // The crew prices leave the projects' running staff totals (as projectFinance::crewResourcePrice works them out)
        $this->execute("UPDATE projectsFinanceCache JOIN (
                SELECT projects_id, SUM(projectsResources_dayRate * projectsResources_quantity * (DATEDIFF(DATE(projectsResources_end - INTERVAL 1 SECOND), DATE(projectsResources_start)) + 1)) AS crew
                FROM projectsResources
                WHERE projectsResources_deleted = 0 AND projectsResources_status != 'cancelled' AND crewRoles_id IS NOT NULL AND projectsResources_dayRate IS NOT NULL
                GROUP BY projects_id
            ) c ON c.projects_id = projectsFinanceCache.projects_id
            SET projectsFinanceCache.projectsFinanceCache_staffTotal = projectsFinanceCache.projectsFinanceCache_staffTotal - c.crew,
                projectsFinanceCache.projectsFinanceCache_grandTotal = projectsFinanceCache.projectsFinanceCache_grandTotal - c.crew");

        // Each booking keeps its first person
        $this->execute("UPDATE projectsResources r JOIN (SELECT projectsResources_id, MIN(projectsResourcesPeople_id) first FROM projectsResourcesPeople GROUP BY projectsResources_id) f ON f.projectsResources_id = r.projectsResources_id JOIN projectsResourcesPeople p ON p.projectsResourcesPeople_id = f.first SET r.users_userid = p.users_userid");
        $this->table('projectsResourcesPeople')->drop()->save();
        $this->table('projectsResources')
            ->dropForeignKey('crewRoles_id')
            ->removeColumn('crewRoles_id')
            ->removeColumn('projectsResources_quantity')
            ->removeColumn('projectsResources_dayRate')
            ->update();
        $this->table('crewRoles')->drop()->save();
    }
}
