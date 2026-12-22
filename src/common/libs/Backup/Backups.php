<?php
require_once __DIR__ . '/../FileStorage/FileStorage.php';

/**
 * Database backups made by AdamRMS itself (v2): a gzipped SQL dump of the whole database, kept under "backups/" in the
 * file storage the server already uses (the S3 bucket, or the local storage folder). Made on a schedule, before every
 * upgrade that has database migrations to run (migrate.sh), and on request. Restored with `php bin/backup.php restore`.
 *
 * Uploaded files are not in a backup: they live in the storage itself (turn on bucket versioning in MinIO / S3).
 *
 * A dump is one statement per line, so it can be restored line by line without parsing SQL. Binary values are written
 * as hex, and text is escaped by the server, so no value contains a raw line break.
 */
class Backups
{
    public const FOLDER = "backups/";
    private const NAME = '/^adamrms-(\d{8}-\d{6})-v([0-9A-Za-z.\-]+)-([a-z]+)\.sql\.gz$/';

    /** Why a backup was made: shown on the page and kept in its file name */
    public const REASONS = ["scheduled" => "Scheduled", "manual" => "Made by hand", "upgrade" => "Before an update", "restore" => "Before a restore"];

    /** The backups, newest first: [name, key, size, made (Unix time), version, reason] */
    public static function list(): array
    {
        $backups = [];
        foreach (FileStorage::configured()->list(self::FOLDER) as $file) {
            $name = basename($file['key']);
            if (!preg_match(self::NAME, $name, $match)) continue;
            $made = DateTime::createFromFormat('Ymd-His', $match[1], new DateTimeZone('UTC'));
            $backups[] = ["name" => $name, "key" => $file['key'], "size" => $file['size'], "made" => $made ? $made->getTimestamp() : $file['modified'],
                "version" => $match[2], "reason" => $match[3]];
        }
        usort($backups, fn($a, $b) => $b['made'] <=> $a['made']);
        return $backups;
    }

    /** A backup by name ("latest" for the newest), or null */
    public static function find(string $name): ?array
    {
        $backups = self::list();
        if ($name === "latest") return $backups[0] ?? null;
        foreach ($backups as $backup) if ($backup['name'] === $name) return $backup;
        return null;
    }

    /** The version this code is */
    public static function version(): string
    {
        $version = trim((string) @file_get_contents(__DIR__ . '/../../../../VERSION'));
        return preg_match('/^[0-9A-Za-z.\-]+$/', $version) ? $version : "unknown";
    }

    /**
     * Dumps the database and stores it. Returns the backup. $reason is a key of REASONS; $log gets progress lines.
     * @throws Exception when the dump or the upload fails (nothing half-written is left in the storage)
     */
    public static function create(mysqli $db, string $reason, ?callable $log = null): array
    {
        if (!isset(self::REASONS[$reason])) throw new InvalidArgumentException("Unknown reason " . $reason);
        $log ??= fn($line) => null;
        $name = "adamrms-" . gmdate("Ymd-His") . "-v" . self::version() . "-" . $reason . ".sql.gz";
        $temporary = tempnam(sys_get_temp_dir(), "adamrms-backup");
        try {
            self::dump($db, $temporary, $log);
            $log("Storing " . $name . " (" . round(filesize($temporary) / 1048576, 2) . " MB)");
            if (!FileStorage::configured()->put(self::FOLDER . $name, $temporary, "application/gzip")) throw new Exception("The backup could not be stored - check the file storage settings");
            return self::find($name) ?? ["name" => $name, "key" => self::FOLDER . $name, "size" => filesize($temporary), "made" => time(), "version" => self::version(), "reason" => $reason];
        } finally {
            @unlink($temporary);
        }
    }

    /** Writes the whole database as gzipped SQL to $file, from one consistent snapshot */
    public static function dump(mysqli $db, string $file, callable $log): void
    {
        $out = gzopen($file, "wb6");
        if (!$out) throw new Exception("Could not write " . $file);
        $write = function (string $line) use ($out) {
            if (gzwrite($out, $line . "\n") === false) throw new Exception("Could not write the backup");
        };
        $db->set_charset("utf8mb4");
        $db->query("SET time_zone = '+00:00'"); // TIMESTAMP values exactly as stored, whatever the server's zone
        $db->query("SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ");
        $db->query("START TRANSACTION WITH CONSISTENT SNAPSHOT");
        try {
            $write("-- AdamRMS backup, version " . self::version() . ", made " . gmdate("Y-m-d H:i:s") . " UTC. One statement per line.");
            $write("SET NAMES utf8mb4;");
            $write("SET time_zone='+00:00';");
            $write("SET FOREIGN_KEY_CHECKS=0;");
            $write("SET UNIQUE_CHECKS=0;");
            $write("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';");
            $tables = [];
            $result = $db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
            while ($row = $result->fetch_row()) $tables[] = $row[0];
            foreach ($tables as $table) {
                $quoted = "`" . str_replace("`", "``", $table) . "`";
                $create = $db->query("SHOW CREATE TABLE " . $quoted)->fetch_row()[1];
                $write("DROP TABLE IF EXISTS " . $quoted . ";");
                $write(str_replace(["\r\n", "\n"], " ", $create) . ";");
                // Generated columns are worked out by the server again, so they aren't written
                $statement = $db->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND EXTRA NOT LIKE '%VIRTUAL GENERATED%' AND EXTRA NOT LIKE '%STORED GENERATED%' ORDER BY ORDINAL_POSITION");
                $statement->bind_param("s", $table);
                $statement->execute();
                $names = array_column($statement->get_result()->fetch_all(), 0);
                $statement->close();
                $rows = $db->query("SELECT " . implode(",", array_map(fn($name) => "`" . str_replace("`", "``", $name) . "`", $names)) . " FROM " . $quoted, MYSQLI_USE_RESULT);
                $fields = $rows->fetch_fields();
                $binary = array_map(fn($field) => $field->charsetnr === 63 && in_array($field->type, [MYSQLI_TYPE_STRING, MYSQLI_TYPE_VAR_STRING, MYSQLI_TYPE_BLOB, MYSQLI_TYPE_TINY_BLOB, MYSQLI_TYPE_MEDIUM_BLOB, MYSQLI_TYPE_LONG_BLOB, MYSQLI_TYPE_GEOMETRY]), $fields);
                $bit = array_map(fn($field) => $field->type === MYSQLI_TYPE_BIT, $fields);
                $columns = "(" . implode(",", array_map(fn($field) => "`" . str_replace("`", "``", $field->name) . "`", $fields)) . ")";
                $batch = [];
                $length = 0;
                $count = 0;
                $flush = function () use (&$batch, &$length, $write, $quoted, $columns) {
                    if (!$batch) return;
                    $write("INSERT INTO " . $quoted . " " . $columns . " VALUES " . implode(",", $batch) . ";");
                    $batch = [];
                    $length = 0;
                };
                while ($row = $rows->fetch_row()) {
                    $values = [];
                    foreach ($row as $index => $value) {
                        if ($value === null) $values[] = "NULL";
                        elseif ($binary[$index]) $values[] = $value === "" ? "''" : "0x" . bin2hex($value);
                        elseif ($bit[$index]) $values[] = "b'" . decbin(hexdec(bin2hex($value))) . "'";
                        else $values[] = "'" . $db->real_escape_string($value) . "'";
                    }
                    $tuple = "(" . implode(",", $values) . ")";
                    $batch[] = $tuple;
                    $length += strlen($tuple);
                    $count++;
                    if ($length > 512 * 1024) $flush();
                }
                $rows->free();
                $flush();
                $log($table . ": " . $count . " rows");
            }
            $write("SET FOREIGN_KEY_CHECKS=1;");
            $write("-- End of backup");
        } finally {
            $db->query("COMMIT");
            gzclose($out);
        }
    }

    /**
     * Replaces the database with a backup: every table is dropped first, so tables added after the backup go too.
     * Only for the command line, with the app stopped or quiet. A safety backup of the current state is made first.
     */
    public static function restore(mysqli $db, array $backup, callable $log): void
    {
        $temporary = tempnam(sys_get_temp_dir(), "adamrms-restore");
        try {
            if (!FileStorage::configured()->download($backup['key'], $temporary)) throw new Exception("Could not download " . $backup['name']);
            $in = gzopen($temporary, "rb");
            if (!$in) throw new Exception("Could not read " . $backup['name']);
            $first = gzgets($in);
            if (!str_starts_with((string) $first, "-- AdamRMS backup")) throw new Exception($backup['name'] . " is not an AdamRMS backup");
            // Check the file is complete before touching anything
            $complete = false;
            while (($line = gzgets($in)) !== false) if (rtrim($line) === "-- End of backup") $complete = true;
            if (!$complete) throw new Exception($backup['name'] . " is incomplete - it was not restored");
            gzrewind($in);

            $db->set_charset("utf8mb4");
            $db->query("SET time_zone = '+00:00'");
            $db->query("SET FOREIGN_KEY_CHECKS=0");
            $existing = [];
            $result = $db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
            while ($row = $result->fetch_row()) $existing[] = "`" . str_replace("`", "``", $row[0]) . "`";
            if ($existing) {
                $log("Removing " . count($existing) . " current tables");
                if (!$db->query("DROP TABLE " . implode(",", $existing))) throw new Exception("Could not remove the current tables: " . $db->error);
            }
            $statements = 0;
            while (($line = gzgets($in, 64 * 1024 * 1024)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === "" or str_starts_with($line, "--")) continue;
                if (!$db->query($line)) throw new Exception("Statement " . ($statements + 1) . " failed: " . $db->error);
                if (++$statements % 200 === 0) $log($statements . " statements");
            }
            gzclose($in);
            $db->query("SET FOREIGN_KEY_CHECKS=1");
            $log("Restored " . $backup['name'] . " (" . $statements . " statements)");
        } finally {
            @unlink($temporary);
        }
    }

    /** Deletes a backup */
    public static function delete(array $backup): bool
    {
        return FileStorage::configured()->delete($backup['key']);
    }

    /**
     * Removes old backups beyond the number to keep. Backups made before an update or a restore are kept for twice as
     * long as the others, as they are the ones to go back to after a bad update. Returns the names removed.
     */
    public static function prune(int $keep): array
    {
        if ($keep < 1) return [];
        $removed = [];
        $routine = array_values(array_filter(self::list(), fn($b) => in_array($b['reason'], ["scheduled", "manual"], true)));
        $special = array_values(array_filter(self::list(), fn($b) => !in_array($b['reason'], ["scheduled", "manual"], true)));
        foreach ([[$routine, $keep], [$special, $keep * 2]] as [$backups, $limit]) {
            foreach (array_slice($backups, $limit) as $backup) if (self::delete($backup)) $removed[] = $backup['name'];
        }
        return $removed;
    }

    /** Whether a scheduled backup is due: backups are on and the newest one is older than the interval */
    public static function due(int $intervalHours, ?array $latest): bool
    {
        if ($intervalHours < 1) return false;
        return $latest === null or $latest['made'] <= time() - $intervalHours * 3600 + 300;
    }
}
