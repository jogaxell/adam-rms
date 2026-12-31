<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/Booking/JobMaterial.php';
require_once __DIR__ . '/../../../common/libs/Booking/JobMaterialEditor.php';

use Money\Currencies\ISOCurrencies;
use Money\Parser\DecimalMoneyParser;

/** Stops unless the user has this permission and sent the job */
function materialRequire(string $permission): void
{
    global $AUTH;
    if (!$AUTH->instancePermissionCheck($permission) or !is_numeric($_POST['projects_id'] ?? null)) die("404");
}

function materialFail(string $message): never
{
    global $bCMS;
    finish(false, ["code" => "PARAM-ERROR", "message" => $bCMS->sanitizeString($message)]); // Shown as HTML, and can hold the names of jobs or what was typed
}

/** The posted answer to "In case ...": "book", "takeout" or null */
function materialInCase(): ?string
{
    return in_array($_POST['inCase'] ?? null, ['book', 'takeout'], true) ? $_POST['inCase'] : null;
}

/** Finishes with the question, which the pages ask and send the request again with the answer */
function materialAskCase(CaseQuestion $question): never
{
    global $bCMS;
    finish(false, ["code" => "INCASE", "message" => $bCMS->sanitizeString($question->getMessage())]);
}

/** Makes a change to the posted job and answers with $changes' result under $name, and the lines that are short now */
function materialChange(callable $changes, string $name = "result", bool $preview = false): never
{
    try {
        $done = JobMaterialEditor::run((int) $_POST['projects_id'], $changes, $preview);
    } catch (CaseQuestion $question) {
        materialAskCase($question);
    } catch (BookingException $error) {
        materialFail($error->getMessage());
    }
    finish(true, null, [$name => $done['result'], "short" => array_map(fn($id, $short) => ["id" => $id, "short" => $short], array_keys($done['short']), $done['short']), "othersShort" => $done['others'] ? max($done['others']) : 0, "kept" => array_map([$GLOBALS['bCMS'], 'sanitizeString'], $done['kept']), "came" => array_map([$GLOBALS['bCMS'], 'sanitizeString'], $done['came'])]);
}

/** Whose stock is being booked from: the posted business (stockInstance), one the user belongs to, or else the job's own */
function materialStockInstance(): int
{
    global $AUTH;
    $posted = $_POST['stockInstance'] ?? '';
    if ($posted === '') return (int) $AUTH->data['instance']['instances_id'];
    if (!is_numeric($posted) or !in_array((int) $posted, array_map('intval', $AUTH->data['instance_ids']), true)) materialFail("You can't book this business's stock");
    return (int) $posted;
}

/** @return array<int, string> the businesses whose stock the user may book: id => name, the job's own first */
function materialBusinesses(): array
{
    global $AUTH;
    $own = (int) $AUTH->data['instance']['instances_id'];
    $names = [];
    foreach ($AUTH->data['instances'] as $business) $names[(int) $business['instances_id']] = $business['instances_name'];
    uksort($names, fn($a, $b) => [$a !== $own, $names[$a]] <=> [$b !== $own, $names[$b]]);
    return $names;
}

/** @return int[] a posted list of ids */
function materialIds(string $field): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST[$field] ?? [])), fn($id) => $id > 0)));
    if (!$ids or count($ids) > 1000) materialFail("Please choose between 1 and 1000");
    return $ids;
}

/** The posted section, null for none */
function materialSection(): ?int
{
    return is_numeric($_POST['projectsSections_id'] ?? null) && $_POST['projectsSections_id'] > 0 ? (int) $_POST['projectsSections_id'] : null;
}

/** The section new material is for: 0 when "no section" was chosen, null when nothing was */
function materialAddSection(): ?int
{
    return ($_POST['projectsSections_id'] ?? null) === '0' ? 0 : materialSection();
}

/**
 * Checks one field typed into the list
 * @return mixed what to store: prices in the currency's smallest unit, null for an empty field
 */
function materialValue(string $field, mixed $value): mixed
{
    global $AUTH;
    if ($value !== null and !is_scalar($value)) materialFail("Invalid " . $field);
    $text = trim((string) $value);
    if ($field === "name") {
        if ($text === '' or mb_strlen($text) > 200) materialFail("A line needs a text of up to 200 characters");
        return $text;
    }
    if ($field === "comment") {
        if (mb_strlen($text) > 500) materialFail("A comment is longer than 500 characters");
        return $text === '' ? null : $text;
    }
    if ($field === "dispatch") return $text === "1" ? 1 : 0;
    if ($text === '') return $field === "discount" ? 0.0 : null;
    $number = str_replace(',', '.', $text);
    $formats = ["quantity" => '/^\d{1,5}(\.\d{1,2})?$/', "customPrice" => '/^-?\d{1,9}(\.\d{1,4})?$/', "discount" => '/^\d{1,3}(\.\d{1,2})?$/', "mass" => '/^\d{1,6}(\.\d{1,5})?$/', "bufferHours" => '/^\d{1,4}$/'];
    if (!preg_match($formats[$field], $number)) materialFail("Invalid " . (["customPrice" => "price", "bufferHours" => "number of hours", "mass" => "weight"][$field] ?? $field) . ": " . mb_substr($text, 0, 30));
    if ($field === "discount" and $number > 100) materialFail("A discount must be between 0 and 100%");
    if ($field !== "customPrice") return (float) $number;
    return (int) (new DecimalMoneyParser(new ISOCurrencies()))->parse($number, new Money\Currency($AUTH->data['instance']['instances_config_currency']))->getAmount();
}
