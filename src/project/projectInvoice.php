<?php
require_once __DIR__ . '/../common/headSecure.php';
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_GET['id'])) die($TWIG->render('404.twig', $PAGEDATA));
require_once __DIR__ . '/../api/projects/data.php'; //Where most of the data comes from

$PAGEDATA['GET'] = $_GET;
$PAGEDATA['GET']['generate'] = true;

require_once __DIR__ . '/documentPrepare.php';

// Document type => file type of the stored PDF (s3files_meta_type)
$typeIds = ["invoice" => 20, "quote" => 21, "deliveryNote" => 22, "pickingList" => 23, "returnNote" => 24];
$documentType = array_key_exists($_GET['type'] ?? '', $typeIds) ? $_GET['type'] : 'invoice';
$typeId = $typeIds[$documentType];
// Switched-off modules: no quotes or invoices
if (!$AUTH->data['instance']['modules']['finance'] and ($documentType == "invoice" or $documentType == "quote")) die($TWIG->render('404.twig', $PAGEDATA));

$DBLIB->where("s3files_meta_type", $typeId);
$DBLIB->where("instances_id",$AUTH->data['instance']['instances_id']);
$DBLIB->where("s3files_meta_subType",$_GET['id']);
$count = $DBLIB->getValue ("s3files", "count(*)");
if ($count) $fileNumber = ($count+1);
else $fileNumber = 1;
// Sub-jobs with a section of their own on a main job's quote, invoice or picking list
$sections = null;
if (!empty($_GET['withSections']) and in_array($documentType, ["invoice", "quote", "pickingList"])) $sections = array_map('intval', (array) ($_GET['sections'] ?? []));
prepareProjectDocument($documentType, $fileNumber, $sections);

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
    // The same choice of sub-jobs as in the dialog
    $PAGEDATA['PREVIEWSECTIONS'] = in_array($documentType, ["invoice", "quote", "pickingList"]) ? array_map(fn($job) => $job + ["checked" => $sections !== null && in_array((int) $job['projects_id'], $sections)], $PAGEDATA['project']['subProjects']) : [];
    $PAGEDATA['PREVIEWNOTES'] = $documentType == "deliveryNote"
        ? ["field" => "projects_deliveryNotes", "api" => "projects/changeDeliveryNotes.php", "label" => "Delivery notes", "canEdit" => $AUTH->instancePermissionCheck("PROJECTS:EDIT:DELIVERY_NOTES")]
        : ["field" => "projects_invoiceNotes", "api" => "projects/changeInvoiceNotes.php", "label" => "Invoice notes", "canEdit" => $AUTH->instancePermissionCheck("PROJECTS:EDIT:INVOICE_NOTES")];
}

echo $TWIG->render('project/pdf.twig', $PAGEDATA);