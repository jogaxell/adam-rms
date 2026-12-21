<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Cases (v2 step 4): any asset can be a case. What is linked to it are its contents: fixed units can't be booked
 * without the case, the others still can. The types it comes with are its usual contents. Units packed into a case
 * for one job remember it on their assignment. Assets that already had something linked to them become cases.
 */
final class Cases extends AbstractMigration
{
    public function up(): void
    {
        $this->table('assets')
            ->addColumn('assets_isCase', 'boolean', ['null' => false, 'default' => false, 'after' => 'assets_linkedTo'])
            ->addColumn('assets_caseFixed', 'boolean', ['null' => false, 'default' => false, 'after' => 'assets_isCase', 'comment' => 'Fixed in the case it is linked to: only booked with it'])
            ->update();
        $this->table('assetsAssignments')
            ->addColumn('assetsAssignments_case', 'integer', ['null' => true, 'comment' => 'The case (asset) it was packed into for this job'])
            ->update();
        $this->execute("UPDATE assets SET assets_isCase = 1 WHERE assets_deleted = 0 AND (
            EXISTS (SELECT 1 FROM (SELECT assets_linkedTo FROM assets WHERE assets_deleted = 0 AND assets_linkedTo IS NOT NULL) AS contents WHERE contents.assets_linkedTo = assets.assets_id)
            OR EXISTS (SELECT 1 FROM assetsLinkedTypes WHERE assetsLinkedTypes.assets_id = assets.assets_id AND assetsLinkedTypes_deleted = 0))");
    }

    public function down(): void
    {
        $this->table('assetsAssignments')->removeColumn('assetsAssignments_case')->update();
        $this->table('assets')->removeColumn('assets_caseFixed')->removeColumn('assets_isCase')->update();
    }
}
