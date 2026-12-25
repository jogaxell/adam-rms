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
    /** Whether crew can apply for this business's vacancies */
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

    public static function applicationsOn(array $instance): bool
    {
        return Modules::enabled($instance)['crewApplications'];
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
