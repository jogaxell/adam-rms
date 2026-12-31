<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * External crew and companies (fork).
 *
 * - users.users_company: the company a user works for, shown next to their name where crew is chosen
 * - crewExternal: a business's people without an account (freelancers, hired-in crew), with their company and
 *   contact details, who can be assigned to crew bookings like users
 * - projectsResourcesPeople: a row is now either a user or an external person
 *
 * BUSINESS:EXTERNAL_CREW:EDIT goes to the roles that can book resources.
 */
final class ExternalCrewAndCompany extends AbstractMigration
{
    public function up(): void
    {
        $this->table('users')
            ->addColumn('users_company', 'string', ['limit' => 100, 'null' => true, 'after' => 'users_name2'])
            ->update();

        $this->table('crewExternal', ['id' => false, 'primary_key' => ['crewExternal_id'], 'collation' => 'utf8mb4_0900_ai_ci', 'encoding' => 'utf8mb4'])
            ->addColumn('crewExternal_id', 'integer', ['null' => false, 'identity' => true, 'signed' => true])
            ->addColumn('instances_id', 'integer', ['null' => false, 'signed' => true])
            ->addColumn('crewExternal_name1', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('crewExternal_name2', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('crewExternal_company', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('crewExternal_email', 'string', ['limit' => 200, 'null' => true])
            ->addColumn('crewExternal_phone', 'string', ['limit' => 50, 'null' => true])
            ->addColumn('crewExternal_notes', 'text', ['null' => true])
            ->addColumn('crewExternal_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('crewExternal_created', 'timestamp', ['null' => true, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['instances_id'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        $this->table('projectsResourcesPeople')
            ->changeColumn('users_userid', 'integer', ['null' => true, 'signed' => true])
            ->addColumn('crewExternal_id', 'integer', ['null' => true, 'signed' => true, 'after' => 'users_userid'])
            ->addIndex(['projectsResources_id', 'crewExternal_id'], ['unique' => true, 'name' => 'projectsResourcesPeople_external'])
            ->addForeignKey('crewExternal_id', 'crewExternal', 'crewExternal_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->update();

        $this->execute("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, ',BUSINESS:EXTERNAL_CREW:EDIT') WHERE FIND_IN_SET('PROJECTS:RESOURCES:EDIT', REPLACE(instancePositions_actions, ' ', '')) AND NOT FIND_IN_SET('BUSINESS:EXTERNAL_CREW:EDIT', REPLACE(instancePositions_actions, ' ', ''))");
    }

    public function down(): void
    {
        $this->execute("UPDATE instancePositions SET instancePositions_actions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', REPLACE(instancePositions_actions, ' ', ''), ','), ',BUSINESS:EXTERNAL_CREW:EDIT,', ',')) WHERE FIND_IN_SET('BUSINESS:EXTERNAL_CREW:EDIT', REPLACE(instancePositions_actions, ' ', ''))");
        // External people leave the bookings they fill (the bookings and their prices stay)
        $this->execute("DELETE FROM projectsResourcesPeople WHERE users_userid IS NULL");
        $this->table('projectsResourcesPeople')
            ->dropForeignKey('crewExternal_id')
            ->removeIndexByName('projectsResourcesPeople_external')
            ->removeColumn('crewExternal_id')
            ->changeColumn('users_userid', 'integer', ['null' => false, 'signed' => true])
            ->update();
        $this->table('crewExternal')->drop()->save();
        $this->table('users')->removeColumn('users_company')->update();
    }
}
