<?php

use Money\Currency;
use Money\Money;

/**
 * What a job costs the business: sub-hired material and the crew, vehicles and other resources it pays for. Internal -
 * only for people with PROJECTS:PROJECT_COSTS:VIEW, never on documents. Cancelled bookings cost nothing.
 */
class JobCosts
{
    private const RESOURCES = ["crew" => "crew", "vehicle" => "vehicles"];

    /** @return array{subHire: Money, crew: Money, vehicles: Money, other: Money, subJobs: Money, total: Money, entered: array<string, int>} */
    public static function of(int $projectId, string $currencyCode): array
    {
        $own = self::sums([$projectId]);
        // A main job's total has its sub-jobs' in it, so its margin has their costs
        $subJobs = array_column(projectFinance::subJobs($projectId)['jobs'], 'projects_id');
        $below = $subJobs ? array_sum(self::sums($subJobs)['costs']) : 0;
        $money = fn($amount) => new Money((int) $amount, new Currency($currencyCode));
        return array_map($money, $own['costs']) + ["subJobs" => $money($below), "total" => $money(array_sum($own['costs']) + $below), "entered" => $own['entered']];
    }

    private static function sums(array $projectIds): array
    {
        global $DBLIB;
        $in = implode(",", array_map('intval', $projectIds));
        $costs = ["subHire" => 0, "crew" => 0, "vehicles" => 0, "other" => 0];
        $entered = ["subHire" => 0, "crew" => 0, "vehicles" => 0, "other" => 0];
        $row = $DBLIB->rawQueryOne("SELECT COALESCE(SUM(projectsSubHires_cost), 0) AS cost, COUNT(*) AS n FROM projectsSubHires WHERE projects_id IN ($in) AND projectsSubHires_deleted = 0");
        [$costs['subHire'], $entered['subHire']] = [(int) $row['cost'], (int) $row['n']];
        foreach ($DBLIB->rawQuery("SELECT resourceTypes_kind AS kind, SUM(projectsResources_cost) AS cost, COUNT(*) AS n
            FROM projectsResources LEFT JOIN resourceTypes ON resourceTypes.resourceTypes_id = projectsResources.resourceTypes_id
            WHERE projects_id IN ($in) AND projectsResources_deleted = 0 AND projectsResources_status != 'cancelled' AND projectsResources_cost IS NOT NULL GROUP BY resourceTypes_kind") as $row) {
            $key = self::RESOURCES[$row['kind']] ?? "other";
            $costs[$key] += (int) $row['cost'];
            $entered[$key] += (int) $row['n'];
        }
        return ["costs" => $costs, "entered" => $entered];
    }
}
