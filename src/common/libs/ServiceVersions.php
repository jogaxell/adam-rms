<?php
/**
 * The versions of what runs beside AdamRMS, for Server settings > Updates (v2): the database, and the file storage when it
 * is MinIO or Silo (its maintained successor). AdamRMS can't update them; docs/guide/install/updating.md says how to.
 * The newest versions come from endoflife.date and from Silo's releases on GitHub, kept for 12 hours in the temp folder.
 */
class ServiceVersions
{
    private const DATABASES = "https://endoflife.date/api/%s.json";
    private const SILO = "https://api.github.com/repos/pgsty/silo/releases?per_page=20";
    private const SILO_SINCE = "2026-08-06"; // Its first release under that name; before, it was the image pgsty/minio

    /**
     * @param bool $ask Whether to look up the newest versions; without it only the running ones are returned
     * @param bool $refresh Look them up again even if that was done lately
     * @return array [key, name, version (null: unknown), newest (null: unknown), status (current, update, ended or unknown), ended (date or null), guide (heading in updating.md)]
     */
    public static function all(bool $ask, bool $refresh): array
    {
        global $DBLIB;
        $running = (string) ($DBLIB->rawQueryOne("SELECT VERSION() AS version")['version'] ?? '');
        $product = stripos($running, 'mariadb') !== false ? 'mariadb' : 'mysql';
        $services = [self::database($running, $ask ? self::fetch(sprintf(self::DATABASES, $product), $refresh) : null)];
        $storage = self::storageVersion();
        if ($storage !== null) $services[] = self::storage($storage, $ask ? self::fetch(self::SILO, $refresh) : null);
        return $services;
    }

    /** @param ?array $series endoflife.date's list: [cycle, latest, eol (a date, or false), lts] */
    public static function database(string $running, ?array $series): array
    {
        $isMaria = stripos($running, 'mariadb') !== false;
        // "5.5.5-10.11.6-MariaDB" is how some report 10.11.6
        preg_match('/^(?:5\.5\.5-)?(\d+\.\d+)\.\d+/', $running, $match);
        $version = $match ? preg_replace('/^5\.5\.5-/', '', $match[0]) : null;
        $row = ["key" => "database", "name" => $isMaria ? "MariaDB" : "MySQL", "version" => $version, "newest" => null, "status" => "unknown", "ended" => null, "guide" => "database"];
        $series = array_filter($series ?? [], fn($entry) => is_array($entry) and isset($entry['cycle'], $entry['latest']));
        $own = array_values(array_filter($series, fn($entry) => $version !== null and (string) $entry['cycle'] === $match[1]))[0] ?? null;
        if (!$own) return $row;
        $over = fn($entry) => is_string($entry['eol'] ?? null) and strtotime($entry['eol']) < time();
        if ($over($own)) {
            // The next one with long support, as a database is updated one step at a time
            $next = array_filter($series, fn($entry) => !$over($entry) and !empty($entry['lts']) and version_compare((string) $entry['cycle'], $match[1], '>'));
            usort($next, fn($a, $b) => version_compare((string) $a['cycle'], (string) $b['cycle']));
            return ["newest" => $next ? (string) $next[0]['latest'] : (string) $own['latest'], "status" => "ended", "ended" => $own['eol']] + $row;
        }
        return ["newest" => (string) $own['latest'], "status" => version_compare((string) $own['latest'], $version, '>') ? "update" : "current"] + $row;
    }

    /** @param string $running "2026-08-06T00:00:00Z", or "" when MinIO didn't say. @param ?array $releases GitHub's list */
    public static function storage(string $running, ?array $releases): array
    {
        $day = preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $running) ? substr($running, 0, 10) : null;
        $row = ["key" => "storage", "name" => ($day !== null and $day >= self::SILO_SINCE) ? "Silo (MinIO)" : "MinIO", "version" => $day, "newest" => null, "status" => "unknown", "ended" => null, "guide" => "minio"];
        $newest = "";
        foreach ($releases ?? [] as $release) {
            if (!is_array($release) or !empty($release['draft']) or !empty($release['prerelease'])) continue;
            if (preg_match('/^RELEASE\.(\d{4}-\d\d-\d\d)T(\d\d)-(\d\d)-(\d\d)Z$/', (string) ($release['tag_name'] ?? ''), $match)) $newest = max($newest, "$match[1]T$match[2]:$match[3]:$match[4]Z");
        }
        if ($newest === "") return $row;
        return ["newest" => substr($newest, 0, 10), "status" => $day === null ? "unknown" : ($newest > $running ? "update" : "current")] + $row;
    }

    /** MinIO's version, "" when it doesn't tell (the storage user needs admin:ServerInfo), or null when files aren't kept in a MinIO */
    private static function storageVersion(): ?string
    {
        global $CONFIGCLASS;
        if ($CONFIGCLASS->get('FILES_ENABLED') !== 'Enabled' or strcasecmp(trim((string) $CONFIGCLASS->get('FILES_STORAGE_DRIVER')), "Local") === 0) return null;
        $endpoint = rtrim((string) $CONFIGCLASS->get('AWS_S3_SERVER_ENDPOINT'), "/");
        if (!preg_match('#^https?://#i', $endpoint)) return null;
        $client = new GuzzleHttp\Client(['http_errors' => false, 'timeout' => 5, 'connect_timeout' => 3, 'allow_redirects' => false]);
        try {
            // Only MinIO answers here, so nothing signed is sent to another service
            if ($client->get($endpoint . "/minio/health/live")->getStatusCode() !== 200) return null;
            $request = new GuzzleHttp\Psr7\Request('GET', $endpoint . "/minio/admin/v3/info", ['X-Amz-Content-Sha256' => hash('sha256', '')]);
            $signature = new Aws\Signature\SignatureV4('s3', (string) $CONFIGCLASS->get('AWS_S3_REGION') ?: 'us-east-1');
            $response = $client->send($signature->signRequest($request, new Aws\Credentials\Credentials((string) $CONFIGCLASS->get('AWS_S3_KEY'), (string) $CONFIGCLASS->get('AWS_S3_SECRET'))));
            if ($response->getStatusCode() !== 200) return "";
            return (string) (json_decode((string) $response->getBody(), true)['servers'][0]['version'] ?? "");
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** A JSON list from the web, or null when it can't be had */
    private static function fetch(string $url, bool $refresh): ?array
    {
        $cache = sys_get_temp_dir() . "/adamrms-versions-" . md5($url) . ".json";
        if (!$refresh and is_file($cache) and filemtime($cache) > time() - 43200) return json_decode((string) file_get_contents($cache), true) ?: null;
        $body = @file_get_contents($url, false, stream_context_create(["http" => ["timeout" => 8, "header" => "User-Agent: AdamRMS\r\nAccept: application/json\r\n"]]));
        $list = $body === false ? null : json_decode($body, true);
        if (is_array($list) and array_is_list($list) and $list) {
            @file_put_contents($cache, $body);
            return $list;
        }
        // An old answer is better than none
        return is_file($cache) ? (json_decode((string) file_get_contents($cache), true) ?: null) : null;
    }
}
