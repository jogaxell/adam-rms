<?php
require_once __DIR__ . '/../common/headSecure.php';
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_GET['id'])) die($TWIG->render('404.twig', $PAGEDATA));
require_once __DIR__ . '/../api/projects/data.php'; //Where most of the data comes from

$PAGEDATA['GET'] = $_GET;
$PAGEDATA['GET']['generate'] = true;

// Document type => file type of the stored PDF (s3files_meta_type)
$typeIds = ["invoice" => 20, "quote" => 21, "deliveryNote" => 22, "pickingList" => 23, "returnNote" => 24];
$documentType = array_key_exists($_GET['type'] ?? '', $typeIds) ? $_GET['type'] : 'invoice';
$typeId = $typeIds[$documentType];
$PAGEDATA['GET']['type'] = $documentType;
$PAGEDATA['GET']['quote'] = $documentType == "quote";
$PAGEDATA['GET']['deliveryNote'] = $documentType == "deliveryNote";
// Switched-off modules: no quotes or invoices and no money on the other documents, no maintenance marks
if (!$AUTH->data['instance']['modules']['finance']) {
    if ($documentType == "invoice" or $documentType == "quote") die($TWIG->render('404.twig', $PAGEDATA));
    unset($PAGEDATA['GET']['totalvalue']);
}
if (!$AUTH->data['instance']['modules']['maintenance']) unset($PAGEDATA['GET']['flagsBlocks']);
$isWarehouse = in_array($documentType, ["pickingList", "returnNote"]);
// Only the invoice and quote show money, so nothing in the address can switch it on for the others
if ($documentType != "invoice" and $documentType != "quote") {
    foreach (["finance", "prices", "discounts", "subHires", "sales", "staff", "transport", "subJobs", "paymentTerms", "contents"] as $key) unset($PAGEDATA['GET'][$key]);
    $PAGEDATA['GET']['contents'] = true;
}
if ($isWarehouse) foreach (["totalmass", "totalvalue", "invoiceNotes"] as $key) unset($PAGEDATA['GET'][$key]);

// Picking list: each line's first storage location, so a section can be sorted in the order of the shelves
if ($documentType == "pickingList") {
    $PAGEDATA['PICKORDER'] = [];
    $lines = $PAGEDATA['MATERIAL']->lines;
    foreach ($lines as $line) {
        foreach ($line['units'] as $unit) {
            if (!$unit['storage_name']) continue;
            for ($walk = $line; $walk; $walk = $lines[$walk['projectsLines_parent']] ?? null) {
                $first = $PAGEDATA['PICKORDER'][$walk['id']] ?? null;
                if ($first === null or strcasecmp($unit['storage_name'], $first) < 0) $PAGEDATA['PICKORDER'][$walk['id']] = $unit['storage_name'];
            }
        }
    }
}

// Packages that are charged by their contents (no price of their own) show the sum of what is in them when the contents are left out
if ($documentType == "invoice" or $documentType == "quote") {
    $PAGEDATA['CONTENTSUMS'] = [];
    $lines = $PAGEDATA['MATERIAL']->lines;
    foreach ($lines as $line) {
        for ($parent = $lines[$line['projectsLines_parent']] ?? null; $parent; $parent = $lines[$parent['projectsLines_parent']] ?? null) {
            if ($parent['projectsLines_kind'] != 'package') continue;
            $sum = $PAGEDATA['CONTENTSUMS'][$parent['id']] ?? ["price" => $line['price']->multiply(0), "discountPrice" => $line['price']->multiply(0)];
            $PAGEDATA['CONTENTSUMS'][$parent['id']] = ["price" => $sum['price']->add($line['price']), "discountPrice" => $sum['discountPrice']->add($line['discountPrice'])];
        }
    }
}

// The business's own texts for this kind of document (fork), placeholders filled in
$texts = $bCMS->projectDocumentTexts($AUTH->data['instance'])[$documentType];
$placeholderValues = [
    "job_number" => $PAGEDATA['project']['projects_number'] ?: $PAGEDATA['project']['projects_id'],
    "project" => $PAGEDATA['project']['projects_name'],
    "client" => $PAGEDATA['project']['clients_name'] ?? '',
    "business" => $AUTH->data['instance']['instances_name'],
    "date" => DateFormat::date("now", false, true),
    "document" => $texts['title'],
];
foreach ($texts as $field => $text) $texts[$field] = bCMS::fillDocumentText($text, $placeholderValues);
$PAGEDATA['TEXTS'] = $texts;
$PAGEDATA['GET']['fileType'] = $texts['title'];

$DBLIB->where("s3files_meta_type", $typeId);
$DBLIB->where("instances_id",$AUTH->data['instance']['instances_id']);
$DBLIB->where("s3files_meta_subType",$_GET['id']);
$count = $DBLIB->getValue ("s3files", "count(*)");
if ($count) $fileNumber = ($count+1);
else $fileNumber = 1;
$PAGEDATA['fileNumber'] = $fileNumber;

if ($PAGEDATA['USERDATA']['instance']['instances_logo'] and $PAGEDATA['GET']['instancelogo']) {
    $PAGEDATA['INSTANCELOGO'] = $bCMS->s3DataUri($PAGEDATA['USERDATA']['instance']['instances_logo']);
} else $PAGEDATA['INSTANCELOGO'] = false;

// Preview (fork): the options that can be changed next to the preview - the same ones, with the same rules, as the
// Create dialog on the project page - and whether this user may edit the notes the document shows
if (isset($_GET['preview'])) {
    $applies = $bCMS->projectDocumentDefaults($AUTH->data['instance'])[$documentType];
    $assetOptions = ["totalmass", "totalvalue", "assets", "showAll", "contents", "flagsBlocks", "checkboxes", "comments", "masses", "prices", "discounts"];
    $financeOptions = ["finance", "prices", "discounts", "subHires", "sales", "staff", "transport", "subJobs", "paymentTerms"];
    $showFinance = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:VIEW") && $PAGEDATA['project']['projectsTypes_config_finance'] == 1;
    $PAGEDATA['PREVIEWOPTIONS'] = [];
    foreach ($bCMS->projectDocumentOptions() as $key => $option) {
        if (!array_key_exists($key, $applies)) continue;
        if (in_array($key, $assetOptions) and $PAGEDATA['project']['projectsTypes_config_assets'] != 1) continue;
        if (in_array($key, $financeOptions) and !$showFinance) continue;
        $PAGEDATA['PREVIEWOPTIONS'][] = [
            "key" => $key,
            "label" => $option['label'],
            "checked" => isset($_GET[$key]),
            "disabled" => $key == "instancelogo" && !$PAGEDATA['USERDATA']['instance']['instances_logo'],
            "finance" => in_array($key, $financeOptions),
        ];
    }
    $PAGEDATA['PREVIEWNOTES'] = $documentType == "deliveryNote"
        ? ["field" => "projects_deliveryNotes", "api" => "projects/changeDeliveryNotes.php", "label" => "Delivery notes", "canEdit" => $AUTH->instancePermissionCheck("PROJECTS:EDIT:DELIVERY_NOTES")]
        : ["field" => "projects_invoiceNotes", "api" => "projects/changeInvoiceNotes.php", "label" => "Invoice notes", "canEdit" => $AUTH->instancePermissionCheck("PROJECTS:EDIT:INVOICE_NOTES")];
}

echo $TWIG->render('project/pdf.twig', $PAGEDATA);