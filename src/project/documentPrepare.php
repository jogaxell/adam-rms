<?php
require_once __DIR__ . '/../common/libs/bCMS/documentSettings.php';

/**
 * Everything project/pdf/definition.twig needs on top of the job itself (api/projects/data.php, or the sample job), put
 * into $PAGEDATA. Used by the document (projectInvoice.php) and by the preview in the document settings.
 * $PAGEDATA['GET'] holds what is ticked to be shown.
 */
function prepareProjectDocument(string $documentType, int $fileNumber): void
{
    global $PAGEDATA, $AUTH, $bCMS;
    $PAGEDATA['fileNumber'] = $fileNumber;
    $PAGEDATA['GET']['type'] = $documentType;
    $PAGEDATA['GET']['quote'] = $documentType == "quote";
    $PAGEDATA['GET']['deliveryNote'] = $documentType == "deliveryNote";
    // Switched-off modules: no quotes or invoices and no money on the other documents, no maintenance marks
    if (!$AUTH->data['instance']['modules']['finance']) {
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

    if ($PAGEDATA['USERDATA']['instance']['instances_logo'] and $PAGEDATA['GET']['instancelogo']) {
        $PAGEDATA['INSTANCELOGO'] = $bCMS->s3DataUri($PAGEDATA['USERDATA']['instance']['instances_logo']);
    } else $PAGEDATA['INSTANCELOGO'] = false;

    $settings = DocumentSettings::read($AUTH->data['instance']);
    $isClient = in_array($documentType, ["invoice", "quote", "deliveryNote"]); // The documents a client gets
    $number = (string) ($PAGEDATA['project']['projects_number'] ?: $PAGEDATA['project']['projects_id']);
    $rows = [];
    if ($isClient) $rows[] = [$texts['date'], DateFormat::date("now", false, true)];
    if ($documentType == "invoice" and $settings['invoiceNumber']) $rows[] = [$texts['invoiceNumber'], $number . "-" . $fileNumber];
    $due = ($documentType == "invoice" and $settings['paymentDays'] !== null) ? DateFormat::date(strtotime("+" . $settings['paymentDays'] . " days"), false, true) : "";
    if ($due !== "") $rows[] = [$texts['dueDate'], $due];
    if ($documentType == "quote" and $settings['quoteDays'] !== null) $rows[] = [$texts['validUntil'], DateFormat::date(strtotime("+" . $settings['quoteDays'] . " days"), false, true)];

    // The footer of an invoice or quote (terms and payment), with the same placeholders as the texts and {due_date}
    $terms = "";
    if (!empty($PAGEDATA['GET']['paymentTerms']) and ($documentType == "invoice" or $documentType == "quote")) {
        $terms = DocumentSettings::plainTerms($AUTH->data['instance'][$documentType == "quote" ? "instances_quoteTerms" : "instances_termsAndPayment"]);
        $terms = strtr(bCMS::fillDocumentText($terms, $placeholderValues), ["{due_date}" => $due]);
    }

    // The company details at the foot of every page a client gets, once any of them is filled in
    $company = [];
    if ($isClient) {
        $labelled = function (string $key) use ($settings, $texts) {
            return $settings[$key] === '' ? null : trim($texts[$key] . " " . $settings[$key]);
        };
        $legal = array_values(array_filter([$labelled('vatId'), $labelled('taxNumber'), $labelled('managingDirector'), $labelled('register')]));
        $bank = [];
        if ($documentType != "deliveryNote" and $settings['iban'] !== '') {
            $bank = array_values(array_filter([$settings['bankHolder'], $settings['bankName'], "IBAN: " . $settings['iban'], $settings['bic'] === '' ? null : "BIC: " . $settings['bic']]));
        }
        if ($legal or $bank) {
            $instance = $AUTH->data['instance'];
            $company = array_values(array_filter([
                array_values(array_filter([$instance['instances_name'], trim((string) $instance['instances_address'])])),
                array_values(array_filter([$instance['instances_phone'], $instance['instances_email'], $instance['instances_website']])),
                $legal,
                $bank,
            ]));
        }
    }

    $PAGEDATA['DOCUMENT'] = [
        "rows" => array_values(array_filter($rows, fn($row) => $row[0] !== "")),
        "terms" => $terms,
        "taxNote" => ($documentType == "invoice" or $documentType == "quote") ? $settings['taxNote'] : "",
        "company" => array_map(fn($column) => implode("\n", $column), $company),
        "accent" => $settings['accent'] ? DocumentSettings::ink($settings['accent']) : null,
    ];
}
