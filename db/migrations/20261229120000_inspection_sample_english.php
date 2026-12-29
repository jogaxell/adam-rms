<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * The sample inspection template was in German and named after a German rule. Samples that were never used for an
 * inspection and still have their first texts get English, general ones; limits, intervals and asset types stay.
 */
final class InspectionSampleEnglish extends AbstractMigration
{
    private const NAME = ["DGUV V3 (Beispiel)", "Electrical equipment (example)"];
    private const DESCRIPTION = ["Prüfung ortsveränderlicher elektrischer Betriebsmittel. Grenzwerte und Prüffrist legt eure Elektrofachkraft je nach Gerät und Einsatz fest.", "Safety test of portable electrical equipment. Limits and interval are set by a qualified electrician."];
    private const CHECKS = [
        "Sichtprüfung: Gehäuse unbeschädigt" => "Housing undamaged",
        "Anschlussleitung und Stecker unbeschädigt" => "Cable and plug undamaged",
        "Zugentlastung und Knickschutz in Ordnung" => "Strain relief in order",
        "Typenschild und Kennzeichnung lesbar" => "Labels readable",
        "Schutzklasse" => "Protection class",
        "Schutzleiterwiderstand" => "Protective conductor resistance",
        "Isolationswiderstand" => "Insulation resistance",
        "Schutzleiterstrom / Ersatzableitstrom" => "Protective conductor current",
        "Berührungsstrom" => "Touch current",
        "Funktionsprüfung bestanden" => "Works as it should",
        "Messgerät (Typ, Seriennummer)" => "Test device (model, serial number)",
    ];

    public function up(): void
    {
        $this->translate(self::NAME, self::DESCRIPTION, self::CHECKS);
    }

    public function down(): void
    {
        $this->translate(array_reverse(self::NAME), array_reverse(self::DESCRIPTION), array_flip(self::CHECKS));
    }

    private function translate(array $name, array $description, array $checks): void
    {
        $connection = $this->getAdapter()->getConnection();
        $run = function (string $query, array $values) use ($connection) { $statement = $connection->prepare($query); $statement->execute($values); return $statement; };
        $templates = $run("SELECT inspectionTemplates_id FROM inspectionTemplates WHERE inspectionTemplates_name = ? AND inspectionTemplates_description = ?
            AND NOT EXISTS (SELECT 1 FROM inspectionRecords WHERE inspectionRecords.inspectionTemplates_id = inspectionTemplates.inspectionTemplates_id)", [$name[0], $description[0]])->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($templates as $id) {
            $labels = $run("SELECT inspectionChecks_label FROM inspectionChecks WHERE inspectionTemplates_id = ? AND inspectionChecks_deleted = 0", [$id])->fetchAll(\PDO::FETCH_COLUMN);
            if (array_diff($labels, array_keys($checks))) continue; // Someone made it their own
            $run("UPDATE inspectionTemplates SET inspectionTemplates_name = ?, inspectionTemplates_description = ? WHERE inspectionTemplates_id = ?", [$name[1], $description[1], $id]);
            foreach ($checks as $from => $to) $run("UPDATE inspectionChecks SET inspectionChecks_label = ? WHERE inspectionTemplates_id = ? AND inspectionChecks_label = ?", [$to, $id, $from]);
        }
    }
}
