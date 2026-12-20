<?php

use Money\Currency;
use Money\Money;

require_once __DIR__ . '/BookingTotals.php';

/**
 * Turns the assignments of older versions (one row per unit on a job) into booking lines. Used by the upgrade, so it
 * works on a plain PDO connection. Only assignments without a line are converted, so running it again is safe.
 */
class BookingConverter
{
    /** The statuses a new business has always started with. "Tested" is there twice, before and after the job */
    private const STEPS = [
        "pending pick" => "pick", "picked" => "prepared", "prepping" => "prepared", "packed" => "prepared",
        "dispatched" => "out", "awaiting check-in" => "out",
        "case opened" => "back", "unpacked" => "back", "stored" => "back",
    ];

    /** @var array<int, int> booking group => section */
    private array $sections = [];

    public function __construct(private PDO $db)
    {
    }

    private function rows(string $sql, array $values = []): array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * The step of each status in a business's list, from its name. A status with another name stays null, for an
     * administrator to decide, as guessing wrong would show kit as back that is still out
     * @param string[] $names In the business's order
     * @return array<int, string|null>
     */
    public static function stepsFor(array $names): array
    {
        $names = array_map(fn($name) => mb_strtolower(trim($name)), array_values($names));
        $firstOut = null;
        foreach ($names as $index => $name) {
            if ((self::STEPS[$name] ?? null) === "out") {
                $firstOut = $index;
                break;
            }
        }
        $steps = [];
        foreach ($names as $index => $name) {
            if ($name === "tested" and $firstOut !== null) $steps[] = $index < $firstOut ? "prepared" : "back";
            else $steps[] = self::STEPS[$name] ?? null;
        }
        return $steps;
    }

    public function assignSteps(): void
    {
        $businesses = [];
        foreach ($this->rows("SELECT assetsAssignmentsStatus_id AS id, instances_id, assetsAssignmentsStatus_name AS name, assetsAssignmentsStatus_step AS step
            FROM assetsAssignmentsStatus WHERE assetsAssignmentsStatus_deleted = 0 ORDER BY instances_id, assetsAssignmentsStatus_order, assetsAssignmentsStatus_id") as $status) $businesses[$status['instances_id']][] = $status;
        $update = $this->db->prepare("UPDATE assetsAssignmentsStatus SET assetsAssignmentsStatus_step = ? WHERE assetsAssignmentsStatus_id = ?");
        foreach ($businesses as $statuses) {
            foreach (self::stepsFor(array_column($statuses, 'name')) as $index => $step) {
                if ($step !== null and $statuses[$index]['step'] === null) $update->execute([$step, $statuses[$index]['id']]);
            }
        }
    }

    private function hasTable(string $table): bool
    {
        return (bool) $this->rows("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?", [$table]);
    }

    /** What version 2.0.0 of the fork charged for a free text line: each step rounded to the currency's smallest unit */
    private static function freeLineTotals(array $line, string $currencyCode): array
    {
        $price = (new Money((int) $line['projectsFreeLines_unitPrice'], new Currency($currencyCode)))->multiply(number_format((float) $line['projectsFreeLines_quantity'], 2, '.', ''));
        $discount = (int) round(((float) $line['projectsFreeLines_discount']) * 100);
        return ["price" => $price, "discountPrice" => $discount > 0 ? $price->multiply(number_format((10000 - $discount) / 10000, 4, '.', '')) : $price];
    }

    /**
     * Turns booking groups into sections and free text lines into lines, also deleted ones. Run before convertAssignments(),
     * which looks up the section of each assignment
     * @return int free text lines
     * @throws RuntimeException if a line's price would change
     */
    public function convertGroupsAndFreeLines(): int
    {
        if (!$this->hasTable('projectsFreeLines')) return 0;
        $insert = $this->db->prepare("INSERT INTO projectsSections (projects_id, projectsSections_name, projectsSections_rank, projectsSections_deleted) VALUES (?, ?, ?, ?)");
        foreach ($this->rows("SELECT * FROM projectsBookingGroups ORDER BY projectsBookingGroups_id") as $group) {
            $insert->execute([$group['projects_id'], $group['projectsBookingGroups_name'], $group['projectsBookingGroups_rank'], $group['projectsBookingGroups_deleted']]);
            $this->sections[$group['projectsBookingGroups_id']] = (int) $this->db->lastInsertId();
        }
        $insert = $this->db->prepare("INSERT INTO projectsLines (projects_id, projectsSections_id, projectsLines_kind, projectsLines_name, projectsLines_quantity, projectsLines_customPrice, projectsLines_discount,
            projectsLines_mass, projectsLines_comment, projectsLines_rank, projectsLines_added, projectsLines_deleted) VALUES (?, ?, 'text', ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $lines = $this->rows("SELECT projectsFreeLines.*, instances.instances_config_currency FROM projectsFreeLines INNER JOIN projects ON projects.projects_id = projectsFreeLines.projects_id
            INNER JOIN instances ON instances.instances_id = projects.instances_id ORDER BY projectsFreeLines_rank, projectsFreeLines_id");
        foreach ($lines as $line) {
            $insert->execute([$line['projects_id'], $this->sections[$line['projectsBookingGroups_id']] ?? null, $line['projectsFreeLines_name'], $line['projectsFreeLines_quantity'], $line['projectsFreeLines_unitPrice'], $line['projectsFreeLines_discount'],
                $line['projectsFreeLines_mass'], $line['projectsFreeLines_comment'], $line['projectsFreeLines_rank'], $line['projectsFreeLines_created'], $line['projectsFreeLines_deleted']]);
            $before = self::freeLineTotals($line, $line['instances_config_currency']);
            $after = BookingTotals::linePrice($this->rows("SELECT * FROM projectsLines WHERE projectsLines_id = ?", [$this->db->lastInsertId()])[0], ["days" => 0, "weeks" => 0], new Currency($line['instances_config_currency']));
            if (!$before['price']->equals($after['price']) or !$before['discountPrice']->equals($after['discountPrice'])) {
                throw new RuntimeException("Job " . $line['projects_id'] . ": the price of \"" . $line['projectsFreeLines_name'] . "\" would change. The upgrade stopped and no job was converted.");
            }
        }
        return count($lines);
    }

    /**
     * Takes assets off a job that were only reserved to book a quantity: their line has the quantity now. Run after convertAssignments()
     */
    public function dropPlaceholders(): int
    {
        return $this->db->exec("UPDATE assetsAssignments SET assetsAssignments_deleted = 1 WHERE assetsAssignments_bound = 0 AND assetsAssignments_deleted = 0 AND projectsLines_id IS NOT NULL");
    }

    /**
     * @return array{projects: int, assignments: int, lines: int}
     * @throws RuntimeException if a job's totals would change
     */
    public function convertAssignments(): array
    {
        $done = ["projects" => 0, "assignments" => 0, "lines" => 0];
        // Assignments of deleted assets are left alone: older versions never showed or charged them
        $projects = $this->rows("SELECT DISTINCT projects.*, instances.instances_config_currency, instances.instances_dayRateMultipliers
            FROM projects
            INNER JOIN instances ON instances.instances_id = projects.instances_id
            INNER JOIN assetsAssignments ON assetsAssignments.projects_id = projects.projects_id
            INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id
            WHERE assetsAssignments.assetsAssignments_deleted = 0 AND assetsAssignments.projectsLines_id IS NULL AND assets.assets_deleted = 0");
        foreach ($projects as $project) {
            $converted = $this->convertProject($project);
            $done['projects']++;
            $done['assignments'] += $converted['assignments'];
            $done['lines'] += $converted['lines'];
        }
        return $done;
    }

    private function convertProject(array $project): array
    {
        $assignments = $this->rows("SELECT assetsAssignments.*, assets.assetTypes_id, assets.instances_id AS stockInstance, assets.assets_mass, assets.assets_value,
                COALESCE(assets.assets_dayRate, assetTypes.assetTypes_dayRate) AS dayRate, COALESCE(assets.assets_weekRate, assetTypes.assetTypes_weekRate) AS weekRate,
                assetTypes.assetTypes_mass, assetTypes.assetTypes_value
            FROM assetsAssignments
            INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id
            INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
            LEFT JOIN assetCategories ON assetCategories.assetCategories_id = assetTypes.assetCategories_id
            WHERE assetsAssignments.projects_id = ? AND assetsAssignments.assetsAssignments_deleted = 0 AND assetsAssignments.projectsLines_id IS NULL AND assets.assets_deleted = 0
            ORDER BY assetCategories.assetCategories_rank, assetCategories.assetCategories_id, assetTypes.assetTypes_id, assets.assets_tag, assetsAssignments.assetsAssignments_id", [$project['projects_id']]);
        $byId = array_column($assignments, null, 'assetsAssignments_id');

        // Units become one line when everything a line holds is the same. What came with a unit stays below that unit's line
        $lines = [];
        $lineOf = [];
        $place = function ($id, $path) use (&$place, &$lines, &$lineOf, $byId) {
            if (isset($lineOf[$id])) return $lineOf[$id];
            $unit = $byId[$id];
            $parentId = $unit['assetsAssignments_linkedTo'];
            $parent = ($parentId !== null and isset($byId[$parentId]) and !isset($path[$parentId]) and $parentId != $id) ? $place($parentId, $path + [$id => true]) : null;
            if (isset($lineOf[$id])) return $lineOf[$id];
            $customPrice = $unit['assetsAssignments_customPrice'] != 0 ? $unit['assetsAssignments_customPrice'] : null; // 0 has always meant none
            $comment = trim((string) $unit['assetsAssignments_comment']) === '' ? null : $unit['assetsAssignments_comment'];
            $section = $this->sections[$unit['projectsBookingGroups_id'] ?? 0] ?? null;
            $key = json_encode([$parent, $section, $unit['assetTypes_id'], $unit['stockInstance'], (string) $unit['dayRate'], (string) $unit['weekRate'], $customPrice === null ? null : (string) $customPrice, (string) (float) $unit['assetsAssignments_discount'], $comment]);
            if (!isset($lines[$key])) $lines[$key] = [
                "parent" => $parent, "section" => $section, "assetTypes_id" => $unit['assetTypes_id'], "projectsLines_stockInstance" => $unit['stockInstance'], "projectsLines_kind" => "type",
                "projectsLines_dayRate" => $unit['dayRate'], "projectsLines_weekRate" => $unit['weekRate'], "projectsLines_customPrice" => $customPrice,
                "projectsLines_discount" => (float) $unit['assetsAssignments_discount'], "projectsLines_comment" => $comment,
                "assetTypes_mass" => $unit['assetTypes_mass'], "assetTypes_value" => $unit['assetTypes_value'],
                "added" => $unit['assetsAssignments_timestamp'], "units" => [],
            ];
            $lines[$key]['units'][] = $id;
            return $lineOf[$id] = $key;
        };
        foreach ($byId as $id => $unit) $place($id, []);

        $insert = $this->db->prepare("INSERT INTO projectsLines (projects_id, projectsSections_id, projectsLines_parent, projectsLines_kind, assetTypes_id, projectsLines_stockInstance, projectsLines_quantity,
            projectsLines_dayRate, projectsLines_weekRate, projectsLines_customPrice, projectsLines_discount, projectsLines_comment, projectsLines_rank, projectsLines_added)
            VALUES (?, ?, NULL, 'type', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $setLine = $this->db->prepare("UPDATE assetsAssignments SET projectsLines_id = ? WHERE assetsAssignments_id = ?");
        $setParent = $this->db->prepare("UPDATE projectsLines SET projectsLines_parent = ? WHERE projectsLines_id = ?");
        $rank = (int) $this->rows("SELECT COALESCE(MAX(projectsLines_rank) + 1, 0) AS next FROM projectsLines WHERE projects_id = ?", [$project['projects_id']])[0]['next'];
        foreach ($lines as $key => $line) {
            $insert->execute([$project['projects_id'], $line['section'], $line['assetTypes_id'], $line['projectsLines_stockInstance'], count($line['units']), $line['projectsLines_dayRate'], $line['projectsLines_weekRate'],
                $line['projectsLines_customPrice'], $line['projectsLines_discount'], $line['projectsLines_comment'], $rank++, $line['added']]);
            $lines[$key]['id'] = (int) $this->db->lastInsertId();
            foreach ($line['units'] as $id) $setLine->execute([$lines[$key]['id'], $id]);
        }
        foreach ($lines as $line) if ($line['parent'] !== null) $setParent->execute([$lines[$line['parent']]['id'], $line['id']]);

        $this->compare($project, $assignments);
        return ["assignments" => count($assignments), "lines" => count($lines)];
    }

    /**
     * Works the job out the old way, unit by unit, and from the lines just saved, read back from the database
     */
    private function compare(array $project, array $assignments): void
    {
        $currency = new Currency($project['instances_config_currency']);
        $project['projects_dates_deliver_start'] ??= '';
        $project['projects_dates_deliver_end'] ??= '';
        $maths = (new projectFinance())->durationMathsForProject($project, projectFinance::parseDayRateMultipliers($project['instances_dayRateMultipliers']));

        $zero = new Money(0, $currency);
        $before = ["subTotal" => $zero, "discounts" => $zero, "total" => $zero, "value" => $zero, "mass" => 0.0, "units" => count($assignments)];
        foreach ($assignments as $unit) {
            if ($unit['assetsAssignments_customPrice'] == null) {
                $price = (new Money($unit['dayRate'] ?? 0, $currency))->multiply($maths['days'])->add((new Money($unit['weekRate'] ?? 0, $currency))->multiply($maths['weeks']));
            } else $price = new Money($unit['assetsAssignments_customPrice'], $currency);
            $discounted = $unit['assetsAssignments_discount'] > 0 ? $price->multiply(1 - ($unit['assetsAssignments_discount'] / 100)) : $price;
            $before['subTotal'] = $before['subTotal']->add($price);
            $before['discounts'] = $before['discounts']->add($price->subtract($discounted));
            $before['total'] = $before['total']->add($discounted);
            $before['value'] = $before['value']->add(new Money(($unit['assets_value'] != null ? $unit['assets_value'] : $unit['assetTypes_value']) ?? 0, $currency));
            $before['mass'] += (float) ($unit['assets_mass'] == null ? $unit['assetTypes_mass'] : $unit['assets_mass']);
        }

        $ids = array_column($assignments, 'assetsAssignments_id');
        $marks = implode(",", array_fill(0, count($ids), "?"));
        $lines = $this->rows("SELECT projectsLines.*, assetTypes.assetTypes_mass, assetTypes.assetTypes_value FROM projectsLines
            INNER JOIN assetTypes ON assetTypes.assetTypes_id = projectsLines.assetTypes_id
            WHERE projectsLines_id IN (SELECT projectsLines_id FROM assetsAssignments WHERE assetsAssignments_id IN ($marks))", $ids);
        $units = [];
        foreach ($this->rows("SELECT assetsAssignments.projectsLines_id, assets.assets_mass, assets.assets_value FROM assetsAssignments
            INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id WHERE assetsAssignments_id IN ($marks)", $ids) as $unit) $units[$unit['projectsLines_id']][] = $unit;
        $after = BookingTotals::sum($lines, $units, $maths, $currency);

        foreach ($before as $what => $value) {
            $new = $after[$what];
            $same = $value instanceof Money ? $value->equals($new) : abs($value - $new) < 0.00001 * max(1, abs($value));
            if (!$same) throw new RuntimeException("Job " . $project['projects_id'] . " (" . $project['projects_name'] . "): its " . $what . " would change from "
                . ($value instanceof Money ? $value->getAmount() : $value) . " to " . ($new instanceof Money ? $new->getAmount() : $new) . ". The upgrade stopped and no job was converted.");
        }
    }
}
