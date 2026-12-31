<?php
/**
 * The dashboard's resource view (fork), like easyjob's: the "riders" across the top (ongoing jobs, open maintenance
 * jobs, ...) and a timeline of the next days - jobs with their resources, and who and what is booked when.
 *
 * A job's main timeslot is its delivery dates when it has both, otherwise its dates in use. A job is "live" while
 * it isn't deleted or archived and its status isn't closed or cancelled (projectsStatuses_assetsReleased = 0).
 */
require_once __DIR__ . '/projectStatusHistory.php';

class dashboardTimeline
{
    /** When a booking is there: in each of its periods (v2, ResourcePeriods), or else from its own start to its end */
    const BOOKED_START = "COALESCE(slot.projectsResourcesPeriods_start, projectsResources.projectsResources_start)";
    const BOOKED_END = "COALESCE(slot.projectsResourcesPeriods_end, projectsResources.projectsResources_end)";

    /** While a business has the Vehicles module off, its vehicle bookings are left out */
    private static function skipVehicles($instanceId)
    {
        global $DBLIB;
        if (!Modules::on((int) $instanceId, "vehicles")) $DBLIB->where("(resourceTypes.resourceTypes_kind IS NULL OR resourceTypes.resourceTypes_kind != 'vehicle')");
    }

    /** SQL for a job's main timeslot: delivery dates when both are set, else dates in use */
    const SLOT_START = "(CASE WHEN projects.projects_dates_deliver_start IS NOT NULL AND projects.projects_dates_deliver_end IS NOT NULL THEN projects.projects_dates_deliver_start ELSE projects.projects_dates_use_start END)";
    const SLOT_END = "(CASE WHEN projects.projects_dates_deliver_start IS NOT NULL AND projects.projects_dates_deliver_end IS NOT NULL THEN projects.projects_dates_deliver_end ELSE projects.projects_dates_use_end END)";

    /** The business calendar also shows released jobs ($all) and, for one location, its archived jobs */
    private static function liveJobs($instanceId, $all = false, $locationId = null)
    {
        global $DBLIB;
        $DBLIB->where("projects.instances_id", $instanceId);
        $DBLIB->where("projects.projects_deleted", 0);
        if ($locationId) $DBLIB->where("projects.locations_id", $locationId);
        else $DBLIB->where("projects.projects_archived", 0);
        $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
        if (!$all) $DBLIB->where("(projectsStatuses.projectsStatuses_assetsReleased = 0 OR projects.projectsStatuses_id IS NULL)");
    }

    /**
     * The dashboard card's filters: only jobs a user manages or is booked on ("mine"), only some statuses
     * @param array $filter ["mine" => ?int user id, "statuses" => int[]]
     */
    private static function filtered(array $filter)
    {
        global $DBLIB;
        if (!empty($filter['statuses'])) $DBLIB->where("projects.projectsStatuses_id", array_map('intval', $filter['statuses']), "IN");
        if (!empty($filter['mine'])) {
            $user = (int) $filter['mine'];
            $DBLIB->where("(projects.projects_manager = " . $user . "
                OR EXISTS (SELECT 1 FROM projectsResources r INNER JOIN projectsResourcesPeople rp ON rp.projectsResources_id = r.projectsResources_id WHERE r.projects_id = projects.projects_id AND r.projectsResources_deleted = 0 AND r.projectsResources_status != 'cancelled' AND rp.users_userid = " . $user . ")
                OR EXISTS (SELECT 1 FROM crewAssignments c WHERE c.projects_id = projects.projects_id AND c.crewAssignments_deleted = 0 AND c.users_userid = " . $user . "))");
        }
    }

    /** The first $limit jobs of the query, and in $total how many there are in all (the rider's number) */
    private static function jobList(&$total = null, $limit = 50)
    {
        global $DBLIB;
        $DBLIB->orderBy(self::SLOT_START, "ASC");
        $jobs = $DBLIB->withTotalCount()->get("projects", $limit, ["projects.projects_id", "projects.projects_number", "projects.projects_name", self::SLOT_START . " AS slotStart", self::SLOT_END . " AS slotEnd"]);
        $total = (int) $DBLIB->totalCount;
        return $jobs;
    }

    /**
     * The riders: each a count and, for most, the jobs behind it (up to 50).
     * @param ?array $only Keys to look up, to save the queries of the rest; null for all
     * @return array key => ["title", "value", "icon", "colour", "items" => [["projects_id", "projects_number", "projects_name", "detail"], ...] | null, "href" => ?string]
     */
    static function riders($instanceId, $userId, $canResources, $canMaintenance, $days = 10, ?array $only = null)
    {
        global $DBLIB, $bCMS;
        $now = date("Y-m-d H:i:s");
        $horizon = date("Y-m-d H:i:s", strtotime("+" . (int) $days . " days"));
        $riders = [];
        $want = fn(string $key) => $only === null or in_array($key, $only, true);

        // Ongoing: now is within the job's main timeslot
        if ($want('ongoing')) {
            self::liveJobs($instanceId);
            $DBLIB->where(self::SLOT_START . " <= ?", [$now]);
            $DBLIB->where(self::SLOT_END . " > ?", [$now]);
            $ongoing = self::jobList($ongoingTotal);
            $riders['ongoing'] = ["title" => "Ongoing jobs", "value" => $ongoingTotal, "icon" => "fas fa-play-circle", "colour" => "purple", "items" => array_map(fn($p) => $p + ["detail" => "until " . DateFormat::dayMonthTime($p['slotEnd'], true)], $ongoing)];
        }

        // Starting in the next days
        if ($want('upcoming')) {
            self::liveJobs($instanceId);
            $DBLIB->where(self::SLOT_START . " > ?", [$now]);
            $DBLIB->where(self::SLOT_START . " <= ?", [$horizon]);
            $upcoming = self::jobList($upcomingTotal);
            $riders['upcoming'] = ["title" => "Starting in " . (int) $days . " days", "value" => $upcomingTotal, "icon" => "fas fa-calendar-day", "colour" => "blue", "items" => array_map(fn($p) => $p + ["detail" => DateFormat::dayMonthTime($p['slotStart'], true)], $upcoming)];
        }

        // Overdue: the timeslot is over but the job still holds its kit (its status doesn't release the stock)
        if ($want('overdue')) {
            self::liveJobs($instanceId);
            $DBLIB->where("(projectsStatuses.projectsStatuses_stockEffect IS NULL OR projectsStatuses.projectsStatuses_stockEffect != 'release')");
            $DBLIB->where(self::SLOT_END . " <= ?", [$now]);
            $DBLIB->where(self::SLOT_END . " IS NOT NULL");
            $overdue = self::jobList($overdueTotal);
            $riders['overdue'] = ["title" => "Overdue", "value" => $overdueTotal, "icon" => "fas fa-hourglass-end", "colour" => "pink", "items" => array_map(fn($p) => $p + ["detail" => "ended " . DateFormat::dayMonth($p['slotEnd'], true)], $overdue)];
        }

        // Maintenance: open maintenance jobs, as the maintenance list counts them
        if ($canMaintenance and $want('maintenance')) {
            $DBLIB->where("maintenanceJobs.instances_id", $instanceId);
            $DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
            $DBLIB->join("maintenanceJobsStatuses", "maintenanceJobs.maintenanceJobsStatuses_id=maintenanceJobsStatuses.maintenanceJobsStatuses_id", "LEFT");
            $DBLIB->where("(maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList = 1 OR maintenanceJobs.maintenanceJobsStatuses_id IS NULL)");
            $tickets = (int) $DBLIB->getValue("maintenanceJobs", "COUNT(*)");
            $riders['maintenance'] = ["title" => "Maintenance jobs", "value" => $tickets, "icon" => "fas fa-tools", "colour" => "orange", "items" => null, "href" => "/maintenance/"];
        }

        // Crew roles nobody fills, on jobs that are on now or start in the next days
        if ($want('crew')) {
            self::liveJobs($instanceId);
            $DBLIB->join("crewAssignments", "crewAssignments.projects_id=projects.projects_id", "INNER");
            $DBLIB->where("crewAssignments.crewAssignments_deleted", 0);
            $DBLIB->where("crewAssignments.users_userid IS NULL");
            $DBLIB->where("(crewAssignments.crewAssignments_personName IS NULL OR crewAssignments.crewAssignments_personName = '')");
            $DBLIB->where(self::SLOT_END . " > ?", [$now]);
            $DBLIB->where(self::SLOT_START . " <= ?", [$horizon]);
            $DBLIB->groupBy("projects.projects_id");
            $DBLIB->orderBy(self::SLOT_START, "ASC");
            $crew = $DBLIB->get("projects", 50, ["projects.projects_id", "projects.projects_number", "projects.projects_name", "COUNT(*) AS roles", "GROUP_CONCAT(crewAssignments.crewAssignments_role ORDER BY crewAssignments.crewAssignments_rank SEPARATOR ', ') AS roleNames"]);
            $crew = array_map(fn($p) => $p + ["detail" => $p['roleNames']], $crew);
            // ...and crew bookings (fork) with fewer people assigned than booked, where the booking is on now or soon
            $DBLIB->where("projectsResources.instances_id", $instanceId);
            $DBLIB->where("projectsResources.projectsResources_deleted", 0);
            $DBLIB->where("projectsResources.projectsResources_status", "cancelled", "!=");
            $DBLIB->where("projectsResources.projectsResources_end", $now, ">");
            $DBLIB->where("projectsResources.projectsResources_start", $horizon, "<=");
            $DBLIB->where("resourceTypes.resourceTypes_kind", "crew");
            $DBLIB->where("projects.projects_deleted", 0);
            $DBLIB->where("projects.projects_archived", 0);
            $DBLIB->join("projects", "projectsResources.projects_id=projects.projects_id", "LEFT");
            $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
            $DBLIB->where("(projectsStatuses.projectsStatuses_assetsReleased = 0 OR projects.projectsStatuses_id IS NULL)");
            $DBLIB->join("resourceTypes", "projectsResources.resourceTypes_id=resourceTypes.resourceTypes_id", "LEFT");
            $DBLIB->join("crewRoles", "projectsResources.crewRoles_id=crewRoles.crewRoles_id", "LEFT");
            $DBLIB->orderBy("projectsResources.projectsResources_start", "ASC");
            $bookings = $DBLIB->get("projectsResources", 500, ["projectsResources.projectsResources_id", "projectsResources.projectsResources_quantity", "projects.projects_id", "projects.projects_number", "projects.projects_name", "COALESCE(crewRoles.crewRoles_name, NULLIF(projectsResources.projectsResources_title, ''), resourceTypes.resourceTypes_name) AS roleName"]);
            $filled = $bCMS->resourcePeople(array_column($bookings, 'projectsResources_id'));
            $byProject = array_flip(array_column($crew, 'projects_id'));
            foreach ($bookings as $booking) {
                $open = (int) $booking['projectsResources_quantity'] - count($filled[$booking['projectsResources_id']] ?? []);
                if ($open <= 0) continue;
                $label = $open . "× " . $booking['roleName'];
                if (isset($byProject[$booking['projects_id']])) {
                    $index = $byProject[$booking['projects_id']];
                    $crew[$index]['roles'] += $open;
                    $crew[$index]['detail'] .= ($crew[$index]['detail'] ? ", " : "") . $label;
                } else {
                    $byProject[$booking['projects_id']] = count($crew);
                    $crew[] = ["projects_id" => $booking['projects_id'], "projects_number" => $booking['projects_number'], "projects_name" => $booking['projects_name'], "roles" => $open, "detail" => $label];
                }
            }
            $roles = array_sum(array_column($crew, 'roles'));
            $riders['crew'] = ["title" => "Unfilled crew roles", "value" => (int) $roles, "icon" => "fas fa-user-plus", "colour" => "gray", "items" => array_slice($crew, 0, 50)];
        }

        // Clashes: a person or vehicle booked twice at once, from now to the horizon
        if ($canResources and $want('clashes')) {
            $clashes = [];
            foreach (self::bookings($instanceId, $now, $horizon) as $lane) {
                foreach ($lane['bookings'] as $booking) {
                    if (!$booking['clash']) continue;
                    $clashes[$booking['projects_id']] = ($clashes[$booking['projects_id']] ?? []) + ["projects_id" => $booking['projects_id'], "projects_number" => $booking['projects_number'], "projects_name" => $booking['projects_name'], "detail" => $lane['label'] . ", " . DateFormat::dayMonthTime($booking['start'], true)];
                }
            }
            $riders['clashes'] = ["title" => "Resource clashes", "value" => count($clashes), "icon" => "fas fa-exclamation-triangle", "colour" => "red", "items" => array_values($clashes)];
        }
        return $riders;
    }

    /**
     * Resource bookings that overlap [from, to), grouped into lanes: one per person and one per vehicle (people
     * first, by name), with each booking marked when it overlaps another in the same lane. Of the same jobs as the
     * timeline lists: $all and $locationId as in liveJobs().
     */
    static function bookings($instanceId, $from, $to, $locationId = null, array $filter = [], $all = false)
    {
        global $DBLIB, $bCMS;
        self::skipVehicles($instanceId);
        if ($locationId) $DBLIB->where("projects.locations_id", $locationId);
        else $DBLIB->where("projects.projects_archived", 0);
        if (!$all) $DBLIB->where("(projectsStatuses.projectsStatuses_assetsReleased = 0 OR projects.projectsStatuses_id IS NULL)");
        self::filtered($filter);
        $DBLIB->where("projectsResources.instances_id", $instanceId);
        $DBLIB->where("projectsResources.projectsResources_deleted", 0);
        $DBLIB->where("projectsResources.projectsResources_status", "cancelled", "!=");
        $DBLIB->join("projectsResourcesPeriods slot", "slot.projectsResources_id=projectsResources.projectsResources_id", "LEFT");
        $DBLIB->where(self::BOOKED_START . " < ?", [$to]);
        $DBLIB->where(self::BOOKED_END . " > ?", [$from]);
        $DBLIB->where("projects.projects_deleted", 0);
        $DBLIB->join("projects", "projectsResources.projects_id=projects.projects_id", "LEFT");
        $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
        $DBLIB->join("resourceTypes", "projectsResources.resourceTypes_id=resourceTypes.resourceTypes_id", "LEFT");
        $DBLIB->join("crewRoles", "projectsResources.crewRoles_id=crewRoles.crewRoles_id", "LEFT");
        $DBLIB->join("vehicles", "projectsResources.vehicles_id=vehicles.vehicles_id", "LEFT");
        $DBLIB->orderBy(self::BOOKED_START, "ASC");
        $rows = $DBLIB->get("projectsResources", 2000, ["projectsResources.projectsResources_id", "projectsResources.projectsResources_title", self::BOOKED_START . " AS start", self::BOOKED_END . " AS end", "projectsResources.projectsResources_status AS status", "slot.projectsPeriods_id AS periodId", "projectsResources.vehicles_id", "projects.projects_id", "projects.projects_number", "projects.projects_name", "resourceTypes.resourceTypes_name", "resourceTypes.resourceTypes_icon", "resourceTypes.resourceTypes_colour", "crewRoles.crewRoles_name", "vehicles.vehicles_name", "vehicles.vehicles_licensePlate"]);
        $people = $bCMS->resourcePeople(array_column($rows, 'projectsResources_id'));
        $lanes = [];
        foreach ($rows as $row) {
            // A crew booking shows on the lane of each person filling it (fork)
            foreach ($people[$row['projectsResources_id']] ?? [] as $person) {
                $key = $person['external'] ? "external-" . $person['crewExternal_id'] : "person-" . $person['users_userid'];
                $lanes[$key] = $lanes[$key] ?? ["key" => $key, "kind" => "person", "label" => trim($person['users_name1'] . " " . $person['users_name2']), "bookings" => []];
                $lanes[$key]['bookings'][] = $row + ["users_userid" => $person['users_userid'], "users_name1" => $person['users_name1'], "users_name2" => $person['users_name2']];
            }
            if ($row['vehicles_id']) {
                $key = "vehicle-" . $row['vehicles_id'];
                $lanes[$key] = $lanes[$key] ?? ["key" => $key, "kind" => "vehicle", "label" => $row['vehicles_name'] . ($row['vehicles_licensePlate'] ? " (" . $row['vehicles_licensePlate'] . ")" : ""), "bookings" => []];
                $lanes[$key]['bookings'][] = $row;
            }
        }
        foreach ($lanes as $key => $lane) {
            $bookings = $lane['bookings']; // Already by start
            foreach ($bookings as $i => $booking) $bookings[$i]['clash'] = false;
            for ($i = 0; $i < count($bookings); $i++) {
                for ($j = $i + 1; $j < count($bookings) and $bookings[$j]['start'] < $bookings[$i]['end']; $j++) {
                    // Two periods of one booking that overlap aren't a clash
                    if ($bookings[$j]['projectsResources_id'] != $bookings[$i]['projectsResources_id']) $bookings[$i]['clash'] = $bookings[$j]['clash'] = true;
                }
            }
            $lanes[$key]['bookings'] = $bookings;
        }
        uasort($lanes, fn($a, $b) => [$a['kind'] !== 'person', mb_strtolower($a['label'])] <=> [$b['kind'] !== 'person', mb_strtolower($b['label'])]);
        return array_values($lanes);
    }

    /**
     * The timeline from $start (a date) for $days days: live jobs whose timeslot, periods or bookings overlap it, each
     * with its periods there and what is booked outside both its timeslot and its periods ("booked"), and the people and vehicles lanes (both need $canResources). $all and $locationId as in liveJobs().
     * Each job has its status changes in those days, unless $statusChanges is false.
     */
    static function timeline($instanceId, $start, $days, $canResources, $all = false, $locationId = null, array $filter = [], $statusChanges = true)
    {
        global $DBLIB, $bCMS;
        $from = date("Y-m-d 00:00:00", strtotime($start));
        $to = date("Y-m-d 00:00:00", strtotime($from . " +" . (int) $days . " days"));

        $lanes = $canResources ? self::bookings($instanceId, $from, $to, $locationId, $filter, $all) : [];
        $bookings = [];
        foreach ($lanes as $lane) foreach ($lane['bookings'] as $booking) $bookings[$booking['projectsResources_id'] . $booking['start']] = $booking;

        self::liveJobs($instanceId, $all, $locationId);
        self::filtered($filter);
        $inSlot = "(" . self::SLOT_START . " < ? AND " . self::SLOT_END . " > ?)";
        if ($canResources) {
            $DBLIB->where("(" . $inSlot . " OR EXISTS (SELECT 1 FROM projectsPeriods AS p WHERE p.projects_id = projects.projects_id AND p.projectsPeriods_deleted = 0
                AND p.projectsPeriods_start < ? AND p.projectsPeriods_end > ?)
                OR projects.projects_id IN (" . implode(",", [0, ...array_map('intval', array_column($bookings, 'projects_id'))]) . "))", [$to, $from, $to, $from]);
        } else $DBLIB->where($inSlot, [$to, $from]);
        $DBLIB->join("clients", "projects.clients_id=clients.clients_id", "LEFT");
        $DBLIB->join("users", "projects.projects_manager=users.users_userid", "LEFT");
        $DBLIB->orderBy(self::SLOT_START, "ASC");
        $DBLIB->orderBy("projects.projects_id", "ASC");
        $projects = $DBLIB->get("projects", 200, ["projects.projects_id", "projects.projects_number", "projects.projects_name", "projects.projects_dates_use_start", "projects.projects_dates_use_end", "projects.projects_dates_deliver_start", "projects.projects_dates_deliver_end", self::SLOT_START . " AS slotStart", self::SLOT_END . " AS slotEnd", "projectsStatuses.projectsStatuses_name", "projectsStatuses.projectsStatuses_backgroundColour", "projectsStatuses.projectsStatuses_foregroundColour", "clients.clients_name", "users.users_name1", "users.users_name2"]);
        $byId = [];
        foreach ($projects as $index => $project) {
            $projects[$index]['periods'] = $projects[$index]['booked'] = [];
            $byId[$project['projects_id']] = $index;
        }

        if ($canResources) {
            $periods = [];
            if ($byId) {
                $DBLIB->where("projects_id", array_keys($byId), "IN");
                $DBLIB->where("projectsPeriods_deleted", 0);
                $DBLIB->where("projectsPeriods_start", $to, "<");
                $DBLIB->where("projectsPeriods_end", $from, ">");
                $DBLIB->orderBy("projectsPeriods_start", "ASC");
                $DBLIB->orderBy("projectsPeriods_rank", "ASC");
                foreach ($DBLIB->get("projectsPeriods", null, ["projectsPeriods_id AS id", "projects_id", "projectsPeriods_name AS name", "projectsPeriods_start AS start", "projectsPeriods_end AS end"]) as $period) {
                    $projects[$byId[$period['projects_id']]]['periods'][] = ["id" => (int) $period['id'], "name" => $period['name'], "start" => $period['start'], "end" => $period['end']];
                    $periods[$period['id']] = $period;
                }
            }
            foreach ($bookings as $booking) {
                $index = $byId[$booking['projects_id']] ?? null;
                if ($index === null) continue;
                $inside = fn($start, $end) => $start and $end and $booking['start'] >= $start and $booking['end'] <= $end;
                $own = $periods[$booking['periodId']] ?? null;
                if ($inside($projects[$index]['slotStart'], $projects[$index]['slotEnd']) or ($own and $own['projects_id'] == $booking['projects_id'] and $inside($own['start'], $own['end']))) continue;
                $name = $booking['crewRoles_name'] ?: ($booking['projectsResources_title'] ?: $booking['resourceTypes_name']);
                $at = $booking['start'] . $booking['end'];
                $names = $projects[$index]['booked'][$at]['name'] ?? "";
                if (!in_array($name, explode(", ", $names), true)) $names = $names === "" ? $name : $names . ", " . $name;
                $projects[$index]['booked'][$at] = ["name" => $names, "start" => $booking['start'], "end" => $booking['end']];
            }
            foreach ($projects as $index => $project) $projects[$index]['booked'] = array_values($project['booked']);
        }
        if ($statusChanges) {
            foreach ($projects as $index => $project) {
                $projects[$index]['statusChanges'] = [];
                $byId[$project['projects_id']] = $index;
            }
            foreach (ProjectStatusHistory::changes(array_keys($byId), (int) $instanceId, $from, $to) as $change) {
                $projects[$byId[$change['projects_id']]]['statusChanges'][] = ["at" => $change['at'], "name" => $change['toName'] ?? "Project created", "colour" => $change['toBackground'], "who" => $change['who']];
            }
        }
        foreach ($projects as $index => $project) $projects[$index]['jobNumber'] = $project['projects_number'] ?: (string) $project['projects_id'];
        return ["from" => $from, "to" => $to, "days" => (int) $days, "now" => date("Y-m-d H:i:s"), "projects" => $projects, "lanes" => $lanes];
    }
}
