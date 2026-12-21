<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/AssetBarcodes.php';

use Money\Currencies\ISOCurrencies;
use Money\Parser\DecimalMoneyParser;

/* Creates or changes a package and its contents */
if (!$AUTH->instancePermissionCheck("ASSETS:PACKAGES:EDIT")) die("404");
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$userId = (int) $AUTH->data['users_userid'];
$fail = fn(string $message) => finish(false, ["code" => "PARAM-ERROR", "message" => $bCMS->sanitizeString($message)]);

$packageId = is_numeric($_POST['packages_id'] ?? null) ? (int) $_POST['packages_id'] : null;
if ($packageId) {
    // Someone else's personal package is not there for this user
    $existing = $DBLIB->rawQueryOne("SELECT packages_id FROM packages WHERE packages_id = ? AND instances_id = ? AND packages_deleted = 0 AND (users_userid IS NULL OR users_userid = ?)", [$packageId, $instanceId, $userId]);
    if (!$existing) $fail("Package not found");
}

$name = trim((string) ($_POST['name'] ?? ''));
if ($name === '' or mb_strlen($name) > 200) $fail("A package needs a name of up to 200 characters");
$description = trim((string) ($_POST['description'] ?? ''));
if (mb_strlen($description) > 5000) $fail("The description is too long");
$rate = function (string $field) use ($fail, $AUTH): ?int {
    $text = str_replace(',', '.', trim((string) ($_POST[$field] ?? '')));
    if ($text === '') return null;
    if (!preg_match('/^\d{1,9}(\.\d{1,4})?$/', $text)) $fail("Invalid price: " . mb_substr($text, 0, 30));
    return (int) (new DecimalMoneyParser(new ISOCurrencies()))->parse($text, new Money\Currency($AUTH->data['instance']['instances_config_currency']))->getAmount();
};
$dayRate = $rate('dayRate');
$weekRate = $rate('weekRate');
$barcode = trim((string) ($_POST['barcode'] ?? ''));
if ($barcode !== '') {
    if (mb_strlen($barcode) > 500) $fail("The code is too long");
    $taken = AssetBarcodes::usedBy($barcode, $instanceId, 0, 0, $packageId ?? 0);
    if ($taken) $fail("This code is already " . $taken);
}

$items = json_decode((string) ($_POST['items'] ?? '[]'), true);
if (!is_array($items) or count($items) > 200) $fail("Invalid contents");
$clean = [];
foreach ($items as $item) {
    $typeId = filter_var($item['assetTypes_id'] ?? null, FILTER_VALIDATE_INT);
    $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1, "max_range" => 1000]]);
    if (!$typeId or $quantity === false) $fail("Each type needs a quantity between 1 and 1000");
    $clean[$typeId] = ($clean[$typeId] ?? 0) + $quantity;
}
if ($clean) {
    $known = $DBLIB->rawQuery("SELECT assetTypes_id FROM assetTypes WHERE assetTypes_deleted = 0 AND (instances_id IS NULL OR instances_id = ?) AND assetTypes_id IN (" . implode(",", array_map('intval', array_keys($clean))) . ")", [$instanceId]);
    if (count($known) !== count($clean)) $fail("An asset type wasn't found");
}

$values = ["packages_name" => $name, "packages_description" => $description === '' ? null : $description, "packages_dayRate" => $dayRate, "packages_weekRate" => $weekRate,
    "packages_barcode" => $barcode === '' ? null : $barcode];
if (isset($_POST['personal'])) $values["users_userid"] = $_POST['personal'] === '1' ? $userId : null;

$DBLIB->startTransaction();
if ($packageId) {
    $DBLIB->where("packages_id", $packageId);
    $saved = $DBLIB->update("packages", $values);
} else {
    $saved = $packageId = $DBLIB->insert("packages", $values + ["instances_id" => $instanceId]);
}
if (!$saved) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-FAIL", "message" => "Could not save the package"]);
}
$DBLIB->where("packages_id", $packageId);
$DBLIB->update("packagesItems", ["packagesItems_deleted" => 1]);
$rank = 0;
foreach ($clean as $typeId => $quantity) {
    if (!$DBLIB->insert("packagesItems", ["packages_id" => $packageId, "assetTypes_id" => $typeId, "packagesItems_quantity" => $quantity, "packagesItems_rank" => $rank++])) {
        $DBLIB->rollback();
        finish(false, ["code" => "SAVE-FAIL", "message" => "Could not save the contents"]);
    }
}
$DBLIB->commit();
$bCMS->auditLog(isset($existing) ? "EDIT-PACKAGE" : "NEW-PACKAGE", "packages", $name, $userId, null, null, $packageId);
finish(true, null, ["packages_id" => (int) $packageId]);

/** @OA\Post(
 *     path="/packages/save.php",
 *     summary="Save a package",
 *     description="Creates a package, or changes one (packages_id), with its contents. Requires Instance Permission ASSETS:PACKAGES:EDIT",
 *     operationId="savePackage",
 *     tags={"packages"},
 *     @OA\Response(response="200", description="packages_id"),
 *     @OA\Parameter(name="packages_id", in="query", description="The package to change; left out a new one is made", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="name", in="query", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="description", in="query", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="dayRate", in="query", description="Own price per day. Without day and week rate its contents are charged", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="weekRate", in="query", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="barcode", in="query", description="A code that adds the package when scanned on a job, unique in the business", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="personal", in="query", description="1: only you see it, 0: everyone in the business. Left out it stays as it is", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="items", in="query", description="JSON list of {assetTypes_id, quantity}; replaces the contents", required="true", @OA\Schema(type="string")),
 * )
 */
