<?php
require_once __DIR__ . '/../../../api/notifications/notificationTypes.php';

/* USEFUL FUNCTIONS */
class bCMS
{
  function sanitizeString($var)
  {
    global $DBLIB;
    //Setup Sanitize String Function
    //$var = strip_tags($var);
    $var = htmlspecialchars($var, ENT_NOQUOTES);
    //$var = stripslashes($var);
    return $var;
  }
  function sanitizeStringMYSQL($var)
  {
    global $DBLIB;
    return $DBLIB->escape($this->sanitizeString($var));
  }
  function randomString($length = 10, $stringonly = false)
  { //Generate a random string
    $characters = 'abcdefghkmnopqrstuvwxyzABCDEFGHKMNOPQRSTUVWXYZ';
    if (!$stringonly) $characters .= '0123456789';
    $charactersLength = strlen($characters);
    $randomString = '';
    for ($i = 0; $i < $length; $i++) {
      $randomString .= $characters[rand(0, $charactersLength - 1)];
    }
    return $randomString;
  }
  function cleanString($var)
  {
    //HTML Purification
    //$var = str_replace(array("\r", "\n"), '<br>', $var); //Replace newlines

    $config = HTMLPurifier_Config::createDefault();
    $config->set('Cache.DefinitionImpl', null);
    //$config->set('AutoFormat.Linkify', true);
    $purifier = new HTMLPurifier($config);
    return $purifier->purify($var); //NOTE THAT THIS REQUIRES THE USE OF PREPARED STATEMENTS AS IT'S NOT ESCAPED
  }
  function formatSize($bytes)
  {
    if ($bytes >= 1073741824) {
      $bytes = number_format($bytes / 1073741824, 1) . ' GB';
    } elseif ($bytes >= 100000) {
      $bytes = number_format($bytes / 1048576, 1) . ' MB';
    } elseif ($bytes >= 1024) {
      $bytes = number_format($bytes / 1024, 0) . ' KB';
    } elseif ($bytes > 1) {
      $bytes = $bytes . ' bytes';
    } elseif ($bytes == 1) {
      $bytes = $bytes . ' byte';
    } else {
      $bytes = '0 bytes';
    }
    return $bytes;
  }
  function modifyGet($array)
  {
    //Used to setup links that don't affect search terms etc.
    foreach ($array as $key => $value) {
      $_GET[$key] = $value;
    }
    return $_GET;
  }
  /** Sensitive keys that are stripped from logged payloads before storage. */
  private const SENSITIVE_KEYS = ['password', 'pass', 'newpass', 'oldpass', 'token', 'secret', 'key'];

  private function isSensitiveAuditLogKey(string $key): bool
  {
    $keyLower = strtolower($key);
    foreach (self::SENSITIVE_KEYS as $sensitiveKey) {
      $needle = strtolower($sensitiveKey);
      if (
        $keyLower === $needle ||
        str_starts_with($keyLower, $needle . '_') ||
        str_ends_with($keyLower, '_' . $needle) ||
        str_contains($keyLower, '_' . $needle . '_')
      ) {
        return true;
      }
    }

    return false;
  }

  /** Recursively remove sensitive keys (case-insensitive) from an array. */
  private function redactSensitiveData(array $data): array
  {
    foreach ($data as $key => $value) {
      if ($this->isSensitiveAuditLogKey((string)$key)) {
        unset($data[$key]);
        continue;
      }

      if (is_array($value)) {
        $data[$key] = $this->redactSensitiveData($value);
      } elseif (is_object($value)) {
        $data[$key] = $this->redactSensitiveData((array)$value);
      }
    }
    return $data;
  }

  private function encodeAuditLogArray(array $data): ?string
  {
    $data = $this->redactSensitiveData($data);
    $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    return ($encoded !== false) ? $encoded : null;
  }

  private function sanitizeJsonAuditLogString(string $data): ?string
  {
    $decoded = json_decode($data, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
      return null;
    }

    return $this->encodeAuditLogArray($decoded);
  }

  /** Prefer descriptive strings; arrays and JSON strings are redacted before storage.
   *  Never pass raw request payloads unless you explicitly want the remaining non-sensitive fields logged.
   */
  public function sanitizeLoggedPayload($payload)
  {
    if (is_array($payload)) {
      return $this->encodeAuditLogArray($payload);
    }
    if (!is_string($payload)) {
      return $payload;
    }

    $sanitizedPayload = $this->sanitizeJsonAuditLogString($payload);
    if ($sanitizedPayload !== null) {
      return $sanitizedPayload;
    }

    foreach (['{', '['] as $jsonOpeningCharacter) {
      $jsonStart = strpos($payload, $jsonOpeningCharacter);
      if ($jsonStart === false) {
        continue;
      }

      $sanitizedJsonPayload = $this->sanitizeJsonAuditLogString(substr($payload, $jsonStart));
      if ($sanitizedJsonPayload !== null) {
        return substr($payload, 0, $jsonStart) . $sanitizedJsonPayload;
      }
    }
    return $payload;
  }

  function auditLog($actionType = null, $table = null, $revelantData = null, $userid = null, $useridTo = null, $projectid = null, $targetid = null)
  { //Keep an audit trail of actions - $userid is this user, and $useridTo is who this action was done to if it was at all
    global $DBLIB;
    $revelantData = $this->sanitizeLoggedPayload($revelantData);
    $data = [
      "auditLog_actionType" => $actionType,
      "auditLog_actionTable" => $table,
      "auditLog_actionData" =>  $revelantData,
      "auditLog_timestamp" =>  date("Y-m-d H:i:s"),
      "projects_id" => $projectid,
      "auditLog_targetID" => ($targetid ? $this->sanitizeString($targetid) : null)
    ];
    if ($userid > 0) $data["users_userid"] = $this->sanitizeString($userid);
    if ($useridTo > 0) $data["auditLog_actionUserid"] = $this->sanitizeString($useridTo);

    if ($DBLIB->insert("auditLog", $data)) return true;
    else throw new Exception("Could not audit log - " . $DBLIB->getLastError());
  }
  function s3StorageUsed($instancesid)
  {
    global $DBLIB;
    $DBLIB->where("s3files.instances_id", $instancesid);
    $DBLIB->where("(s3files_meta_deleteOn IS NULL)");
    $DBLIB->where("s3files_meta_physicallyStored", 1);
    return $DBLIB->getValue("s3files", "SUM(s3files_meta_size)");
  }
  function s3SubTypeIsInInstance($typeid, $subtype)
  { //Files are listed by type and subtype (the record they're attached to) whatever business uploaded them, so an uploaded file may only be attached to the current business's records
    global $DBLIB, $AUTH;
    if (!is_numeric($typeid) or !in_array((int) $typeid, [2, 3, 4, 5, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 25, 26, 27, 28])) return false; //Only the file types AdamRMS uses (see the files docs)
    if ($subtype === null or $subtype === "") return true; //Not attached to anything
    if (!is_numeric($subtype)) return false;
    $instanceId = $AUTH->data['instance']['instances_id'];
    if (in_array($typeid, [5, 10, 15, 16, 17, 28])) return $subtype == $instanceId; //The business's own branding and public site
    if ($typeid == 9) return $subtype == $AUTH->data['users_userid'] or $AUTH->serverPermissionCheck("USERS:EDIT:THUMBNAIL"); //User thumbnails
    $records = [ // type => [table, id column, SQL limiting the table to the business]
      2 => ["assetTypes", "assetTypes_id", "(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)"], //Shared types too
      3 => ["assetTypes", "assetTypes_id", "(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)"],
      4 => ["assets", "assets_id", "assets.instances_id = ?"],
      7 => ["projects", "projects_id", "projects.instances_id = ?"],
      8 => ["maintenanceJobs", "maintenanceJobs_id", "maintenanceJobs.instances_id = ?"],
      11 => ["locations", "locations_id", "locations.instances_id = ?"],
      12 => ["modules", "modules_id", "modules.instances_id = ?"],
      13 => ["modulesSteps", "modulesSteps_id", "modulesSteps.modules_id IN (SELECT modules_id FROM modules WHERE instances_id = ?)"],
      14 => ["payments", "payments_id", "payments.projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)"],
      18 => ["projectsVacantRoles", "projectsVacantRoles_id", "projectsVacantRoles.projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)"],
      19 => ["cmsPages", "cmsPages_id", "cmsPages.instances_id = ?"],
      20 => ["projects", "projects_id", "projects.instances_id = ?"],
      21 => ["projects", "projects_id", "projects.instances_id = ?"],
      22 => ["projects", "projects_id", "projects.instances_id = ?"],
      25 => ["inspectionRecords", "inspectionRecords_id", "inspectionRecords.instances_id = ?"], //A test device's record attached to an inspection
      26 => ["inspectionRecords", "inspectionRecords_id", "inspectionRecords.instances_id = ?"], //The PDF of an inspection record
      27 => ["projects", "projects_id", "projects.instances_id = ?"], //A Crewmail version
    ];
    if (!isset($records[$typeid])) return false; //Unknown types can't be attached to anything
    [$table, $idColumn, $inBusiness] = $records[$typeid];
    $DBLIB->where($idColumn, $subtype);
    //Server admins can edit any business's (and shared) asset types
    if (!in_array($typeid, [2, 3]) or !$AUTH->serverPermissionCheck("ASSETS:EDIT:ANY_ASSET_TYPE")) $DBLIB->where($inBusiness, [$instanceId]);
    return (bool) $DBLIB->getOne($table, [$idColumn]);
  }
  function s3List($typeid, $subTypeid = false, $sort = 's3files_meta_uploaded', $sortOrder = 'ASC', $limit = null)
  {
    global $DBLIB, $CONFIG;
    $DBLIB->where("s3files_meta_type", $typeid);
    if ($subTypeid) $DBLIB->where("s3files_meta_subType", $subTypeid);
    $DBLIB->where("(s3files_meta_deleteOn >= '" . date("Y-m-d H:i:s") . "' OR s3files_meta_deleteOn IS NULL)"); //If the file is to be deleted soon or has been deleted don't let them download it
    $DBLIB->where("s3files_meta_physicallyStored", 1); //If we've lost the file or deleted it we can't actually let them download it
    $DBLIB->orderBy($sort, $sortOrder);
    $files = $DBLIB->get("s3files", $limit, ["s3files_id", "s3files_extension", "s3files_name", "s3files_meta_size", "s3files_meta_uploaded", "s3files_shareKey"]);
    //The key a share link carries is a hash of the stored one (see share.php and s3URL)
    foreach ($files as &$file) $file['s3files_shareKeyHash'] = empty($file['s3files_shareKey']) ? null : hash('sha256', $file['s3files_shareKey'] . "|" . $file['s3files_id']);
    return $files;
  }
  function s3DataUri($fileid)
  {
    /**
     * Returns a data URI for the file, upto a limit of 10MB. 
     * The PDF library used to generate PDFs from HTML requires a data URI for images, so this is used to generate them. It can accept file URLs but misses the cors preflight when sending the request so fails CORS in the browser.
     */
    $file = $this->s3Passthrough($fileid);
    if (!$file) return false;

    if ($file["type"] == "png") $type = "image/png";
    elseif ($file["type"] == "jpg") $type = "image/jpeg";
    elseif ($file["type"] == "jpeg") $type = "image/jpeg";
    elseif ($file["type"] == "jfif") $type = "image/jpeg";
    elseif ($file["type"] == "gif") $type = "image/gif";
    elseif ($file["type"] == "webp") $type = "image/webp";
    elseif ($file["type"] == "heic") $type = "image/heic";
    elseif ($file["type"] == "heif") $type = "image/heif";
    else return false; // Only supports images

    return 'data: ' . $type . ';base64,' . base64_encode($file['data']);
  }
  function s3Passthrough($fileid)
  {
    global $DBLIB;
    $DBLIB->where("s3files_id", intval($fileid));
    $DBLIB->where("(s3files_meta_deleteOn >= '" . date("Y-m-d H:i:s") . "' OR s3files_meta_deleteOn IS NULL)"); //If the file is to be deleted soon or has been deleted don't let them download it
    $DBLIB->where("s3files_meta_physicallyStored", 1); //If we've lost the file or deleted it we can't actually let them download it
    $DBLIB->where("s3files_meta_size", 10485760, "<="); //Limit files to 10mb for this function
    $file = $DBLIB->getone("s3files", ["s3files_extension", "s3files_id", "s3files_path", "s3files_filename", "s3files_storage"]);
    if (!$file) return false;

    $url = $this->s3URL($file["s3files_id"], false); //Checks the user may see the file
    if (!$url) return false;

    //Read the file from the server's side of the storage, rather than fetching the link made for browsers, which the server may not be able to reach (e.g. MinIO in Docker)
    $data = FileStorage::forFile($file)->get(FileStorage::key($file));
    if (!$data) return false;

    return [
      "data" => $data,
      "type" => $file["s3files_extension"],
      "url" => $url
    ];
  }
  function s3URL($fileid, $forceDownload = false, $expire = '+10 minutes', $shareKey = false, $size = null)
  {
    global $DBLIB, $CONFIG, $AUTH, $CONFIGCLASS;
    /*
         * File interface for the file storage (S3 or local, see FileStorage).
         *  Parameters
         *      f (required) - the file id as specified in the database
         *      d (optional, default false) - should a download be forced or should it be displayed in the browser? (if set it will download)
         *      e (optional, default 1 minute) - when should the link expire? Must be a string describing how long in words basically. If this file type has security features then it will default to 1 minute.
         */
    $fileid = $this->sanitizeString($fileid);
    if (strlen($fileid) < 1) return false;
    $DBLIB->where("s3files_id", $fileid);
    $DBLIB->where("(s3files_meta_deleteOn >= '" . date("Y-m-d H:i:s") . "' OR s3files_meta_deleteOn IS NULL)"); //If the file is to be deleted soon or has been deleted don't let them download it
    $DBLIB->where("s3files_meta_physicallyStored", 1); //If we've lost the file or deleted it we can't actually let them download it
    $file = $DBLIB->getone("s3files");
    if (!$file) return false;
    if ($expire == null or $expire === false or !is_string($expire)) $expire = '+1 minute';
    $file['expiry'] = $expire;


    // File visibility is based on their type (stored as s3files_meta_type).
    // @see https://open-source.adam-rms.com/docs/v1/contributor/files for full file types 
    // This list is also used to populate the files deletion suggestor
    // A file that requiresInstance is one that requires the user to have the same instance as the file to view that file
    // A file that is secure requires an authenticated user to view it.
    // By default, a file is both secure and requiresInstance. Types listed below are **exceptions**.
    // A file that requires an Instance implicitly means that file is secure.
    // Eg file type 9 (User Thumbnails) are secure, but do not requireInstance

    $requireInstance = !in_array($file['s3files_meta_type'], [2, 5, 9, 10, 15, 16, 17]);
    $secure = !in_array($file['s3files_meta_type'], [2, 5, 10, 15, 16, 17]);

    //File has been shared publicly, and the key matches? An unshared file has no share key, so never accept one for it
    if ($shareKey and !empty($file['s3files_shareKey']) and is_string($shareKey) and hash_equals(hash('sha256', $file['s3files_shareKey'] . "|" . $file['s3files_id']), $shareKey)) $secure = false;

    if ($secure and !$GLOBALS['AUTH']->login) return false;
    elseif ($secure and $requireInstance and $file["instances_id"] != $AUTH->data['instance']['instances_id']) return false;

    //Generate the url
    // Determine if this image will be routed through Cloudflare Image Transformation.
    // If so, omit the response-content-disposition parameter as it causes 403 errors
    // when Cloudflare fetches the origin URL.
    // Bypass Cloudflare when a download is forced so the response-content-disposition
    // attachment header is preserved and the documented `d` parameter keeps working.
    $useCloudflareTransform = (!$forceDownload && $this->isCloudflareImageTransformable($file['s3files_extension']));

    $url = FileStorage::forFile($file)->url($file, (bool) $forceDownload, $file['expiry'], !$useCloudflareTransform);
    if (!$url) return false;
    return $this->applyCloudflareImageTransform($url, $file['s3files_extension'], $size);
  }

  /**
   * Check if a file extension is an image type that can be processed by Cloudflare
   * Image Transformation, and if the transformation is configured.
   *
   * @param string $extension The file extension
   * @return bool Whether Cloudflare Image Transformation should be applied
   */
  private function isCloudflareImageTransformable($extension)
  {
    global $CONFIGCLASS;
    $imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'tiff', 'tif', 'ico'];
    return $CONFIGCLASS->get('CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN') && in_array(strtolower($extension), $imageExtensions);
  }

  /**
   * Apply Cloudflare Image Transformation to image URLs if configured.
   * The resulting URL format is: {DOMAIN}/cdn-cgi/image/onerror=redirect{SIZE_OPTIONS}/{ORIGINAL_URL}
   * The source URL is NOT encoded — Cloudflare expects a plain absolute URL.
   *
   * @param string $url The original file URL (S3 or CloudFront signed URL)
   * @param string $extension The file extension
   * @param string|null $size Optional named size (tiny, small, medium, large) for Cloudflare resizing
   * @return string The original URL, or a Cloudflare-wrapped URL for image files
   */
  private function applyCloudflareImageTransform($url, $extension, $size = null)
  {
    global $CONFIGCLASS;
    if ($this->isCloudflareImageTransformable($extension)) {
      $cfDomain = rtrim($CONFIGCLASS->get('CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN'), '/');
      $sizeOptions = '';
      $sizeMap = [
        'tiny' => ',width=50,fit=scale-down',
        'small' => ',width=100,fit=scale-down',
        'medium' => ',width=500,fit=scale-down',
        'large' => ',width=1000,fit=scale-down',
      ];
      if ($size !== null && isset($sizeMap[strtolower($size)])) {
        $sizeOptions = $sizeMap[strtolower($size)];
      }
      return $cfDomain . '/cdn-cgi/image/onerror=redirect' . $sizeOptions . '/' . $url;
    }
    return $url;
  }
  function aTag($id)
  {
    //This is an old function we no longer use - kept to save refactoring
    return $id;
  }
  function notificationSettings($userid)
  {
    global $DBLIB, $NOTIFICATIONTYPES;
    $DBLIB->where("users_userid", $userid);
    $user = $DBLIB->getone("users", ["users_email", "users_userid", "users_name1", "users_name2", "users_notificationSettings"]);
    if (!$user) return false;
    $user["users_notificationSettings"] = json_decode($user["users_notificationSettings"], true);
    if (!$user["users_notificationSettings"]) $user["users_notificationSettings"] = [];
    $configReturn = [];
    foreach ($NOTIFICATIONTYPES['TYPES'] as $type) {
      $type['methodsUser'] = [];
      foreach ($type['methods'] as $method) {
        if ($type['canDisable']) {
          foreach ($user["users_notificationSettings"] as $individualSetting) {
            if ($individualSetting['method'] == $method and $individualSetting['type'] == $type['id']) {
              $type['methodsUser'][$method] = ($individualSetting['setting'] == "true" ? true : false);
              break;
            }
          }
          if (!isset($type['methodsUser'][$method])) $type['methodsUser'][$method] = $type['default'];
        } else {
          $type['methodsUser'][$method] = true;
        }
      }
      $configReturn[$type['id']] = $type;
    }
    return ["userData" => $user, "settings" => $configReturn];
  }
  function positionIsInInstance($positionid, $instanceid)
  { //Whether the role (instance position) exists and belongs to the business
    global $DBLIB;
    if (!is_numeric($positionid)) return false;
    $DBLIB->where("instancePositions_id", $positionid);
    $DBLIB->where("instances_id", $instanceid);
    $DBLIB->where("instancePositions_deleted", 0);
    return $DBLIB->getValue("instancePositions", "COUNT(*)") > 0;
  }
  /**
   * The version shown in the footer and sent to Sentry and telemetry. H&B Branch (fork): releases are numbered
   * MAJOR.MINOR.PATCH (VERSION file in the repo root, checked against the release tag when the image is built),
   * so a release tag or the VERSION file wins over a commit hash. A leading "v" is dropped.
   */
  function getVersionNumber()
  {
    $root = __DIR__ . '/../../../';
    $read = function ($file) {
      return file_exists($file) ? ltrim(trim((string) file_get_contents($file)), "vV") : null;
    };
    $isRelease = function ($version) {
      return is_string($version) and preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', $version) === 1;
    };
    $tag = $read($root . 'version/TAG.txt');
    if ($isRelease($tag)) return $tag;
    $file = $read($root . '../VERSION');
    if ($isRelease($file)) return $file;
    if (getenv('VERSION_NUMBER')) {
      $env = ltrim(trim(getenv('VERSION_NUMBER')), "vV");
      if ($isRelease($env)) return $env;
      return substr($env, 0, 7);
    }
    if ($tag) return $tag;
    $commit = $read($root . 'version/COMMIT.txt');
    if ($commit) return $commit;
    return "Version Unknown";
  }
  function instanceLimitReachedMessage($instanceid, $type)
  { //What to tell someone who has hit a limit a server administrator set for the business. $type is user, asset or project
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceid);
    $limit = $DBLIB->getValue("instances", "instances_" . $type . "Limit");
    return "This business has reached its limit of " . $limit . " " . $type . ($limit == 1 ? "" : "s") . " set by your server administrator.";
  }
  /**
   * Delete page view and API call events (analyticsEvents) older than the ANALYTICS_RETENTION_DAYS config value.
   * At most $limit rows go in one call, oldest first, so it is cheap enough to run from an ordinary request.
   * @return int The number of events deleted
   */
  function pruneAnalyticsEvents($limit = 5000)
  {
    global $DBLIB, $CONFIG;
    $days = is_numeric($CONFIG['ANALYTICS_RETENTION_DAYS'] ?? null) ? intval($CONFIG['ANALYTICS_RETENTION_DAYS']) : 90; // Left blank means the default
    if ($days < 1) return 0; // 0 keeps events forever
    $cutoff = date("Y-m-d H:i:s", time() - ($days * 86400));
    try {
      // Events are added in time order, so if the first one is recent enough there is nothing to delete, and this avoids searching the whole table
      $DBLIB->orderBy("analyticsEvents_id", "ASC");
      $oldest = $DBLIB->getOne("analyticsEvents", ["analyticsEvents_timestamp"]);
      if (!$oldest or $oldest['analyticsEvents_timestamp'] >= $cutoff) return 0;
      // Only the oldest $limit events are looked at: the timestamp has no index, so searching by it alone reads (and locks) the whole table whenever fewer than $limit events have expired
      $firstKept = $DBLIB->rawQuery("SELECT MIN(analyticsEvents_id) AS id FROM (SELECT analyticsEvents_id, analyticsEvents_timestamp FROM analyticsEvents ORDER BY analyticsEvents_id ASC LIMIT " . intval($limit) . ") AS oldest WHERE analyticsEvents_timestamp >= ?", [$cutoff])[0]['id'] ?? null;
      if ($firstKept !== null) $DBLIB->where("analyticsEvents_id", $firstKept, "<");
      else $DBLIB->where("analyticsEvents_timestamp", $cutoff, "<"); // Every one of them has expired
      $DBLIB->orderBy("analyticsEvents_id", "ASC");
      $DBLIB->delete("analyticsEvents", intval($limit));
      return max(0, (int) $DBLIB->count);
    } catch (Exception $e) {
      $this->resetDatabaseQuery();
      return 0; // Housekeeping must never break the request it happens to run in
    }
  }
  /**
   * The database class only clears the conditions of the query it was building once that query has succeeded, so
   * after catching a failed query call this, or the next query is built with the failed one's conditions and fails too.
   */
  function resetDatabaseQuery()
  {
    global $DBLIB;
    (function () {
      $this->reset();
    })->call($DBLIB);
  }
  function instanceHasUserCapacity($instanceid)
  {
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceid);
    $userCapacity = $DBLIB->getvalue("instances", "instances_userLimit");
    $DBLIB->join("userInstances", "users.users_userid=userInstances.users_userid", "LEFT");
    $DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "LEFT");
    $DBLIB->where("instances_id", $instanceid);
    $DBLIB->where("userInstances.userInstances_deleted",  0);
    $DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= '" . date('Y-m-d H:i:s') . "')");
    $userUsed = $DBLIB->getValue("users", "COUNT(users.users_userid)");
    if ($userCapacity > 0 and $userUsed >= $userCapacity)
      return false;
    return true;
  }
  function userIsInInstance($userid, $instanceid)
  { //Whether the user is a current (not deleted, removed or archived) member of the business
    global $DBLIB;
    $DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "LEFT");
    $DBLIB->join("users", "userInstances.users_userid=users.users_userid", "LEFT");
    $DBLIB->where("users.users_deleted", 0); //Deleting an account leaves its memberships in place
    $DBLIB->where("userInstances.users_userid", $userid);
    $DBLIB->where("instancePositions.instances_id", $instanceid);
    $DBLIB->where("userInstances.userInstances_deleted", 0);
    $DBLIB->where("instancePositions.instancePositions_deleted", 0);
    $DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= '" . date('Y-m-d H:i:s') . "')");
    return $DBLIB->getValue("userInstances", "COUNT(*)") > 0;
  }
  /**
   * Location rows in tree order for pickers: each sub-location directly under its parent, with 'depth' (0 at the
   * top) and 'path' ("Parent › Child"). Rows need locations_id, locations_name and locations_subOf. Siblings keep
   * the order they came in. A row whose parent isn't in the list is put at the top level.
   */
  function locationTree($rows)
  {
    $byId = [];
    foreach ($rows as $row) $byId[$row['locations_id']] = $row;
    $children = [];
    foreach ($byId as $id => $row) {
      $parent = $row['locations_subOf'] ?? null;
      $children[($parent and $parent != $id and isset($byId[$parent])) ? $parent : 0][] = $id;
    }
    $tree = [];
    $seen = [];
    $add = function ($id, $depth, $path) use (&$add, &$tree, &$seen, $byId, $children) {
      if (isset($seen[$id])) return; // Guards against a loop in the tree
      $seen[$id] = true;
      $name = $byId[$id]['locations_name'];
      // A sub-location listed without its parent still says where it is, if the query gave the parent's name
      if ($path === null) $path = !empty($byId[$id]['parentLocation_name']) ? $byId[$id]['parentLocation_name'] . " › " . $name : $name;
      else $path .= " › " . $name;
      $tree[] = ["depth" => $depth, "path" => $path] + $byId[$id];
      foreach ($children[$id] ?? [] as $child) $add($child, $depth + 1, $path);
    };
    foreach ($children[0] ?? [] as $id) $add($id, 0, null);
    foreach (array_keys($byId) as $id) $add($id, 0, null); // Rows only reachable through a loop aren't lost
    return $tree;
  }
  /**
   * Ids of the business's storage locations: those marked as a warehouse and everything below them (shelves, bays),
   * which inherit it. Not archived or deleted. Cached for the request.
   */
  function warehouseLocationIds($instanceid)
  {
    global $DBLIB;
    static $cache = [];
    if (isset($cache[$instanceid])) return $cache[$instanceid];
    $DBLIB->where("instances_id", $instanceid);
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("locations_archived", 0);
    $children = [];
    $warehouses = [];
    foreach ($DBLIB->get("locations", null, ["locations_id", "locations_subOf", "locations_isWarehouse"]) as $location) {
      $children[$location['locations_subOf'] ?? 0][] = (int) $location['locations_id'];
      if ($location['locations_isWarehouse'] == 1) $warehouses[] = (int) $location['locations_id'];
    }
    $ids = [];
    $queue = $warehouses;
    while ($queue) {
      $id = array_shift($queue);
      if (isset($ids[$id])) continue; // Guards against a loop in the tree
      $ids[$id] = true;
      foreach ($children[$id] ?? [] as $child) $queue[] = $child;
    }
    return $cache[$instanceid] = array_keys($ids);
  }
  /**
   * Per location id: ['stored' => assets whose storage location is it or one of its sub-locations,
   * 'out' => how many of those are on a project right now (between its delivery dates, assets not released)]
   */
  function locationStorageCounts($instanceid)
  {
    global $DBLIB;
    $now = date("Y-m-d H:i:s");
    $DBLIB->where("instances_id", $instanceid);
    $DBLIB->where("locations_deleted", 0);
    $parentOf = [];
    foreach ($DBLIB->get("locations", null, ["locations_id", "locations_subOf"]) as $location) $parentOf[(int) $location['locations_id']] = $location['locations_subOf'] ? (int) $location['locations_subOf'] : null;

    $DBLIB->where("assets.instances_id", $instanceid);
    $DBLIB->where("assets.assets_deleted", 0);
    $DBLIB->where("(assets.assets_endDate IS NULL OR assets.assets_endDate >= ?)", [$now]);
    $DBLIB->where("assets.assets_storageLocation", null, "IS NOT");
    $DBLIB->groupBy("assets.assets_storageLocation");
    $direct = [];
    foreach ($DBLIB->get("assets", null, ["assets.assets_storageLocation", "COUNT(*) AS storedTotal"]) as $row) $direct[(int) $row['assets_storageLocation']]['stored'] = (int) $row['storedTotal'];

    $DBLIB->join("assetsAssignments", "assetsAssignments.assets_id=assets.assets_id", "INNER");
    $DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "INNER");
    $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
    $DBLIB->where("assets.instances_id", $instanceid);
    $DBLIB->where("assets.assets_deleted", 0);
    $DBLIB->where("assets.assets_storageLocation", null, "IS NOT");
    $DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projectsStatuses.projectsStatuses_assetsReleased", 0);
    $DBLIB->where("projects.projects_dates_deliver_start", $now, "<=");
    $DBLIB->where("projects.projects_dates_deliver_end", $now, ">=");
    $DBLIB->groupBy("assets.assets_storageLocation");
    foreach ($DBLIB->get("assets", null, ["assets.assets_storageLocation", "COUNT(DISTINCT assets.assets_id) AS outNow"]) as $row) $direct[(int) $row['assets_storageLocation']]['out'] = (int) $row['outNow'];

    // Add each location's numbers to itself and every location above it
    $totals = [];
    foreach ($direct as $locationId => $counts) {
      $seen = [];
      for ($id = $locationId; $id !== null and array_key_exists($id, $parentOf) and !isset($seen[$id]); $id = $parentOf[$id]) {
        $seen[$id] = true;
        $totals[$id]['stored'] = ($totals[$id]['stored'] ?? 0) + ($counts['stored'] ?? 0);
        $totals[$id]['out'] = ($totals[$id]['out'] ?? 0) + ($counts['out'] ?? 0);
      }
    }
    return $totals;
  }
  function instanceHasProjectCapacity($instanceid)
  {
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceid);
    $projectCapacity = $DBLIB->getvalue("instances", "instances_projectLimit");

    $DBLIB->where("projects.instances_id", $instanceid);
    $DBLIB->where("projects.projects_deleted", 0);
    $projectsUsed = $DBLIB->getValue("projects", "COUNT(projects.projects_id)");

    if ($projectCapacity > 0 and $projectsUsed >= $projectCapacity)
      return false;
    return true;
  }
  function instanceHasAssetCapacity($instanceid, $adding = 1)
  {
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceid);
    $projectCapacity = $DBLIB->getvalue("instances", "instances_assetLimit");

    $DBLIB->where("instances_id", $instanceid);
    $DBLIB->where("assets_deleted", 0);
    $assetUsed = $DBLIB->getValue("assets", "COUNT(assets_id)");

    if ($projectCapacity > 0 and $assetUsed + $adding > $projectCapacity)
      return false;
    return true;
  }
  /**
   * Resolve which project order to use: $requested if it is a known key (the Projects page's sort menu),
   * otherwise the business's choice (instances_projectsSidebarSort), otherwise the default.
   * Anything that is not a string, such as ?sort[]=x, counts as unknown.
   *
   * @return string a key of projectsSorts()
   */
  function projectsSortKey($instance, $requested = null)
  {
    $sorts = $this->projectsSorts();
    foreach ([$requested, $instance['instances_projectsSidebarSort'] ?? null] as $key) {
      if (is_string($key) and isset($sorts[$key])) return $key;
    }
    return array_key_first($sorts);
  }
  /**
   * A custom job number as typed (fork), or why it can't be used: trimmed, at most 50 characters of letters, digits
   * and - _ / . (no spaces), and not used by another project of the same business. '' means "no custom number".
   *
   * @return array ["number" => string|null] or ["error" => string]
   */
  function validateJobNumber($number, $instanceId, $projectId = null)
  {
    global $DBLIB;
    if (!is_string($number) and !is_numeric($number) and $number !== null) return ["error" => "Invalid job number"];
    $number = trim((string) $number);
    if ($number === '') return ["number" => null];
    if (mb_strlen($number) > 50) return ["error" => "A job number can be at most 50 characters"];
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9\-_\/.]*$/', $number)) return ["error" => "A job number can only have letters, digits and - _ / . (no spaces)"];
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("projects_number", $number);
    if ($projectId) $DBLIB->where("projects_id", $projectId, "!=");
    $taken = $DBLIB->getOne("projects", ["projects_id", "projects_name", "projects_deleted"]);
    // A deleted project gives its number up (releaseFrom: the caller clears it there before saving)
    if ($taken and $taken['projects_deleted']) return ["number" => $number, "releaseFrom" => $taken['projects_id']];
    if ($taken) return ["error" => "Job number " . $this->sanitizeString($number) . " is already used by \"" . $this->sanitizeString($taken['projects_name']) . "\""];
    return ["number" => $number];
  }
  /**
   * Saves a project's job number checked by validateJobNumber() (fork), first taking it off a deleted project that had it.
   */
  function saveJobNumber($projectId, $checked)
  {
    global $DBLIB;
    if (!empty($checked['releaseFrom'])) {
      $DBLIB->where("projects_id", $checked['releaseFrom']);
      $DBLIB->where("projects_deleted", 1);
      $DBLIB->update("projects", ["projects_number" => null]);
    }
    $DBLIB->where("projects_id", $projectId);
    return $DBLIB->update("projects", ["projects_number" => $checked['number']]);
  }
  /**
   * The server's branding (fork) from its config, checked again here as values from environment variables skip
   * the config form's checks: title (empty = project name), accent colour with the text colour that reads best
   * on it and whether it's readable as link text on white / on black, and the logo (null = AdamRMS's).
   */
  static function branding($config)
  {
    $title = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string) ($config['BRANDING_TITLE'] ?? '')));
    $branding = ["title" => mb_substr($title, 0, 40) ?: ($config['PROJECT_NAME'] ?? 'AdamRMS'), "customTitle" => $title !== '', "accent" => null, "logo" => null];
    $accent = strtolower(trim((string) ($config['BRANDING_ACCENT_COLOUR'] ?? '')));
    if (preg_match('/^#?([0-9a-f]{6})$/', $accent, $match)) {
      $hex = $match[1];
      $channel = function ($i) use ($hex) {
        $c = hexdec(substr($hex, $i * 2, 2)) / 255;
        return $c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4);
      };
      $luminance = 0.2126 * $channel(0) + 0.7152 * $channel(1) + 0.0722 * $channel(2);
      $onWhite = 1.05 / ($luminance + 0.05);
      $onBlack = ($luminance + 0.05) / 0.05;
      $branding['accent'] = [
        "colour" => "#" . $hex,
        "contrast" => $onBlack >= $onWhite ? "#000000" : "#ffffff",
        "linkOnLight" => $onWhite >= 3,
        "linkOnDark" => $onBlack >= 3,
      ];
    }
    $logo = trim((string) ($config['BRANDING_LOGO'] ?? ''));
    if (preg_match('#^data:image/(png|jpeg|gif|webp|svg\+xml);base64,[A-Za-z0-9+/]+=*$#', $logo) or preg_match('#^/(?!/)[^\s"\'<>\\\\]*$#', $logo) or (filter_var($logo, FILTER_VALIDATE_URL) and preg_match('#^https://[^\s"\'<>\\\\]+$#i', $logo))) {
      $branding['logo'] = $logo;
    }
    return $branding;
  }
  /** Resource management (fork): the kinds of resource type and the presets a business starts with */
  const RESOURCE_KINDS = ["crew" => "Crew (a person)", "vehicle" => "Vehicle", "appointment" => "Appointment", "delivery" => "Delivery / pick-up", "other" => "Other"];
  /** What each kind of resource is for (v2), as the Resources tab and the resource types explain it */
  const RESOURCE_KIND_HELP = [
    "crew" => "A role and the people filling it, priced by the role's day rate. Handled on the job's Crew tab.",
    "vehicle" => "Which vehicle is needed when, e.g. the truck to the venue. A vehicle booked twice is flagged, and it can bring its driver.",
    "appointment" => "A time to be somewhere or talk to someone, e.g. a site visit, a planning meeting or a hand-over. Say where with Location, and keep the meeting link, contact name or phone number in Link or contact.",
    "delivery" => "When material is brought or fetched, e.g. a supplier's delivery slot or the client picking up. Say where with Location and who to call in Link or contact.",
    "other" => "Anything else with a time, e.g. a power connection, catering or a permit.",
  ];
  const RESOURCE_TYPE_DEFAULTS = [
    ["Crew", "crew", "fas fa-user", "#3498db", 480],
    ["Vehicle", "vehicle", "fas fa-truck", "#e67e22", 240],
    ["Appointment", "appointment", "far fa-calendar-check", "#9b59b6", 60],
    ["Material delivery", "delivery", "fas fa-dolly", "#16a085", 60],
    ["Pick-up", "delivery", "fas fa-truck-loading", "#2c3e50", 60],
  ];
  /**
   * A business's crew roles in their order (fork), each with its day rate (minor units). $withDeleted adds the
   * deleted ones, for showing what an older booking was made in.
   */
  function crewRoles($instanceId, $withDeleted = false)
  {
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceId);
    if (!$withDeleted) $DBLIB->where("crewRoles_deleted", 0);
    $DBLIB->orderBy("crewRoles_rank", "ASC");
    $DBLIB->orderBy("crewRoles_id", "ASC");
    return $DBLIB->get("crewRoles", null, ["crewRoles_id", "crewRoles_name", "crewRoles_dayRate", "crewRoles_rank", "crewRoles_deleted"]);
  }
  /**
   * A business's resource types in their order (fork). A business that never had any (one created after the
   * migration) gets the defaults first; one that deleted them all keeps none.
   */
  function resourceTypes($instanceId)
  {
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceId);
    if ((int) $DBLIB->getValue("resourceTypes", "COUNT(*)") === 0) {
      foreach (self::RESOURCE_TYPE_DEFAULTS as $rank => [$name, $kind, $icon, $colour, $minutes]) {
        $DBLIB->insert("resourceTypes", ["instances_id" => $instanceId, "resourceTypes_name" => $name, "resourceTypes_kind" => $kind, "resourceTypes_icon" => $icon, "resourceTypes_colour" => $colour, "resourceTypes_defaultMinutes" => $minutes, "resourceTypes_rank" => $rank]);
      }
    }
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("resourceTypes_deleted", 0);
    $DBLIB->orderBy("resourceTypes_rank", "ASC");
    $DBLIB->orderBy("resourceTypes_id", "ASC");
    return $DBLIB->get("resourceTypes");
  }
  /**
   * Splits a list of people (fork) into user ids and external crew ids. A person is a user id ("12" or "u12") or an
   * external crew member ("e5"). @return [[user ids], [external ids]], each without duplicates
   */
  static function splitPeople($people)
  {
    $users = [];
    $externals = [];
    foreach ((is_array($people) ? $people : [$people]) as $person) {
      $person = strtolower(trim((string) $person));
      if (preg_match('/^u?(\d{1,10})$/', $person, $m) and (int) $m[1] > 0) $users[(int) $m[1]] = true;
      elseif (preg_match('/^e(\d{1,10})$/', $person, $m) and (int) $m[1] > 0) $externals[(int) $m[1]] = true;
    }
    return [array_keys($users), array_keys($externals)];
  }
  /**
   * Other bookings of the same people or vehicle that overlap [start, end) in this business (fork): resources on
   * any project that aren't cancelled or deleted. Overlap, not touching: one ending at 12:00 and one starting at
   * 12:00 don't clash. $times is when this one is there ([["start", "end"], ...]); it and the others count only in
   * their periods, not the gaps between them (v2). Each other booking comes once, with its first overlapping time. $people is one person or a list (a crew booking's people: user ids, "u12" or "e5").
   *
   * @return array [["projectsResources_id", "projects_id", "projects_name", "projects_number", "start", "end", "with" => "person"|"vehicle", "who"], ...]
   */
  function resourceConflicts($instanceId, $people, $vehicleId, array $times, $excludeId = null)
  {
    global $DBLIB;
    $conflicts = [];
    [$userIds, $externalIds] = self::splitPeople($people);
    $theirStart = "COALESCE(slot.projectsResourcesPeriods_start, projectsResources.projectsResources_start)";
    $theirEnd = "COALESCE(slot.projectsResourcesPeriods_end, projectsResources.projectsResources_end)";
    $overlap = [];
    $bounds = [];
    foreach ($times as $time) {
      $overlap[] = "(" . $theirStart . " < ? AND " . $theirEnd . " > ?)";
      array_push($bounds, $time['end'], $time['start']);
    }
    if (!$overlap) return [];
    $base = function () use ($DBLIB, $instanceId, $overlap, $bounds, $theirStart, $excludeId) {
      $DBLIB->where("projectsResources.instances_id", $instanceId);
      $DBLIB->where("projectsResources.projectsResources_deleted", 0);
      $DBLIB->where("projectsResources.projectsResources_status", "cancelled", "!=");
      $DBLIB->join("projectsResourcesPeriods slot", "slot.projectsResources_id=projectsResources.projectsResources_id", "LEFT");
      $DBLIB->where("(" . implode(" OR ", $overlap) . ")", $bounds);
      $DBLIB->where("projects.projects_deleted", 0);
      if ($excludeId) $DBLIB->where("projectsResources.projectsResources_id", $excludeId, "!=");
      $DBLIB->join("projects", "projectsResources.projects_id=projects.projects_id", "LEFT");
      $DBLIB->orderBy($theirStart, "ASC");
    };
    $fields = ["projectsResources.projectsResources_id", "projects.projects_id", "projects.projects_name", "projects.projects_number", $theirStart . " AS start", $theirEnd . " AS end"];
    if ($userIds) {
      $base();
      $DBLIB->join("projectsResourcesPeople", "projectsResourcesPeople.projectsResources_id=projectsResources.projectsResources_id", "INNER");
      $DBLIB->join("users", "projectsResourcesPeople.users_userid=users.users_userid", "LEFT");
      $DBLIB->where("projectsResourcesPeople.users_userid", $userIds, "IN");
      foreach ($DBLIB->get("projectsResources", 200, array_merge($fields, ["users.users_userid", "users.users_name1", "users.users_name2"])) as $row) {
        $row['with'] = "person";
        $row['who'] = trim($row['users_name1'] . " " . $row['users_name2']);
        $conflicts[] = $row;
      }
    }
    if ($externalIds) {
      $base();
      $DBLIB->join("projectsResourcesPeople", "projectsResourcesPeople.projectsResources_id=projectsResources.projectsResources_id", "INNER");
      $DBLIB->join("crewExternal", "projectsResourcesPeople.crewExternal_id=crewExternal.crewExternal_id", "LEFT");
      $DBLIB->where("projectsResourcesPeople.crewExternal_id", $externalIds, "IN");
      foreach ($DBLIB->get("projectsResources", 200, array_merge($fields, ["crewExternal.crewExternal_id", "crewExternal.crewExternal_name1", "crewExternal.crewExternal_name2"])) as $row) {
        $row['with'] = "person";
        $row['who'] = trim($row['crewExternal_name1'] . " " . $row['crewExternal_name2']);
        $conflicts[] = $row;
      }
    }
    if ($vehicleId) {
      $base();
      $DBLIB->where("projectsResources.vehicles_id", $vehicleId);
      foreach ($DBLIB->get("projectsResources", 200, $fields) as $row) {
        $row['with'] = "vehicle";
        $row['who'] = null;
        $conflicts[] = $row;
      }
    }
    $once = [];
    foreach ($conflicts as $conflict) $once[$conflict['projectsResources_id'] . "|" . $conflict['with'] . "|" . $conflict['who']] ??= $conflict;
    return array_values($once);
  }
  /**
   * The people assigned to resources (fork): resource id => [person, ...] in the order they were assigned. A person
   * is a user or an external crew member: "key" ("u12" / "e5"), "users_userid" or "crewExternal_id" (the other one
   * null), "users_name1" and "users_name2" (the name, either way), "company" and "external".
   */
  function resourcePeople($resourceIds)
  {
    global $DBLIB;
    $people = [];
    $resourceIds = array_values(array_filter(array_map('intval', $resourceIds)));
    if (!$resourceIds) return $people;
    foreach (array_chunk($resourceIds, 500) as $chunk) {
      $DBLIB->where("projectsResourcesPeople.projectsResources_id", $chunk, "IN");
      $DBLIB->join("users", "projectsResourcesPeople.users_userid=users.users_userid", "LEFT");
      $DBLIB->join("crewExternal", "projectsResourcesPeople.crewExternal_id=crewExternal.crewExternal_id", "LEFT");
      $DBLIB->orderBy("projectsResourcesPeople.projectsResourcesPeople_id", "ASC");
      foreach ($DBLIB->get("projectsResourcesPeople", null, ["projectsResourcesPeople.projectsResources_id", "projectsResourcesPeople.users_userid", "projectsResourcesPeople.crewExternal_id", "users.users_name1", "users.users_name2", "users.users_company", "crewExternal.crewExternal_name1", "crewExternal.crewExternal_name2", "crewExternal.crewExternal_company"]) as $row) {
        $external = $row['users_userid'] === null;
        $people[$row['projectsResources_id']][] = [
          "key" => $external ? "e" . $row['crewExternal_id'] : "u" . $row['users_userid'],
          "users_userid" => $external ? null : (int) $row['users_userid'],
          "crewExternal_id" => $external ? (int) $row['crewExternal_id'] : null,
          "users_name1" => $external ? $row['crewExternal_name1'] : $row['users_name1'],
          "users_name2" => $external ? $row['crewExternal_name2'] : $row['users_name2'],
          "company" => $external ? $row['crewExternal_company'] : $row['users_company'],
          "external" => $external,
        ];
      }
    }
    return $people;
  }
  /**
   * The people crew can be chosen from (fork): the business's current users, then its external crew, each with
   * "key", "name", "company" and "external", by name.
   */
  function crewCandidates($instanceId)
  {
    global $DBLIB;
    $DBLIB->where("users.users_deleted", 0);
    $DBLIB->join("userInstances", "users.users_userid=userInstances.users_userid", "LEFT");
    $DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "LEFT");
    $DBLIB->where("instancePositions.instances_id", $instanceId);
    $DBLIB->where("instancePositions.instancePositions_deleted", 0);
    $DBLIB->where("userInstances.userInstances_deleted", 0);
    $DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= ?)", [date('Y-m-d H:i:s')]);
    $DBLIB->groupBy("users.users_userid");
    $DBLIB->orderBy("users.users_name1", "ASC");
    $DBLIB->orderBy("users.users_name2", "ASC");
    $candidates = [];
    foreach ($DBLIB->get("users", null, ["users.users_userid", "users.users_name1", "users.users_name2", "users.users_company"]) as $user) {
      $candidates[] = ["key" => "u" . $user['users_userid'], "name" => trim($user['users_name1'] . " " . $user['users_name2']), "company" => $user['users_company'], "external" => false];
    }
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("crewExternal_deleted", 0);
    $DBLIB->orderBy("crewExternal_name1", "ASC");
    $DBLIB->orderBy("crewExternal_name2", "ASC");
    foreach ($DBLIB->get("crewExternal", null, ["crewExternal_id", "crewExternal_name1", "crewExternal_name2", "crewExternal_company"]) as $person) {
      $candidates[] = ["key" => "e" . $person['crewExternal_id'], "name" => trim($person['crewExternal_name1'] . " " . $person['crewExternal_name2']), "company" => $person['crewExternal_company'], "external" => true];
    }
    return $candidates;
  }
  /**
   * Add a project order (a key from projectsSortKey()) to the next $DBLIB query.
   */
  function applyProjectsSort($sortKey)
  {
    global $DBLIB;
    foreach ($this->projectsSorts()[$sortKey]['orderBy'] as $order) {
      $DBLIB->orderBy($order[0], $order[1]);
    }
  }
  /**
   * The project documents that can be printed from a project (the type= of project/projectInvoice.php).
   */
  const PROJECT_DOCUMENT_TYPES = ["invoice" => "Invoice", "quote" => "Quote", "deliveryNote" => "Delivery Note", "pickingList" => "Picking List", "returnNote" => "Return Note"];
  /**
   * The editable texts of project documents (fork): field => [group, label, default (a string, or one per
   * document type), multi-line?, max length]. Texts may use the placeholders in PROJECT_DOCUMENT_PLACEHOLDERS.
   */
  const PROJECT_DOCUMENT_TEXTS = [
    "title" => ["Headings and text", "Document title", ["invoice" => "Invoice", "quote" => "Quotation", "deliveryNote" => "Delivery Note", "pickingList" => "Picking List", "returnNote" => "Return Note"], false, 60],
    "intro" => ["Headings and text", "Text before the details", "", true, 2000],
    "closing" => ["Headings and text", "Text at the end", "", true, 2000],
    "pageFooter" => ["Headings and text", "Page footer (from page 2)", "Generated by AdamRMS", false, 200],
    "notes" => ["Headings and text", "Notes heading", "Notes", false, 60],
    "deliveryNotes" => ["Headings and text", "Delivery notes heading", "Delivery Notes", false, 60],
    "equipment" => ["Headings and text", "Equipment heading", "Equipment", false, 60],
    "outByCase" => ["Headings and text", "What is out, by case (delivery note)", "What is out, by case", false, 60],
    "notInCase" => ["Headings and text", "Units in no case", "Not in a case", false, 60],
    "back" => ["Headings and text", "What is back (return note)", "Back", false, 60],
    "missing" => ["Headings and text", "What is missing (return note)", "Missing", false, 60],
    "stillOut" => ["Headings and text", "What is still out (return note)", "Still out", false, 60],
    "additionalHires" => ["Headings and text", "Additional hires heading", "Additional Hire Items", false, 60],
    "sales" => ["Headings and text", "Sales heading", "Sales", false, 60],
    "staff" => ["Headings and text", "Staff heading", "Staff", false, 60],
    "transport" => ["Headings and text", "Transport heading", "Transport", false, 60],
    "subJobs" => ["Headings and text", "Jobs heading (sub-jobs)", "Jobs", false, 60],
    "services" => ["Headings and text", "Services heading (priced resources)", "Services", false, 60],
    "paymentDetails" => ["Headings and text", "Payment details heading", "Payment details", false, 60],
    "total" => ["Headings and text", "Total of a list", "Total:", false, 60],
    "reference" => ["Details", "Reference", "Our Reference:", false, 60],
    "deliver" => ["Details", "Delivery", "Deliver:", false, 60],
    "start" => ["Details", "Start", "Start:", false, 60],
    "finish" => ["Details", "Finish", "Finish:", false, 60],
    "collect" => ["Details", "Collection", "Collect:", false, 60],
    "hireLength" => ["Details", "Hire length", "Hire Length:", false, 60],
    "mass" => ["Details", "Mass", "Mass Estimate:", false, 60],
    "value" => ["Details", "Value", "Value Estimate:", false, 60],
    "venue" => ["Details", "Venue", "Venue", false, 60],
    "date" => ["Details", "Date of the document", "Date:", false, 60],
    "invoiceNumber" => ["Details", "Invoice number", "Invoice number:", false, 60],
    "dueDate" => ["Details", "Due date", "Due date:", false, 60],
    "validUntil" => ["Details", "Quote valid until", "Valid until:", false, 60],
    "vatId" => ["Company footer", "VAT ID", "VAT ID:", false, 60],
    "taxNumber" => ["Company footer", "Tax number", "Tax number:", false, 60],
    "managingDirector" => ["Company footer", "Managing director", "Managing director:", false, 60],
    "register" => ["Company footer", "Company registration", "Registration:", false, 60],
    "equipmentSubTotal" => ["Totals", "Equipment subtotal", "Equipment SubTotal", false, 60],
    "discounts" => ["Totals", "Discounts", "Discounts", false, 60],
    "adjustments" => ["Totals", "No discounts", "Adjustments", false, 60],
    "equipmentTotal" => ["Totals", "Equipment total", "Equipment Total", false, 60],
    "salesTotal" => ["Totals", "Sales", "Sales", false, 60],
    "staffing" => ["Totals", "Staffing", "Staffing", false, 60],
    "subHires" => ["Totals", "Sub hires", "Sub Hires", false, 60],
    "transportTotal" => ["Totals", "Transport", "Transport", false, 60],
    "servicesTotal" => ["Totals", "Services", "Services", false, 60],
    "subJobsTotal" => ["Totals", "Jobs (sub-jobs)", "Jobs", false, 60],
    "paidViaParent" => ["Totals", "Paid via the main job (on a sub-job)", "Paid via main job", false, 60],
    "subTotal" => ["Totals", "Subtotal", "SubTotal", false, 60],
    "paymentsReceived" => ["Totals", "Payments received", "Payments Received to Date", false, 60],
    "grandTotal" => ["Totals", "Grand total", ["invoice" => "Grand Total Outstanding", "quote" => "Grand Total", "deliveryNote" => "Grand Total Outstanding", "pickingList" => "Grand Total", "returnNote" => "Grand Total"], false, 60],
  ];
  /** Which documents show a text (fork); one not listed here is on all of them. The settings only offer these */
  const PROJECT_DOCUMENT_TEXT_TYPES = [
    "notes" => ["invoice", "quote", "deliveryNote"], "deliveryNotes" => ["deliveryNote"], "outByCase" => ["deliveryNote"], "notInCase" => ["deliveryNote"],
    "back" => ["returnNote"], "missing" => ["returnNote"], "stillOut" => ["returnNote"],
    "additionalHires" => ["invoice", "quote"], "sales" => ["invoice", "quote"], "staff" => ["invoice", "quote"], "transport" => ["invoice", "quote"], "subJobs" => ["invoice", "quote"], "total" => ["invoice", "quote"], "services" => ["invoice", "quote"], "paymentDetails" => ["invoice"],
    "hireLength" => ["invoice", "quote"], "mass" => ["invoice", "quote", "deliveryNote"], "value" => ["invoice", "quote", "deliveryNote"],
    "date" => ["invoice", "quote", "deliveryNote"], "invoiceNumber" => ["invoice"], "dueDate" => ["invoice"], "validUntil" => ["quote"],
    "vatId" => ["invoice", "quote", "deliveryNote"], "taxNumber" => ["invoice", "quote", "deliveryNote"], "managingDirector" => ["invoice", "quote", "deliveryNote"], "register" => ["invoice", "quote", "deliveryNote"],
    "equipmentSubTotal" => ["invoice", "quote"], "discounts" => ["invoice", "quote"], "adjustments" => ["invoice", "quote"], "equipmentTotal" => ["invoice", "quote"], "salesTotal" => ["invoice", "quote"],
    "staffing" => ["invoice", "quote"], "subHires" => ["invoice", "quote"], "transportTotal" => ["invoice", "quote"], "subJobsTotal" => ["invoice", "quote"], "servicesTotal" => ["invoice", "quote"], "paidViaParent" => ["invoice"], "subTotal" => ["invoice"], "paymentsReceived" => ["invoice"], "grandTotal" => ["invoice", "quote"],
  ];
  const PROJECT_DOCUMENT_PLACEHOLDERS = ["{job_number}" => "Job number", "{project}" => "Project name", "{client}" => "Client", "{business}" => "Business name", "{date}" => "Today's date", "{document}" => "Document title", "{page}" => "Page (page footer only)", "{pages}" => "Number of pages (page footer only)"];
  /**
   * A business's document texts for each document type: its own where it set one, else the default (fork).
   * With $onlyStored, just the ones it set. Stored texts are rebuilt from the known fields, so nothing else
   * comes through.
   */
  function projectDocumentTexts($instance, $onlyStored = false)
  {
    $stored = json_decode($instance['instances_documentTexts'] ?? '', true);
    if (!is_array($stored)) $stored = [];
    $texts = [];
    foreach (array_keys(self::PROJECT_DOCUMENT_TYPES) as $type) {
      $texts[$type] = [];
      foreach (self::PROJECT_DOCUMENT_TEXTS as $field => [$group, $label, $default, $multiLine, $maxLength]) {
        $value = $stored[$type][$field] ?? null;
        $default = is_array($default) ? $default[$type] : $default;
        // Empty means the default; a single "-" means nothing at all (not for the title)
        if (is_string($value)) {
          $value = self::cleanDocumentText($value, $multiLine, $maxLength);
          if ($value === '' or $value === $default or ($value === '-' and $field === 'title')) $value = null;
        } else $value = null;
        if ($onlyStored) {
          if ($value !== null) $texts[$type][$field] = $value;
        } else $texts[$type][$field] = $value === '-' ? '' : ($value ?? $default);
      }
    }
    return $texts;
  }
  /** One document text tidied (fork): no control characters (but line breaks where allowed), trimmed, cut to length */
  static function cleanDocumentText($value, $multiLine, $maxLength)
  {
    $value = str_replace(["\r\n", "\r"], "\n", (string) $value);
    $value = preg_replace($multiLine ? '/[\x00-\x09\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $value) ?? '';
    return mb_substr(trim($value), 0, $maxLength);
  }
  /** A document text with its placeholders filled in (fork); {page} and {pages} are left for the PDF to fill */
  static function fillDocumentText($text, $values)
  {
    $replace = [];
    foreach (["job_number", "project", "client", "business", "date", "document"] as $key) $replace["{" . $key . "}"] = (string) ($values[$key] ?? '');
    return strtr((string) $text, $replace);
  }

  /**
   * The "include" options of the project document dialog (the checkbox names projectInvoice.php reads),
   * with the defaults used before a business set its own. An option missing from a type's defaults
   * doesn't apply to that document, and the dialog hides it.
   *
   * @return array key => ["label" => string, "defaults" => [documentType => bool]]
   */
  function projectDocumentOptions()
  {
    // $warehouse: the default on the picking list and return note, or null where the option doesn't apply to them
    $all = function ($default, $warehouse = null) {
      $types = ["invoice" => $default, "quote" => $default, "deliveryNote" => $default];
      return $warehouse === null ? $types : $types + ["pickingList" => $warehouse, "returnNote" => $warehouse];
    };
    // Money is only on invoices and quotes
    $money = fn($default) => ["invoice" => $default, "quote" => $default];
    return [
      "instancelogo" => ["label" => "Business Logo", "defaults" => $all(true, true)],
      "addresses" => ["label" => "Addresses", "defaults" => $all(true, true)],
      "pmdetails" => ["label" => "Project Manager", "defaults" => $all(true, true)],
      "totalmass" => ["label" => "Total Mass", "defaults" => $all(true)],
      "totalvalue" => ["label" => "Total Value", "defaults" => $all(true)],
      "venue" => ["label" => "Venue", "defaults" => $all(true, true)],
      "invoiceNotes" => ["label" => "Invoice Notes", "defaults" => $all(true)],
      "assets" => ["label" => "Equipment List", "defaults" => $all(true)],
      "showAll" => ["label" => "Individual Items in Equipment List", "defaults" => $all(false)],
      "contents" => ["label" => "Contents of packages and cases", "defaults" => ["invoice" => true, "quote" => true]],
      "flagsBlocks" => ["label" => "Flags & Blocks in Equipment List", "defaults" => ["invoice" => false, "quote" => false]],
      "checkboxes" => ["label" => "Equipment Checkboxes", "defaults" => $all(false) + ["pickingList" => true]],
      "comments" => ["label" => "Equipment Comments", "defaults" => $all(false)],
      "masses" => ["label" => "Equipment Masses", "defaults" => $all(true)],
      "finance" => ["label" => "Financial Totals", "defaults" => ["invoice" => true, "quote" => true]],
      "prices" => ["label" => "Prices", "defaults" => ["invoice" => true, "quote" => true]],
      "discounts" => ["label" => "Equipment Discounts", "defaults" => ["invoice" => true, "quote" => true]],
      "subHires" => ["label" => "Additional Hires", "defaults" => $money(true)],
      "sales" => ["label" => "Sales", "defaults" => $money(true)],
      "staff" => ["label" => "Staff", "defaults" => $money(true)],
      "transport" => ["label" => "Transport and services", "defaults" => $money(true)], // fork
      "subJobs" => ["label" => "Jobs (sub-jobs)", "defaults" => $money(true)], // fork
      "paymentTerms" => ["label" => "Invoice/Quotation Footer", "defaults" => $money(true)],
    ];
  }
  /**
   * The business's default "include" options per project document (instances_documentDefaults, a JSON object of
   * documentType => [option => bool]), filled in from projectDocumentOptions() for anything it hasn't set.
   * Unknown document types and options, and options that don't apply to a document, are ignored.
   *
   * @return array documentType => [option => bool]
   */
  function projectDocumentDefaults($instance)
  {
    $stored = json_decode($instance['instances_documentDefaults'] ?? '', true);
    if (!is_array($stored)) $stored = [];
    $defaults = [];
    foreach (array_keys(self::PROJECT_DOCUMENT_TYPES) as $type) {
      $defaults[$type] = [];
      foreach ($this->projectDocumentOptions() as $key => $option) {
        if (!array_key_exists($type, $option['defaults'])) continue;
        $value = $stored[$type][$key] ?? null;
        $defaults[$type][$key] = is_bool($value) ? $value : $option['defaults'][$type];
      }
    }
    return $defaults;
  }
  /**
   * The project orders a business can choose for the sidebar, which is also the Projects page's starting order.
   * The first entry is the default (fork: the job number; businesses that chose another order keep it).
   *
   * @return array key => ["label" => string, "orderBy" => [[column, direction], ...]]
   */
  function projectsSorts()
  {
    // Job number (fork): the custom number where there is one, otherwise the ID; by length first, so 99 comes before 100
    $jobNumber = "COALESCE(projects.projects_number, CAST(projects.projects_id AS CHAR))";
    return [
      "jobNumber" => ["label" => "Job number", "orderBy" => [["LENGTH(" . $jobNumber . ")", "ASC"], [$jobNumber, "ASC"], ["projects.projects_id", "ASC"]]],
      "deliverStart" => ["label" => "Delivery start date", "orderBy" => [["projects.projects_dates_deliver_start", "ASC"], ["projects.projects_name", "ASC"], ["projects.projects_created", "ASC"]]],
      "useStart" => ["label" => "Event start date", "orderBy" => [["projects.projects_dates_use_start", "ASC"], ["projects.projects_name", "ASC"], ["projects.projects_created", "ASC"]]],
      "name" => ["label" => "Project name", "orderBy" => [["projects.projects_name", "ASC"], ["projects.projects_created", "ASC"]]],
      "createdNewest" => ["label" => "Newest first", "orderBy" => [["projects.projects_created", "DESC"], ["projects.projects_id", "DESC"]]],
      "createdOldest" => ["label" => "Oldest first", "orderBy" => [["projects.projects_created", "ASC"], ["projects.projects_id", "ASC"]]],
    ];
  }
}
