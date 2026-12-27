<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Case types (v2 step 21): an asset type can be a case with a content list, per business as types can be shared. A unit
 * of it is filled with units linked into it, which are inside: not stock of their type. Booking a case type adds its
 * contents as lines that only change with the case. A unit booked without its case is marked as taken out of it.
 *
 * Units that hold others today become filled cases: the content list of their type is what most of them hold. Every
 * unit linked into another is now inside it; how it was before is kept in assetsCaseBefore. No job's lines change.
 */
final class CaseTypes extends AbstractMigration
{
    public function up(): void
    {
        $this->table('assetTypesCases', ['id' => 'assetTypesCases_id'])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('assetTypes_id', 'integer', ['null' => false])
            ->addColumn('assetTypesCases_priceIncludes', 'boolean', ['null' => false, 'default' => false, 'comment' => 'The case carries the price of its contents'])
            ->addIndex(['instances_id', 'assetTypes_id'], ['unique' => true])
            ->create();
        $this->table('assetTypesCaseContents', ['id' => 'assetTypesCaseContents_id'])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('assetTypes_id', 'integer', ['null' => false, 'comment' => 'The case type'])
            ->addColumn('contentType_id', 'integer', ['null' => false])
            ->addColumn('assetTypesCaseContents_quantity', 'integer', ['null' => false])
            ->addIndex(['instances_id', 'assetTypes_id', 'contentType_id'], ['unique' => true])
            ->create();
        $this->table('projectsLines')
            ->addColumn('projectsLines_perCase', 'integer', ['null' => true, 'comment' => 'Contents of the case line above: how many in each case, 0 for extra units. NULL: any other line'])
            ->update();
        $this->table('assetsAssignments')
            ->addColumn('assetsAssignments_takenOut', 'integer', ['null' => true, 'comment' => 'The case (asset) it was booked without'])
            ->addIndex(['assetsAssignments_takenOut'])
            ->update();
        $this->table('assetsCaseBefore', ['id' => false, 'primary_key' => ['assets_id']])
            ->addColumn('assets_id', 'integer', ['null' => false])
            ->addColumn('assets_linkedTo', 'integer', ['null' => true])
            ->addColumn('assets_caseFixed', 'boolean', ['null' => false])
            ->create();

        $this->execute("INSERT INTO assetsCaseBefore (assets_id, assets_linkedTo, assets_caseFixed) SELECT assets_id, assets_linkedTo, assets_caseFixed FROM assets WHERE assets_linkedTo IS NOT NULL");

        // What each case unit holds today, by type
        $holds = [];
        foreach ($this->fetchAll("SELECT unit.assets_id AS unit, unit.assets_tag AS tag, unit.instances_id AS instance, unit.assetTypes_id AS type, child.assetTypes_id AS content, COUNT(*) AS quantity
            FROM assets AS unit INNER JOIN assets AS child ON child.assets_linkedTo = unit.assets_id AND child.assets_deleted = 0 AND (child.assets_endDate IS NULL OR child.assets_endDate > NOW())
            WHERE unit.assets_deleted = 0 GROUP BY unit.assets_id, child.assetTypes_id ORDER BY unit.assets_tag, unit.assets_id, child.assetTypes_id") as $row) {
            $key = (int) $row['instance'] . "-" . (int) $row['type'];
            $holds[$key][(int) $row['unit']]['tag'] = $row['tag'];
            $holds[$key][(int) $row['unit']]['contents'][(int) $row['content']] = (int) $row['quantity'];
        }
        foreach ($holds as $key => $units) {
            [$instance, $type] = array_map('intval', explode("-", $key));
            // The most common set; among equally common ones the larger
            $sets = [];
            foreach ($units as $unit) {
                $set = json_encode($unit['contents']);
                $sets[$set] ??= ["count" => 0, "size" => array_sum($unit['contents']), "contents" => $unit['contents']];
                $sets[$set]['count']++;
            }
            usort($sets, fn($a, $b) => [$b['count'], $b['size']] <=> [$a['count'], $a['size']]);
            $list = $sets[0]['contents'];
            $this->execute("INSERT INTO assetTypesCases (instances_id, assetTypes_id) VALUES ($instance, $type)");
            foreach ($list as $content => $quantity) $this->execute("INSERT INTO assetTypesCaseContents (instances_id, assetTypes_id, contentType_id, assetTypesCaseContents_quantity) VALUES ($instance, $type, " . (int) $content . ", " . (int) $quantity . ")");
            foreach ($units as $unit) {
                $missing = $extra = false;
                foreach ($list + $unit['contents'] as $content => $ignored) {
                    $difference = ($unit['contents'][$content] ?? 0) - ($list[$content] ?? 0);
                    $missing = $missing || $difference < 0;
                    $extra = $extra || $difference > 0;
                }
                if ($missing or $extra) $this->getOutput()->writeln("Case " . $unit['tag'] . " (type $type, business $instance): " . implode(" and ", array_filter([$missing ? "incomplete" : null, $extra ? "extra" : null])));
            }
        }
        // Cases without contents, such as those packed per job, stay cases
        $this->execute("INSERT IGNORE INTO assetTypesCases (instances_id, assetTypes_id)
            SELECT DISTINCT instances_id, assetTypes_id FROM assets WHERE assets_isCase = 1 AND assets_deleted = 0
            AND NOT EXISTS (SELECT 1 FROM assetsLinkedTypes WHERE assetsLinkedTypes.assets_id = assets.assets_id AND assetsLinkedTypes_deleted = 0)");
        $this->execute("UPDATE assets AS unit INNER JOIN assetTypesCases ON assetTypesCases.instances_id = unit.instances_id AND assetTypesCases.assetTypes_id = unit.assetTypes_id SET unit.assets_isCase = 1");

        // Everything linked into a unit is inside it
        $this->execute("UPDATE assets AS child INNER JOIN assetsCaseBefore AS link ON link.assets_id = child.assets_id
            INNER JOIN assets AS unit ON unit.assets_id = child.assets_linkedTo AND unit.assets_deleted = 0 SET child.assets_caseFixed = 1");
        // What a job holds of a case's contents without the case itself was booked without it
        $this->execute("UPDATE assetsAssignments INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id AND assets.assets_caseFixed = 1 AND assets.assets_linkedTo IS NOT NULL
            SET assetsAssignments.assetsAssignments_takenOut = assets.assets_linkedTo
            WHERE assetsAssignments_deleted = 0 AND assetsAssignments.projectsLines_id IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM (SELECT projects_id, assets_id FROM assetsAssignments WHERE assetsAssignments_deleted = 0 AND projectsLines_id IS NOT NULL) AS holder
                WHERE holder.projects_id = assetsAssignments.projects_id AND holder.assets_id = assets.assets_linkedTo)");
    }

    public function down(): void
    {
        $this->execute("UPDATE assets INNER JOIN assetsCaseBefore AS link ON link.assets_id = assets.assets_id SET assets.assets_caseFixed = link.assets_caseFixed");
        $this->table('assetsCaseBefore')->drop()->save();
        $this->table('assetsAssignments')->removeColumn('assetsAssignments_takenOut')->update();
        $this->table('projectsLines')->removeColumn('projectsLines_perCase')->update();
        $this->table('assetTypesCaseContents')->drop()->save();
        $this->table('assetTypesCases')->drop()->save();
    }
}
