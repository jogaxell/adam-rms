<?php
require_once __DIR__ . '/ResourcePeriods.php';

require_once __DIR__ . '/JobTotals.php';
require_once __DIR__ . '/Crewmail.php';

/**
 * Crew vacancies and the job's crew bookings. A vacancy can belong to a crew booking ("Find crew") or a period: whoever
 * is accepted is then booked there. One that belongs to neither adds to the job's earlier crew list, as before.
 * Taking such a person off their booking gives their place back (release()).
 * With the business's "Crew applications" module off, vacancies are shown but nobody can apply for them.
 */
class Vacancies
{
    /**
     * Whether this user may see and decide a vacancy's applications: "project manager only" limits it to the job's
     * manager, a list of users to them and the manager (same rule as the applications page)
     */
    public static function mayDecide(array $role, int $userId): bool
    {
        if (!empty($role['projectsVacantRoles_privateToPM'])) return (int) $role['projects_manager'] === $userId;
        if (!empty($role['projectsVacantRoles_applicationVisibleToUsers'])) {
            return (int) $role['projects_manager'] === $userId or in_array((string) $userId, explode(",", $role['projectsVacantRoles_applicationVisibleToUsers']), true);
        }
        return true;
    }

    /** Whether crew can apply for this business's vacancies */
    public static function applicationsOn(array $instance): bool
    {
        return Modules::enabled($instance)['crewApplications'];
    }

    /**
     * The places nobody fills yet on this business's coming jobs that still count (not deleted, archived, closed or
     * cancelled): crew bookings with fewer people than booked, and open roles of the earlier crew list
     * @return array<int, array>
     */
    public static function openPlaces(int $instanceId): array
    {
        global $DBLIB;
        $jobs = "projects.instances_id = ? AND projects.projects_deleted = 0 AND projects.projects_archived = 0
            AND (projectsStatuses.projectsStatuses_assetsReleased = 0 OR projects.projectsStatuses_id IS NULL)";
        $join = "LEFT JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id
            LEFT JOIN clients ON clients.clients_id = projects.clients_id LEFT JOIN locations ON locations.locations_id = projects.locations_id
            LEFT JOIN projects AS main ON main.projects_id = projects.projects_parent_project_id AND main.projects_deleted = 0";
        $fields = "projects.projects_id, projects.projects_name, projects.projects_number, main.projects_name AS mainName, clients.clients_name, locations.locations_name";
        $places = [];
        $bookings = $DBLIB->rawQuery("SELECT " . $fields . ", r.projectsResources_id, r.projectsResources_start AS start, r.projectsResources_end AS end,
                COALESCE(crewRoles.crewRoles_name, NULLIF(r.projectsResources_title, ''), resourceTypes.resourceTypes_name) AS role, r.projectsResources_quantity AS quantity,
                (SELECT COUNT(*) FROM projectsResourcesPeople WHERE projectsResourcesPeople.projectsResources_id = r.projectsResources_id) AS people
            FROM projectsResources AS r
            INNER JOIN resourceTypes ON resourceTypes.resourceTypes_id = r.resourceTypes_id AND resourceTypes.resourceTypes_kind = 'crew'
            INNER JOIN projects ON projects.projects_id = r.projects_id " . $join . " LEFT JOIN crewRoles ON crewRoles.crewRoles_id = r.crewRoles_id
            WHERE r.instances_id = ? AND r.projectsResources_deleted = 0 AND r.projectsResources_status != 'cancelled' AND r.projectsResources_end >= ? AND " . $jobs . "
            HAVING quantity > people ORDER BY start, r.projectsResources_id LIMIT 1000", [$instanceId, date("Y-m-d H:i:s"), $instanceId]);
        $slots = ResourcePeriods::slots(array_column($bookings, 'projectsResources_id'));
        foreach ($bookings as $booking) {
            $places[] = $booking + ["open" => $booking['quantity'] - $booking['people'], "slots" => $slots[$booking['projectsResources_id']] ?? []];
        }
        // The crew list from before crew roles: a role without a person or a name
        $end = "COALESCE(projects.projects_dates_deliver_end, projects.projects_dates_use_end)";
        $listed = $DBLIB->rawQuery("SELECT " . $fields . ", c.crewAssignments_role AS role, COUNT(*) AS open,
                COALESCE(projects.projects_dates_deliver_start, projects.projects_dates_use_start) AS start, " . $end . " AS end
            FROM crewAssignments AS c INNER JOIN projects ON projects.projects_id = c.projects_id " . $join . "
            WHERE c.crewAssignments_deleted = 0 AND c.users_userid IS NULL AND (c.crewAssignments_personName IS NULL OR c.crewAssignments_personName = '')
                AND (" . $end . " IS NULL OR " . $end . " >= ?) AND " . $jobs . "
            GROUP BY projects.projects_id, c.crewAssignments_role LIMIT 500", [date("Y-m-d H:i:s"), $instanceId]);
        foreach ($listed as $row) $places[] = $row + ["projectsResources_id" => null, "quantity" => null, "people" => null, "slots" => []];
        return $places;
    }

    /** Whether the business has its public list of open crew places switched on */
    public static function publicSiteOn(array $instance): bool
    {
        $public = $instance['publicData'] ?? json_decode((string) ($instance['instances_publicConfig'] ?? ''), true);
        return !empty($public['enabled']) and !empty($public['enableVacancies']);
    }

    /**
     * The vacancies on the business's public site, soonest first, each with "state" (describe()): marked public, open
     * to everyone, with places left on a job that is still to come
     * @return array<int, array>
     */
    public static function onPublicSite(int $instanceId): array
    {
        global $DBLIB;
        $roles = $DBLIB->rawQuery("SELECT projectsVacantRoles.*, projects.projects_name, projects.projects_manager, clients.clients_name, users.users_name1, users.users_name2, main.projects_name AS mainName
            FROM projectsVacantRoles INNER JOIN projects ON projects.projects_id = projectsVacantRoles.projects_id
            LEFT JOIN projects AS main ON main.projects_id = projects.projects_parent_project_id AND main.projects_deleted = 0 AND main.projects_archived = 0
            LEFT JOIN clients ON clients.clients_id = projects.clients_id LEFT JOIN users ON users.users_userid = projects.projects_manager
            LEFT JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id
            WHERE projects.instances_id = ? AND projects.projects_deleted = 0 AND projects.projects_archived = 0
                AND (projectsStatuses.projectsStatuses_assetsReleased = 0 OR projects.projectsStatuses_id IS NULL)
                AND projectsVacantRoles_deleted = 0 AND projectsVacantRoles_open = 1 AND projectsVacantRoles_showPublic = 1 AND projectsVacantRoles_visibleToGroups IS NULL
            ORDER BY projectsVacantRoles_added", [$instanceId]);
        $listed = [];
        foreach ($roles as $role) {
            $role['state'] = self::describe($role);
            // Not for a time that has passed, though the job may go on
            if (!$role['state']['closed'] and (!$role['state']['end'] or strtotime($role['state']['end']) >= time())) $listed[] = $role;
        }
        usort($listed, fn($a, $b) => [$a['state']['start'] ?? '9999', $a['projects_id'], $a['projectsVacantRoles_name']] <=> [$b['state']['start'] ?? '9999', $b['projects_id'], $b['projectsVacantRoles_name']]);
        return $listed;
    }

    /**
     * Puts a crew booking's open places on the public site, or takes them off. Without a vacancy that can still be
     * filled, one is made for them. Returns what went wrong, or null
     */
    public static function setPublic(int $projectId, int $resourceId, bool $public): ?string
    {
        global $DBLIB;
        $booking = self::booking($projectId, $resourceId);
        if (!$booking) return "The crew booking has been removed or cancelled";
        $vacancies = $DBLIB->rawQuery("SELECT * FROM projectsVacantRoles WHERE projects_id = ? AND projectsResources_id = ? AND projectsVacantRoles_deleted = 0 ORDER BY projectsVacantRoles_id DESC", [$projectId, $resourceId]);
        if (!$public) {
            $DBLIB->rawQuery("UPDATE projectsVacantRoles SET projectsVacantRoles_showPublic = 0 WHERE projects_id = ? AND projectsResources_id = ?", [$projectId, $resourceId]);
            return null;
        }
        $open = (int) $booking['projectsResources_quantity'] - (int) $booking['people'];
        if ($open < 1) return "Everyone on the crew booking is assigned already";
        $limited = false;
        foreach ($vacancies as $vacancy) {
            if (!in_array(self::describe($vacancy)['closed'], [null, "hidden"], true)) continue;
            if ($vacancy['projectsVacantRoles_visibleToGroups'] !== null) {
                $limited = true;
                continue;
            }
            $DBLIB->where("projectsVacantRoles_id", $vacancy['projectsVacantRoles_id']);
            return $DBLIB->update("projectsVacantRoles", ["projectsVacantRoles_open" => 1, "projectsVacantRoles_showPublic" => 1]) ? null : "Could not change the vacancy";
        }
        if ($limited) return "The vacancy for these places is limited to some roles";
        return $DBLIB->insert("projectsVacantRoles", [
            "projects_id" => $projectId, "projectsResources_id" => $resourceId, "projectsVacantRoles_added" => date("Y-m-d H:i:s"),
            "projectsVacantRoles_name" => $booking['crewRoles_name'] ?: ($booking['projectsResources_title'] ?: "Crew"),
            "projectsVacantRoles_slots" => $open, "projectsVacantRoles_open" => 1, "projectsVacantRoles_showPublic" => 1,
            "projectsVacantRoles_privateToPM" => 1, "projectsVacantRoles_collectPhone" => 1, "projectsVacantRoles_fileUploads" => 1,
        ]) ? null : "Could not add the vacancy";
    }

    /** The job's crew booking with this id, unless it was removed or cancelled; "people" is how many are on it */
    public static function booking(int $projectId, $resourceId): ?array
    {
        global $DBLIB;
        if (!$resourceId) return null;
        return $DBLIB->rawQueryOne("SELECT projectsResources.*, crewRoles_name,
                (SELECT GROUP_CONCAT(p.projectsPeriods_name ORDER BY s.projectsResourcesPeriods_start SEPARATOR ', ') FROM projectsResourcesPeriods AS s
                    INNER JOIN projectsPeriods AS p ON p.projectsPeriods_id = s.projectsPeriods_id AND p.projectsPeriods_deleted = 0 WHERE s.projectsResources_id = projectsResources.projectsResources_id) AS projectsPeriods_name,
                (SELECT COUNT(*) FROM projectsResourcesPeople WHERE projectsResourcesPeople.projectsResources_id = projectsResources.projectsResources_id) AS people
            FROM projectsResources INNER JOIN resourceTypes ON resourceTypes.resourceTypes_id = projectsResources.resourceTypes_id AND resourceTypes_kind = 'crew'
            LEFT JOIN crewRoles ON crewRoles.crewRoles_id = projectsResources.crewRoles_id
            WHERE projectsResources.projects_id = ? AND projectsResources_id = ? AND projectsResources_deleted = 0 AND projectsResources_status != 'cancelled'", [$projectId, $resourceId]) ?: null;
    }

    /**
     * What a vacancy row needs to be shown: when and where, how many places are filled and left, and why it's closed,
     * if it is: "removed" (its booking), "full", "deadline", "finished", "hidden" or null
     */
    public static function describe(array $role): array
    {
        global $DBLIB;
        $projectId = (int) $role['projects_id'];
        $job = $DBLIB->rawQueryOne("SELECT projects_dates_use_start, projects_dates_use_end, projects_dates_deliver_start, projects_dates_deliver_end, locations_name, locations_address
            FROM projects LEFT JOIN locations ON locations.locations_id = projects.locations_id WHERE projects_id = ?", [$projectId]);
        $booking = self::booking($projectId, $role['projectsResources_id']);
        $period = (!$booking and $role['projectsPeriods_id']) ? $DBLIB->rawQueryOne("SELECT * FROM projectsPeriods WHERE projectsPeriods_id = ? AND projects_id = ? AND projectsPeriods_deleted = 0", [$role['projectsPeriods_id'], $projectId]) : null;
        $left = max(0, (int) $role['projectsVacantRoles_slots'] - (int) $role['projectsVacantRoles_slotsFilled']);
        if ($booking) $left = min($left, max(0, (int) $booking['projectsResources_quantity'] - (int) $booking['people']));
        $end = $job['projects_dates_use_end'] ?: $job['projects_dates_deliver_end'];
        $closed = null;
        if ($role['projectsResources_id'] and !$booking) $closed = "removed";
        elseif ($left < 1) $closed = "full";
        elseif ($role['projectsVacantRoles_deadline'] and strtotime($role['projectsVacantRoles_deadline']) < time()) $closed = "deadline";
        elseif ($end and strtotime($end) < time()) $closed = "finished";
        elseif (!$role['projectsVacantRoles_open']) $closed = "hidden";
        $labels = ["removed" => "Booking removed", "full" => "All places filled", "deadline" => "Deadline passed", "finished" => "Project finished", "hidden" => "Hidden"];
        return [
            "start" => $booking['projectsResources_start'] ?? $period['projectsPeriods_start'] ?? $job['projects_dates_use_start'] ?? $job['projects_dates_deliver_start'],
            "end" => $booking['projectsResources_end'] ?? $period['projectsPeriods_end'] ?? $end,
            "period" => $booking['projectsPeriods_name'] ?? $period['projectsPeriods_name'] ?? null,
            "venue" => trim((string) $job['locations_name']), "address" => trim((string) $job['locations_address']),
            "left" => $left, "filledText" => (int) $role['projectsVacantRoles_slotsFilled'] . " of " . (int) $role['projectsVacantRoles_slots'] . " filled",
            "closed" => $closed, "closedText" => $closed ? $labels[$closed] : null,
        ];
    }

    /**
     * Books an accepted applicant. Call inside a transaction.
     * @return array{error?: string, resource: ?int} the crew booking they are on; null when they went to the earlier crew list
     */
    public static function book(array $role, int $userId, int $applicationId, array $instance, int $byUserId): array
    {
        global $DBLIB, $bCMS;
        $projectId = (int) $role['projects_id'];
        $resourceId = null;
        $on = null;
        if ($role['projectsResources_id']) {
            $booking = self::booking($projectId, $role['projectsResources_id']);
            if (!$booking) return ["error" => "The crew booking this vacancy belongs to has been removed or cancelled", "resource" => null];
            $resourceId = (int) $booking['projectsResources_id'];
            $on = $DBLIB->rawQueryOne("SELECT 1 AS found FROM projectsResourcesPeople WHERE projectsResources_id = ? AND users_userid = ?", [$resourceId, $userId]);
            if (!$on and $booking['people'] >= $booking['projectsResources_quantity']) return ["error" => "Everyone on the crew booking is assigned already - raise the number of people on it first", "resource" => null];
        } elseif ($role['projectsPeriods_id']) {
            $period = $DBLIB->rawQueryOne("SELECT * FROM projectsPeriods WHERE projectsPeriods_id = ? AND projects_id = ? AND projectsPeriods_deleted = 0", [$role['projectsPeriods_id'], $projectId]);
            $types = array_values(array_filter($bCMS->resourceTypes($instance['instances_id']), fn($t) => $t['resourceTypes_kind'] === 'crew'));
            if ($period and $period['projectsPeriods_start'] and $types) {
                // A booking for the vacancy in its period, made with its first acceptance. A crew role of the same name prices it
                $crewRole = array_values(array_filter($bCMS->crewRoles($instance['instances_id']), fn($r) => mb_strtolower($r['crewRoles_name']) === mb_strtolower($role['projectsVacantRoles_name'])))[0] ?? null;
                $resourceId = $DBLIB->insert("projectsResources", [
                    "projects_id" => $projectId, "instances_id" => $instance['instances_id'], "resourceTypes_id" => $types[0]['resourceTypes_id'],
                    "projectsResources_title" => $crewRole ? null : mb_substr($role['projectsVacantRoles_name'], 0, 200),
                    "projectsResources_start" => $period['projectsPeriods_start'], "projectsResources_end" => $period['projectsPeriods_end'],
                    "crewRoles_id" => $crewRole['crewRoles_id'] ?? null, "projectsResources_quantity" => max(1, (int) $role['projectsVacantRoles_slots']),
                    "projectsResources_dayRate" => $crewRole['crewRoles_dayRate'] ?? null, "projectsResources_status" => "planned", "projectsResources_createdBy" => $byUserId,
                ]);
                if (!$resourceId or !ResourcePeriods::save((int) $resourceId, [["periodId" => (int) $period['projectsPeriods_id'], "start" => $period['projectsPeriods_start'], "end" => $period['projectsPeriods_end']]])) return ["error" => "Could not book the role", "resource" => null];
                $DBLIB->where("projectsVacantRoles_id", $role['projectsVacantRoles_id']);
                $DBLIB->update("projectsVacantRoles", ["projectsResources_id" => $resourceId]);
            }
        }
        if ($resourceId) {
            if (!$on and !$DBLIB->insert("projectsResourcesPeople", ["projectsResources_id" => $resourceId, "users_userid" => $userId])) return ["error" => "Could not assign this user to the role", "resource" => null];
            JobTotals::refresh($projectId);
            Crewmail::changed($projectId);
            return ["resource" => (int) $resourceId];
        }
        if (!$DBLIB->insert("crewAssignments", ["projects_id" => $projectId, "users_userid" => $userId, "crewAssignments_role" => $role['projectsVacantRoles_name'], "projectsVacantRolesApplications_id" => $applicationId])) return ["error" => "Could not assign this user to the role", "resource" => null];
        return ["resource" => null];
    }

    /** Gives back the place of everyone accepted who is no longer on their crew booking. Call after changing a job's bookings */
    public static function release(int $projectId): void
    {
        global $DBLIB;
        $gone = $DBLIB->rawQuery("SELECT a.projectsVacantRolesApplications_id, a.projectsVacantRoles_id FROM projectsVacantRolesApplications AS a
            INNER JOIN projectsVacantRoles AS v ON v.projectsVacantRoles_id = a.projectsVacantRoles_id
            WHERE v.projects_id = ? AND a.projectsVacantRolesApplications_status = 1 AND a.projectsVacantRolesApplications_deleted = 0 AND a.projectsResources_id IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM projectsResources AS r INNER JOIN projectsResourcesPeople AS p ON p.projectsResources_id = r.projectsResources_id
                WHERE r.projectsResources_id = a.projectsResources_id AND r.projectsResources_deleted = 0 AND p.users_userid = a.users_userid)", [$projectId]);
        foreach ($gone as $application) {
            $DBLIB->rawQuery("UPDATE projectsVacantRolesApplications SET projectsVacantRolesApplications_status = 2 WHERE projectsVacantRolesApplications_id = ?", [$application['projectsVacantRolesApplications_id']]);
            $DBLIB->rawQuery("UPDATE projectsVacantRoles SET projectsVacantRoles_slotsFilled = GREATEST(projectsVacantRoles_slotsFilled - 1, 0) WHERE projectsVacantRoles_id = ?", [$application['projectsVacantRoles_id']]);
        }
    }
}
