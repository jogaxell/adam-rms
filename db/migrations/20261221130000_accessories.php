<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Accessories (v2 step 4): what a type comes with is always included (as every link was until now), included but can be
 * left out, or an optional extra offered when booking. A line added as an always-included accessory can't be removed
 * on its own; lines from before keep being removable.
 */
final class Accessories extends AbstractMigration
{
    public function change(): void
    {
        $this->table('assetTypesLinkedTypes')
            ->addColumn('assetTypesLinkedTypes_kind', 'enum', ['values' => ['always', 'default', 'optional'], 'null' => false, 'default' => 'always', 'after' => 'assetTypesLinkedTypes_quantity'])
            ->update();
        $this->table('projectsLines')
            ->addColumn('projectsLines_included', 'boolean', ['null' => false, 'default' => false, 'after' => 'projectsLines_parent'])
            ->update();
    }
}
