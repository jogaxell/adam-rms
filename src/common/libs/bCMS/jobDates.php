<?php

/**
 * The short "Dates" list on a job's overview (v2): the job's own dates, its periods, resource bookings (each of their times) and sub-jobs,
 * in the order they start. Only what the page has loaded for this user is in it. Entries without a date come last.
 */
class JobDates
{
    /**
     * @param array $project The job, with subProjects (from api/projects/data.php)
     * @param array|null $periods Crewmail::periods(), null if the user can't see them
     * @param array $resources The job's resource bookings, with resourceTypes_* and names joined, and their "slots"
     * @return array<int, array{kind: string, icon: string, name: string, detail: ?string, start: ?string, end: ?string, target: ?string, url: ?string, project: ?array}>
     */
    public static function entries(array $project, ?array $periods, array $resources, bool $crewTab): array
    {
        $entries = [];
        $add = function (string $kind, string $icon, string $name, ?string $start, ?string $end, array $more = []) use (&$entries) {
            $entries[] = $more + ["kind" => $kind, "icon" => $icon, "name" => $name, "detail" => null, "start" => $start, "end" => $end, "target" => null, "url" => null, "project" => null];
        };
        if ($project['projects_dates_use_start']) $add("job", "far fa-calendar-alt", "Event", $project['projects_dates_use_start'], $project['projects_dates_use_end'], ["target" => "#projectDatesContainer"]);
        if ($project['projectsTypes_config_assets'] == 1 and $project['projects_dates_deliver_start']) $add("job", "fas fa-boxes", "Assets in use", $project['projects_dates_deliver_start'], $project['projects_dates_deliver_end'], ["target" => "#projectAssetDatesContainer"]);
        foreach ($periods ?? [] as $period) $add("period", "far fa-clock", $period['projectsPeriods_name'], $period['projectsPeriods_start'], $period['projectsPeriods_end'], ["target" => "#periodsCard"]);
        foreach ($resources as $resource) {
            if ($resource['projectsResources_status'] === 'cancelled') continue;
            $crew = $resource['resourceTypes_kind'] === 'crew';
            $what = $resource['crewRoles_name'] ? $resource['projectsResources_quantity'] . "× " . $resource['crewRoles_name'] : ($resource['vehicles_name'] ?: $resource['resourceTypes_name']);
            // One entry for each time the booking is there, as it may have gaps (ResourcePeriods, loaded by the page)
            foreach (ResourcePeriods::times($resource) as $time) {
                $detail = implode(" · ", array_filter([$resource['projectsResources_title'] ? $what : null, $time['name']]));
                $add("resource", $resource['resourceTypes_icon'] ?: "fas fa-stream", $resource['projectsResources_title'] ?: (string) $what, $time['start'], $time['end'],
                    ["detail" => $detail ?: null, "target" => ($crew and $crewTab) ? "#crew-view" : "#resources-view"]);
            }
        }
        foreach ($project['subProjects'] ?: [] as $sub) {
            $start = $sub['projects_dates_use_start'] ?: $sub['projects_dates_deliver_start'];
            $add("sub", "fas fa-level-up-alt fa-rotate-90", $sub['projects_name'], $start, $sub['projects_dates_use_start'] ? $sub['projects_dates_use_end'] : $sub['projects_dates_deliver_end'], ["url" => $sub['projects_id'], "project" => $sub]);
        }
        // Stable, so entries that start together stay in the order above
        usort($entries, fn($a, $b) => [$a['start'] === null, $a['start']] <=> [$b['start'] === null, $b['start']]);
        return $entries;
    }
}
