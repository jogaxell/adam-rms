<?php
header('Content-type: application/json');
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");
// CORS headers are set once the config (ROOTURL) is loaded, below - no more "Allow-Origin: *" (#870)
//Copy the payload over to get&post to maintain compatibility between the app and the frontend
$dataPayload = json_decode(file_get_contents('php://input'));
$dataPayload = (array) $dataPayload;
foreach ($dataPayload as $key=>$item) {
    if (is_array($item) or is_object($item)) continue; //Do this for simple values only for now
    $_GET[$key] = $item;
    $_POST[$key] = $item;
}
//Copy GET over to POST for older clients
foreach ($_GET as $key=>$item) {
    $_POST[$key] = $item;
}
//POST is now the authoritarian copy

//Many endpoints use the names of the fields they're sent as column names, which the database class doesn't escape, so drop any name that isn't a plain identifier
foreach (array_keys($_POST) as $key) {
    if (!preg_match('/^\w+$/', $key)) unset($_POST[$key]);
}
if (isset($_POST['formData']) and is_array($_POST['formData'])) {
    $_POST['formData'] = array_values(array_filter($_POST['formData'], function ($item) {
        return is_array($item) and isset($item['name']) and is_string($item['name']) and preg_match('/^\w+$/', $item['name']);
    }));
}


require_once __DIR__ . '/../common/head.php';
require_once __DIR__ . '/notifications/main.php';

/**
 * The origin (scheme://host[:port]) of a URL, or null
 */
function apiUrlOrigin($url) {
    $parts = parse_url((string) $url);
    if (!$parts or !isset($parts['scheme'], $parts['host'])) return null;
    return strtolower($parts['scheme'] . "://" . $parts['host'] . (isset($parts['port']) ? ":" . $parts['port'] : ""));
}
/**
 * Origins allowed to call the API from a browser page on another address: the server's own ROOTURL,
 * plus any listed (comma separated) in the CORS_ALLOWED_ORIGINS environment variable.
 */
function apiAllowedOrigins() {
    global $CONFIG;
    $origins = [apiUrlOrigin($CONFIG['ROOTURL'] ?? '')];
    foreach (explode(",", (string) getenv('CORS_ALLOWED_ORIGINS')) as $origin) {
        $origin = apiUrlOrigin(trim($origin));
        if ($origin) $origins[] = $origin;
    }
    return array_values(array_filter(array_unique($origins)));
}
/**
 * Whether this request was made by a page on another site (or another subdomain): the browser says so in
 * Sec-Fetch-Site, and older browsers in Origin. A request with neither (an app, curl, an old browser
 * navigating) is not treated as cross-site.
 */
function apiRequestIsCrossSite() {
    if (isset($_SERVER['HTTP_SEC_FETCH_SITE'])) {
        return !in_array(strtolower($_SERVER['HTTP_SEC_FETCH_SITE']), ["same-origin", "none"]);
    }
    if (isset($_SERVER['HTTP_ORIGIN']) and $_SERVER['HTTP_ORIGIN'] !== "null") {
        $origin = apiUrlOrigin($_SERVER['HTTP_ORIGIN']);
        $ownOrigins = apiAllowedOrigins();
        $scheme = (!empty($_SERVER['HTTPS']) and $_SERVER['HTTPS'] !== 'off') ? "https" : "http";
        if (isset($_SERVER['HTTP_HOST'])) $ownOrigins[] = strtolower($scheme . "://" . $_SERVER['HTTP_HOST']);
        return !in_array($origin, $ownOrigins);
    }
    return false;
}

if (isset($_SERVER['HTTP_ORIGIN']) and in_array(apiUrlOrigin($_SERVER['HTTP_ORIGIN']), apiAllowedOrigins())) {
    header("Access-Control-Allow-Origin: " . apiUrlOrigin($_SERVER['HTTP_ORIGIN']));
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
}
header("Vary: Origin", false);
if (($_SERVER['REQUEST_METHOD'] ?? '') === "OPTIONS") {
    http_response_code(204);
    exit;
}
//To prevent errors showing on the json output
if (getenv('DEV_MODE') == "true") {
    error_reporting(E_ERROR | E_PARSE);
    ini_set('display_errors', 1);
} else {
    // Errors are logged rather than shown - see common/head.php
    error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED & ~E_USER_DEPRECATED);
    ini_set('display_errors', 0);
}


//Finish function
function finish($result = false, $error = ["code" => null, "message"=> null], $response = []) {
    $dataReturn = ["result" => $result];
    if ($error) $dataReturn["error"] = $error;
    else $dataReturn["response"] = $response;

    die(json_encode($dataReturn));
}
use Money\Currency;
use Money\Money;
use Money\Currencies\ISOCurrencies;
use Money\Formatter\IntlMoneyFormatter;
function apiMoney($variable) {
    global $AUTH;
    if (!is_object($variable)) $variable = new Money($variable, new Currency($AUTH->data['instance']['instances_config_currency']));
    $currencies = new ISOCurrencies();
    $numberFormatter = new NumberFormatter('en_GB', NumberFormatter::CURRENCY);
    $moneyFormatter = new IntlMoneyFormatter($numberFormatter, $currencies);
    return $moneyFormatter->format($variable);
}
function apiMass($variable) {
    return number_format((float)$variable, 2, '.', '') . "kg";
}

class assetAssignmentSelector
{
    private $assignmentsProcess;
    private $projectid = false;
    private function selectAssignments($linkedassigmentid, $assignmentid = false)
    {
        global $DBLIB, $AUTH;
        if ($assignmentid) $DBLIB->where("assetsAssignments_id", $assignmentid);
        elseif ($linkedassigmentid) $DBLIB->where("assetsAssignments_linkedTo", $linkedassigmentid);
        else return false;
        $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("projects.projects_deleted", 0);
        $DBLIB->where("assets_deleted", 0);
        $DBLIB->where("assetsAssignments_deleted", 0);
        $DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "LEFT");
        $DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id","LEFT");
        $DBLIB->join("assetTypes","assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
        $assignments = $DBLIB->get("assetsAssignments", null, ["assetsAssignments_id", "assetsAssignments.projects_id","assetsAssignments.assetsAssignments_discount","assetsAssignments.assetsAssignments_customPrice","assetsAssignments.assetsAssignments_bound","projects.projects_id","assetsAssignments.assets_id","assets.assets_dayRate","assets.assets_weekRate","assetTypes_dayRate","assetTypes_weekRate","assetTypes_mass","assetTypes_value","assets.assets_value","assets.assets_mass","assetTypes.assetTypes_name","assets.assets_tag","assets.assets_assetGroups"]);
        if (!$assignments) return false;
        foreach ($assignments as $assignment) {
            $this->projectid = $assignment['projects_id'];
            $this->assignmentsProcess[] = $assignment;
            $this->selectAssignments($assignment['assetsAssignments_id']);
        }
    }
    public function __construct($assetsAssignments)
    {
        $this->assignmentsProcess = [];
        foreach ($assetsAssignments as $assignment) {
            $this->selectAssignments(false, $assignment);
        }
        if (count($this->assignmentsProcess) < 1) finish(false, ["message" => "No assignments to modify found"]);
        else return true;
    }
    public function getData() {
        return ["assignments" => $this->assignmentsProcess, "projectid" => $this->projectid];
    }
}