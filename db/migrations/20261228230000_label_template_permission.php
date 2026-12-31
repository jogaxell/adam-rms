<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** Label templates have a permission of their own. Roles that could already assign barcodes to assets keep the designer */
final class LabelTemplatePermission extends AbstractMigration
{
    private const NEW = 'ASSETS:ASSET_BARCODES:LABEL_TEMPLATES:EDIT';
    private const LIKE = 'ASSETS:ASSET_BARCODES:EDIT:ASSOCIATE_UNNASOCIATED_BARCODES_WITH_ASSETS';
    private const LISTS = [['instancePositions', 'instancePositions_actions'], ['defaultInstancePositions', 'defaultInstancePositions_actions'], ['userInstances', 'userInstances_extraPermissions']];

    public function up(): void
    {
        foreach (self::LISTS as [$table, $column]) $this->execute("UPDATE $table SET $column = CONCAT($column, '," . self::NEW . "')
            WHERE FIND_IN_SET('" . self::LIKE . "', REPLACE($column, ' ', '')) AND NOT FIND_IN_SET('" . self::NEW . "', REPLACE($column, ' ', ''))");
    }

    public function down(): void
    {
        foreach (self::LISTS as [$table, $column]) $this->execute("UPDATE $table SET $column = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', REPLACE($column, ' ', ''), ','), '," . self::NEW . ",', ','))
            WHERE FIND_IN_SET('" . self::NEW . "', REPLACE($column, ' ', ''))");
    }
}
