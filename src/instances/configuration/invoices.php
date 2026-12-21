<?php
require_once __DIR__ . '/../../common/headSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/Crewmail.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Business Invoice Settings", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['DOCUMENTDEFAULTS'] = [
    "types" => bCMS::PROJECT_DOCUMENT_TYPES,
    "options" => $bCMS->projectDocumentOptions(),
    "current" => $bCMS->projectDocumentDefaults($AUTH->data['instance']),
];

// Document texts (fork): the business's own wording, by document type, with the defaults for the empty fields
$PAGEDATA['DOCUMENTTEXTS'] = [
    "types" => bCMS::PROJECT_DOCUMENT_TYPES,
    "fields" => bCMS::PROJECT_DOCUMENT_TEXTS,
    "placeholders" => bCMS::PROJECT_DOCUMENT_PLACEHOLDERS,
    "stored" => $bCMS->projectDocumentTexts($AUTH->data['instance'], true),
    "defaults" => $bCMS->projectDocumentTexts([]),
];
// The latest project, to preview a document with
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
$DBLIB->orderBy("projects_id", "DESC");
$PAGEDATA['DOCUMENTTEXTS']['previewProject'] = $AUTH->instancePermissionCheck("PROJECTS:VIEW") ? $DBLIB->getOne("projects", ["projects_id", "projects_name"]) : null;

// The Crewmail: texts (a text equal to its default is not shown as an own text), accent, current logo
$crewmail = Crewmail::settings($AUTH->data['instance']);
$PAGEDATA['CREWMAIL'] = [
    "defaults" => Crewmail::TEXTS,
    "texts" => array_filter($crewmail['texts'], fn($text, $key) => $text !== Crewmail::TEXTS[$key], ARRAY_FILTER_USE_BOTH),
    "accent" => $crewmail['accent'],
    "logoId" => $crewmail['logo'],
    "logo" => Crewmail::logoDataUri($AUTH->data['instance']),
];

echo $TWIG->render('instances/configuration/instances_configuration_invoices.twig', $PAGEDATA);
?>
