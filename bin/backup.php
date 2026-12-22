<?php
/**
 * Database backups (see src/common/libs/Backup/Backups.php). Run it on the server with the web server's environment -
 * in Docker with `docker compose exec`:
 *
 *   docker compose exec adamrms php bin/backup.php list
 *
 * Commands:
 *   list                         The backups, newest first
 *   create [--reason=manual]     Makes a backup now (reasons: manual, scheduled, upgrade, restore)
 *   restore <name|latest>        Replaces the database with a backup. A backup of the current state is made first.
 *        [--yes]                 Don't ask for confirmation
 *   delete <name>                Deletes a backup
 *   prune                        Deletes old backups beyond the number to keep (Backups to keep in the settings)
 *   due                          Makes a scheduled backup if one is due, then prunes (run every few minutes)
 *   upgrade                      Makes a backup if database migrations are waiting to run (used by migrate.sh)
 *
 * Exits with 0 on success, 1 if anything failed, and 2 for a usage error.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/common/libs/Config/Config.php';
require_once __DIR__ . '/../src/common/libs/Backup/Backups.php';

function usage($message = null)
{
    if ($message) fwrite(STDERR, $message . "\n\n");
    $docs = file_get_contents(__FILE__);
    preg_match('/Commands:\n(.*?)\n \*\n/s', $docs, $matches);
    fwrite(STDERR, "Usage: php bin/backup.php <command> [options]\n\n" . preg_replace('/^ \* ?/m', '', $matches[1] ?? '') . "\n");
    exit(2);
}

$command = $argv[1] ?? null;
$arguments = [];
$options = [];
foreach (array_slice($argv, 2) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $match)) $options[$match[1]] = $match[2] ?? true;
    else $arguments[] = $argument;
}
$known = ["list" => [], "create" => ["reason"], "restore" => ["yes"], "delete" => [], "prune" => [], "due" => [], "upgrade" => []];
if (!isset($known[$command])) usage($command ? "Unknown command " . $command : null);
foreach (array_keys($options) as $option) if (!in_array($option, $known[$command])) usage("Unknown option --" . $option . " for " . $command);

$DBLIB = new MysqliDb(['host' => getenv('DB_HOSTNAME'), 'username' => getenv('DB_USERNAME'), 'password' => getenv('DB_PASSWORD'), 'db' => getenv('DB_DATABASE'),
    'port' => getenv('DB_PORT') ?: 3306, 'charset' => 'utf8mb4']);
/** A connection of its own for dumping and restoring */
function connection(): mysqli
{
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = mysqli_init();
    if (!@$db->real_connect(getenv('DB_HOSTNAME'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), getenv('DB_DATABASE'), (int) (getenv('DB_PORT') ?: 3306))) {
        fwrite(STDERR, "Could not connect to the database: " . mysqli_connect_error() . "\n");
        exit(1);
    }
    return $db;
}
$log = fn($line) => print("  " . $line . "\n");

/** Whether the database has been set up and the settings can be read (on a brand-new database they can't yet) */
function configReadable(): bool
{
    $db = connection();
    $result = $db->query("SHOW TABLES LIKE 'config'");
    return $result && $result->num_rows > 0;
}

if (!configReadable()) {
    if ($command === "upgrade" or $command === "due") {
        echo "AdamRMS - No database to back up yet\n";
        exit(0);
    }
    fwrite(STDERR, "The database isn't set up yet\n");
    exit(1);
}
$CONFIGCLASS = new Config;
$CONFIG = $CONFIGCLASS->getConfigArray();

/** Makes a backup, reporting on the way; exits with 1 on failure */
function makeBackup(string $reason): array
{
    global $log;
    echo "AdamRMS - Backing up the database (" . Backups::REASONS[$reason] . ")\n";
    try {
        $backup = Backups::create(connection(), $reason, $log);
    } catch (Exception $e) {
        fwrite(STDERR, "AdamRMS - Backup failed: " . $e->getMessage() . "\n");
        exit(1);
    }
    echo "AdamRMS - Backup stored: " . $backup['name'] . "\n";
    return $backup;
}

function keep(): int
{
    global $CONFIGCLASS;
    return (int) $CONFIGCLASS->get('BACKUPS_KEEP');
}

switch ($command) {
    case "list":
        $backups = Backups::list();
        if (!$backups) echo "No backups yet\n";
        foreach ($backups as $backup) {
            printf("%s  %s UTC  %8.2f MB  %s\n", $backup['name'], gmdate("Y-m-d H:i", $backup['made']), $backup['size'] / 1048576, Backups::REASONS[$backup['reason']] ?? $backup['reason']);
        }
        exit(0);

    case "create":
        $reason = is_string($options['reason'] ?? null) ? $options['reason'] : "manual";
        if (!isset(Backups::REASONS[$reason])) usage("--reason must be one of " . implode(", ", array_keys(Backups::REASONS)));
        makeBackup($reason);
        Backups::prune(keep());
        exit(0);

    case "restore":
        if (count($arguments) !== 1) usage("Name the backup to restore, or latest");
        $backup = Backups::find($arguments[0]);
        if (!$backup) {
            fwrite(STDERR, "There is no backup " . $arguments[0] . " - see php bin/backup.php list\n");
            exit(1);
        }
        echo "This replaces the whole database with " . $backup['name'] . " (made " . gmdate("Y-m-d H:i", $backup['made']) . " UTC, version " . $backup['version'] . ").\n";
        echo "Everything changed since then is lost. A backup of the current state is made first.\n";
        if ($backup['version'] !== Backups::version()) {
            echo "\nThis backup is from version " . $backup['version'] . " and this is version " . Backups::version() . ". If it is older, the database\n";
            echo "is brought up to date again the next time the container starts. To go back to the older version instead,\n";
            echo "set the image to " . $backup['version'] . " and restore with that version's container.\n";
        }
        if (!isset($options['yes'])) {
            echo "\nType RESTORE to continue: ";
            if (trim((string) fgets(STDIN)) !== "RESTORE") {
                echo "Nothing was changed\n";
                exit(1);
            }
        }
        makeBackup("restore");
        echo "AdamRMS - Restoring " . $backup['name'] . "\n";
        try {
            Backups::restore(connection(), $backup, $log);
        } catch (Exception $e) {
            fwrite(STDERR, "AdamRMS - Restore failed: " . $e->getMessage() . "\nThe backup made just before is the way back: php bin/backup.php restore latest\n");
            exit(1);
        }
        echo "AdamRMS - Done. Restart the container (docker compose restart adamrms) so it migrates the database if needed.\n";
        exit(0);

    case "delete":
        if (count($arguments) !== 1) usage("Name the backup to delete");
        $backup = Backups::find($arguments[0]);
        if (!$backup or $arguments[0] === "latest") {
            fwrite(STDERR, "There is no backup " . $arguments[0] . "\n");
            exit(1);
        }
        exit(Backups::delete($backup) ? 0 : 1);

    case "prune":
        foreach (Backups::prune(keep()) as $name) echo "Deleted " . $name . "\n";
        exit(0);

    case "due":
        $hours = (int) $CONFIGCLASS->get('BACKUPS_INTERVAL_HOURS');
        if (!Backups::due($hours, Backups::list()[0] ?? null)) exit(0);
        makeBackup("scheduled");
        foreach (Backups::prune(keep()) as $name) echo "AdamRMS - Deleted old backup " . $name . "\n";
        exit(0);

    case "upgrade":
        // Phinx reports migrations that haven't run as "down"
        exec("php " . escapeshellarg(__DIR__ . "/../vendor/bin/phinx") . " status -e production 2>&1", $output);
        $pending = count(preg_grep('/^\s+down\s+\d{14}/', $output));
        if ($pending === 0) {
            echo "AdamRMS - Database is up to date, no backup needed\n";
            exit(0);
        }
        echo "AdamRMS - " . $pending . " database migration(s) to run\n";
        makeBackup("upgrade");
        exit(0);
}
