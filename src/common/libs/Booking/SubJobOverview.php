<?php

use Money\Currency;
use Money\Money;

require_once __DIR__ . '/JobMaterial.php';
require_once __DIR__ . '/JobTotals.php';

/** What the main job's overview says about each of its sub-jobs */
class SubJobOverview
{
    /**
     * @param array $subJobs projects rows of the user's business, with their status's name and colours
     * @return array the rows in the order they start, each with "material" (lines, units, short; null for a type without
     * material), "crew" (people booked and places open; null when the user may not see resources) and "money" (total
     * before payments and outstanding; null when the user may not see it or the sub-job has no finances)
     */
    public static function rows(array $subJobs): array
    {
        global $DBLIB, $AUTH;
        if (!$subJobs) return [];
        $instance = $AUTH->data['instance'];
        $types = array_column($DBLIB->rawQuery("SELECT * FROM projectsTypes WHERE instances_id = ?", [$instance['instances_id']]), null, 'projectsTypes_id');
        $seesMoney = $instance['modules']['finance'] && $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:VIEW");
        $seesCrew = $AUTH->instancePermissionCheck("PROJECTS:RESOURCES:VIEW");
        usort($subJobs, fn($a, $b) => [(string) ($a['projects_dates_deliver_start'] ?? $a['projects_dates_use_start']), $a['projects_id']] <=> [(string) ($b['projects_dates_deliver_start'] ?? $b['projects_dates_use_start']), $b['projects_id']]);
        foreach ($subJobs as $index => $job) {
            $type = $types[$job['projectsTypes_id']] ?? [];
            $id = (int) $job['projects_id'];
            $material = null;
            if (!empty($type['projectsTypes_config_assets'])) {
                $totals = (new JobMaterial($job, (new projectFinance())->durationMathsForProject($job), $instance['instances_config_currency']))->totals;
                $material = ["lines" => $totals['lines'], "units" => $totals['units'], "short" => $totals['short']];
            }
            $crew = null;
            if ($seesCrew) {
                // Each person once, and the places nobody fills yet
                $row = $DBLIB->rawQueryOne("SELECT COALESCE(SUM(GREATEST(0, CAST(r.projectsResources_quantity AS SIGNED) - (SELECT COUNT(*) FROM projectsResourcesPeople p WHERE p.projectsResources_id = r.projectsResources_id))), 0) AS open
                        FROM projectsResources r INNER JOIN resourceTypes t ON t.resourceTypes_id = r.resourceTypes_id AND t.resourceTypes_kind = 'crew'
                        WHERE r.projects_id = ? AND r.projectsResources_deleted = 0 AND r.projectsResources_status != 'cancelled'", [$id]);
                $people = $DBLIB->rawQueryOne("SELECT COUNT(DISTINCT COALESCE(CONCAT('u', p.users_userid), CONCAT('e', p.crewExternal_id))) AS n FROM projectsResourcesPeople p
                        INNER JOIN projectsResources r ON r.projectsResources_id = p.projectsResources_id
                        WHERE r.projects_id = ? AND r.projectsResources_deleted = 0 AND r.projectsResources_status != 'cancelled'", [$id]);
                $crew = ["people" => (int) $people['n'], "open" => (int) $row['open']];
            }
            $money = null;
            if ($seesMoney and !empty($type['projectsTypes_config_finance'])) {
                $cache = projectFinance::latestCache($id);
                if (!$cache) {
                    JobTotals::refresh($id);
                    $cache = projectFinance::latestCache($id);
                }
                $total = projectFinance::subJobContribution($cache);
                $currency = new Currency($instance['instances_config_currency']);
                $via = max(0, (int) $cache['projectsFinanceCache_allocated']);
                $money = ["total" => new Money($total, $currency), "outstanding" => new Money($total - (int) $cache['projectsFinanceCache_paymentsReceived'] - $via, $currency), "viaParent" => new Money($via, $currency)];
            }
            $subJobs[$index] = $job + ["material" => $material, "crew" => $crew, "money" => $money];
        }
        return $subJobs;
    }
}
