<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Free text lines go through the warehouse too (v2): how many of a line are picked, out and back, counted as sub-hired
 * units are. projectsLines_dispatch switches it off for what isn't packed, such as a flat rate; the charge for a unit
 * that was written off never is.
 */
final class FreeTextDispatch extends AbstractMigration
{
    public function up(): void
    {
        $this->table('projectsLines')
            ->addColumn('projectsLines_dispatch', 'boolean', ['null' => false, 'default' => 1, 'comment' => 'Free text lines only: whether the warehouse packs it'])
            ->addColumn('projectsLines_prepared', 'integer', ['null' => false, 'default' => 0, 'comment' => 'Free text lines only: how many are picked'])
            ->addColumn('projectsLines_out', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('projectsLines_back', 'integer', ['null' => false, 'default' => 0])
            ->update();
        // As Warehouse::writeOff() adds them
        $this->execute("UPDATE projectsLines SET projectsLines_dispatch = 0 WHERE projectsLines_kind = 'text' AND projectsLines_name LIKE 'Replacement: %' AND projectsLines_comment = 'Didn\\'t come back'");
    }

    public function down(): void
    {
        $this->table('projectsLines')->removeColumn('projectsLines_dispatch')->removeColumn('projectsLines_prepared')->removeColumn('projectsLines_out')->removeColumn('projectsLines_back')->update();
    }
}
