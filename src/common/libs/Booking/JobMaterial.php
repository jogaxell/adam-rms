<?php

use Money\Currency;
use Money\Money;

require_once __DIR__ . '/AssetInfo.php';
require_once __DIR__ . '/BookingAvailability.php';
require_once __DIR__ . '/BookingTotals.php';

/**
 * A job's material list, ready to show. Screens and documents all read this one; JobMaterialEditor changes it. The
 * number of queries doesn't depend on how much is on the job.
 *
 * A line: the projectsLines row with its type, category and manufacturer, and
 *   id, name, quantity, children (lines that come with it), units (the assets chosen), open (how many still have to be chosen),
 *   short, others, tight and taken (see BookingAvailability::forProject), autoPrice, unitPrice (each), price, discountPrice, mass and value (whole line)
 */
class JobMaterial
{
    private const LINE_FIELDS = ["projectsLines.*", "assetTypes.assetTypes_name", "assetTypes.assetTypes_mass", "assetTypes.assetTypes_value", "assetTypes.assetTypes_definableFields", "assetTypes.assetTypes_bufferHours",
        "manufacturers.manufacturers_id", "manufacturers.manufacturers_name", "assetCategories.assetCategories_id", "assetCategories.assetCategories_name", "assetCategories.assetCategories_fontAwesome", "owner.instances_name AS owner_name"];

    /** @var array<int, array> every line by id, also those that come with another line */
    public array $lines = [];
    /** @var array<int, array{id: int|null, name: string|null, lines: array, totals: array}> lines in no section first, then each section. Lines that come with another are in its children */
    public array $sections = [];
    public array $totals;
    /** @var array<int, array{id: int, name: string, order: int, count: int}> how many units are in each warehouse status; 0 = none yet, -1 = not chosen yet */
    public array $statuses = [];
    /** @var array<int, array> sums by owning business, category and type, for the Total tab. 0 = free text */
    public array $summary = [];

    private Currency $currency;

    /**
     * @param array $project A projects row, checked to belong to the user's business
     * @param array $maths projectFinance::durationMaths() of the job
     */
    public function __construct(private array $project, array $maths, string $currencyCode)
    {
        $this->currency = new Currency($currencyCode);
        $units = $this->loadUnits();
        $this->loadLines($units, $maths);
        $this->totals = BookingTotals::sum($this->lines, $units, $maths, $this->currency);
        $this->totals['lines'] = count(array_filter($this->lines, fn($line) => $line['projectsLines_kind'] === 'type'));
        $this->totals['texts'] = count($this->lines) - $this->totals['lines'];
        $this->totals['short'] = array_sum(array_column($this->lines, 'short'));
        $this->totals['open'] = array_sum(array_column($this->lines, 'open'));
        // How many of the assets above a supplier covers
        $this->totals['subHired'] = (int) array_sum(array_map(fn($line) => min($line['quantity'], $line['subHired']), $this->lines));
        // Your costs, which no client document shows
        $this->totals['subHireCost'] = new Money(array_sum(array_map(fn($subHire) => (int) $subHire['projectsSubHires_cost'], $this->subHires())), $this->currency);
        $this->buildSections();
        $this->buildSummary();
        $this->countStatuses();
    }

    /** The units chosen on this job by line, with what the lists and the warehouse show about them */
    private function loadUnits(): array
    {
        global $DBLIB;
        $DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "INNER");
        $DBLIB->join("assetsAssignmentsStatus", "assetsAssignments.assetsAssignmentsStatus_id=assetsAssignmentsStatus.assetsAssignmentsStatus_id", "LEFT");
        $DBLIB->join("locations", "assets.assets_storageLocation=locations.locations_id AND locations.locations_deleted=0 AND locations.locations_archived=0", "LEFT");
        $DBLIB->where("assetsAssignments.projects_id", $this->project['projects_id']);
        $DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
        $DBLIB->where("assetsAssignments.projectsLines_id IS NOT NULL");
        $DBLIB->where("assets.assets_deleted", 0);
        $DBLIB->orderBy("assets.assets_tag", "ASC");
        $rows = $DBLIB->get("assetsAssignments", null, ["assetsAssignments.assetsAssignments_id", "assetsAssignments.projectsLines_id", "assetsAssignments.assetsAssignments_missing", "assetsAssignments.assetsAssignmentsStatus_id",
            "assetsAssignmentsStatus.assetsAssignmentsStatus_name", "assetsAssignmentsStatus.assetsAssignmentsStatus_order", "assetsAssignmentsStatus.assetsAssignmentsStatus_step",
            "assetsAssignments.assetsAssignments_case", "assets.assets_linkedTo", "assets.assets_id", "assets.assets_tag", "assets.assets_isCase", "assets.instances_id", "assets.assetTypes_id", "assets.assets_mass", "assets.assets_value", "assets.assets_notes", "assets.assets_storageLocation", "locations.locations_name AS storage_name",
            ...array_map(fn($number) => "assets.asset_definableFields_" . $number, range(1, 10))]);
        $ids = array_column($rows, 'assets_id');
        $marks = AssetInfo::marks($ids);
        $scans = AssetInfo::latestScans($ids);
        require_once __DIR__ . '/Cases.php';
        $caseWarnings = Cases::warnings(array_column(array_filter($rows, fn($unit) => $unit['assets_isCase']), 'assets_id'));
        $lacking = Cases::lacking(array_column(array_filter($rows, fn($unit) => $unit['assets_isCase'] and !in_array($unit['assetsAssignmentsStatus_step'], ['out', 'back'], true)), 'assets_id'), $this->project);
        require_once __DIR__ . '/Inspections.php';
        $inspections = Inspections::dueBefore($ids, $this->project['projects_dates_deliver_end'] ?? null);
        require_once __DIR__ . '/AssetBarcodes.php';
        $codes = AssetBarcodes::codes($ids);
        $units = [];
        foreach ($rows as $unit) $units[$unit['projectsLines_id']][] = $unit + ["flagsblocks" => $marks[$unit['assets_id']], "latestScan" => $scans[$unit['assets_id']] ?? null, "taken" => null,
            "caseWarning" => $caseWarnings[$unit['assets_id']] ?? null, "lacking" => isset($lacking[$unit['assets_id']]) ? Cases::lackingText($lacking[$unit['assets_id']]) : null, "inspectionDue" => $inspections[$unit['assets_id']] ?? null, "codes" => $codes[$unit['assets_id']] ?? []];
        return $units;
    }

    private function loadLines(array $units, array $maths): void
    {
        global $DBLIB;
        $DBLIB->join("assetTypes", "projectsLines.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
        $DBLIB->join("manufacturers", SharedLists::on("manufacturers", "assetTypes.manufacturers_id", (int) $this->project['instances_id']), "LEFT");
        $DBLIB->join("assetCategories", SharedLists::on("assetCategories", "assetTypes.assetCategories_id", (int) $this->project['instances_id']), "LEFT");
        $DBLIB->join("instances AS owner", "projectsLines.projectsLines_stockInstance=owner.instances_id", "LEFT");
        $DBLIB->where("projectsLines.projects_id", $this->project['projects_id']);
        $DBLIB->where("projectsLines.projectsLines_deleted", 0);
        // Free text first, as it has no category
        $DBLIB->orderBy("assetCategories.assetCategories_rank", "ASC");
        $DBLIB->orderBy("assetCategories.assetCategories_id", "ASC");
        $DBLIB->orderBy("projectsLines.projectsLines_rank", "ASC");
        $DBLIB->orderBy("projectsLines.projectsLines_id", "ASC");
        $rows = $DBLIB->get("projectsLines", null, self::LINE_FIELDS);
        $cover = BookingAvailability::forProject((int) $this->project['projects_id']);
        $subHires = [];
        foreach ($DBLIB->rawQuery("SELECT projectsSubHires.*, clients.clients_name FROM projectsSubHires LEFT JOIN clients ON clients.clients_id = projectsSubHires.clients_id
            WHERE projectsSubHires.projects_id = ? AND projectsSubHires_deleted = 0 ORDER BY projectsSubHires_id", [$this->project['projects_id']]) as $subHire) {
            $subHires[$subHire['projectsLines_id']][] = $subHire;
        }
        $with = [];
        foreach ($DBLIB->rawQuery("SELECT DISTINCT projectsUnitContents.projectsLines_id, assets.assets_tag FROM projectsUnitContents
            INNER JOIN assetsAssignments ON assetsAssignments.assetsAssignments_id = projectsUnitContents.assetsAssignments_id AND assetsAssignments_deleted = 0
            INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id WHERE projectsUnitContents.projects_id = ? ORDER BY assets.assets_tag", [$this->project['projects_id']]) as $row) {
            $with[$row['projectsLines_id']][] = $row['assets_tag'];
        }
        $bringing = $this->typesBringingThings($rows);
        foreach ($rows as $row) {
            $id = (int) $row['projectsLines_id'];
            $isText = $row['projectsLines_kind'] === 'text';
            $isType = $row['projectsLines_kind'] === 'type';
            $chosen = $units[$id] ?? [];
            $price = BookingTotals::linePrice($row, $maths, $this->currency);
            $sum = BookingTotals::sum([$row], [$id => $chosen], $maths, $this->currency);
            $state = $cover[$id] ?? ["short" => 0, "others" => 0, "tight" => null, "taken" => [], "spare" => null];
            $takenBy = array_column($state['taken'], null, 'assets_id');
            foreach ($chosen as $index => $unit) $chosen[$index]['taken'] = $takenBy[$unit['assets_id']] ?? null;
            $this->lines[$id] = $row + [
                "id" => $id,
                "name" => $isType ? self::typeName($row) : $row['projectsLines_name'],
                "quantity" => (float) $row['projectsLines_quantity'],
                "units" => $chosen,
                "subHires" => $subHires[$id] ?? [],
                "subHired" => array_sum(array_column($subHires[$id] ?? [], 'projectsSubHires_quantity')),
                "with" => $with[$id] ?? [],
                "open" => $isType ? max(0, (int) $row['projectsLines_quantity'] - count($chosen) - array_sum(array_column($subHires[$id] ?? [], 'projectsSubHires_quantity'))) : 0,
                "autoPrice" => BookingTotals::unitPrice(["projectsLines_customPrice" => null] + $row, $maths, $this->currency),
                "unitPrice" => $price['unit'], "price" => $price['price'], "discountPrice" => $price['discountPrice'],
                "mass" => $sum['mass'], "value" => $sum['value'],
                "children" => [],
            ] + $state;
            // Set in buildSections(): whether it is a case line, and the weight with its contents
            $this->lines[$id]['isCase'] = $this->lines[$id]['caseFixed'] = false;
            $this->lines[$id]['blockMass'] = $sum['mass'];
            // Only where it matters which asset goes: it decides what else is booked. Everything else is chosen when picked
            $this->lines[$id]['chooseAhead'] = $row['projectsLines_perCase'] === null && $this->lines[$id]['open'] > 0 && isset($bringing[$row['projectsLines_stockInstance'] . "-" . $row['assetTypes_id']]);
        }
    }

    /**
     * The types on the job that have assets bringing something along: what is inside or linked to them, or items set on the one asset
     * @return array<string, true> by "owning business-type"
     */
    private function typesBringingThings(array $lines): array
    {
        global $DBLIB;
        $typeIds = array_values(array_unique(array_filter(array_map(fn($line) => (int) $line['assetTypes_id'], $lines))));
        if (!$typeIds) return [];
        $bringing = [];
        foreach ($DBLIB->rawQuery("SELECT DISTINCT unit.instances_id, unit.assetTypes_id FROM assets AS unit
            WHERE unit.assetTypes_id IN (" . implode(",", $typeIds) . ") AND unit.assets_deleted = 0 AND (
                EXISTS (SELECT 1 FROM assets AS child WHERE child.assets_linkedTo = unit.assets_id AND child.assets_deleted = 0)
                OR EXISTS (SELECT 1 FROM assetsLinkedTypes WHERE assetsLinkedTypes.assets_id = unit.assets_id AND assetsLinkedTypes.instances_id = ? AND assetsLinkedTypes_deleted = 0))",
            [$this->project['instances_id']]) as $row) $bringing[$row['instances_id'] . "-" . $row['assetTypes_id']] = true;
        return $bringing;
    }

    /** Every sub-hire of the job, with its line's name */
    public function subHires(): array
    {
        $all = [];
        foreach ($this->lines as $line) foreach ($line['subHires'] as $subHire) $all[] = $subHire + ["lineName" => $line['name']];
        return $all;
    }

    /** "Shure - SM58". The manufacturer with id 1 stands for "generic" */
    public static function typeName(array $type): string
    {
        return ($type['manufacturers_id'] != 1 && $type['manufacturers_name'] != '' ? $type['manufacturers_name'] . " - " : "") . $type['assetTypes_name'];
    }

    private function emptySums(): array
    {
        $zero = new Money(0, $this->currency);
        return ["count" => 0, "mass" => 0.0, "value" => $zero, "price" => $zero, "discountPrice" => $zero];
    }

    private static function addTo(array &$sums, array $line): void
    {
        if ($line['projectsLines_kind'] === 'type') $sums['count'] += (int) $line['quantity'];
        $sums['mass'] += $line['mass'];
        foreach (["value", "price", "discountPrice"] as $amount) $sums[$amount] = $sums[$amount]->add($line[$amount]);
    }

    private function buildSections(): void
    {
        global $DBLIB;
        $DBLIB->where("projects_id", $this->project['projects_id']);
        $DBLIB->where("projectsSections_deleted", 0);
        $DBLIB->orderBy("projectsSections_rank", "ASC");
        $DBLIB->orderBy("projectsSections_id", "ASC");
        $this->sections[0] = ["id" => null, "name" => null, "lines" => [], "totals" => $this->emptySums()];
        foreach ($DBLIB->get("projectsSections") as $section) $this->sections[(int) $section['projectsSections_id']] = ["id" => (int) $section['projectsSections_id'], "name" => $section['projectsSections_name'], "lines" => [], "totals" => $this->emptySums()];

        $children = [];
        foreach ($this->lines as $id => $line) if (isset($this->lines[$line['projectsLines_parent']])) $children[$line['projectsLines_parent']][] = $id;
        require_once __DIR__ . '/Cases.php';
        $cases = [];
        foreach (array_unique(array_column($this->lines, 'projectsLines_stockInstance')) as $owner) {
            if ($owner) $cases[$owner] = Cases::types(array_column(array_filter($this->lines, fn($line) => $line['projectsLines_stockInstance'] == $owner), 'assetTypes_id'), (int) $owner);
        }
        $block = function (int $id) use (&$block, $children): float {
            $mass = $this->lines[$id]['mass'];
            foreach ($children[$id] ?? [] as $child) if ($this->lines[$child]['projectsLines_perCase'] !== null) $mass += $block($child);
            return $mass;
        };
        foreach ($this->lines as $id => $line) {
            $case = $cases[$line['projectsLines_stockInstance']][$line['assetTypes_id']] ?? null;
            $this->lines[$id]['isCase'] = $case !== null;
            $this->lines[$id]['caseFixed'] = $case['fixed'] ?? false;
            $this->lines[$id]['blockMass'] = $block($id);
        }
        $tree = function (int $id, int $sectionId) use (&$tree, $children): array {
            self::addTo($this->sections[$sectionId]['totals'], $this->lines[$id]);
            $this->lines[$id]['section'] = $sectionId;
            $line = $this->lines[$id];
            foreach ($children[$id] ?? [] as $child) $line['children'][] = $tree($child, $sectionId);
            return $line;
        };
        foreach ($this->lines as $id => $line) {
            if (isset($this->lines[$line['projectsLines_parent']])) continue;
            $sectionId = isset($this->sections[$line['projectsSections_id']]) ? (int) $line['projectsSections_id'] : 0;
            $this->sections[$sectionId]['lines'][] = $tree($id, $sectionId);
        }
    }

    private function buildSummary(): void
    {
        foreach ($this->lines as $line) {
            if ($line['projectsLines_kind'] === 'package' and $line['discountPrice']->isZero() and $line['price']->isZero()) continue; // Priced by its contents
            $isText = $line['projectsLines_kind'] !== 'type';
            $owner = (int) ($isText ? $this->project['instances_id'] : $line['projectsLines_stockInstance']);
            $category = $isText ? ($line['projectsLines_kind'] === 'package' ? -1 : 0) : (int) $line['assetCategories_id'];
            $type = $isText ? $line['projectsLines_kind'] . $line['id'] : (int) $line['assetTypes_id'];
            $this->summary[$owner] ??= ["id" => $owner, "name" => $line['owner_name'], "categories" => []] + $this->emptySums();
            $this->summary[$owner]['name'] ??= $line['owner_name'];
            $this->summary[$owner]['categories'][$category] ??= ["name" => $category === -1 ? "Packages" : ($isText ? "Free text" : $line['assetCategories_name']), "icon" => $category === -1 ? "fas fa-box-open" : ($isText ? "fas fa-i-cursor" : $line['assetCategories_fontAwesome']), "types" => []] + $this->emptySums();
            $this->summary[$owner]['categories'][$category]['types'][$type] ??= ["name" => $line['name'], "quantity" => 0] + $this->emptySums();
            $this->summary[$owner]['categories'][$category]['types'][$type]['quantity'] += $line['quantity'];
            self::addTo($this->summary[$owner], $line);
            self::addTo($this->summary[$owner]['categories'][$category], $line);
            self::addTo($this->summary[$owner]['categories'][$category]['types'][$type], $line);
        }
        $own = (int) $this->project['instances_id'];
        uksort($this->summary, fn($a, $b) => [$a !== $own, $a] <=> [$b !== $own, $b]);
        foreach ($this->summary as $owner => $business) { // Free text at the end
            if (!isset($business['categories'][0])) continue;
            unset($this->summary[$owner]['categories'][0]);
            $this->summary[$owner]['categories'][0] = $business['categories'][0];
        }
    }

    private function countStatuses(): void
    {
        if ($this->totals['open']) $this->statuses[-1] = ["id" => -1, "name" => "Not chosen yet", "order" => -2, "count" => $this->totals['open']];
        foreach ($this->units() as $unit) {
            $id = (int) $unit['assetsAssignmentsStatus_id'];
            $this->statuses[$id] ??= ["id" => $id, "name" => $unit['assetsAssignmentsStatus_name'] ?? "No status", "order" => $id ? (int) $unit['assetsAssignmentsStatus_order'] : -1, "count" => 0];
            $this->statuses[$id]['count']++;
        }
        uasort($this->statuses, fn($a, $b) => $a['order'] <=> $b['order']);
    }

    /** Every chosen unit together with its line */
    public function units(): array
    {
        $units = [];
        foreach ($this->lines as $line) foreach ($line['units'] as $unit) $units[] = $unit + ["line" => $line['id'], "name" => $line['name'], "assetTypes_name" => $line['assetTypes_name'], "manufacturers_id" => $line['manufacturers_id'], "manufacturers_name" => $line['manufacturers_name'],
            "assetCategories_name" => $line['assetCategories_name'], "assetTypes_mass" => $line['assetTypes_mass'], "assetTypes_definableFields" => $line['assetTypes_definableFields'], "comment" => $line['projectsLines_comment']];
        return $units;
    }

    /**
     * The units by the case they travel in on this job (packed into it, or linked into it), for delivery and return notes.
     * Units in no case come first, under case null. Optionally only units in these steps
     * @return array[] [case => unit or null, units => unit[]]
     */
    public function byCase(?array $steps = null): array
    {
        $units = $this->units();
        $onJob = array_column($units, null, 'assets_id');
        $groups = [0 => ["case" => null, "units" => []]];
        foreach ($units as $unit) if ($unit['assets_isCase']) $groups[$unit['assets_id']] = ["case" => $unit, "units" => []];
        foreach ($units as $unit) {
            if ($steps !== null and !in_array($unit['assetsAssignmentsStatus_step'], $steps, true)) continue;
            $case = (int) ($unit['assetsAssignments_case'] ?: $unit['assets_linkedTo']);
            $groups[isset($onJob[$case], $groups[$case]) ? $case : 0]['units'][] = $unit;
        }
        return array_values(array_filter($groups, fn($group) => $group['units'] or ($group['case'] and ($steps === null or in_array($group['case']['assetsAssignmentsStatus_step'], $steps, true)))));
    }

    /** The other businesses whose stock is on this job: id => name */
    public function otherOwners(): array
    {
        $owners = array_column($this->summary, 'name', 'id');
        unset($owners[$this->project['instances_id']]);
        return $owners;
    }
}
