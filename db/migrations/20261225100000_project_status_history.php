<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * v2 step 15: when each project's status changed, and by whom (see ProjectStatusHistory).
 *
 * Older history is recovered from the audit log, which has had one entry per change since the start:
 * actionType UPDATE-STATUS, data "Set the status to <name>". The status before is the one of the previous entry.
 * A name no status of the business has any more (renamed since) is kept as text. The creation is taken from the
 * project's INSERT entry (projects_created was overwritten by edits before v2, so it isn't used); the status it
 * was created with is only known when it was never changed. Entries that can't be read are left out.
 */
final class ProjectStatusHistory extends AbstractMigration
{
    private const PREFIX = "Set the status to ";

    public function up(): void
    {
        // MySQL can't roll back a table: one left by an attempt that stopped halfway is made and filled again
        if ($this->hasTable('projectsStatusChanges')) $this->table('projectsStatusChanges')->drop()->save();
        $this->table('projectsStatusChanges', ['id' => 'projectsStatusChanges_id'])
            ->addColumn('projects_id', 'integer', ['null' => false])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('projectsStatusChanges_from', 'integer', ['null' => true, 'comment' => 'Status before, if known'])
            ->addColumn('projectsStatusChanges_to', 'integer', ['null' => true, 'comment' => 'Status after, if known'])
            ->addColumn('projectsStatusChanges_fromName', 'string', ['null' => true, 'limit' => 200, 'comment' => 'Only for history whose status is not known by id'])
            ->addColumn('projectsStatusChanges_toName', 'string', ['null' => true, 'limit' => 200])
            ->addColumn('users_userid', 'integer', ['null' => true, 'comment' => 'Null for the system'])
            ->addColumn('projectsStatusChanges_created', 'boolean', ['null' => false, 'default' => false, 'comment' => 'The creation of the project'])
            ->addColumn('projectsStatusChanges_timestamp', 'datetime', ['null' => false])
            ->addIndex(['instances_id', 'projects_id', 'projectsStatusChanges_timestamp'])
            ->addForeignKey('projects_id', 'projects', 'projects_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('projectsStatusChanges_from', 'projectsStatuses', 'projectsStatuses_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('projectsStatusChanges_to', 'projectsStatuses', 'projectsStatuses_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();
        $this->backfill();
    }

    public function down(): void
    {
        $this->table('projectsStatusChanges')->drop()->save();
    }

    private function backfill(): void
    {
        $statuses = [];
        foreach ($this->fetchAll("SELECT projectsStatuses_id, instances_id, projectsStatuses_name FROM projectsStatuses ORDER BY projectsStatuses_deleted DESC, projectsStatuses_id DESC") as $status) {
            $statuses[$status['instances_id']][$this->key($status['projectsStatuses_name'])] = (int) $status['projectsStatuses_id']; // A current one wins over a deleted one
        }

        $changes = []; // projects_id => its UPDATE-STATUS entries, in order
        $logged = $this->query("SELECT projects_id, auditLog_actionData AS data, auditLog_timestamp AS at, users_userid FROM auditLog
            WHERE auditLog_actionType = 'UPDATE-STATUS' AND auditLog_actionTable = 'projects' AND auditLog_deleted = 0 AND projects_id IS NOT NULL AND auditLog_timestamp > '1970-01-01'
            ORDER BY auditLog_timestamp, auditLog_id");
        while ($row = $logged->fetch(PDO::FETCH_ASSOC)) {
            if (!str_starts_with((string) $row['data'], self::PREFIX)) continue;
            $name = trim(substr($row['data'], strlen(self::PREFIX)));
            if ($name !== '') $changes[$row['projects_id']][] = ["name" => $name, "at" => $row['at'], "user" => $row['users_userid']];
        }
        $created = [];
        $inserted = $this->query("SELECT projects_id, auditLog_timestamp AS at, users_userid FROM auditLog
            WHERE auditLog_actionType = 'INSERT' AND auditLog_actionTable = 'projects' AND projects_id IS NOT NULL AND auditLog_timestamp > '1970-01-01'
            ORDER BY auditLog_timestamp, auditLog_id");
        while ($row = $inserted->fetch(PDO::FETCH_ASSOC)) $created[$row['projects_id']] ??= $row;
        $users = array_flip(array_column($this->fetchAll("SELECT users_userid FROM users"), 'users_userid'));

        $insert = $this->getAdapter()->getConnection()->prepare("INSERT INTO projectsStatusChanges (projects_id, instances_id, projectsStatusChanges_from, projectsStatusChanges_to,
            projectsStatusChanges_fromName, projectsStatusChanges_toName, users_userid, projectsStatusChanges_created, projectsStatusChanges_timestamp) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($this->fetchAll("SELECT projects_id, instances_id, projectsStatuses_id, projects_status_follow_parent FROM projects") as $project) {
            $id = $project['projects_id'];
            $instance = $project['instances_id'];
            $user = fn($userId) => isset($users[$userId]) ? $userId : null;
            if (isset($created[$id])) {
                // Sub-jobs following their parent changed status without an entry
                $status = (empty($changes[$id]) and !$project['projects_status_follow_parent']) ? $project['projectsStatuses_id'] : null;
                $insert->execute([$id, $instance, null, $status, null, null, $user($created[$id]['users_userid']), 1, $created[$id]['at']]);
            }
            $previous = [null, null]; // id, name
            foreach ($changes[$id] ?? [] as $change) {
                // Some versions stored the name HTML-escaped
                $status = $statuses[$instance][$this->key($change['name'])] ?? $statuses[$instance][$this->key(html_entity_decode($change['name'], ENT_QUOTES | ENT_HTML5))] ?? null;
                $next = [$status, $status ? null : mb_substr(mb_scrub($change['name'], 'UTF-8'), 0, 200)];
                if ($next === $previous) continue; // Saved again without a change
                $insert->execute([$id, $instance, $previous[0], $next[0], $previous[1], $next[1], $user($change['user']), 0, $change['at']]);
                $previous = $next;
            }
        }
    }

    private function key(?string $name): string
    {
        return mb_strtolower(trim((string) $name));
    }
}
