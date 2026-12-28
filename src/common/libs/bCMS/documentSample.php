<?php
require_once __DIR__ . '/../Booking/JobMaterial.php';

use Money\Currency;
use Money\Money;

/**
 * A made-up job for the live preview in the document settings, shaped like the real one (api/projects/data.php), so the
 * preview runs through the same templates as the documents. Nothing of it is stored.
 */
class SampleMaterial extends JobMaterial
{
    public function __construct(string $currencyCode, int $instanceId)
    {
        $money = fn(int $cents) => new Money($cents, new Currency($currencyCode));
        $unit = function (int $id, string $tag, ?string $step, ?string $storage, int $case = 0, bool $missing = false, bool $isCase = false) {
            return ["assets_id" => $id, "assets_tag" => $tag, "assetsAssignmentsStatus_step" => $step, "assetsAssignmentsStatus_id" => 0, "storage_name" => $storage,
                "assetsAssignments_case" => $case ?: null, "assets_linkedTo" => null, "assets_isCase" => $isCase ? 1 : 0, "assetsAssignments_missing" => $missing ? 1 : 0, "flagsblocks" => ["FLAG" => [], "BLOCK" => []]];
        };
        $line = function (int $id, string $kind, string $name, int $quantity, int $each, array $units = [], array $extra = []) use ($money, $instanceId) {
            return $extra + ["id" => $id, "projectsLines_kind" => $kind, "name" => $name, "quantity" => (float) $quantity, "units" => $units, "children" => [], "open" => 0, "subHired" => 0, "subHires" => [],
                "projectsLines_parent" => null, "projectsLines_comment" => "", "projectsLines_stockInstance" => $instanceId, "owner_name" => null, "projectsLines_discount" => 0,
                "projectsLines_dayRate" => $each, "projectsLines_weekRate" => null, "projectsLines_customPrice" => null, "assetCategories_name" => null, "assetTypes_name" => $name,
                "manufacturers_id" => 1, "manufacturers_name" => "", "assetTypes_mass" => 0, "assetTypes_definableFields" => null,
                "mass" => $units ? count($units) * 4.5 : 0, "value" => $money($each * $quantity * 20), "unitPrice" => $money($each), "price" => $money($each * $quantity), "discountPrice" => $money($each * $quantity)];
        };
        $case = $unit(9001, "A-0101", "out", "Warehouse, shelf 1", 0, false, true);
        $speakers = $line(2, "type", "Loudspeaker 12\"", 2, 7500, [$unit(9002, "A-0012", "out", "Warehouse, shelf 2"), $unit(9003, "A-0013", "back", "Warehouse, shelf 2")], ["projectsLines_parent" => 1, "assetCategories_name" => "Audio", "price" => $money(0), "discountPrice" => $money(0), "unitPrice" => $money(0)]);
        $package = $line(1, "package", "Small PA", 1, 22000, [], ["children" => [$speakers]]);
        $cables = $line(3, "type", "XLR cable 10 m", 6, 300, [$unit(9004, "C-0001", "out", "Warehouse, shelf 4", 9001), $unit(9005, "C-0002", "out", "Warehouse, shelf 4", 9001),
            $unit(9006, "C-0003", "pick", "Warehouse, shelf 4"), $unit(9007, "C-0004", "out", "Warehouse, shelf 4", 0, true)], ["assetCategories_name" => "Cables", "open" => 2, "projectsLines_comment" => "black"]);
        $caseLine = $line(4, "type", "Cable case", 1, 500, [$case], ["assetCategories_name" => "Cables"]);
        $lights = $line(5, "type", "LED PAR", 4, 1500, [], ["assetCategories_name" => "Lighting", "subHired" => 4, "subHires" => [["projectsSubHires_back" => 2]], "projectsLines_discount" => 10, "discountPrice" => $money(5400)]);
        $text = $line(6, "text", "Delivery, setup and dismantling", 1, 18000);

        $this->lines = [];
        foreach ([$package, $speakers, $cables, $caseLine, $lights, $text] as $item) $this->lines[$item['id']] = $item;
        $section = fn(?int $id, ?string $name, array $lines) => ["id" => $id, "name" => $name, "lines" => $lines,
            "totals" => ["price" => array_reduce($lines, fn($sum, $l) => $sum->add($l['price']), $money(0)), "discountPrice" => array_reduce($lines, fn($sum, $l) => $sum->add($l['discountPrice']), $money(0))]];
        $this->sections = [$section(0, null, [$text]), $section(1, "Audio", [$package, $cables, $caseLine]), $section(2, "Lighting", [$lights])];
        $sum = fn(string $key) => array_reduce($this->lines, fn($total, $l) => $total->add($l[$key]), $money(0));
        $this->totals = ["units" => count($this->units()), "subTotal" => $sum("price"), "total" => $sum("discountPrice"), "discounts" => $sum("price")->subtract($sum("discountPrice")),
            "mass" => array_sum(array_column($this->lines, "mass")), "value" => $sum("value")];
    }
}

/** Puts the sample job into $PAGEDATA, as api/projects/data.php would for a real one */
function sampleDocumentData(array $instance): void
{
    global $PAGEDATA, $AUTH;
    $currency = $instance['instances_config_currency'];
    $money = fn(int $cents) => new Money($cents, new Currency($currency));
    $day = fn(int $days, string $time) => date("Y-m-d ", strtotime("+" . $days . " days")) . $time;
    $PAGEDATA['project'] = [
        "projects_id" => 0, "instances_id" => $instance['instances_id'], "projects_number" => "2026-042", "projects_name" => "Summer festival",
        "projectsTypes_config_client" => 1, "projectsTypes_config_venue" => 1, "projectsTypes_config_assets" => 1, "projectsTypes_config_finance" => 1,
        "clients_name" => "Example Client", "clients_address" => "12 Example Street\n12345 Example City", "clients_website" => "www.example.com", "clients_email" => "office@example.com", "clients_phone" => "01234 567890",
        "users_name1" => $AUTH->data['users_name1'], "users_name2" => $AUTH->data['users_name2'], "users_email" => $AUTH->data['users_email'],
        "projects_dates_deliver_start" => $day(14, "08:00:00"), "projects_dates_use_start" => $day(14, "14:00:00"), "projects_dates_use_end" => $day(16, "23:00:00"), "projects_dates_deliver_end" => $day(17, "10:00:00"),
        "locations_name" => "Festival ground", "locations_address" => "1 Park Road, 12345 Example City",
        "projects_invoiceNotes" => "Sample note on the invoice.", "projects_deliveryNotes" => "Sample delivery note: use the east gate.",
    ];
    $PAGEDATA['MATERIAL'] = new SampleMaterial($currency, (int) $instance['instances_id']);
    $totals = $PAGEDATA['MATERIAL']->totals;
    $ledger = fn(array $entries) => ["ledger" => $entries, "total" => array_reduce($entries, fn($sum, $e) => $sum->add($e['payments_amountTotal']), $money(0))];
    $entry = fn(int $quantity, string $comment, int $each, array $extra = []) => $extra + ["payments_quantity" => $quantity, "payments_comment" => $comment, "payments_supplier" => "", "payments_amount" => $money($each), "payments_amountTotal" => $money($each * $quantity)];
    $payments = [
        "received" => $ledger([$entry(1, "Deposit", 10000)]),
        "sales" => $ledger([$entry(2, "Gaffer tape", 900)]),
        "subHire" => $ledger([$entry(1, "Generator", 15000)]),
        "staff" => $ledger([]),
        "transport" => $ledger([$entry(1, "There and back", 9000, ["vehicles_name" => "Van", "vehicles_licensePlate" => "AB 123", "payments_distanceKm" => 75.0])]),
        "services" => ["ledger" => [], "total" => $money(4000)],
        "subJobs" => ["ledger" => [], "total" => $money(0), "paid" => $money(0), "viaParent" => $money(0)],
        "viaParent" => ["total" => $money(0), "parent" => null],
    ];
    $crew = ["projectsResources_status" => "confirmed", "projectsResources_quantity" => 2, "crewRoles_name" => "Technician", "days" => 3, "dayRanges" => [[$day(14, "00:00:00"), $day(16, "00:00:00")]], "projectsResources_start" => $day(14, "08:00:00"), "projectsResources_end" => $day(16, "23:00:00"), "dayRate" => $money(25000), "price" => $money(150000)];
    $payments["staff"]["total"] = $crew['price'];
    $payments["subTotal"] = $totals['total']->add($payments['sales']['total'], $payments['subHire']['total'], $payments['staff']['total'], $payments['transport']['total'], $payments['services']['total']);
    $payments["total"] = $payments['subTotal']->subtract($payments['received']['total']);
    $PAGEDATA['FINANCIALS'] = ["priceMaths" => ["durationDays" => 4, "dayRateMultiplier" => 2.5], "mass" => $totals['mass'], "value" => $totals['value'],
        "prices" => ["subTotal" => $totals['subTotal'], "discounts" => $totals['discounts'], "total" => $totals['total']], "payments" => $payments, "crew" => [$crew], "transportBookings" => [],
        "services" => [["name" => "Site visit", "resourceTypes_name" => "Appointment", "projectsResources_status" => "confirmed", "projectsResources_priceMethod" => "hour", "projectsResources_start" => $day(7, "10:00:00"), "dayRanges" => [[$day(7, "00:00:00"), $day(7, "00:00:00")]], "units" => 1, "rate" => $money(4000), "price" => $money(4000)]]];
}
