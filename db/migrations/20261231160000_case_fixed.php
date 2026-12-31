<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Two kinds of case types: fixed ones hold particular units, the others only say which types go in, and the units are
 * chosen on each job. A case type of which no unit holds anything becomes one that isn't fixed, and the contents lines
 * booked with it become ordinary lines below the case. Going back, those stay ordinary lines.
 */
final class CaseFixed extends AbstractMigration
{
    public function up(): void
    {
        $this->table('assetTypesCases')
            ->addColumn('assetTypesCases_fixed', 'boolean', ['null' => false, 'default' => true, 'after' => 'assetTypes_id', 'comment' => 'Holds particular units. Otherwise its contents are chosen on each job'])
            ->update();
        $this->execute("UPDATE assetTypesCases SET assetTypesCases_fixed = 0 WHERE NOT EXISTS (SELECT 1 FROM assets AS unit
            INNER JOIN assets AS child ON child.assets_linkedTo = unit.assets_id AND child.assets_deleted = 0
            WHERE unit.assetTypes_id = assetTypesCases.assetTypes_id AND unit.instances_id = assetTypesCases.instances_id AND unit.assets_deleted = 0)");
        $this->execute("UPDATE projectsLines AS content INNER JOIN projectsLines AS holder ON holder.projectsLines_id = content.projectsLines_parent
            INNER JOIN assetTypesCases ON assetTypesCases.assetTypes_id = holder.assetTypes_id AND assetTypesCases.instances_id = holder.projectsLines_stockInstance AND assetTypesCases_fixed = 0
            SET content.projectsLines_included = (content.projectsLines_dayRate <=> 0 AND content.projectsLines_weekRate <=> 0), content.projectsLines_perCase = NULL
            WHERE content.projectsLines_perCase IS NOT NULL");
    }

    public function down(): void
    {
        $this->table('assetTypesCases')->removeColumn('assetTypesCases_fixed')->update();
    }
}
