<?php

require_once __DIR__ . '/JobMaterialEditor.php';

/**
 * Inspections: templates of checks with an interval, assigned to asset types, and records for each unit, for DGUV V3
 * and any other regular check. A record is never changed or deleted; a correction is a new record that refers to the
 * one it corrects, so the newest record of a unit and template counts.
 */
class Inspections
{
    public const KINDS = ['yesno', 'choice', 'text', 'reading'];

    /** The sample DGUV V3 checks for portable equipment: label, kind, unit, choices. The same as in migration 20261221170000 */
    public const DGUV_V3 = [
        ["Sichtprüfung: Gehäuse unbeschädigt", "yesno", null, null],
        ["Anschlussleitung und Stecker unbeschädigt", "yesno", null, null],
        ["Zugentlastung und Knickschutz in Ordnung", "yesno", null, null],
        ["Typenschild und Kennzeichnung lesbar", "yesno", null, null],
        ["Schutzklasse", "choice", null, [["label" => "I", "pass" => true], ["label" => "II", "pass" => true], ["label" => "III", "pass" => true]]],
        ["Schutzleiterwiderstand", "reading", "Ω", null],
        ["Isolationswiderstand", "reading", "MΩ", null],
        ["Schutzleiterstrom / Ersatzableitstrom", "reading", "mA", null],
        ["Berührungsstrom", "reading", "mA", null],
        ["Funktionsprüfung bestanden", "yesno", null, null],
        ["Messgerät (Typ, Seriennummer)", "text", null, null],
    ];

    /** Gives a new business the sample DGUV V3 template, without limits or an interval */
    public static function addSample(int $instanceId): void
    {
        global $DBLIB;
        $templateId = $DBLIB->insert("inspectionTemplates", ["instances_id" => $instanceId, "inspectionTemplates_name" => "DGUV V3 (Beispiel)",
            "inspectionTemplates_description" => "Prüfung ortsveränderlicher elektrischer Betriebsmittel. Grenzwerte und Prüffrist legt eure Elektrofachkraft je nach Gerät und Einsatz fest."]);
        if (!$templateId) return;
        foreach (self::DGUV_V3 as $rank => [$label, $kind, $unit, $choices]) {
            $DBLIB->insert("inspectionChecks", ["inspectionTemplates_id" => $templateId, "inspectionChecks_rank" => $rank, "inspectionChecks_label" => $label, "inspectionChecks_kind" => $kind,
                "inspectionChecks_unit" => $unit, "inspectionChecks_choices" => $choices === null ? null : json_encode($choices, JSON_UNESCAPED_UNICODE)]);
        }
    }

    /** The business's templates with their checks and asset types */
    public static function templates(int $instanceId, ?int $templateId = null): array
    {
        global $DBLIB;
        $templates = $DBLIB->rawQuery("SELECT * FROM inspectionTemplates WHERE instances_id = ? AND inspectionTemplates_deleted = 0" . ($templateId ? " AND inspectionTemplates_id = " . (int) $templateId : "") . " ORDER BY inspectionTemplates_name", [$instanceId]);
        if (!$templates) return [];
        $ids = implode(",", array_map('intval', array_column($templates, 'inspectionTemplates_id')));
        $checks = [];
        foreach ($DBLIB->rawQuery("SELECT * FROM inspectionChecks WHERE inspectionTemplates_id IN ($ids) AND inspectionChecks_deleted = 0 ORDER BY inspectionChecks_rank, inspectionChecks_id") as $check) {
            $check['choices'] = json_decode((string) $check['inspectionChecks_choices'], true) ?: [];
            $checks[$check['inspectionTemplates_id']][] = $check;
        }
        $types = [];
        foreach ($DBLIB->rawQuery("SELECT inspectionTemplatesTypes.inspectionTemplates_id, assetTypes.assetTypes_id, assetTypes.assetTypes_name FROM inspectionTemplatesTypes
            INNER JOIN assetTypes ON assetTypes.assetTypes_id = inspectionTemplatesTypes.assetTypes_id WHERE inspectionTemplates_id IN ($ids) AND assetTypes_deleted = 0 ORDER BY assetTypes_name") as $type) {
            $types[$type['inspectionTemplates_id']][] = $type;
        }
        foreach ($templates as &$template) {
            $template['checks'] = $checks[$template['inspectionTemplates_id']] ?? [];
            $template['types'] = $types[$template['inspectionTemplates_id']] ?? [];
        }
        return $templates;
    }

    /**
     * Sets which of the business's templates an asset type needs. Templates of other businesses are left alone,
     * as shared types can be used by several businesses
     * @param int[] $templateIds
     */
    public static function setTypeTemplates(int $typeId, array $templateIds, int $instanceId): void
    {
        global $DBLIB;
        $own = array_map('intval', array_column(self::templates($instanceId), 'inspectionTemplates_id'));
        $wanted = array_values(array_intersect($own, array_map('intval', $templateIds)));
        if (count($wanted) !== count(array_unique(array_map('intval', $templateIds)))) throw new BookingException("Template not found");
        if ($own) {
            $DBLIB->where("assetTypes_id", $typeId);
            $DBLIB->where("inspectionTemplates_id", $own, "IN");
            $DBLIB->delete("inspectionTemplatesTypes");
        }
        foreach ($wanted as $templateId) $DBLIB->insert("inspectionTemplatesTypes", ["inspectionTemplates_id" => $templateId, "assetTypes_id" => $typeId]);
    }

    /**
     * Where these units stand with each template of their type
     * @return array<int, array<int, array>> by asset, then template: template name, dueEffect, interval (months or null), last (newest record or null), nextDue (date or null), overdue
     */
    public static function status(array $assetIds): array
    {
        global $DBLIB;
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        if (!$assetIds) return [];
        $in = implode(",", $assetIds);
        $rows = $DBLIB->rawQuery("SELECT assets.assets_id, inspectionTemplates.inspectionTemplates_id, inspectionTemplates_name, inspectionTemplates_dueEffect,
                COALESCE(inspectionIntervals_months, inspectionTemplates_intervalMonths) AS intervalMonths
            FROM assets INNER JOIN inspectionTemplatesTypes ON inspectionTemplatesTypes.assetTypes_id = assets.assetTypes_id
            INNER JOIN inspectionTemplates ON inspectionTemplates.inspectionTemplates_id = inspectionTemplatesTypes.inspectionTemplates_id AND inspectionTemplates.instances_id = assets.instances_id AND inspectionTemplates_deleted = 0
            LEFT JOIN inspectionIntervals ON inspectionIntervals.inspectionTemplates_id = inspectionTemplates.inspectionTemplates_id AND inspectionIntervals.assets_id = assets.assets_id
            WHERE assets.assets_id IN ($in)");
        if (!$rows) return [];
        $latest = [];
        foreach ($DBLIB->rawQuery("SELECT inspectionRecords_id, assets_id, inspectionTemplates_id, inspectionRecords_timestamp, inspectionRecords_passed, inspectionRecords_nextDue FROM (
                SELECT inspectionRecords.*, ROW_NUMBER() OVER (PARTITION BY assets_id, inspectionTemplates_id ORDER BY inspectionRecords_timestamp DESC, inspectionRecords_id DESC) AS position
                FROM inspectionRecords WHERE assets_id IN ($in)) AS ranked WHERE position = 1") as $record) {
            $latest[$record['assets_id']][$record['inspectionTemplates_id']] = $record;
        }
        $status = [];
        foreach ($rows as $row) {
            $last = $latest[$row['assets_id']][$row['inspectionTemplates_id']] ?? null;
            $interval = $row['intervalMonths'] === null ? null : (int) $row['intervalMonths'];
            // Never inspected is due now, once there is an interval
            $nextDue = $last ? $last['inspectionRecords_nextDue'] : ($interval !== null ? date("Y-m-d H:i:s") : null);
            $status[$row['assets_id']][$row['inspectionTemplates_id']] = [
                "inspectionTemplates_id" => (int) $row['inspectionTemplates_id'], "name" => $row['inspectionTemplates_name'], "dueEffect" => $row['inspectionTemplates_dueEffect'],
                "interval" => $interval, "last" => $last, "nextDue" => $nextDue, "failed" => $last && !$last['inspectionRecords_passed'],
                "overdue" => $nextDue !== null && strtotime($nextDue) <= time(),
            ];
        }
        return $status;
    }

    /**
     * What is due before a date for these units (a job's end), by asset
     * @return array<int, array> assets_id => [name, nextDue, dueEffect] of the most pressing template, block before warn
     */
    public static function dueBefore(array $assetIds, ?string $before): array
    {
        // With the Inspections module switched off nothing is inspected, so nothing can be due (v2)
        global $AUTH;
        if (isset($AUTH->data['instance']['modules']) and !($AUTH->data['instance']['modules']['inspections'] ?? true)) return [];
        $due = [];
        $limit = $before ? strtotime($before) : time();
        foreach (self::status($assetIds) as $assetId => $templates) {
            foreach ($templates as $template) {
                if ($template['nextDue'] === null or strtotime($template['nextDue']) > $limit) continue;
                if (!isset($due[$assetId]) or ($template['dueEffect'] === 'block' and $due[$assetId]['dueEffect'] !== 'block')) {
                    $due[$assetId] = ["name" => $template['name'], "nextDue" => $template['nextDue'], "dueEffect" => $template['dueEffect']];
                }
            }
        }
        return $due;
    }

    /**
     * Checks the answers against the template
     * @param array $answers check id => the answer: "yes"/"no", a choice's index, a text, a number
     * @return array{passed: bool, checks: array} The checks as they are now, each with its answer and whether it passed
     */
    public static function evaluate(array $template, array $answers): array
    {
        $result = [];
        $passed = true;
        foreach ($template['checks'] as $check) {
            $id = $check['inspectionChecks_id'];
            $answer = isset($answers[$id]) && is_scalar($answers[$id]) ? trim((string) $answers[$id]) : '';
            $label = $check['inspectionChecks_label'];
            switch ($check['inspectionChecks_kind']) {
                case 'yesno':
                    if (!in_array($answer, ['yes', 'no'], true)) throw new BookingException("Answer: " . $label);
                    $ok = $answer === 'yes';
                    $shown = $ok ? "Yes" : "No";
                    break;
                case 'choice':
                    $choice = ctype_digit($answer) ? ($check['choices'][(int) $answer] ?? null) : null;
                    if (!$choice) throw new BookingException("Choose: " . $label);
                    $ok = (bool) ($choice['pass'] ?? true);
                    $shown = (string) $choice['label'];
                    break;
                case 'reading':
                    $number = str_replace(',', '.', $answer);
                    if (!is_numeric($number)) throw new BookingException("Enter the reading: " . $label);
                    $number = (float) $number;
                    $ok = ($check['inspectionChecks_min'] === null or $number >= (float) $check['inspectionChecks_min']) and ($check['inspectionChecks_max'] === null or $number <= (float) $check['inspectionChecks_max']);
                    $shown = rtrim(rtrim(number_format($number, 4, '.', ''), '0'), '.') . ($check['inspectionChecks_unit'] ? " " . $check['inspectionChecks_unit'] : "");
                    break;
                default:
                    if (mb_strlen($answer) > 2000) throw new BookingException("Too long: " . $label);
                    $ok = true;
                    $shown = $answer;
            }
            $passed = $passed && $ok;
            $result[] = ["id" => (int) $id, "label" => $label, "kind" => $check['inspectionChecks_kind'], "unit" => $check['inspectionChecks_unit'],
                "min" => $check['inspectionChecks_min'], "max" => $check['inspectionChecks_max'], "answer" => $shown, "passed" => $ok];
        }
        if (!$result) throw new BookingException("This template has no checks yet");
        return ["passed" => $passed, "checks" => $result];
    }

    /**
     * Saves a record for a unit. A failed inspection blocks the unit and opens a maintenance job; the block is lifted
     * when that job is closed, as with any maintenance job.
     * @return array The record
     */
    public static function record(int $assetId, int $templateId, array $answers, ?string $comment, ?int $corrects, array $instance, int $userId): array
    {
        global $DBLIB, $bCMS;
        $instanceId = (int) $instance['instances_id'];
        $asset = $DBLIB->rawQueryOne("SELECT assets.assets_id, assets.assets_tag, assets.assetTypes_id, assetTypes.assetTypes_name FROM assets INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
            WHERE assets.assets_id = ? AND assets.instances_id = ? AND assets.assets_deleted = 0", [$assetId, $instanceId]);
        if (!$asset) throw new BookingException("Asset not found");
        $template = self::templates($instanceId, $templateId)[0] ?? null;
        if (!$template) throw new BookingException("Template not found");
        if (!in_array((int) $asset['assetTypes_id'], array_map('intval', array_column($template['types'], 'assetTypes_id')), true)) throw new BookingException("This template isn't used for " . $asset['assetTypes_name']);
        if ($corrects !== null and !$DBLIB->rawQueryOne("SELECT inspectionRecords_id FROM inspectionRecords WHERE inspectionRecords_id = ? AND assets_id = ? AND inspectionTemplates_id = ?", [$corrects, $assetId, $templateId])) {
            throw new BookingException("The record to correct wasn't found");
        }
        if ($comment !== null and mb_strlen($comment) > 5000) throw new BookingException("The comment is too long");
        $result = self::evaluate($template, $answers);
        $interval = self::status([$assetId])[$assetId][$templateId]['interval'] ?? null;
        $now = date("Y-m-d H:i:s");
        $DBLIB->startTransaction();
        $maintenance = null;
        if (!$result['passed']) {
            $failed = implode(", ", array_column(array_filter($result['checks'], fn($check) => !$check['passed']), 'label'));
            $maintenance = $DBLIB->insert("maintenanceJobs", ["maintenanceJobs_assets" => (string) $assetId, "maintenanceJobs_timestamp_added" => $now, "maintenanceJobs_user_creator" => $userId,
                "maintenanceJobs_title" => mb_substr("Failed " . $template['inspectionTemplates_name'] . ": " . $asset['assets_tag'], 0, 500), "maintenanceJobs_faultDescription" => "Failed checks: " . $failed,
                "maintenanceJobs_priority" => 1, "instances_id" => $instanceId, "maintenanceJobs_blockAssets" => 1, "maintenanceJobs_flagAssets" => 0]);
            if (!$maintenance) {
                $DBLIB->rollback();
                throw new RuntimeException("Could not open the maintenance job");
            }
        }
        $id = $DBLIB->insert("inspectionRecords", ["instances_id" => $instanceId, "assets_id" => $assetId, "inspectionTemplates_id" => $templateId, "users_userid" => $userId,
            "inspectionRecords_timestamp" => $now, "inspectionRecords_passed" => (int) $result['passed'], "inspectionRecords_answers" => json_encode($result['checks'], JSON_UNESCAPED_UNICODE),
            "inspectionRecords_comment" => $comment === null || trim($comment) === '' ? null : trim($comment),
            "inspectionRecords_nextDue" => $interval === null ? null : date("Y-m-d H:i:s", strtotime("+" . $interval . " months")), "inspectionRecords_corrects" => $corrects, "maintenanceJobs_id" => $maintenance]);
        if (!$id) {
            $DBLIB->rollback();
            throw new RuntimeException("Could not save the record");
        }
        $DBLIB->commit();
        $bCMS->auditLog("INSPECTION", "inspectionRecords", $template['inspectionTemplates_name'] . " " . ($result['passed'] ? "passed" : "failed") . ": " . $asset['assets_tag'], $userId, null, null, $assetId);
        return self::get($id, $instanceId);
    }

    /** One record with its asset, template and tester, or null */
    public static function get(int $recordId, int $instanceId): ?array
    {
        global $DBLIB;
        $record = $DBLIB->rawQueryOne("SELECT inspectionRecords.*, inspectionTemplates.inspectionTemplates_name, assets.assets_tag, assets.assetTypes_id, assetTypes.assetTypes_name,
                users.users_name1, users.users_name2, corrected.inspectionRecords_timestamp AS correctedTimestamp
            FROM inspectionRecords INNER JOIN inspectionTemplates ON inspectionTemplates.inspectionTemplates_id = inspectionRecords.inspectionTemplates_id
            INNER JOIN assets ON assets.assets_id = inspectionRecords.assets_id INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
            LEFT JOIN users ON users.users_userid = inspectionRecords.users_userid
            LEFT JOIN inspectionRecords AS corrected ON corrected.inspectionRecords_id = inspectionRecords.inspectionRecords_corrects
            WHERE inspectionRecords.inspectionRecords_id = ? AND inspectionRecords.instances_id = ?", [$recordId, $instanceId]);
        if (!$record) return null;
        $record['answers'] = json_decode($record['inspectionRecords_answers'], true) ?: [];
        return $record;
    }
}
