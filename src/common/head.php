<?php

/**
 * This file is used by every page. It is included in every page and contains the following:
 * - Database connection
 * - Twig setup
 * - Error handling
 * - Sentry error reporting
 * - Global functions ("bCMS" class)
 * - Config Variables 
 */
require_once(__DIR__ . '/../../vendor/autoload.php'); //Composer
require_once __DIR__ . '/libs/Config/Config.php';

use Aws\S3\S3Client;
use Aws\S3\Exception\S3Exception;
use Aws\CloudFront\CloudFrontClient;
use Aws\Exception\AwsException;
use Twig\Extra\String\StringExtension;

//TWIG
$TWIGLOADER = new \Twig\Loader\FilesystemLoader([__DIR__ . '/../']);
if (getenv('DEV_MODE') == "true") {
    $TWIG = new \Twig\Environment($TWIGLOADER, array(
        'debug' => true,
        'auto_reload' => true,
        'charset' => 'utf-8'
    ));
    $TWIG->addExtension(new \Twig\Extension\DebugExtension());
} else {
    $TWIG = new \Twig\Environment($TWIGLOADER, array(
        'debug' => false,
        'auto_reload' => false,
        'cache' => '/tmp/',
        'charset' => 'utf-8'
    ));
}
$TWIG->addExtension(new StringExtension());

if (getenv('DEV_MODE') == "true") {
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
    error_reporting(E_ERROR | E_PARSE);
} else {
    // Never show errors to visitors, but do log them (to the web server's error log, which Docker shows in the
    // container's log) and let Sentry see them. Warnings and notices are left out as they'd drown out real errors.
    ini_set('display_errors', 0);
    ini_set('display_startup_errors', 0);
    ini_set('log_errors', 1);
    error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED & ~E_USER_DEPRECATED);
}

/* DATBASE CONNECTION */
try {
    $DBLIB = new MysqliDb([
        'host' => getenv('DB_HOSTNAME'),
        'username' => getenv('DB_USERNAME'), //CREATE INSERT SELECT UPDATE DELETE
        'password' => getenv('DB_PASSWORD'),
        'db' => getenv('DB_DATABASE'),
        'port' => getenv('DB_PORT') ?: 3306,
        //'prefix' => 'adamrms_',
        'charset' => 'utf8mb4'
    ]);
} catch (Exception $e) {
    // TODO use twig for this
    if (getenv('DEV_MODE') == "true") {
        echo "Could not connect to database: " . $e->getMessage() . "\n\n\nPlease doulbe check you have setup environment variables correctly for the database connection.";
        exit;
    } else {
        echo "Could not connect to database";
        exit;
    }
}

$CONFIGCLASS = new Config;
$CONFIG = $CONFIGCLASS->getConfigArray();
if (count($CONFIGCLASS->CONFIG_MISSING_VALUES) > 0) {
    $update = false;
    if (isset($_POST['settingUpConfigUsingConfigFormTwig']) and $_POST['settingUpConfigUsingConfigFormTwig'] == "true") {
        $update = $CONFIGCLASS->formArrayProcess($_POST);
    }
    if ($update !== true)
        die($TWIG->render('common/libs/Config/configForm.twig', ["form" => $CONFIGCLASS->formArrayBuild(), "errors" => is_array($update) ? $update : []]));
    else {
        header("Location: " . $CONFIG['ROOTURL'] . "?");
        exit;
    }
}

// Set the timezone
date_default_timezone_set($CONFIG['TIMEZONE']);

// Include the bCMS class, which contains useful functions 
require_once __DIR__ . '/libs/bCMS/bCMS.php';
require_once __DIR__ . '/libs/SharedLists.php';
$GLOBALS['bCMS'] = new bCMS;
require_once __DIR__ . '/libs/FileStorage/FileStorage.php';
$CONFIG['FILES_STORAGE_DRIVER'] = FileStorage::configured()->name(); //So every check of it (in Twig and the upload endpoints) agrees with the driver actually used

if (getenv('DEV_MODE') != "true" and $CONFIG['ERRORS_PROVIDERS_SENTRY'] and strlen($CONFIG['ERRORS_PROVIDERS_SENTRY']) > 0) {
    Sentry\init([
        'dsn' => $CONFIG['ERRORS_PROVIDERS_SENTRY'],
        'release' => $bCMS->getVersionNumber(),
        'sample_rate' => 1.0,
    ]);
}

// TODO move these functions to a class
const ASSET_TAG_COUNTER_MAX_LENGTH = 18; //The most digits that always fit in a 64-bit integer
const ASSET_TAG_PATTERN_REGEX = '/^([^{}]*)\{([1-9]|1[0-8])\}([^{}]*)$/Du'; //One counter, such as A-{4}, with anything before and after it
const ASSET_TAG_GENERATION_FAILED_MESSAGE = "Could not generate a new asset tag, as the counter in the asset tag pattern has reached its highest number or other assets are still being added. Please enter a tag, or try again.";

// TODO move these functions to a class
/**
 * The next asset tag in a business's pattern, or false if there isn't one. Other requests generating a tag for the
 * business wait until this one ends (or calls releaseNewTagLock), so insert the asset before then.
 */
function generateNewTag($instancesId)
{
    global $DBLIB;
    $lock = $DBLIB->rawQueryOne("SELECT GET_LOCK(CONCAT('assetTag-', MD5(DATABASE()), '-', ?), 10) AS locked", [intval($instancesId)]);
    if (!$lock or $lock["locked"] != 1) return false;

    $DBLIB->where("instances_id", $instancesId);
    $pattern = $DBLIB->getValue("instances", "instances_assetTagPattern");
    if (!$pattern or !preg_match(ASSET_TAG_PATTERN_REGEX, $pattern, $matches)) preg_match(ASSET_TAG_PATTERN_REGEX, "A-{4}", $matches);

    $prefix = $matches[1];
    $digits = intval($matches[2]);
    $suffix = $matches[3];
    //Get highest current tag, comparing as numbers so A-10000 ranks above A-9999. Numbers too long to be a counter are ignored
    $databaseTagPattern = '^' . preg_quote($prefix) . '[0-9]{1,' . ASSET_TAG_COUNTER_MAX_LENGTH . '}' . preg_quote($suffix) . '$';
    $row = $DBLIB->rawQueryOne(
        "SELECT MAX(CAST(SUBSTRING(assets_tag, ?, CHAR_LENGTH(assets_tag) - ?) AS UNSIGNED)) AS highest FROM assets WHERE instances_id = ? AND (assets_tag REGEXP ?)",
        [mb_strlen($prefix, 'UTF-8') + 1, mb_strlen($prefix, 'UTF-8') + mb_strlen($suffix, 'UTF-8'), $instancesId, $databaseTagPattern]
    );
    $next = intval($row["highest"] ?? 0) + 1;
    if (strlen((string) $next) > ASSET_TAG_COUNTER_MAX_LENGTH) return false;

    return $prefix . str_pad((string) $next, $digits, '0', STR_PAD_LEFT) . $suffix;
}
function releaseNewTagLock($instancesId)
{
    global $DBLIB;
    $DBLIB->rawQueryOne("SELECT RELEASE_LOCK(CONCAT('assetTag-', MD5(DATABASE()), '-', ?)) AS released", [intval($instancesId)]);
}
// Setup the "PAGEDATA" array which is used by Twig
$PAGEDATA = array('CONFIG' => $CONFIG, 'VERSION' => $bCMS->getVersionNumber());
$PAGEDATA['BRANDING'] = bCMS::branding($CONFIG); // Server-wide branding (fork)

// Setup the "MAINTENANCEJOBPRIORITIES" array which is used by Twig
$GLOBALS['MAINTENANCEJOBPRIORITIES'] = [
    1 => ["class" => "danger", "id" => 1, "text" => "Emergency"],
    2 => ["class" => "danger", "id" => 2, "text" => "Business Critical"],
    3 => ["class" => "danger", "id" => 3, "text" => "Urgent"],
    4 => ["class" => "danger", "id" => 4, "text" => "Routine - High"],
    5 => ["class" => "warning", "id" => 5, "text" => "Routine - Medium", "default" => true],
    6 => ["class" => "warning", "id" => 6, "text" => "Routine - Low"],
    7 => ["class" => "warning", "id" => 7, "text" => "Monthly-cycle Maintenance"],
    8 => ["class" => "success", "id" => 8, "text" => "Annual-cycle Maintenance"],
    9 => ["class" => "success", "id" => 9, "text" => "Long Term"],
    10 => ["class" => "info", "id" => 10, "text" => "Log only"]
];
$PAGEDATA['MAINTENANCEJOBPRIORITIES'] = $GLOBALS['MAINTENANCEJOBPRIORITIES'];


// Include Twig Extensions
require_once __DIR__ . '/libs/twigExtensions.php';

// Did this request actually arrive over https? The reverse proxy terminates TLS, so $_SERVER['HTTPS'] alone isn't enough
function requestIsHttps() {
    if (!empty($_SERVER['HTTPS']) and strtolower($_SERVER['HTTPS']) !== 'off') return true;
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) and strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') return true;
    return false;
}

// How long a login lasts (in seconds) before inactivity ends it - configurable server-wide
function authSessionLifetimeSeconds() {
    global $CONFIG;
    $days = intval($CONFIG['AUTH_SESSION_LIFETIME_DAYS'] ?? 7);
    if ($days < 1 or $days > 365) $days = 7; //Guard against a missing or nonsense config value
    return $days * 24 * 60 * 60;
}

// Try to open up a session cookie
try {
    $sessionLifetime = authSessionLifetimeSeconds();
    //Without this PHP bins the session data after 24 minutes idle, no matter how long the cookie lasts
    ini_set('session.gc_maxlifetime', $sessionLifetime);
    ini_set('session.use_strict_mode', '1'); //Don't adopt a session id the client made up
    //A dedicated directory stops another PHP process sweeping /tmp with the default lifetime from binning our sessions,
    //and lets the container mount it as a volume so logins survive a restart
    $sessionSavePath = getenv('SESSION_SAVE_PATH') ?: '/var/lib/adamrms-sessions';
    if (!is_dir($sessionSavePath)) @mkdir($sessionSavePath, 0700, true);
    //If we can't write there, stay on PHP's default - a session that can't be saved logs everybody out silently
    if (is_dir($sessionSavePath) and is_writable($sessionSavePath)) session_save_path($sessionSavePath);
    $sessionCookieParams = [
        'path' => '/',
        'domain' => '',
        //Only mark it secure when the request really came over https, or direct http access could never log in
        'secure' => requestIsHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
    session_set_cookie_params(['lifetime' => $sessionLifetime] + $sessionCookieParams);
    session_start(); //Open up the session
    //PHP only sends the cookie when the session is created, so re-send it to slide the expiry forward on every request
    if (session_status() === PHP_SESSION_ACTIVE and isset($_COOKIE[session_name()]) and !headers_sent()) {
        setcookie(session_name(), session_id(), ['expires' => time() + $sessionLifetime] + $sessionCookieParams);
    }
} catch (Exception $e) {
    //Do Nothing
}


// Include the content security policy
$CSP = [
    "default-src" => [
        ["value" => "'none'", "comment" => ""]
    ],
    "script-src" => [
        ["value" => "'self'", "comment" => ""],
        ["value" => "'unsafe-inline'", "comment" => "We have loads of inline JS"],
        ["value" => "'unsafe-eval'", "comment" => ""],
        ["value" => "https://www.youtube.com", "comment" => "Training modules allow youtube embed"],
        ["value" => "https://*.ytimg.com", "comment" => "Training modules allow youtube embed"]
    ],
    "style-src" => [
        ["value" => "'unsafe-inline'", "comment" => "We have loads of inline CSS"],
        ["value" => "'self'", "comment" => ""],
    ],
    "font-src" => [
        ["value" => "'self'", "comment" => ""],
        ["value" => "data:", "comment" => ""],
    ],
    "manifest-src" => [
        ["value" => "'self'", "comment" => ""]
    ],
    "img-src" => [
        ["value" => "'self'", "comment" => ""],
        ["value" => "data:", "comment" => ""],
        ["value" => "blob:", "comment" => ""],
        ["value" => "https://*.ytimg.com", "comment" => "Training modules allow youtube embed"]
    ],
    "connect-src" => [
        ["value" => "'self'", "comment" => ""],
    ],
    "frame-src" => [
        ["value" => "'self'", "comment" => ""],
        ["value" => "blob:", "comment" => "Previews of PDFs made in the browser"],
        ["value" => "data:", "comment" => "The preview in the document settings"],
        ["value" => "https://www.youtube.com", "comment" => "Training modules allow youtube embed"]
    ],
    "object-src" => [
        ["value" => "'self'", "comment" => ""],
        ["value" => "blob:", "comment" => "Inline PDFs generated by the system"]
    ],
    "worker-src" => [
        ["value" => "'self'", "comment" => ""],
        ["value" => "blob:", "comment" => "Use of camera"]
    ],
    "frame-ancestors" => [
        ["value" => "'self'", "comment" => ""]
    ]
];

// A branding logo on another host (fork) may be shown
$brandingLogo = bCMS::branding($CONFIG)['logo'];
if ($brandingLogo and preg_match('#^https://([a-z0-9.-]+(?::\d{1,5})?)(?:[/?\#]|$)#i', $brandingLogo, $brandingLogoHost)) {
    $CSP['img-src'][] = ["value" => "https://" . $brandingLogoHost[1], "comment" => "Branding logo"];
}

if ($CONFIG['CSP_ENABLED'] === "Enabled") {
    // The only values allowed into the header from config: a host, optionally with a scheme, a leading "*." and a port
    $CSPSourcePattern = '/^((https?|wss?):\/\/)?(\*\.)?[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*(:\d{1,5})?$/';

    // Browsers upload to and show files from the file storage, wherever this installation keeps it (AWS S3, MinIO, Backblaze B2, Cloudflare R2 etc.)
    $CSPStorageSources = [];
    $CSPStorageBucket = $CONFIGCLASS->get('AWS_S3_BUCKET');
    if ($CSPStorageBucket) { //Whichever driver new uploads use, older files may still be in the bucket
        $CSPStorageURLs = [$CONFIGCLASS->get('AWS_S3_BROWSER_ENDPOINT')];
        if ($CONFIGCLASS->get('AWS_CLOUDFRONT_ENABLED') === 'Enabled') $CSPStorageURLs[] = $CONFIGCLASS->get('AWS_CLOUDFRONT_ENDPOINT');
        foreach ($CSPStorageURLs as $index => $CSPStorageURL) {
            $CSPStorageURL = parse_url((string) $CSPStorageURL);
            if (!is_array($CSPStorageURL) or !isset($CSPStorageURL['scheme'], $CSPStorageURL['host'])) continue;
            $CSPStoragePort = isset($CSPStorageURL['port']) ? ":" . $CSPStorageURL['port'] : "";
            $CSPStorageSources[] = $CSPStorageURL['scheme'] . "://" . $CSPStorageURL['host'] . $CSPStoragePort;
            // Unless path-style requests are on, the bucket is reached at a subdomain of the endpoint
            if ($index === 0) $CSPStorageSources[] = $CSPStorageURL['scheme'] . "://" . $CSPStorageBucket . "." . $CSPStorageURL['host'] . $CSPStoragePort;
        }
    }
    // Images can be resized through an image transform domain whichever storage driver holds them, Local included
    $CSPTransformURL = parse_url((string) $CONFIGCLASS->get('CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN'));
    if (is_array($CSPTransformURL) and isset($CSPTransformURL['scheme'], $CSPTransformURL['host'])) {
        $CSPStorageSources[] = $CSPTransformURL['scheme'] . "://" . $CSPTransformURL['host'] . (isset($CSPTransformURL['port']) ? ":" . $CSPTransformURL['port'] : "");
    }
    foreach (array_unique($CSPStorageSources) as $CSPSource) {
        if (!preg_match($CSPSourcePattern, $CSPSource)) continue;
        foreach (["img-src", "connect-src"] as $CSPDirective) {
            $CSP[$CSPDirective][] = ["value" => $CSPSource, "comment" => "File storage"];
        }
    }

    // Extra sources the administrator has allowed, such as an analytics host
    foreach (array_unique(preg_split('/[\s,]+/', (string) $CONFIG['CSP_EXTRA_SOURCES'], -1, PREG_SPLIT_NO_EMPTY)) as $CSPSource) {
        if (!preg_match($CSPSourcePattern, $CSPSource)) continue;
        foreach (["script-src", "style-src", "font-src", "img-src", "connect-src", "frame-src"] as $CSPDirective) {
            $CSP[$CSPDirective][] = ["value" => $CSPSource, "comment" => "Set in config"];
        }
    }

    $CSPString = "Content-Security-Policy: ";
    foreach ($CSP as $key => $value) {
        $CSPString .= $key;
        foreach ($value as $subvalue) {
            $CSPString .= " " . $subvalue['value'];
        }
        $CSPString .= ";";
    }
    header($CSPString);
}


// Include the Auth class
require_once __DIR__ . '/libs/Auth/main.php';
$GLOBALS['AUTH'] = new bID;
