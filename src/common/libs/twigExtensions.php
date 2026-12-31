<?php
use Money\Currency;
use Money\Money;
use Money\Currencies\ISOCurrencies;
use Money\Formatter\IntlMoneyFormatter;
use Money\Formatter\DecimalMoneyFormatter;

$TWIG->addFilter(new \Twig\TwigFilter('timeago', function ($datetime) {
    $time = time() - strtotime($datetime);
    $units = array (
        31536000 => 'year',
        2592000 => 'month',
        604800 => 'week',
        86400 => 'day',
        3600 => 'hour',
        60 => 'minute',
        1 => 'second'
    );
    foreach ($units as $unit => $val) {
        if ($time < $unit) continue;
        $numberOfUnits = floor($time / $unit);
        return ($val == 'second')? 'a few seconds ago' :
            (($numberOfUnits>1) ? $numberOfUnits : 'a')
            .' '.$val.(($numberOfUnits>1) ? 's' : '').' ago';
    }
}));
// Dates and times (fork): user* follow the signed-in user's choice; document* are the same for everyone, for PDFs and messages
require_once __DIR__ . '/bCMS/dateFormat.php';
foreach (["user" => false, "document" => true] as $prefix => $standard) {
    $TWIG->addFilter(new \Twig\TwigFilter($prefix . 'Date', fn($value, $weekday = false) => DateFormat::date($value, $weekday, $standard)));
    $TWIG->addFilter(new \Twig\TwigFilter($prefix . 'DayMonth', fn($value, $weekday = false) => DateFormat::dayMonth($value, $weekday, $standard)));
    $TWIG->addFilter(new \Twig\TwigFilter($prefix . 'Time', fn($value, $seconds = false) => DateFormat::time($value, $seconds, $standard)));
    $TWIG->addFilter(new \Twig\TwigFilter($prefix . 'DateTime', fn($value, $weekday = false, $seconds = false) => DateFormat::dateTime($value, $weekday, $seconds, $standard)));
    $TWIG->addFilter(new \Twig\TwigFilter($prefix . 'DayMonthTime', fn($value, $weekday = false) => DateFormat::dayMonthTime($value, $weekday, $standard)));
}
$TWIG->addFunction(new \Twig\TwigFunction('datePreferences', fn() => DateFormat::preferences()));
$TWIG->addFilter(new \Twig\TwigFilter('formatsize', function ($var) {
    global $bCMS;
    return $bCMS->formatSize($var);
}));
$TWIG->addFilter(new \Twig\TwigFilter('cleanString', function ($var) {
    global $bCMS;
    return $bCMS->cleanString($var);
}));
$TWIG->addFilter(new \Twig\TwigFilter('serverPermissions', function ($permissionid) {
    global $AUTH;
    if (!$AUTH->login) return false;
    else return $AUTH->serverPermissionCheck($permissionid);
}));
$TWIG->addFilter(new \Twig\TwigFilter('instancePermissions', function ($permissionid) {
    global $AUTH;
    if (!$AUTH->login) return false;
    else return $AUTH->instancePermissionCheck($permissionid);
}));
$TWIG->addFilter(new \Twig\TwigFilter('modifyGet', function ($array) {
    global $bCMS;
    return http_build_query(($bCMS->modifyGet($array)));
}));
// Pickers (common/macros/pickers.twig): location rows in tree order, and rows grouped under a column's value
$TWIG->addFilter(new \Twig\TwigFilter('locationTree', function ($rows) {
    global $bCMS;
    return $bCMS->locationTree($rows ?: []);
}));
$TWIG->addFilter(new \Twig\TwigFilter('groupRows', function ($rows, $column) {
    $groups = [];
    foreach ($rows ?: [] as $row) $groups[$row[$column] ?? ""][] = $row;
    return $groups;
}));
// The current query string with one flag switched on or off (and back to the first page), for View menus.
// Unlike modifyGet it leaves $_GET alone, so a menu can offer several of these.
$TWIG->addFunction(new \Twig\TwigFunction('toggleGet', function ($key, $state = null) {
    // $state: null switches the flag, true turns it on, false turns it off
    $query = $_GET;
    $on = $state === null ? !array_key_exists($key, $query) : (bool) $state;
    if ($on) $query[$key] = '';
    else unset($query[$key]);
    unset($query['page']);
    return http_build_query($query);
}));
// A static asset's URL with its file's change time on it, so browsers fetch it again after an update instead of
// keeping an old cached copy: {{ 'static-assets/css/fork-modern.css'|withFileVersion }}
$TWIG->addFilter(new \Twig\TwigFilter('withFileVersion', function ($path) {
    $file = __DIR__ . '/../../' . ltrim($path, '/');
    return $path . (is_file($file) ? '?v=' . filemtime($file) : '');
}));
// The current query string with keys set to values (null removes a key), back to the first page; leaves $_GET alone
$TWIG->addFunction(new \Twig\TwigFunction('keepGet', function ($keys) {
    // Hidden fields for a search form, so that searching keeps the list's filter
    $html = '';
    foreach ($keys as $key) if (isset($_GET[$key]) and is_string($_GET[$key])) $html .= '<input type="hidden" name="' . htmlspecialchars($key, ENT_QUOTES) . '" value="' . htmlspecialchars($_GET[$key], ENT_QUOTES) . '">';
    return $html;
}, ['is_safe' => ['html']]));
$TWIG->addFunction(new \Twig\TwigFunction('setGet', function ($values) {
    $query = $_GET;
    foreach ($values as $key => $value) {
        if ($value === null) unset($query[$key]);
        else $query[$key] = $value;
    }
    unset($query['page']);
    return http_build_query($query);
}));
$TWIG->addFilter(new \Twig\TwigFilter('randomString', function ($characters) {
    global $bCMS;
    return $bCMS->randomString($characters);
}));
$TWIG->addFilter(new \Twig\TwigFilter('s3URL', function ($fileid, $size = null) {
    global $CONFIG;
    $url = $CONFIG['ROOTURL'] . "/api/file/index.php?r&f=" . $fileid;
    if ($size !== null) $url .= "&s=" . rawurlencode((string)$size);
    return $url;
}));
$TWIG->addFilter(new \Twig\TwigFilter('jsonDecode', function ($raw) {
    if ($raw == null) return [];
    $data = json_decode($raw,true);
    return $data;
}));
$TWIG->addFilter(new \Twig\TwigFilter('cableColourParse', function ($raw,$length = 1,$text = false) {
    if ($raw == null) return "";
    $data = json_decode($raw,true);
    if (!is_array($data) or count($data) == 0) return ($text ? "white":"black");
    $length = (float) str_replace(",", ".", (string) $length); // "1,5", "1.5" and "1.50" are the same cable
    $closest = null;
    $closestDistance = null;
    foreach ($data as $key=>$item) {
        $distance = abs((float) str_replace(",", ".", (string) $key) - $length);
        if ($closestDistance === null || $distance < $closestDistance) {
            $closest = $key;
            $closestDistance = $distance;
        }
    }
    return $data[$closest][($text ? "text":"background")]; // Exact length if there is one, otherwise the nearest
}));
$TWIG->addFilter(new \Twig\TwigFilter('fontAwesomeFile', function ($extension) {
    switch (strtolower($extension)) {
        case "gif":
            return 'fa-file-image';
            break;

        case "jpeg":
            return 'fa-file-image';
            break;

        case "jpg":
            return 'fa-file-image';
            break;

        case "png":
            return 'fa-file-image';
            break;

        case "pdf":
            return 'fa-file-pdf';
            break;

        case "doc":
            return 'fa-file-word';
            break;

        case "docx":
            return 'fa-file-word';
            break;

        case "ppt":
            return 'fa-file-powerpoint';
            break;

        case "pptx":
            return 'fa-file-powerpoint';
            break;

        case "xls":
            return 'fa-file-excel';
            break;

        case "xlsx":
            return 'fa-file-excel';
            break;

        case "csv":
            return 'fa-file-csv';
            break;

        case "aac":
            return 'fa-file-audio';
            break;

        case "mp3":
            return 'fa-file-audio';
            break;

        case "ogg":
            return 'fa-file-audio';
            break;

        case "avi":
            return 'fa-file-video';
            break;

        case "flv":
            return 'fa-file-video';
            break;

        case "mkv":
            return 'fa-file-video';
            break;

        case "mp4":
            return 'fa-file-video';
            break;

        case "gz":
            return 'fa-file-archive';
            break;

        case "zip":
            return 'fa-file-archive';
            break;

        case "css":
            return 'fa-file-code';
            break;

        case "html":
            return 'fa-file-code';
            break;

        case "js":
            return 'fa-file-code';
            break;

        case "txt":
            return 'fa-file-alt';
            break;
        default:
            return 'fa-file';
            break;

    }
}));

// Job number (fork): a project's custom number, or its ID when it has none
$TWIG->addFilter(new \Twig\TwigFilter('jobNumber', function ($project) {
    if (!is_array($project)) return $project;
    if (isset($project['projects_number']) and $project['projects_number'] !== null and $project['projects_number'] !== '') return $project['projects_number'];
    return $project['projects_id'] ?? '';
}));
$TWIG->addFilter(new \Twig\TwigFilter('aTag', function ($id) {
    global $bCMS;
    return $bCMS->aTag($id);
}));
$TWIG->addFilter(new \Twig\TwigFilter('md5', function ($id) {
    return md5($id);
}));


$TWIG->addFilter(new \Twig\TwigFilter('money', function ($variable,$currency = false) {
    global $AUTH;
    if (!is_object($variable)) $variable = new Money($variable, new Currency(($currency ?: $AUTH->data['instance']['instances_config_currency'])));
    $currencies = new ISOCurrencies();
    $numberFormatter = new NumberFormatter('en_GB', NumberFormatter::CURRENCY);
    $moneyFormatter = new IntlMoneyFormatter($numberFormatter, $currencies);
    return $moneyFormatter->format($variable);
}));
$TWIG->addFilter(new \Twig\TwigFilter('moneyDecimal', function ($variable,$currency = false) {
    global $AUTH;
    if ($variable === null) return null;
    if (!is_object($variable)) $variable = new Money($variable, new Currency(($currency ?: $AUTH->data['instance']['instances_config_currency'])));
    $currencies = new ISOCurrencies();
    $moneyFormatter = new DecimalMoneyFormatter($currencies);
    return $moneyFormatter->format($variable);
}));
$TWIG->addFilter(new \Twig\TwigFilter('moneyPositive', function ($variable) {
    //TO BE USED WITH CAUTION - ONLY NORMALLY FOR CHECKING GREATER THAN 0
    if (!is_object($variable)) return ($variable > 0);
    return $variable->isPositive(); //False when 0
}));
// Storage (warehouse) location ids of the current business, for narrowing storage location pickers
$TWIG->addFunction(new \Twig\TwigFunction('warehouseLocationIds', function () {
    global $bCMS, $AUTH;
    if (!isset($AUTH->data['instance']['instances_id'])) return [];
    return $bCMS->warehouseLocationIds($AUTH->data['instance']['instances_id']);
}));
$TWIG->addFunction(new \Twig\TwigFunction('moneySymbol', function ($currency = false) {
    global $AUTH;
    $currencyCode = $currency ?: $AUTH->data['instance']['instances_config_currency'];
    $numberFormatter = new NumberFormatter('en_GB' . "@currency=$currencyCode", NumberFormatter::CURRENCY);
    $symbol = $numberFormatter->getSymbol(NumberFormatter::CURRENCY_SYMBOL);
    return $symbol;
}));
$TWIG->addFilter(new \Twig\TwigFilter('mass', function ($variable) {
    return number_format((float)$variable, 2, '.', '') . "kg";
}));
$TWIG->addFilter(new \Twig\TwigFilter('nbsp', function ($string) {
    return str_replace(" ","&nbsp;", $string);
}, [
    'pre_escape' => 'html',
    'is_safe' => ['html'],
]));
// Whether a module is switched on for the current business (v2). Without a business everything counts as on
$TWIG->addFunction(new \Twig\TwigFunction('module', function (string $key) {
    global $AUTH;
    if (!$AUTH->login or !$AUTH->data['instance']) return true;
    return (Modules::enabled($AUTH->data['instance'])[$key] ?? true) === true;
}));
// Training: the states someone can be in with a module, and how many required ones the user still has to do
$TWIG->addFunction(new \Twig\TwigFunction('trainingStates', function () {
    require_once __DIR__ . '/Training.php';
    return Training::STATES;
}));
// The guide (v2): guide('jobs/jobs.md') is a page's address, currentGuide() the current page's (see Help)
$TWIG->addFunction(new \Twig\TwigFunction('guide', function (string $page = '') {
    global $CONFIG;
    require_once __DIR__ . '/Help.php';
    return Help::url($CONFIG, $page);
}));
$TWIG->addFunction(new \Twig\TwigFunction('currentGuide', function () {
    global $CONFIG;
    require_once __DIR__ . '/Help.php';
    return Help::current($CONFIG);
}));
$TWIG->addFunction(new \Twig\TwigFunction('trainingTodo', function () {
    global $AUTH;
    if (!$AUTH->login or !$AUTH->data['instance']) return 0;
    require_once __DIR__ . '/Training.php';
    return Training::todoCount($AUTH->data);
}));
// The server's own background for the login pages, or null for the moving heads
$TWIG->addFunction(new \Twig\TwigFunction('loginBackground', function () {
    require_once __DIR__ . '/LoginBackground.php';
    return LoginBackground::url();
}));
// The server settings sidebar (v2), see ServerSettings
$TWIG->addFunction(new \Twig\TwigFunction('serverSettingsMenu', function () {
    global $AUTH, $CONFIG;
    if (!$AUTH->login) return ["open" => false, "url" => null, "groups" => []];
    require_once __DIR__ . '/ServerSettings.php';
    return ServerSettings::menu($AUTH, $CONFIG, $_SERVER['REQUEST_URI'] ?? '');
}));
// Where the current page is (fork): breadcrumbs and the sidebar entry to mark, see Navigation
$TWIG->addFunction(new \Twig\TwigFunction('navigation', function (array $context) {
    global $AUTH, $CONFIG;
    if (!$AUTH->login) return ["crumbs" => [], "sidebar" => [], "tabs" => false];
    require_once __DIR__ . '/Navigation.php';
    require_once __DIR__ . '/ServerSettings.php';
    require_once __DIR__ . '/SettingsMenu.php';
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    $settings = $AUTH->data['instance'] ? SettingsMenu::build($AUTH, $CONFIG, $uri) : ["open" => false, "groups" => []];
    return Navigation::build($AUTH, $CONFIG, $context, $settings, ServerSettings::menu($AUTH, $CONFIG, $uri));
}, ['needs_context' => true]));
// The business settings sidebar (v2), see SettingsMenu
$TWIG->addFunction(new \Twig\TwigFunction('settingsMenu', function () {
    global $AUTH, $CONFIG;
    if (!$AUTH->login or !$AUTH->data['instance']) return ["open" => false, "groups" => []];
    require_once __DIR__ . '/SettingsMenu.php';
    return SettingsMenu::build($AUTH, $CONFIG, $_SERVER['REQUEST_URI'] ?? '');
}));
