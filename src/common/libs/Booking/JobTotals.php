<?php

use Money\Currency;

require_once __DIR__ . '/BookingTotals.php';

/**
 * A job's stored totals (projectsFinanceCache), which lists, clients and statistics read. They are always worked out
 * again from the job itself, never corrected by a difference: call refresh() after saving anything that has a price,
 * a weight or a value. The caller has checked that the job belongs to the user's business.
 */
class JobTotals
{
    private const PAYMENT_FIELDS = [1 => "paymentsReceived", 2 => "salesTotal", 3 => "externalHiresTotal", 4 => "staffTotal", 5 => "transportTotal"];
    /** Where the price of a resource other than crew goes, by the kind of its type */
    public const RESOURCE_FIELDS = ["vehicle" => "transportTotal", "crew" => "staffTotal"];

    /** Everything in the stored totals, by the name of its column without "projectsFinanceCache_" */
    public static function calculate(int $projectId): array
    {
        global $DBLIB;
        $material = BookingTotals::forProject($projectId);
        $currencyCode = $material['total']->getCurrency()->getCode();
        $totals = array_fill_keys(array_values(self::PAYMENT_FIELDS), new Money\Money(0, new Currency($currencyCode)));

        $DBLIB->where("projects_id", $projectId);
        $DBLIB->where("payments_deleted", 0);
        foreach ($DBLIB->get("payments", null, ["payments_type", "payments_amount", "payments_quantity", "payments_distanceKm"]) as $payment) {
            $field = self::PAYMENT_FIELDS[$payment['payments_type']];
            $totals[$field] = $totals[$field]->add(projectFinance::paymentTotal($payment, $currencyCode));
        }
        // Crew at its day rate counts as staff, a priced vehicle as transport, anything else priced as services
        $totals['servicesTotal'] = new Money\Money(0, new Currency($currencyCode));
        $DBLIB->where("projectsResources.projects_id", $projectId);
        $DBLIB->where("projectsResources.projectsResources_deleted", 0);
        $DBLIB->where("(projectsResources.projectsResources_dayRate IS NOT NULL OR projectsResources.projectsResources_rate IS NOT NULL)");
        $DBLIB->join("resourceTypes", "projectsResources.resourceTypes_id=resourceTypes.resourceTypes_id", "LEFT");
        foreach ($DBLIB->get("projectsResources", null, ["projectsResources.*", "resourceTypes.resourceTypes_kind"]) as $booking) {
            $field = $booking['projectsResources_dayRate'] !== null ? "staffTotal" : (self::RESOURCE_FIELDS[$booking['resourceTypes_kind']] ?? "servicesTotal");
            $totals[$field] = $totals[$field]->add(projectFinance::resourcePrice($booking, $currencyCode));
        }

        $subJobs = projectFinance::subJobs($projectId);
        $totals = array_map(fn($amount) => (int) $amount->getAmount(), $totals) + [
            "equipmentSubTotal" => (int) $material['subTotal']->getAmount(), "equiptmentDiscounts" => (int) $material['discounts']->getAmount(), "equiptmentTotal" => (int) $material['total']->getAmount(),
            "value" => (int) $material['value']->getAmount(), "mass" => round($material['mass'], 5), "subJobsTotal" => $subJobs['total'] - $subJobs['paid'] - $subJobs['viaParent'], // What the sub-jobs have left to pay
        ];
        // What one of a main job and its sub-jobs was paid through the other (worked out after, in refresh())
        $totals['allocated'] = (int) (projectFinance::latestCache($projectId)['projectsFinanceCache_allocated'] ?? 0);
        $totals['grandTotal'] = $totals['equiptmentTotal'] + $totals['salesTotal'] + $totals['externalHiresTotal'] + $totals['staffTotal'] + $totals['transportTotal'] + $totals['servicesTotal'] + $totals['subJobsTotal']
            - $totals['paymentsReceived'] - $totals['allocated'];
        return $totals;
    }

    /** Brings the stored totals of some jobs, and of the jobs they are part of, up to date */
    public static function refresh(int ...$projectIds): void
    {
        global $DBLIB;
        $family = []; // Main jobs (or jobs on their own) whose payments and sub-jobs may need sharing out again
        foreach (array_unique($projectIds) as $projectId) {
            $values = ["projectsFinanceCache_timestampUpdated" => date("Y-m-d H:i:s")];
            foreach (self::calculate($projectId) as $field => $value) $values["projectsFinanceCache_" . $field] = $value;
            $stored = projectFinance::latestCache($projectId);
            // A different total means documents made before are out of date
            $changed = !$stored;
            foreach ($values as $field => $value) if ($field !== "projectsFinanceCache_timestampUpdated" and $stored and (string) ($stored[$field] ?? '') !== (string) $value) $changed = true;
            if ($changed) self::changed($projectId);
            if ($stored) {
                $DBLIB->where("projectsFinanceCache_id", $stored['projectsFinanceCache_id']);
                $saved = $DBLIB->update("projectsFinanceCache", $values);
            } else $saved = $DBLIB->insert("projectsFinanceCache", $values + ["projects_id" => $projectId, "projectsFinanceCache_timestamp" => date("Y-m-d H:i:s")]);
            if (!$saved) throw new RuntimeException("Could not save the totals of job " . $projectId);
            $parent = projectFinance::parentOf($projectId);
            $family[$parent ?: $projectId] = true;
            if ($parent and $changed) self::changed((int) $parent); // Its documents include this job
        }
        foreach (array_keys($family) as $jobId) projectFinance::refreshSubJobsTotal($jobId);
    }

    /** Notes that a job's material, dates or prices changed, so a quote made before is marked out of date */
    public static function changed(int $projectId): void
    {
        global $DBLIB;
        $DBLIB->where("projects_id", $projectId);
        $DBLIB->update("projects", ["projects_changed" => date("Y-m-d H:i:s")]);
    }

    /** The jobs in the user's business with any of these types on them, e.g. after a type's weight changed */
    public static function projectsWithType(int $assetTypeId): array
    {
        global $DBLIB;
        $DBLIB->where("assetTypes_id", $assetTypeId);
        $DBLIB->where("projectsLines_deleted", 0);
        return array_map('intval', array_column($DBLIB->get("projectsLines", null, ["DISTINCT projects_id"]), 'projects_id'));
    }
}
