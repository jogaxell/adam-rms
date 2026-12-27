<?php

/** What is booked for each period in the Schedule on a job's overview (v2) */
class JobDates
{
    /**
     * @param array $resources The job's resource bookings, with resourceTypes_* and names joined, and their "slots"
     * @return array<int, string> period id => e.g. "2 crew · 1 vehicle"
     */
    public static function periodSummaries(array $resources): array
    {
        $counts = [];
        foreach ($resources as $resource) {
            if ($resource['projectsResources_status'] === 'cancelled') continue;
            $crew = $resource['resourceTypes_kind'] === 'crew';
            $what = $crew ? "crew" : ($resource['resourceTypes_kind'] === 'vehicle' ? "vehicle" : mb_strtolower((string) $resource['resourceTypes_name']));
            foreach (array_unique(array_filter(array_column($resource['slots'] ?? [], 'periodId'))) as $period) {
                $counts[$period][$what] = ($counts[$period][$what] ?? 0) + ($crew ? max(1, (int) $resource['projectsResources_quantity']) : 1);
            }
        }
        return array_map(fn($booked) => implode(" · ", array_map(fn($what, $number) => $number . " " . $what . (($number > 1 and $what === "vehicle") ? "s" : ""), array_keys($booked), $booked)), $counts);
    }
}
