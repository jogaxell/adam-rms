<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** Each user chooses how the asset list is shown: cards (as before) or a table without images (v2 step 21) */
final class UserAssetView extends AbstractMigration
{
    public function change(): void
    {
        $this->table('users')
            ->addColumn('users_assetView', 'string', ['null' => false, 'default' => 'grid', 'limit' => 4, 'comment' => 'grid or list'])
            ->update();
    }
}
