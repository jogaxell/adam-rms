<?php

require_once __DIR__ . '/Warehouse.php';

/**
 * A job's material as the warehouse works through it (Asset Dispatch): every line with how many of its units are picked,
 * out and back. Sub-hired units are counted on their line too, by quantity, and so are free text lines. Every unit is in exactly one of pick,
 * checkout, out, checkin and done, unless it is missing; problem and return overlap with those.
 */
class DispatchList
{
    public const FILTERS = ["pick", "checkout", "out", "checkin", "done", "return", "problem"];
    /** How far a warehouse step is. A status without a step counts as not picked */
    public const RANKS = ["pick" => 0, "prepared" => 1, "out" => 2, "back" => 3];

    /**
     * @param array $attention Warehouse::attention() of the job
     * @param array $modules The business's modules
     * @return array{sections: array, counts: array<string, int>, owners: array<int, string>, statuses: array<int, array>}
     */
    public static function build(JobMaterial $material, array $project, array $attention, array $modules): array
    {
        $instanceId = (int) $project['instances_id'];
        $end = $project['projects_dates_deliver_end'] ? strtotime($project['projects_dates_deliver_end']) : null;
        $tonight = strtotime("tomorrow") - 1;
        $context = [
            "modules" => $modules,
            "due" => ($end !== null and $end <= $tonight),
            "overdue" => ($end !== null and $end < time()),
            "writtenOff" => array_column(array_filter($attention['missing'], fn($unit) => $unit['writtenOff']), 'assetsAssignments_id'),
            "cases" => array_column($material->units(), 'assets_tag', 'assets_id'),
        ];

        $counts = array_fill_keys(self::FILTERS, 0);
        $sections = [];
        foreach ($material->sections as $section) {
            $rows = [];
            foreach ($section['lines'] as $line) self::add($rows, $line, [], $context, $counts);
            if ($rows) $sections[] = ["id" => $section['id'], "name" => $section['name'], "rows" => $rows];
        }

        $owners = [$instanceId => null] + $material->otherOwners();
        $statuses = [];
        // Nothing to set, or to tick, for another business's assets without the right to change them there
        foreach (array_keys($owners) as $owner) $statuses[$owner] = Warehouse::mayHandle((int) $owner) ? Warehouse::statuses((int) $owner)['all'] : [];
        return ["sections" => $sections, "counts" => $counts, "owners" => $owners, "statuses" => $statuses];
    }

    /**
     * How many of a free text line the warehouse packs: its quantity, or one where that is no whole number (1.5 hours).
     * None of a line that isn't dispatched
     */
    public static function textCount(array $line): int
    {
        $quantity = (float) $line['projectsLines_quantity'];
        if ($line['projectsLines_kind'] !== 'text' or !$line['projectsLines_dispatch'] or $quantity <= 0) return 0;
        return floor($quantity) === $quantity ? (int) $quantity : 1;
    }

    /** A free text line in the form of a sub-hire: counted by hand the same way. Its id is negative, so the two never meet */
    private static function textAsSubHire(array $line): array
    {
        return ["projectsSubHires_id" => -$line['id'], "projectsSubHires_quantity" => self::textCount($line), "projectsSubHires_prepared" => $line['projectsLines_prepared'], "projectsSubHires_out" => $line['projectsLines_out'],
            "projectsSubHires_back" => $line['projectsLines_back'], "projectsSubHires_return" => null, "projectsSubHires_returned" => null, "projectsSubHires_reference" => null, "clients_name" => null];
    }

    private static function empty(): array
    {
        return ["total" => 0, "picked" => 0, "gone" => 0, "back" => 0] + array_fill_keys(self::FILTERS, 0);
    }

    private static function sum(array $a, array $b): array
    {
        foreach ($b as $key => $value) $a[$key] += $value;
        return $a;
    }

    /** Adds a line and what comes with it to the rows, and returns the sums of them all */
    private static function add(array &$rows, array $line, array $ancestors, array $context, array &$counts): array
    {
        $own = self::empty();
        $units = [];
        $statusNames = [];
        foreach ($line['units'] as $unit) {
            $unit = self::unit($unit, $context);
            $units[] = $unit;
            $statusNames[$unit['statusName']] = true;
            $own['total']++;
            if ($unit['rank'] >= 1) $own['picked']++;
            if ($unit['rank'] >= 2) $own['gone']++;
            if ($unit['bucket'] === 'done') $own['back']++;
            if ($unit['bucket']) $own[$unit['bucket']]++;
            if ($unit['problems']) $own['problem']++;
        }

        $subHires = [];
        $suppliers = [];
        $isText = self::textCount($line) > 0;
        foreach ($isText ? [self::textAsSubHire($line)] : $line['subHires'] as $subHire) {
            $quantity = (int) $subHire['projectsSubHires_quantity'];
            $back = (int) $subHire['projectsSubHires_back'];
            $out = max((int) $subHire['projectsSubHires_out'], $back);
            $prepared = max((int) $subHire['projectsSubHires_prepared'], $out);
            $due = $subHire['projectsSubHires_return'] ? strtotime($subHire['projectsSubHires_return']) : null; // Only warns when one was entered
            $returned = $subHire['projectsSubHires_returned'] !== null;
            $dueNow = ($due !== null and $due <= strtotime("tomorrow") - 1);
            $toReturn = (!$isText and !$returned and ($back >= $quantity or $dueNow));
            $overdue = (!$returned and $due !== null and $due < time());
            $buckets = ["pick" => $quantity - $prepared, "checkout" => $prepared - $out, ($context['due'] ? "checkin" : "out") => $out - $back, "done" => $back,
                "return" => $toReturn ? $quantity : 0, "problem" => $overdue ? $quantity : 0];
            $own = self::sum($own, ["total" => $quantity, "picked" => $prepared, "gone" => $out] + $buckets);
            $own['back'] += $back;
            $supplier = (string) $subHire['clients_name']; // Empty: none was entered
            if (!$isText) $suppliers[$supplier] = ($suppliers[$supplier] ?? 0) + $quantity;
            $subHires[] = ["id" => (int) $subHire['projectsSubHires_id'], "quantity" => $quantity, "supplier" => $supplier, "reference" => $subHire['projectsSubHires_reference'],
                "prepared" => $prepared, "out" => $out, "back" => $back, "returned" => $returned, "due" => $due ? date("Y-m-d H:i:s", $due) : null, "overdue" => $overdue,
                "toReturn" => $toReturn, "buckets" => array_keys(array_filter($buckets))];
        }

        // Still to choose: nothing has happened to these yet, so they are still to be picked
        $open = $line['projectsLines_kind'] === 'type' ? (int) $line['open'] : 0;
        $short = $line['projectsLines_kind'] === 'type' ? (int) ($line['short'] ?? 0) : 0;
        $own = self::sum($own, ["total" => $open, "pick" => $open, "problem" => $short]);

        $path = [...$ancestors, $line['id']];
        $index = count($rows);
        $rows[$index] = null; // The line stands above what comes with it
        $tree = $own;
        foreach ($line['children'] as $child) $tree = self::sum($tree, self::add($rows, $child, $path, $context, $counts));
        foreach (self::FILTERS as $filter) $counts[$filter] += $own[$filter];

        // What the line shows: its own units, or for a package everything in it
        $shown = $own['total'] ? $own : $tree;
        if (count($statusNames) === 1 and !$open and !$subHires) $status = array_key_first($statusNames);
        elseif (!$shown['total']) $status = null;
        elseif ($shown['back'] >= $shown['total']) $status = "Back";
        elseif ($shown['gone'] >= $shown['total']) $status = $shown['back'] ? "Partly back" : "Out";
        elseif ($shown['gone']) $status = "Partly out";
        elseif ($shown['picked'] >= $shown['total']) $status = "Picked";
        elseif ($shown['picked']) $status = "Partly picked";
        else $status = "To pick";

        // One badge for all of the line's sub-hires: what is overdue or ready to go back, the earliest date first
        $back = array_values(array_filter($subHires, fn($subHire) => $subHire['toReturn'] or $subHire['overdue']));
        usort($back, fn($a, $b) => [$a['due'] === null, $a['due']] <=> [$b['due'] === null, $b['due']]);
        $return = $back ? ["due" => $back[0]['due'], "overdue" => in_array(true, array_column($back, 'overdue'), true), "list" => $back] : null;

        $rows[$index] = [
            "id" => $line['id'], "kind" => $line['projectsLines_kind'], "name" => $line['name'], "quantity" => $line['quantity'], "comment" => $line['projectsLines_comment'],
            "typeId" => $line['assetTypes_id'], "owner" => (int) $line['projectsLines_stockInstance'], "ownerName" => $line['owner_name'],
            "may" => $line['projectsLines_kind'] !== 'type' || Warehouse::mayHandle((int) $line['projectsLines_stockInstance']),
            "pickable" => ($open > 0 and $line['projectsLines_perCase'] === null) || in_array("pick", array_column($units, 'bucket')),
            "depth" => count($ancestors), "ancestors" => $ancestors, "units" => $units, "subHires" => $subHires, "isText" => $isText, "suppliers" => $suppliers, "return" => $return,
            "ownCount" => $line['units'] ? count($line['units']) : 0, "open" => $open, "short" => $short, "status" => $status,
            "own" => $own, "tree" => $tree, "shown" => $shown,
        ];
        return $tree;
    }

    private static function unit(array $unit, array $context): array
    {
        $rank = self::RANKS[$unit['assetsAssignmentsStatus_step'] ?? "pick"];
        $missing = $unit['assetsAssignments_missing'] !== null;
        $writtenOff = in_array($unit['assetsAssignments_id'], $context['writtenOff']);
        $problems = [];
        if ($missing) $problems[] = $writtenOff ? "Written off" : "Missing";
        elseif ($rank === 2 and $context['overdue']) $problems[] = "Overdue";
        // What can still be changed before it goes out
        if (!$missing and $rank < 2) {
            if ($context['modules']['maintenance'] and (($unit['flagsblocks']['COUNT']['BLOCK'] ?? 0) > 0 or ($unit['caseWarning']['blocked'] ?? 0) > 0)) $problems[] = "Blocked";
            if ($context['modules']['inspections'] and ($unit['inspectionDue'] or ($unit['caseWarning']['inspectionDue'] ?? 0) > 0)) $problems[] = "Inspection due";
            if ($unit['lacking']) $problems[] = "Incomplete";
            if ($unit['taken']) $problems[] = "Double-booked";
        }
        $scan = $unit['latestScan'];
        $location = null;
        if ($scan) {
            if ($scan['locations_name'] ?? null) $location = $scan['locations_name'];
            elseif ($scan['assetTypes_name'] ?? null) $location = "Inside " . $scan['assetTypes_name'] . " (" . $scan['assets_tag'] . ")";
            else $location = $scan['assetsBarcodes_customLocation'] ?? null;
        }
        return [
            "id" => (int) $unit['assetsAssignments_id'], "assetId" => (int) $unit['assets_id'], "tag" => $unit['assets_tag'], "codes" => $unit['codes'], "typeId" => (int) $unit['assetTypes_id'],
            "owner" => (int) $unit['instances_id'], "may" => Warehouse::mayHandle((int) $unit['instances_id']),
            "member" => in_array((int) $unit['instances_id'], array_map('intval', $GLOBALS['AUTH']->data['instance_ids']), true), "statusId" => (int) $unit['assetsAssignmentsStatus_id'], "statusName" => $unit['assetsAssignmentsStatus_name'] ?? "Not picked",
            "rank" => $rank, "bucket" => $missing ? null : ($rank === 0 ? "pick" : ($rank === 1 ? "checkout" : ($rank === 3 ? "done" : ($context['due'] ? "checkin" : "out")))),
            "missing" => $missing, "writtenOff" => $writtenOff, "problems" => $problems, "notes" => $unit['assets_notes'],
            "isCase" => (bool) $unit['assets_isCase'], "packedIn" => $unit['assetsAssignments_case'] ? ($context['cases'][$unit['assetsAssignments_case']] ?? null) : null,
            "location" => $location, "storage" => $unit['storage_name'],
        ];
    }
}
