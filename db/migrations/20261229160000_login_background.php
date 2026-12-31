<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/** The login page's own background is an image kept in the config table, which needs more room than TEXT's 64 KB */
final class LoginBackground extends AbstractMigration
{
    public function up(): void
    {
        $this->table('config')->changeColumn('config_value', 'text', ['null' => true, 'limit' => MysqlAdapter::TEXT_MEDIUM])->update();
    }

    public function down(): void
    {
        $this->execute("DELETE FROM config WHERE config_key = 'BRANDING_LOGIN_BACKGROUND'");
        $this->table('config')->changeColumn('config_value', 'text', ['null' => true])->update();
    }
}
