<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Backup/Backups.php';

/*
 * Updates (v2). Needs the server permission CONFIG:SET.
 *   action=check    This version and the newest release (from GitHub, checked at most every 15 minutes) with its notes
 *   action=services The database and MinIO: the running and the newest version of each (ServiceVersions)
 *   action=update   Asks Watchtower (HTTP API mode) to pull the image and restart AdamRMS. The container then backs up
 *                   the database before migrating (migrate.sh). Only within the image tag in use (e.g. :2).
 */
if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$repository = trim((string) $CONFIGCLASS->get('UPDATES_REPOSITORY'));
$watchtower = rtrim(trim((string) $CONFIGCLASS->get('UPDATES_WATCHTOWER_URL')), "/");
$token = (string) $CONFIGCLASS->get('UPDATES_WATCHTOWER_TOKEN');

/** The newest releases from GitHub, cached in the temp folder */
function releases(string $repository): array
{
    if ($repository === "") return [];
    $cache = sys_get_temp_dir() . "/adamrms-releases-" . md5($repository) . ".json";
    if (is_file($cache) and filemtime($cache) > time() - 900 and empty($_POST['refresh'])) return json_decode(file_get_contents($cache), true) ?: [];
    $context = stream_context_create(["http" => ["timeout" => 10, "ignore_errors" => true, "header" => "User-Agent: AdamRMS\r\nAccept: application/vnd.github+json\r\n"]]);
    $body = @file_get_contents("https://api.github.com/repos/" . $repository . "/releases?per_page=20", false, $context);
    if ($body === false) throw new Exception("Could not reach GitHub to check for updates");
    $list = json_decode($body, true);
    if (is_array($list) and isset($list['message'])) throw new Exception("GitHub answered for " . $repository . ": " . $list['message'] . " - check Where updates come from");
    if (!is_array($list) or !array_is_list($list)) throw new Exception("GitHub's answer could not be read");
    $releases = [];
    foreach ($list as $release) {
        if (!empty($release['draft'])) continue;
        $releases[] = ["version" => ltrim((string) $release['tag_name'], "v"), "name" => (string) ($release['name'] ?: $release['tag_name']), "notes" => (string) ($release['body'] ?? ""),
            "published" => (string) $release['published_at'], "prerelease" => !empty($release['prerelease']), "url" => (string) $release['html_url']];
    }
    @file_put_contents($cache, json_encode($releases));
    return $releases;
}

switch ($_POST['action'] ?? '') {
    case "check":
        $current = Backups::version();
        try {
            $releases = releases($repository);
        } catch (Exception $e) {
            finish(false, ["code" => "CHECK-FAILED", "message" => $e->getMessage()]);
        }
        $stable = array_values(array_filter($releases, fn($r) => !$r['prerelease']));
        $latest = $stable[0] ?? null;
        $major = (int) explode(".", $current)[0];
        // What the button would bring: the newest release with the same major version as this one
        $reachable = array_values(array_filter($stable, fn($r) => (int) explode(".", $r['version'])[0] === $major));
        finish(true, null, [
            "current" => $current,
            "repository" => $repository,
            "latest" => $latest,
            "available" => $reachable && version_compare($reachable[0]['version'], $current, ">") ? $reachable[0] : null,
            "newMajor" => $latest && (int) explode(".", $latest['version'])[0] > $major ? $latest : null,
            "newer" => array_values(array_filter($stable, fn($r) => version_compare($r['version'], $current, ">"))),
            "canUpdate" => $watchtower !== "" && $token !== "",
            "lastBackup" => (function () { try { return Backups::list()[0] ?? null; } catch (\Throwable $e) { return null; } })(), // No or broken file storage: the update check still works
        ]);
    case "services":
        require_once __DIR__ . '/../../common/libs/ServiceVersions.php';
        finish(true, null, ["services" => ServiceVersions::all($repository !== "", !empty($_POST['refresh']))]); // No repository: checking is off
    case "update":
        if ($watchtower === "" or $token === "") finish(false, ["code" => "NOT-SET-UP", "message" => "Updating from here needs Watchtower: set its address and token under Backups & updates"]);
        // Watchtower answers only once the update is done, which can take minutes, and restarts this container on the
        // way; so the request is sent and not waited for
        $parts = parse_url($watchtower);
        if (!$parts or !in_array($parts['scheme'] ?? '', ["http", "https"], true) or empty($parts['host'])) finish(false, ["code" => "PARAM-ERROR", "message" => "The Watchtower address isn't valid"]);
        $port = $parts['port'] ?? (($parts['scheme'] === "https") ? 443 : 80);
        $socket = @fsockopen(($parts['scheme'] === "https" ? "ssl://" : "") . $parts['host'], $port, $errno, $error, 5);
        if (!$socket) finish(false, ["code" => "UNREACHABLE", "message" => "Could not reach Watchtower at " . $watchtower . ": " . $error]);
        fwrite($socket, "POST " . rtrim($parts['path'] ?? "", "/") . "/v1/update HTTP/1.1\r\nHost: " . $parts['host'] . "\r\nAuthorization: Bearer " . $token . "\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        stream_set_timeout($socket, 3);
        $status = fgets($socket);
        fclose($socket);
        // A quick 401 means the token is wrong; no answer within the timeout means the update is running
        if ($status !== false and preg_match('#^HTTP/\S+ (401|403)#', $status)) finish(false, ["code" => "AUTH-ERROR", "message" => "Watchtower refused the token"]);
        $bCMS->auditLog("UPDATE", "server", "Update requested from version " . Backups::version(), $AUTH->data['users_userid']);
        finish(true, null, ["started" => true]);
    default:
        finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown action"]);
}

/** @OA\Post(
 *     path="/server/updates.php",
 *     summary="Check for and start updates",
 *     description="Requires Server Permission CONFIG:SET. action=check|services|update",
 *     operationId="serverUpdates",
 *     tags={"server"},
 *     @OA\Response(response="200", description="current, latest, available, newMajor, newer, canUpdate, lastBackup / services / started"),
 *     @OA\Parameter(name="action", in="query", required="true", @OA\Schema(type="string")),
 * )
 */
