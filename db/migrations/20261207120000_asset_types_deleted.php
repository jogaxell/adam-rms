<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AssetTypesDeleted extends AbstractMigration
{
    /**
     * Change Method.
     *
     * Lets a business delete an asset type it no longer has any assets of. Like everything else it is a
     * soft delete, so past projects whose (deleted) assets point at the type still show its name.
     */
    public function change(): void
    {
        $this->table('assetTypes')
            ->addColumn('assetTypes_deleted', 'boolean', [
                'null' => false,
                'default' => 0,
                'comment' => '1 when the business deleted the type - it is hidden from pickers and searches'
            ])
            ->save();
    }
}
