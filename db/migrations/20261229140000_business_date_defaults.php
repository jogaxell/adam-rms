<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * A business chooses how its documents write dates (instances_documentSettings: dateFormat, timeFormat, weekdays), and a
 * user who hasn't chosen (empty) sees dates that way too. Users who have an account keep what they have.
 * Weekday names on documents were those of whoever made them, so a business where at least half use German ones gets those.
 */
final class BusinessDateDefaults extends AbstractMigration
{
    private const COLUMNS = [
        "users_dateFormat" => ["DD.MM.YYYY", 10, "DD.MM.YYYY, DD/MM/YYYY, MM/DD/YYYY or YYYY-MM-DD"],
        "users_timeFormat" => ["24", 2, "24 or 12 (hour clock)"],
        "users_weekdayNames" => ["en", 2, "en (Mon, Tue) or de (Mo, Di)"],
    ];

    public function up(): void
    {
        $table = $this->table('users');
        foreach (self::COLUMNS as $column => [$old, $limit, $comment]) $table->changeColumn($column, 'string', ['null' => false, 'default' => '', 'limit' => $limit, 'comment' => $comment . '. Empty: as the business writes them']);
        $table->update();

        $german = $this->fetchAll("SELECT instances.instances_id, instances.instances_documentSettings FROM instances
            INNER JOIN instancePositions ON instancePositions.instances_id = instances.instances_id
            INNER JOIN userInstances ON userInstances.instancePositions_id = instancePositions.instancePositions_id AND userInstances.userInstances_deleted = 0
            INNER JOIN users ON users.users_userid = userInstances.users_userid AND users.users_deleted = 0
            GROUP BY instances.instances_id, instances.instances_documentSettings HAVING SUM(users.users_weekdayNames = 'de') * 2 >= COUNT(*)");
        $update = $this->getAdapter()->getConnection()->prepare("UPDATE instances SET instances_documentSettings = ? WHERE instances_id = ?");
        foreach ($german as $instance) {
            $settings = json_decode((string) $instance['instances_documentSettings'], true) ?: [];
            $update->execute([json_encode($settings + ["weekdays" => "de"], JSON_UNESCAPED_UNICODE), $instance['instances_id']]);
        }
    }

    public function down(): void
    {
        $table = $this->table('users');
        foreach (self::COLUMNS as $column => [$old, $limit, $comment]) {
            $this->execute("UPDATE users SET " . $column . " = '" . $old . "' WHERE " . $column . " = ''");
            $table->changeColumn($column, 'string', ['null' => false, 'default' => $old, 'limit' => $limit, 'comment' => $comment]);
        }
        $table->update();
    }
}
