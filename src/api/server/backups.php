<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Backup/Backups.php';

/*
 * Database backups (v2). Needs the server permission CONFIG:SET.
 *   action=list                The backups, newest first, and the backup settings
 *   action=create              Makes a backup now (the page waits for it)
 *   action=delete, name        Deletes a backup
 *   GET ?download=<name>       Downloads a backup
 * Restoring is only done on the command line: php bin/backup.php restore <name>
 */
if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

/** A connection of its own for the dump, so the dump's snapshot doesn't touch this request's queries */
function backupConnection(): mysqli
{
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = mysqli_init();
    if (!@$db->real_connect(getenv('DB_HOSTNAME'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), getenv('DB_DATABASE'), (int) (getenv('DB_PORT') ?: 3306))) {
        finish(false, ["code" => "DB-ERROR", "message" => "Could not connect to the database for the backup"]);
    }
    return $db;
}

if (isset($_GET['download'])) {
    $backup = is_string($_GET['download']) && $_GET['download'] !== "latest" ? Backups::find($_GET['download']) : null;
    if (!$backup) {
        http_response_code(404);
        die("Backup not found");
    }
    $temporary = tempnam(sys_get_temp_dir(), "adamrms-download");
    if (!FileStorage::configured()->download($backup['key'], $temporary)) {
        @unlink($temporary);
        http_response_code(500);
        die("The backup could not be read from the file storage");
    }
    $bCMS->auditLog("BACKUP-DOWNLOAD", "backups", $backup['name'], $AUTH->data['users_userid']);
    header("Content-Type: application/gzip");
    header("Content-Length: " . filesize($temporary));
    header('Content-Disposition: attachment; filename="' . $backup['name'] . '"');
    header("Cache-Control: no-store");
    readfile($temporary);
    unlink($temporary);
    exit;
}

switch ($_POST['action'] ?? '') {
    case "list":
        $backups = Backups::list();
        finish(true, null, [
            "backups" => array_map(fn($b) => $b + ["reasonText" => Backups::REASONS[$b['reason']] ?? $b['reason']], $backups),
            "intervalHours" => (int) $CONFIGCLASS->get('BACKUPS_INTERVAL_HOURS'),
            "keep" => (int) $CONFIGCLASS->get('BACKUPS_KEEP'),
            "storage" => FileStorage::configured()->name(),
            "version" => Backups::version(),
            "overdue" => (int) $CONFIGCLASS->get('BACKUPS_INTERVAL_HOURS') > 0 && ($backups[0]['made'] ?? 0) < time() - 2 * 3600 * (int) $CONFIGCLASS->get('BACKUPS_INTERVAL_HOURS'),
        ]);
    case "create":
        set_time_limit(600);
        try {
            $backup = Backups::create(backupConnection(), "manual");
        } catch (Exception $e) {
            finish(false, ["code" => "BACKUP-FAILED", "message" => $e->getMessage()]);
        }
        Backups::prune((int) $CONFIGCLASS->get('BACKUPS_KEEP'));
        $bCMS->auditLog("BACKUP-CREATE", "backups", $backup['name'], $AUTH->data['users_userid']);
        finish(true, null, ["backup" => $backup]);
    case "delete":
        $backup = is_string($_POST['name'] ?? null) && $_POST['name'] !== "latest" ? Backups::find($_POST['name']) : null;
        if (!$backup) finish(false, ["code" => "NOT-FOUND", "message" => "That backup no longer exists"]);
        if (!Backups::delete($backup)) finish(false, ["code" => "DELETE-FAILED", "message" => "The backup could not be deleted"]);
        $bCMS->auditLog("BACKUP-DELETE", "backups", $backup['name'], $AUTH->data['users_userid']);
        finish(true);
    default:
        finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown action"]);
}

/** @OA\Post(
 *     path="/server/backups.php",
 *     summary="Database backups",
 *     description="Requires Server Permission CONFIG:SET. action=list|create|delete (name); GET download=<name> downloads one",
 *     operationId="serverBackups",
 *     tags={"server"},
 *     @OA\Response(response="200", description="backups / backup"),
 *     @OA\Parameter(name="action", in="query", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="name", in="query", required="false", @OA\Schema(type="string")),
 * )
 */
