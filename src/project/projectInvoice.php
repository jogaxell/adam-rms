<?php
require_once __DIR__ . '/../common/headSecure.php';
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_GET['id'])) die($TWIG->render('404.twig', $PAGEDATA));
require_once __DIR__ . '/../api/projects/data.php'; //Where most of the data comes from

$PAGEDATA['GET'] = $_GET;
$PAGEDATA['GET']['generate'] = true;

$isQuote = $_GET['type'] == "quote";
$isDeliveryNote = $_GET['type'] == "deliveryNote";
$PAGEDATA['GET']['quote'] = $isQuote;
$PAGEDATA['GET']['deliveryNote'] = $isDeliveryNote;

$typeId = 20;
$PAGEDATA['GET']['fileType'] = 'Invoice';

switch ($_GET['type']) {
    case 'quote':
        $typeId = 21;
        $PAGEDATA['GET']['fileType'] = 'Quotation';
        break;
    case 'deliveryNote':
        $typeId = 22;
        $PAGEDATA['GET']['fileType'] = 'Delivery Note';
        break;
    default:
        break;
}

// The business's own texts for this kind of document (fork), placeholders filled in
$textsType = array_key_exists($_GET['type'] ?? '', bCMS::PROJECT_DOCUMENT_TYPES) ? $_GET['type'] : 'invoice';
$texts = $bCMS->projectDocumentTexts($AUTH->data['instance'])[$textsType];
$placeholderValues = [
    "job_number" => $PAGEDATA['project']['projects_number'] ?: $PAGEDATA['project']['projects_id'],
    "project" => $PAGEDATA['project']['projects_name'],
    "client" => $PAGEDATA['project']['clients_name'] ?? '',
    "business" => $AUTH->data['instance']['instances_name'],
    "date" => date("j M Y"),
    "document" => $texts['title'],
];
foreach ($texts as $field => $text) $texts[$field] = bCMS::fillDocumentText($text, $placeholderValues);
$PAGEDATA['TEXTS'] = $texts;
// Booking groups and free text lines (fork): the equipment list is printed in the same sections as on the project
$PAGEDATA['BOOKING'] = [
    "groups" => $PAGEDATA['FINANCIALS']['bookingGroups'],
    "freeLines" => $PAGEDATA['FINANCIALS']['freeLines'],
    "active" => count($PAGEDATA['FINANCIALS']['bookingGroups']) > 0 or count($PAGEDATA['FINANCIALS']['freeLines']) > 0,
    "sections" => projectFinance::bookingSections($PAGEDATA['FINANCIALS']['assetsAssigned'], $PAGEDATA['FINANCIALS']['bookingGroups'], $PAGEDATA['FINANCIALS']['freeLines'], $AUTH->data['instance']['instances_config_currency']),
];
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
    $documentType = array_key_exists($_GET['type'] ?? '', bCMS::PROJECT_DOCUMENT_TYPES) ? $_GET['type'] : 'invoice';
    $applies = $bCMS->projectDocumentDefaults($AUTH->data['instance'])[$documentType];
    $assetOptions = ["totalmass", "totalvalue", "assets", "showAll", "flagsBlocks", "checkboxes", "comments", "masses", "prices", "discounts"];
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