<?php

use Money\Currency;
use Money\Money;

require_once __DIR__ . '/../bCMS/projectFinance.php';

/**
 * A job's totals, always worked out from its lines. One place for every price: screens, documents and the stored totals
 * (projectsFinanceCache) all use this, so they can't drift apart.
 */
class BookingTotals
{
    /**
     * What one unit of a line costs for the whole job, before discount
     * @param array $line projectsLines_customPrice, _dayRate and _weekRate
     * @param array $maths projectFinance::durationMaths() of the job
     */
    public static function unitPrice(array $line, array $maths, Currency $currency): Money
    {
        if ($line['projectsLines_customPrice'] !== null) return new Money($line['projectsLines_customPrice'], $currency);
        return (new Money($line['projectsLines_dayRate'] ?? 0, $currency))->multiply($maths['days'])
            ->add((new Money($line['projectsLines_weekRate'] ?? 0, $currency))->multiply($maths['weeks']));
    }

    /**
     * A line's price and its price after discount. Rounded per unit and then multiplied, so 3 x 0.33 is 0.99. Free text
     * can have part quantities, so its discount is taken off the whole line
     * @return array{unit: Money, price: Money, discountPrice: Money}
     */
    public static function linePrice(array $line, array $maths, Currency $currency): array
    {
        $unit = self::unitPrice($line, $maths, $currency);
        $discounted = $line['projectsLines_discount'] > 0 ? $unit->multiply(1 - ($line['projectsLines_discount'] / 100)) : $unit;
        $quantity = (string) $line['projectsLines_quantity'];
        if ($line['projectsLines_kind'] === 'text') {
            $price = $unit->multiply($quantity);
            return ["unit" => $unit, "price" => $price, "discountPrice" => $line['projectsLines_discount'] > 0 ? $price->multiply(number_format(1 - $line['projectsLines_discount'] / 100, 4, '.', '')) : $price];
        }
        return ["unit" => $unit, "price" => $unit->multiply($quantity), "discountPrice" => $discounted->multiply($quantity)];
    }

    /**
     * Adds up lines and the units on them. Value and mass come from the units already chosen, and from the type for the rest
     * @param array $lines projectsLines rows with assetTypes_mass and assetTypes_value
     * @param array $units projectsLines_id => list of units with assets_mass and assets_value (null = the type's)
     */
    public static function sum(array $lines, array $units, array $maths, Currency $currency): array
    {
        $zero = new Money(0, $currency);
        $totals = ["subTotal" => $zero, "discounts" => $zero, "total" => $zero, "value" => $zero, "mass" => 0.0, "units" => 0];
        foreach ($lines as $line) {
            $price = self::linePrice($line, $maths, $currency);
            $totals['subTotal'] = $totals['subTotal']->add($price['price']);
            $totals['discounts'] = $totals['discounts']->add($price['price']->subtract($price['discountPrice']));
            $totals['total'] = $totals['total']->add($price['discountPrice']);
            if ($line['projectsLines_kind'] === 'text') {
                $totals['mass'] += (float) $line['projectsLines_mass'] * (float) $line['projectsLines_quantity'];
                continue;
            }
            if ($line['projectsLines_kind'] === 'package') continue; // Its contents are lines of their own
            $quantity = (int) $line['projectsLines_quantity'];
            $chosen = $units[$line['projectsLines_id']] ?? [];
            $rest = max(0, $quantity - count($chosen));
            $totals['units'] += $quantity;
            $totals['mass'] += $rest * (float) $line['assetTypes_mass'];
            $totals['value'] = $totals['value']->add((new Money($line['assetTypes_value'] ?? 0, $currency))->multiply($rest));
            foreach ($chosen as $unit) {
                // A unit's own mass or value of 0 has always meant "not set"
                $totals['mass'] += (float) ($unit['assets_mass'] != null ? $unit['assets_mass'] : $line['assetTypes_mass']);
                $totals['value'] = $totals['value']->add(new Money(($unit['assets_value'] != null ? $unit['assets_value'] : $line['assetTypes_value']) ?? 0, $currency));
            }
        }
        return $totals;
    }

    /**
     * A job's material totals from the database. The caller has checked that the job belongs to the user's business
     */
    public static function forProject(int $projectId): array
    {
        global $DBLIB;
        $DBLIB->join("instances", "projects.instances_id=instances.instances_id", "LEFT");
        $DBLIB->where("projects.projects_id", $projectId);
        $project = $DBLIB->getOne("projects", ["projects.*", "instances.instances_config_currency"]);
        if (!$project) throw new InvalidArgumentException("Job " . $projectId . " not found");

        $DBLIB->join("assetTypes", "projectsLines.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
        $DBLIB->where("projectsLines.projects_id", $projectId);
        $DBLIB->where("projectsLines.projectsLines_deleted", 0);
        $lines = $DBLIB->get("projectsLines", null, ["projectsLines.*", "assetTypes.assetTypes_mass", "assetTypes.assetTypes_value"]);

        $DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "INNER");
        $DBLIB->where("assetsAssignments.projects_id", $projectId);
        $DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
        $DBLIB->where("assetsAssignments.projectsLines_id IS NOT NULL");
        $DBLIB->where("assets.assets_deleted", 0);
        $units = [];
        foreach ($DBLIB->get("assetsAssignments", null, ["assetsAssignments.projectsLines_id", "assets.assets_mass", "assets.assets_value"]) as $unit) $units[$unit['projectsLines_id']][] = $unit;

        return self::sum($lines, $units, (new projectFinance())->durationMathsForProject($project), new Currency($project['instances_config_currency']));
    }
}
