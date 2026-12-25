<?php

require_once __DIR__ . '/JobMaterialEditor.php';
require_once __DIR__ . '/../Auth/Modules.php';

/**
 * Inspections: templates of checks with an interval, assigned to asset types, and records for each unit, for DGUV V3
 * and any other regular check. A record is never changed or deleted; a correction is a new record that refers to the
 * one it corrects, so the newest record of a unit and template counts.
 */
class Inspections
{
    public const KINDS = ['yesno', 'choice', 'dropdown', 'text', 'reading'];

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
     * @param array $answers check id => the answer: "yes"/"no" (or "na" where allowed), a choice's index, a text, a number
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
            $na = false;
            $recordOnly = false;
            switch ($check['inspectionChecks_kind']) {
                case 'yesno':
                    $na = $answer === 'na' && !empty($check['inspectionChecks_allowNa']);
                    if (!$na and !in_array($answer, ['yes', 'no'], true)) throw new BookingException("Answer: " . $label);
                    $ok = $na || $answer === 'yes'; // Not applicable counts neither way
                    $shown = $na ? "N/A" : ($ok ? "Yes" : "No");
                    break;
                case 'dropdown':
                    // With no option that fails there is nothing to judge: the value is only recorded
                    $recordOnly = !array_filter($check['choices'], fn($choice) => !($choice['pass'] ?? true));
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
                    $ok = ($check['inspectionChecks_min'] === null || $number >= (float) $check['inspectionChecks_min']) && ($check['inspectionChecks_max'] === null || $number <= (float) $check['inspectionChecks_max']);
                    $shown = rtrim(rtrim(number_format($number, 4, '.', ''), '0'), '.') . ($check['inspectionChecks_unit'] ? " " . $check['inspectionChecks_unit'] : "");
                    break;
                default:
                    if (mb_strlen($answer) > 2000) throw new BookingException("Too long: " . $label);
                    $ok = true;
                    $shown = $answer;
            }
            $passed = $passed && $ok;
            $result[] = ["id" => (int) $id, "label" => $label, "kind" => $check['inspectionChecks_kind'], "unit" => $check['inspectionChecks_unit'],
                "min" => $check['inspectionChecks_min'], "max" => $check['inspectionChecks_max'], "answer" => $shown, "passed" => $ok] + ($na ? ["na" => true] : []) + ($recordOnly ? ["record" => true] : []);
        }
        if (!$result) throw new BookingException("This template has no checks yet");
        return ["passed" => $passed, "checks" => $result];
    }

    /**
     * The inspections units have failed and not passed since: only the newest record of a unit and template counts, and
     * only while the template is still used for the unit's type. What a failure does is the template's setting as it is
     * now ("effect"): "block" blocks the unit, whatever its maintenance jobs say; "warn" only shows a warning.
     * A business with the Inspections module off has none.
     * @param int[]|null $assetIds These units, or null for all units of the businesses
     * @param int[]|null $instanceIds
     * @return array<int, array<int, array{templates_id: int, name: string, effect: string, records_id: int, timestamp: string, job: ?int, failed: string[]}>> by asset, then template
     */
    public static function failures(?array $assetIds, ?array $instanceIds = null): array
    {
        global $DBLIB;
        $ids = array_values(array_unique(array_map('intval', $assetIds ?? $instanceIds ?? [])));
        if (!$ids) return [];
        $scope = ($assetIds !== null ? "assets_id" : "instances_id") . " IN (" . implode(",", $ids) . ")";
        $rows = $DBLIB->rawQuery("SELECT r.assets_id, r.inspectionTemplates_id, r.inspectionRecords_id, r.inspectionRecords_timestamp, r.inspectionRecords_answers, r.maintenanceJobs_id,
                t.inspectionTemplates_name, t.inspectionTemplates_dueEffect, i.instances_modules
            FROM (SELECT inspectionRecords.*, ROW_NUMBER() OVER (PARTITION BY assets_id, inspectionTemplates_id ORDER BY inspectionRecords_timestamp DESC, inspectionRecords_id DESC) AS position
                FROM inspectionRecords WHERE $scope) AS r
            INNER JOIN assets a ON a.assets_id = r.assets_id AND a.instances_id = r.instances_id
            INNER JOIN inspectionTemplatesTypes tt ON tt.inspectionTemplates_id = r.inspectionTemplates_id AND tt.assetTypes_id = a.assetTypes_id
            INNER JOIN inspectionTemplates t ON t.inspectionTemplates_id = r.inspectionTemplates_id AND t.instances_id = a.instances_id AND t.inspectionTemplates_deleted = 0
            INNER JOIN instances i ON i.instances_id = a.instances_id
            WHERE r.position = 1 AND r.inspectionRecords_passed = 0 ORDER BY t.inspectionTemplates_name");
        $failures = [];
        foreach ($rows ?: [] as $row) {
            if (!Modules::enabled($row)['inspections']) continue;
            $checks = array_filter(json_decode($row['inspectionRecords_answers'], true) ?: [], fn($check) => !$check['passed']);
            $failures[(int) $row['assets_id']][(int) $row['inspectionTemplates_id']] = ["templates_id" => (int) $row['inspectionTemplates_id'], "name" => $row['inspectionTemplates_name'],
                "effect" => $row['inspectionTemplates_dueEffect'], "records_id" => (int) $row['inspectionRecords_id'], "timestamp" => $row['inspectionRecords_timestamp'],
                "job" => $row['maintenanceJobs_id'] === null ? null : (int) $row['maintenanceJobs_id'], "failed" => array_values(array_column($checks, 'label'))];
        }
        return $failures;
    }

    /** Maintenance jobs of a business that are still open: no status yet, or one shown in the main list */
    private static function openJobRows(int $instanceId): array
    {
        global $DBLIB;
        return $DBLIB->rawQuery("SELECT maintenanceJobs.maintenanceJobs_id, maintenanceJobs_title, maintenanceJobs_assets, maintenanceJobs_assetsResolved, maintenanceJobsStatuses_name
            FROM maintenanceJobs LEFT JOIN maintenanceJobsStatuses ON maintenanceJobsStatuses.maintenanceJobsStatuses_id = maintenanceJobs.maintenanceJobsStatuses_id
            WHERE maintenanceJobs.instances_id = ? AND maintenanceJobs_deleted = 0 AND (maintenanceJobs.maintenanceJobsStatuses_id IS NULL OR maintenanceJobsStatuses_showJobInMainList = 1)
            ORDER BY maintenanceJobs.maintenanceJobs_id DESC", [$instanceId]) ?: [];
    }

    private static function idList(?string $list): array
    {
        return array_values(array_filter(array_map('intval', explode(",", (string) $list))));
    }

    /**
     * The open jobs a failed unit can be added to: the ones it is already on first, then those with units of its type
     * @return array<int, array{id: int, title: string, status: string, match: string}>
     */
    public static function openJobs(int $assetId, int $typeId, int $instanceId): array
    {
        global $DBLIB;
        $ofType = array_map('intval', array_column($DBLIB->rawQuery("SELECT assets_id FROM assets WHERE assetTypes_id = ? AND instances_id = ?", [$typeId, $instanceId]) ?: [], 'assets_id'));
        $jobs = [];
        foreach (self::openJobRows($instanceId) as $job) {
            $assets = self::idList($job['maintenanceJobs_assets']);
            $match = in_array($assetId, $assets, true) ? "unit" : (array_intersect($assets, $ofType) ? "type" : "");
            $jobs[] = ["id" => (int) $job['maintenanceJobs_id'], "title" => (string) $job['maintenanceJobs_title'], "status" => $job['maintenanceJobsStatuses_name'] ?: "Awaiting sorting", "match" => $match];
        }
        $rank = ["unit" => 0, "type" => 1, "" => 2];
        usort($jobs, fn($a, $b) => $rank[$a['match']] <=> $rank[$b['match']]);
        return array_slice($jobs, 0, 50);
    }

    /**
     * What a maintenance job's units owe it: the inspections they failed on this job. Each needs a passed re-inspection
     * before the unit can be completed. When the unit has failed again since and that went on another job which is still
     * open, it is that job's to see to. Archived units owe nothing.
     * @return array<int, array<int, array{templates_id: int, name: string, effect: string, records_id: int, required: bool}>> by asset, then template
     */
    public static function jobReinspections(int $jobId, array $assetIds, int $instanceId): array
    {
        global $DBLIB;
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        if (!$assetIds) return [];
        $rows = $DBLIB->rawQuery("SELECT r.assets_id, r.inspectionTemplates_id, t.inspectionTemplates_name, t.inspectionTemplates_dueEffect, MAX(r.inspectionRecords_id) AS inspectionRecords_id,
                (a.assets_deleted = 0 AND (a.assets_endDate IS NULL OR a.assets_endDate > NOW())) AS inUse
            FROM inspectionRecords r INNER JOIN assets a ON a.assets_id = r.assets_id
            INNER JOIN inspectionTemplates t ON t.inspectionTemplates_id = r.inspectionTemplates_id
            WHERE r.maintenanceJobs_id = ? AND r.instances_id = ? AND r.inspectionRecords_passed = 0 AND r.assets_id IN (" . implode(",", $assetIds) . ")
            GROUP BY r.assets_id, r.inspectionTemplates_id, t.inspectionTemplates_name, t.inspectionTemplates_dueEffect, inUse ORDER BY t.inspectionTemplates_name", [$jobId, $instanceId]) ?: [];
        if (!$rows) return [];
        $failures = self::failures(array_column($rows, 'assets_id'));
        $open = array_map('intval', array_column(self::openJobRows($instanceId), 'maintenanceJobs_id'));
        $result = [];
        foreach ($rows as $row) {
            $failure = $failures[(int) $row['assets_id']][(int) $row['inspectionTemplates_id']] ?? null;
            $result[(int) $row['assets_id']][(int) $row['inspectionTemplates_id']] = ["templates_id" => (int) $row['inspectionTemplates_id'], "name" => $row['inspectionTemplates_name'],
                "effect" => $row['inspectionTemplates_dueEffect'], "records_id" => (int) $row['inspectionRecords_id'],
                "required" => $row['inUse'] and $failure !== null and ($failure['job'] === $jobId or !in_array($failure['job'], $open, true))];
        }
        return $result;
    }

    /** The units of a job that still need a passed re-inspection, with those inspections, by asset */
    public static function jobNeeds(int $jobId, array $assetIds, int $instanceId): array
    {
        $needs = [];
        foreach (self::jobReinspections($jobId, $assetIds, $instanceId) as $assetId => $templates) {
            $required = array_values(array_filter($templates, fn($template) => $template['required']));
            if ($required) $needs[$assetId] = $required;
        }
        return $needs;
    }

    /**
     * The other units of this one's type to inspect next with a template: those due (never inspected, then longest
     * overdue first), then those not inspected in the last 30 days (longest ago first). Archived units are left out.
     */
    public static function sameType(int $assetId, int $templateId, int $instanceId): array
    {
        global $DBLIB;
        $units = $DBLIB->rawQuery("SELECT other.assets_id, other.assets_tag FROM assets AS this
            INNER JOIN assets AS other ON other.assetTypes_id = this.assetTypes_id AND other.instances_id = this.instances_id AND other.assets_id != this.assets_id
            WHERE this.assets_id = ? AND this.instances_id = ? AND other.assets_deleted = 0 AND (other.assets_endDate IS NULL OR other.assets_endDate > NOW())
            ORDER BY other.assets_tag LIMIT 1000", [$assetId, $instanceId]) ?: [];
        $status = self::status(array_column($units, 'assets_id'));
        $recent = strtotime("-30 days");
        $list = [];
        foreach ($units as $unit) {
            $state = $status[$unit['assets_id']][$templateId] ?? null;
            if (!$state) continue;
            $last = $state['last'] ? $state['last']['inspectionRecords_timestamp'] : null;
            if (!$state['overdue'] and $last !== null and strtotime($last) > $recent) continue;
            $list[] = ["assets_id" => (int) $unit['assets_id'], "assets_tag" => $unit['assets_tag'], "due" => $state['overdue'], "failed" => $state['failed'], "last" => $last, "nextDue" => $state['nextDue']];
        }
        usort($list, fn($a, $b) => $b['due'] <=> $a['due']
            ?: ($a['last'] !== null) <=> ($b['last'] !== null)
            ?: strcmp((string) ($a['due'] ? $a['nextDue'] : $a['last']), (string) ($b['due'] ? $b['nextDue'] : $b['last']))
            ?: strnatcasecmp((string) $a['assets_tag'], (string) $b['assets_tag']));
        return $list;
    }

    /**
     * Saves a record for a unit. A failed inspection goes on a maintenance job, a new one or an open one, and until a
     * later one passes the unit is blocked or shows a warning, as its template says.
     * @param int|string|null $job For a failure: "new", or the id of an open job; null opens a new one unless $askJob.
     *     For a pass made from a job's "Inspect now": that job's id, whose unit is then marked fixed
     * @param bool $askJob Rather than opening a job, hand back the open ones to choose from (when there are any)
     * @return array The record; or ["needsJob" => true, "jobs" => [...]] with nothing saved
     */
    public static function record(int $assetId, int $templateId, array $answers, ?string $comment, ?int $corrects, array $instance, int $userId, $job = null, bool $askJob = false): array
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
        $existing = null;
        if (!$result['passed']) {
            if (is_int($job)) {
                $existing = array_values(array_filter(self::openJobRows($instanceId), fn($row) => (int) $row['maintenanceJobs_id'] === $job))[0] ?? null;
                if (!$existing) throw new BookingException("That maintenance job isn't open any more");
            } elseif ($job === null and $askJob) {
                $jobs = self::openJobs($assetId, (int) $asset['assetTypes_id'], $instanceId);
                if ($jobs) return ["needsJob" => true, "jobs" => $jobs];
            }
        }
        $user = $DBLIB->rawQueryOne("SELECT users_name1, users_name2 FROM users WHERE users_userid = ?", [$userId]);
        $details = ["business" => $instance['instances_name'], "tag" => $asset['assets_tag'], "type" => $asset['assetTypes_name'], "template" => $template['inspectionTemplates_name'],
            "tester" => trim(($user['users_name1'] ?? '') . " " . ($user['users_name2'] ?? ''))];
        $DBLIB->startTransaction();
        $maintenance = null;
        if (!$result['passed']) {
            $failed = implode(", ", array_column(array_filter($result['checks'], fn($check) => !$check['passed']), 'label'));
            $heading = "Failed " . $template['inspectionTemplates_name'] . ": " . $asset['assets_tag'];
            if ($existing) {
                $maintenance = (int) $existing['maintenanceJobs_id'];
                $assets = array_values(array_unique(array_merge(self::idList($existing['maintenanceJobs_assets']), [$assetId])));
                $resolved = array_values(array_diff(self::idList($existing['maintenanceJobs_assetsResolved']), [$assetId]));
                $DBLIB->where("maintenanceJobs_id", $maintenance);
                $saved = $DBLIB->update("maintenanceJobs", ["maintenanceJobs_assets" => implode(",", $assets), "maintenanceJobs_assetsResolved" => $resolved ? implode(",", $resolved) : null])
                    && $DBLIB->insert("maintenanceJobsMessages", ["maintenanceJobs_id" => $maintenance, "users_userid" => $userId, "maintenanceJobsMessages_timestamp" => $now,
                        "maintenanceJobsMessages_text" => $heading . "\nFailed checks: " . $failed]);
            } else {
                // The job doesn't block: whether the unit is blocked follows from the failed record and its template
                $maintenance = $saved = $DBLIB->insert("maintenanceJobs", ["maintenanceJobs_assets" => (string) $assetId, "maintenanceJobs_timestamp_added" => $now, "maintenanceJobs_user_creator" => $userId,
                    "maintenanceJobs_title" => mb_substr($heading, 0, 500), "maintenanceJobs_faultDescription" => "Failed checks: " . $failed,
                    "maintenanceJobs_priority" => 1, "instances_id" => $instanceId, "maintenanceJobs_blockAssets" => 0, "maintenanceJobs_flagAssets" => 0]);
            }
            if (!$saved) {
                $DBLIB->rollback();
                throw new RuntimeException("Could not open the maintenance job");
            }
        }
        $id = $DBLIB->insert("inspectionRecords", ["instances_id" => $instanceId, "assets_id" => $assetId, "inspectionTemplates_id" => $templateId, "users_userid" => $userId,
            "inspectionRecords_timestamp" => $now, "inspectionRecords_passed" => (int) $result['passed'], "inspectionRecords_answers" => json_encode($result['checks'], JSON_UNESCAPED_UNICODE),
            "inspectionRecords_details" => json_encode($details, JSON_UNESCAPED_UNICODE),
            "inspectionRecords_comment" => $comment === null || trim($comment) === '' ? null : trim($comment),
            "inspectionRecords_nextDue" => $interval === null ? null : date("Y-m-d H:i:s", strtotime("+" . $interval . " months")), "inspectionRecords_corrects" => $corrects, "maintenanceJobs_id" => $maintenance]);
        if (!$id) {
            $DBLIB->rollback();
            throw new RuntimeException("Could not save the record");
        }
        $DBLIB->commit();
        $bCMS->auditLog("INSPECTION", "inspectionRecords", $template['inspectionTemplates_name'] . " " . ($result['passed'] ? "passed" : "failed") . ": " . $asset['assets_tag'], $userId, null, null, $assetId);
        if ($maintenance !== null) {
            if ($existing) $bCMS->auditLog("ADD-ASSETS", "maintenanceJobs", "Added " . trim($bCMS->aTag($asset['assets_tag']) . " " . $asset['assetTypes_name']), $userId, null, null, $maintenance);
            else $bCMS->auditLog("INSERT", "maintenanceJobs", null, $userId, null, null, $maintenance);
        }
        $record = self::get($id, $instanceId);
        $record['completedJob'] = $result['passed'] && is_int($job) ? self::completeOnJob($job, $assetId, $instanceId, $userId) : false;
        return $record;
    }

    /** After a passed re-inspection made from a job: marks the unit fixed there, once it owes the job no other inspection */
    private static function completeOnJob(int $jobId, int $assetId, int $instanceId, int $userId): bool
    {
        global $DBLIB, $bCMS;
        $job = array_values(array_filter(self::openJobRows($instanceId), fn($row) => (int) $row['maintenanceJobs_id'] === $jobId))[0] ?? null;
        if (!$job or !in_array($assetId, self::idList($job['maintenanceJobs_assets']), true)) return false;
        $owed = self::jobReinspections($jobId, [$assetId], $instanceId)[$assetId] ?? [];
        if (!$owed or array_filter($owed, fn($template) => $template['required'])) return false;
        $resolved = self::idList($job['maintenanceJobs_assetsResolved']);
        if (in_array($assetId, $resolved, true)) return true;
        $DBLIB->where("maintenanceJobs_id", $jobId);
        if (!$DBLIB->update("maintenanceJobs", ["maintenanceJobs_assetsResolved" => implode(",", array_merge($resolved, [$assetId]))])) return false;
        $asset = $DBLIB->rawQueryOne("SELECT assets_tag, assetTypes_name FROM assets INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id WHERE assets_id = ?", [$assetId]);
        $bCMS->auditLog("RESOLVE-ASSETS", "maintenanceJobs", "Fixed " . trim($bCMS->aTag($asset['assets_tag']) . " " . $asset['assetTypes_name']) . " (passed re-inspection)", $userId, null, null, $jobId);
        return true;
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
        // The names as they were when the record was made
        $details = json_decode((string) $record['inspectionRecords_details'], true) ?: [];
        foreach (["business" => "business", "tag" => "assets_tag", "type" => "assetTypes_name", "template" => "inspectionTemplates_name", "tester" => "tester"] as $key => $column) {
            if (isset($details[$key])) $record[$column] = $details[$key];
        }
        $record['tester'] ??= trim($record['users_name1'] . " " . $record['users_name2']);
        return $record;
    }
}
