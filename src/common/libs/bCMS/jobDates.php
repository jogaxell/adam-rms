<?php

/**
 * What a job's Schedule on its overview says about its bookings (v2): each period with what is booked for it, and the
 * bookings that are in none of the periods shown there, each at its own time. The job's dates and sub-jobs are shown
 * by themselves, so they aren't repeated here.
 */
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

    /**
     * @param array $listed ids of the periods the Schedule shows
     * @return array<int, array{icon: string, name: string, detail: ?string, start: string, end: string, target: string}> in the order they start
     */
    public static function otherBookings(array $resources, array $listed, bool $crewTab): array
    {
        $entries = [];
        foreach ($resources as $resource) {
            if ($resource['projectsResources_status'] === 'cancelled') continue;
            $crew = $resource['resourceTypes_kind'] === 'crew';
            $what = $resource['crewRoles_name'] ? $resource['projectsResources_quantity'] . "× " . $resource['crewRoles_name'] : ($resource['vehicles_name'] ?: $resource['resourceTypes_name']);
            $inPeriods = array_column(array_filter($resource['slots'] ?? [], fn($slot) => in_array($slot['periodId'], $listed)), 'start');
            // One entry for each time the booking is there outside those periods, as it may have gaps (ResourcePeriods)
            foreach (ResourcePeriods::times($resource) as $time) {
                if (in_array($time['start'], $inPeriods, true)) continue;
                $detail = implode(" · ", array_filter([$resource['projectsResources_title'] ? $what : null, $time['name'] ?? null]));
                $entries[] = ["icon" => $resource['resourceTypes_icon'] ?: "fas fa-stream", "name" => $resource['projectsResources_title'] ?: (string) $what, "detail" => $detail ?: null,
                    "start" => $time['start'], "end" => $time['end'], "target" => ($crew and $crewTab) ? "#crew-view" : "#resources-view"];
            }
        }
        usort($entries, fn($a, $b) => $a['start'] <=> $b['start']);
        return $entries;
    }
}
