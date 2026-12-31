<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Each business can change or delete the shared manufacturers, categories and category groups for itself
 * (src/common/libs/SharedLists.php). Nothing existing is touched: a business sees what it saw before.
 */
final class SharedListsCopyOnWrite extends AbstractMigration
{
    public function change(): void
    {
        $this->table('sharedOverrides', ['id' => false, 'primary_key' => ['instances_id', 'sharedOverrides_table', 'sharedOverrides_sharedId']])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('sharedOverrides_table', 'string', ['limit' => 40, 'null' => false])
            ->addColumn('sharedOverrides_sharedId', 'integer', ['null' => false, 'comment' => 'The shared row this business does not see'])
            ->addColumn('sharedOverrides_ownId', 'integer', ['null' => true, 'comment' => 'Its own copy, NULL if it deleted the row'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
    }
}
