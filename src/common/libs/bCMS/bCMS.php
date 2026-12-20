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
    if (!is_numeric($typeid) or !in_array((int) $typeid, [2, 3, 4, 5, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22])) return false; //Only the file types AdamRMS uses (see the files docs)
    if ($subtype === null or $subtype === "") return true; //Not attached to anything
    if (!is_numeric($subtype)) return false;
    $instanceId = $AUTH->data['instance']['instances_id'];
    if (in_array($typeid, [5, 10, 15, 16, 17])) return $subtype == $instanceId; //The business's own branding and public site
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
  function usersWatchingGroup($groupid)
  {
    global $DBLIB;
    if (!is_numeric($groupid)) return false;
    $DBLIB->where("FIND_IN_SET(" . $groupid . ", users_assetGroupsWatching)");
    $users = $DBLIB->get("users", null, ["users_userid"]);
    $return = [];
    foreach ($users as $user) {
      array_push($return, $user['users_userid']);
    }
    return $return;
  }
  function getVersionNumber()
  {
    if (getenv('VERSION_NUMBER')) {
      if (strlen(getenv('VERSION_NUMBER')) > 7) return substr(getenv('VERSION_NUMBER'), 0, 7);
      else return getenv('VERSION_NUMBER');
    } else if (file_exists(__DIR__ . '/../../../version/TAG.txt')) {
      return file_get_contents(__DIR__ . '/../../../version/TAG.txt');
    } else if (file_exists(__DIR__ . '/../../../version/COMMIT.txt')) {
      return file_get_contents(__DIR__ . '/../../../version/COMMIT.txt');
    } else {
      return "Version Unknown";
    }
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
  const PROJECT_DOCUMENT_TYPES = ["invoice" => "Invoice", "quote" => "Quote", "deliveryNote" => "Delivery Note"];
  /**
   * The "include" options of the project document dialog (the checkbox names projectInvoice.php reads),
   * with the defaults used before a business set its own. An option missing from a type's defaults
   * doesn't apply to that document, and the dialog hides it.
   *
   * @return array key => ["label" => string, "defaults" => [documentType => bool]]
   */
  function projectDocumentOptions()
  {
    $all = function ($default) {
      return ["invoice" => $default, "quote" => $default, "deliveryNote" => $default];
    };
    return [
      "instancelogo" => ["label" => "Business Logo", "defaults" => $all(true)],
      "addresses" => ["label" => "Addresses", "defaults" => $all(true)],
      "pmdetails" => ["label" => "Project Manager", "defaults" => $all(true)],
      "totalmass" => ["label" => "Total Mass", "defaults" => $all(true)],
      "totalvalue" => ["label" => "Total Value", "defaults" => $all(true)],
      "venue" => ["label" => "Venue", "defaults" => $all(true)],
      "invoiceNotes" => ["label" => "Invoice Notes", "defaults" => $all(true)],
      "assets" => ["label" => "Equipment List", "defaults" => $all(true)],
      "showAll" => ["label" => "Individual Items in Equipment List", "defaults" => $all(false)],
      "flagsBlocks" => ["label" => "Flags & Blocks in Equipment List", "defaults" => ["invoice" => false, "quote" => false]],
      "checkboxes" => ["label" => "Equipment Checkboxes", "defaults" => $all(false)],
      "comments" => ["label" => "Equipment Comments", "defaults" => $all(false)],
      "masses" => ["label" => "Equipment Masses", "defaults" => $all(true)],
      "finance" => ["label" => "Financial Totals", "defaults" => ["invoice" => true, "quote" => true]],
      "prices" => ["label" => "Prices", "defaults" => ["invoice" => true, "quote" => true]],
      "discounts" => ["label" => "Equipment Discounts", "defaults" => ["invoice" => true, "quote" => true]],
      "subHires" => ["label" => "Additional Hires", "defaults" => $all(true)],
      "sales" => ["label" => "Sales", "defaults" => $all(true)],
      "staff" => ["label" => "Staff", "defaults" => $all(true)],
      "paymentTerms" => ["label" => "Invoice/Quotation Footer", "defaults" => $all(true)],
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
   * The first entry is the default, and matches the sidebar order used before the setting existed.
   *
   * @return array key => ["label" => string, "orderBy" => [[column, direction], ...]]
   */
  function projectsSorts()
  {
    return [
      "deliverStart" => ["label" => "Delivery start date", "orderBy" => [["projects.projects_dates_deliver_start", "ASC"], ["projects.projects_name", "ASC"], ["projects.projects_created", "ASC"]]],
      "useStart" => ["label" => "Event start date", "orderBy" => [["projects.projects_dates_use_start", "ASC"], ["projects.projects_name", "ASC"], ["projects.projects_created", "ASC"]]],
      "name" => ["label" => "Project name", "orderBy" => [["projects.projects_name", "ASC"], ["projects.projects_created", "ASC"]]],
      "createdNewest" => ["label" => "Newest first", "orderBy" => [["projects.projects_created", "DESC"], ["projects.projects_id", "DESC"]]],
      "createdOldest" => ["label" => "Oldest first", "orderBy" => [["projects.projects_created", "ASC"], ["projects.projects_id", "ASC"]]],
    ];
  }
}
