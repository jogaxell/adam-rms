<?php
require_once __DIR__ . '/../../common/headSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/Crewmail.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Documents & invoices", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$instance = $AUTH->data['instance'];
// Which documents this business makes, in the order of a job: invoices and quotes need Finance, the Crewmail Crew
$types = [];
if ($instance['modules']['finance']) $types += ["quote" => "Quote", "invoice" => "Invoice"];
$types += ["deliveryNote" => "Delivery note", "pickingList" => "Picking list", "returnNote" => "Return note"];

$options = $bCMS->projectDocumentOptions();
if (!$instance['modules']['maintenance']) unset($options['flagsBlocks']);
if (!$instance['modules']['finance']) unset($options['totalvalue']);

$PAGEDATA['DOCUMENTS'] = [
    "types" => $types,
    "options" => $options,
    "ticked" => $bCMS->projectDocumentDefaults($instance),
    "fields" => bCMS::PROJECT_DOCUMENT_TEXTS,
    "fieldTypes" => bCMS::PROJECT_DOCUMENT_TEXT_TYPES,
    "placeholders" => bCMS::PROJECT_DOCUMENT_PLACEHOLDERS,
    "stored" => $bCMS->projectDocumentTexts($instance, true),
    "defaults" => $bCMS->projectDocumentTexts([]),
    "details" => DocumentSettings::read($instance),
    "terms" => ["invoice" => DocumentSettings::plainTerms($instance['instances_termsAndPayment']), "quote" => DocumentSettings::plainTerms($instance['instances_quoteTerms'])],
    "smallBusinessNote" => DocumentSettings::SMALL_BUSINESS_NOTE,
];

// The preview can show a sample job or the latest one
$DBLIB->where("instances_id", $instance['instances_id']);
$DBLIB->where("projects_deleted", 0);
$DBLIB->orderBy("projects_id", "DESC");
$PAGEDATA['DOCUMENTS']['latestJob'] = $AUTH->instancePermissionCheck("PROJECTS:VIEW") ? $DBLIB->getOne("projects", ["projects_id", "projects_name"]) : null;

// The Crewmail: texts (a text equal to its default is not shown as an own text) and own logo
if ($instance['modules']['crew']) {
    $crewmail = Crewmail::settings($instance);
    $PAGEDATA['CREWMAIL'] = [
        "defaults" => Crewmail::TEXTS,
        "texts" => array_filter($crewmail['texts'], fn($text, $key) => $text !== Crewmail::TEXTS[$key], ARRAY_FILTER_USE_BOTH),
        "logoId" => $crewmail['logo'],
        "logo" => $crewmail['logo'] ? $bCMS->s3DataUri($crewmail['logo']) : null,
        "latestJob" => $AUTH->instancePermissionCheck("PROJECTS:RESOURCES:VIEW"),
    ];
}

echo $TWIG->render('instances/configuration/instances_configuration_invoices.twig', $PAGEDATA);
?>
