<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Inspections (v2 step 6): checklists with intervals, assigned to asset types, and records for each unit, for DGUV V3
 * and any other regular check. Records are never changed: a correction is a new record pointing at the old one.
 * Every business gets a sample DGUV V3 template without limits or an interval, which its electrician completes.
 */
final class Inspections extends AbstractMigration
{
    /** The sample DGUV V3 checks for portable equipment: label, kind, unit, choices */
    public const DGUV_V3 = [
        ["Sichtprüfung: Gehäuse unbeschädigt", "yesno", null, null],
        ["Anschlussleitung und Stecker unbeschädigt", "yesno", null, null],
        ["Zugentlastung und Knickschutz in Ordnung", "yesno", null, null],
        ["Typenschild und Kennzeichnung lesbar", "yesno", null, null],
        ["Schutzklasse", "choice", null, [["label" => "I", "pass" => true], ["label" => "II", "pass" => true], ["label" => "III", "pass" => true]]],
        ["Schutzleiterwiderstand", "reading", "Ω", null],
        ["Isolationswiderstand", "reading", "MΩ", null],
        ["Schutzleiterstrom / Ersatzableitstrom", "reading", "mA", null],
        ["Berührungsstrom", "reading", "mA", null],
        ["Funktionsprüfung bestanden", "yesno", null, null],
        ["Messgerät (Typ, Seriennummer)", "text", null, null],
    ];

    public function up(): void
    {
        $this->table('inspectionTemplates', ['id' => 'inspectionTemplates_id'])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('inspectionTemplates_name', 'string', ['limit' => 200, 'null' => false])
            ->addColumn('inspectionTemplates_description', 'text', ['null' => true])
            ->addColumn('inspectionTemplates_intervalMonths', 'integer', ['null' => true, 'comment' => 'Months until the next inspection; null: no due date'])
            ->addColumn('inspectionTemplates_dueEffect', 'enum', ['values' => ['warn', 'block'], 'null' => false, 'default' => 'warn', 'comment' => 'What overdue, or due before a job ends, does'])
            ->addColumn('inspectionTemplates_added', 'timestamp', ['null' => true, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('inspectionTemplates_deleted', 'boolean', ['null' => false, 'default' => false])
            ->addIndex(['instances_id', 'inspectionTemplates_deleted'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->table('inspectionChecks', ['id' => 'inspectionChecks_id'])
            ->addColumn('inspectionTemplates_id', 'integer', ['null' => false, 'signed' => false])
            ->addColumn('inspectionChecks_rank', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('inspectionChecks_label', 'string', ['limit' => 300, 'null' => false])
            ->addColumn('inspectionChecks_kind', 'enum', ['values' => ['yesno', 'choice', 'text', 'reading'], 'null' => false])
            ->addColumn('inspectionChecks_choices', 'text', ['null' => true, 'comment' => 'JSON [{label, pass}] for a choice'])
            ->addColumn('inspectionChecks_unit', 'string', ['limit' => 20, 'null' => true])
            ->addColumn('inspectionChecks_min', 'decimal', ['precision' => 14, 'scale' => 4, 'null' => true])
            ->addColumn('inspectionChecks_max', 'decimal', ['precision' => 14, 'scale' => 4, 'null' => true])
            ->addColumn('inspectionChecks_deleted', 'boolean', ['null' => false, 'default' => false])
            ->addIndex(['inspectionTemplates_id', 'inspectionChecks_deleted'])
            ->addForeignKey('inspectionTemplates_id', 'inspectionTemplates', 'inspectionTemplates_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->table('inspectionTemplatesTypes', ['id' => false, 'primary_key' => ['inspectionTemplates_id', 'assetTypes_id']])
            ->addColumn('inspectionTemplates_id', 'integer', ['null' => false, 'signed' => false])
            ->addColumn('assetTypes_id', 'integer', ['null' => false])
            ->addForeignKey('inspectionTemplates_id', 'inspectionTemplates', 'inspectionTemplates_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('assetTypes_id', 'assetTypes', 'assetTypes_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->table('inspectionIntervals', ['id' => false, 'primary_key' => ['inspectionTemplates_id', 'assets_id']])
            ->addColumn('inspectionTemplates_id', 'integer', ['null' => false, 'signed' => false])
            ->addColumn('assets_id', 'integer', ['null' => false])
            ->addColumn('inspectionIntervals_months', 'integer', ['null' => false])
            ->addForeignKey('inspectionTemplates_id', 'inspectionTemplates', 'inspectionTemplates_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('assets_id', 'assets', 'assets_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->table('inspectionRecords', ['id' => 'inspectionRecords_id'])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('assets_id', 'integer', ['null' => false])
            ->addColumn('inspectionTemplates_id', 'integer', ['null' => false, 'signed' => false])
            ->addColumn('users_userid', 'integer', ['null' => false, 'comment' => 'The tester'])
            ->addColumn('inspectionRecords_timestamp', 'datetime', ['null' => false])
            ->addColumn('inspectionRecords_passed', 'boolean', ['null' => false])
            ->addColumn('inspectionRecords_answers', 'text', ['null' => false, 'comment' => 'JSON: the checks as they were, with the answers and whether each passed'])
            ->addColumn('inspectionRecords_comment', 'text', ['null' => true])
            ->addColumn('inspectionRecords_nextDue', 'datetime', ['null' => true])
            ->addColumn('inspectionRecords_corrects', 'integer', ['null' => true, 'signed' => false, 'comment' => 'The record this one corrects'])
            ->addColumn('maintenanceJobs_id', 'integer', ['null' => true, 'comment' => 'Opened because it failed'])
            ->addIndex(['assets_id', 'inspectionTemplates_id', 'inspectionRecords_timestamp'])
            ->addIndex(['instances_id'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('inspectionTemplates_id', 'inspectionTemplates', 'inspectionTemplates_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        foreach ($this->fetchAll("SELECT instances_id FROM instances") as $instance) self::addSample($this->getAdapter()->getConnection(), (int) $instance['instances_id']);

        // Who handles maintenance does inspections, and who sets up the business sets up templates
        foreach ([["MAINTENANCE_JOBS:VIEW", "INSPECTIONS:VIEW"], ["MAINTENANCE_JOBS:EDIT", "INSPECTIONS:INSPECT"], ["BUSINESS:BUSINESS_SETTINGS:EDIT", "INSPECTIONS:TEMPLATES:EDIT"]] as [$has, $gets]) {
            $this->execute("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, '," . $gets . "')
                WHERE FIND_IN_SET('" . $has . "', REPLACE(instancePositions_actions, ' ', '')) AND NOT FIND_IN_SET('" . $gets . "', REPLACE(instancePositions_actions, ' ', ''))");
        }
    }

    /** The sample DGUV V3 template, without limits or an interval */
    private static function addSample(\PDO $connection, int $instanceId): void
    {
        $connection->prepare("INSERT INTO inspectionTemplates (instances_id, inspectionTemplates_name, inspectionTemplates_description) VALUES (?, ?, ?)")
            ->execute([$instanceId, "DGUV V3 (Beispiel)", "Prüfung ortsveränderlicher elektrischer Betriebsmittel. Grenzwerte und Prüffrist legt eure Elektrofachkraft je nach Gerät und Einsatz fest."]);
        $templateId = (int) $connection->lastInsertId();
        $check = $connection->prepare("INSERT INTO inspectionChecks (inspectionTemplates_id, inspectionChecks_rank, inspectionChecks_label, inspectionChecks_kind, inspectionChecks_unit, inspectionChecks_choices) VALUES (?, ?, ?, ?, ?, ?)");
        foreach (self::DGUV_V3 as $rank => [$label, $kind, $unit, $choices]) $check->execute([$templateId, $rank, $label, $kind, $unit, $choices === null ? null : json_encode($choices, JSON_UNESCAPED_UNICODE)]);
    }

    public function down(): void
    {
        foreach (["INSPECTIONS:VIEW", "INSPECTIONS:INSPECT", "INSPECTIONS:TEMPLATES:EDIT"] as $action) {
            $this->execute("UPDATE instancePositions SET instancePositions_actions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', REPLACE(instancePositions_actions, ' ', ''), ','), '," . $action . ",', ','))");
        }
        foreach (['inspectionRecords', 'inspectionIntervals', 'inspectionTemplatesTypes', 'inspectionChecks', 'inspectionTemplates'] as $table) $this->table($table)->drop()->save();
    }
}
