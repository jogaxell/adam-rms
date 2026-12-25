<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Booking/Inspections.php';

/** A record as the record page and the PDF show it */
function inspectionRecordData(array $record): array
{
    global $AUTH;
    return [
        "id" => (int) $record['inspectionRecords_id'], "tag" => $record['assets_tag'], "type" => $record['assetTypes_name'],
        "template" => $record['inspectionTemplates_name'], "date" => date("d M Y H:i", strtotime($record['inspectionRecords_timestamp'])), "tester" => $record['tester'],
        "passed" => (bool) $record['inspectionRecords_passed'], "answers" => array_map(fn($answer) => ["label" => $answer['label'], "answer" => $answer['answer'], "passed" => (bool) $answer['passed'], "na" => !empty($answer['na']), "record" => !empty($answer['record'])], $record['answers']),
        "comment" => $record['inspectionRecords_comment'], "corrects" => $record['correctedTimestamp'] ? date("d M Y H:i", strtotime($record['correctedTimestamp'])) : null,
        "nextDue" => $record['inspectionRecords_nextDue'] ? date("d M Y", strtotime($record['inspectionRecords_nextDue'])) : null,
        "business" => $record['business'] ?? $AUTH->data['instance']['instances_name'],
    ];
}
