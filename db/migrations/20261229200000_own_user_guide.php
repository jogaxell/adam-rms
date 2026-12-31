<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * The Help links open this repository's guide (docs/guide) instead of upstream's (v2). A server that saved one of
 * upstream's addresses goes back to the default, which is the new guide; an address of its own stays.
 */
final class OwnUserGuide extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("DELETE FROM config WHERE config_key = 'LINKS_USERGUIDEURL' AND config_value REGEXP '^https?://(open-source\\\\.)?adam-rms\\\\.com/'");
    }

    public function down(): void
    {
        // The address was only ever the default, saved
    }
}
