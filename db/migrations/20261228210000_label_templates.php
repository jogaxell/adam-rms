<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** Label templates of a business: size, grid and what is on a label (v2 step 23). A business without any gets the starting ones when its labels are first opened */
final class LabelTemplates extends AbstractMigration
{
    public function change(): void
    {
        $this->table('labelTemplates', ['id' => 'labelTemplates_id'])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('labelTemplates_name', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('labelTemplates_design', 'text', ['limit' => \Phinx\Db\Adapter\MysqlAdapter::TEXT_MEDIUM, 'null' => false, 'comment' => 'JSON, see docs/labels.md'])
            ->addColumn('labelTemplates_added', 'timestamp', ['null' => true, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('labelTemplates_deleted', 'boolean', ['null' => false, 'default' => false])
            ->addIndex(['instances_id', 'labelTemplates_deleted'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
    }
}
