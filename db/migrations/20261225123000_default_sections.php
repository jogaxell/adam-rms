<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * The sections a business's new jobs start with (v2 feedback round 2), as a JSON list of names. Empty for businesses
 * that exist already, so nothing changes for them; new businesses get one, "Artikel" (api/instances/new.php).
 */
final class DefaultSections extends AbstractMigration
{
    public function change(): void
    {
        $this->table('instances')
            ->addColumn('instances_defaultSections', 'text', ['null' => true, 'default' => null])
            ->update();
    }
}
