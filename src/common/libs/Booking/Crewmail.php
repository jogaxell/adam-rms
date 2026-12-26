<?php
require_once __DIR__ . '/../bCMS/documentSettings.php';

/**
 * The Crewmail: a PDF for the crew with the job's details, its text fields and everyone's times by period.
 * It never holds prices or day rates. data() gathers everything the PDF shows; the browser lays it out.
 */
class Crewmail
{
    /** The texts a business can change, with their defaults */
    public const TEXTS = [
        "title" => "Produktions Crewmail",
        "confidential" => "Die Inhalte dieses Dokumentes sind nur für die vorgesehenen Empfänger bestimmt.",
        "general" => "Generelle Produktionsinformationen",
        "details" => "Details zur Produktion",
        "schedule" => "Allgemeine Terminübersicht",
        "projectLead" => "Projektleitung",
        "production" => "Produktion",
        "period" => "Zeitraum",
        "client" => "Kunde",
        "venue" => "Produktionsort",
        "dates" => "Termin",
        "open" => "offen",
        "clock" => "Uhr",
        "vehicle" => "Fahrzeug",
        "firstField" => "Beschreibung Produktion",
        "emailSubject" => "Crewmail {job}",
        "emailText" => "Moin,\n\nim Anhang findet ihr die Crewmail zu {job} am {date}.\n\nViele Grüße\n{manager}",
    ];
    /** What a new business's jobs start with */
    public const DEFAULT_PERIODS = ["Load-in", "Show", "Load-out"];

    /** The business's Crewmail settings: texts (defaults filled in), the business's accent colour (null: none), own logo */
    public static function settings(array $instance): array
    {
        $stored = json_decode((string) ($instance['instances_crewmailSettings'] ?? ''), true);
        if (!is_array($stored)) $stored = [];
        $texts = [];
        foreach (self::TEXTS as $key => $default) {
            $value = isset($stored['texts'][$key]) && is_string($stored['texts'][$key]) ? trim($stored['texts'][$key]) : '';
            $texts[$key] = $value === '' ? $default : $value;
        }
        $accent = DocumentSettings::read($instance)['accent'];
        $logo = isset($stored['logo']) && is_int($stored['logo']) ? $stored['logo'] : null;
        return ["texts" => $texts, "accent" => $accent, "ink" => $accent ? DocumentSettings::ink($accent) : null, "logo" => $logo];
    }

    /** The Crewmail's logo as a data URI for the PDF: its own, else the business logo, else none */
    public static function logoDataUri(array $instance): ?string
    {
        global $bCMS;
        $own = self::settings($instance)['logo'];
        foreach ([$own, $instance['instances_logo'] ?? null] as $fileId) {
            if (!$fileId) continue;
            $uri = $bCMS->s3DataUri($fileId);
            if ($uri) return $uri;
        }
        return null;
    }

    /** Checks and stores the texts and own logo */
    public static function saveSettings(int $instanceId, array $texts, ?int $logo): void
    {
        global $DBLIB;
        $DBLIB->where("instances_id", $instanceId);
        $DBLIB->update("instances", ["instances_crewmailSettings" => self::encodeSettings($instanceId, $texts, $logo)]);
    }

    /** The checked texts and own logo, as instances_crewmailSettings stores them */
    public static function encodeSettings(int $instanceId, array $texts, ?int $logo): string
    {
        global $DBLIB;
        $clean = [];
        foreach (self::TEXTS as $key => $default) {
            if (!isset($texts[$key]) or !is_string($texts[$key])) continue;
            // The email's text keeps its lines; everything else is one line
            $value = $key === "emailText" ? trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', str_replace(["\r\n", "\r"], "\n", $texts[$key]))) : trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $texts[$key]));
            if (mb_strlen($value) > ($key === "emailText" ? 5000 : 300)) throw new BookingException("A text is too long");
            if ($value !== '' and $value !== $default) $clean[$key] = $value;
        }
        // Its own logo: an image uploaded as a Crewmail logo (file type 28) of this business
        if ($logo !== null and !$DBLIB->rawQueryOne("SELECT s3files_id FROM s3files WHERE s3files_id = ? AND s3files_meta_type = 28 AND s3files_meta_subType = ? AND instances_id = ?
            AND s3files_extension IN ('png', 'jpg', 'jpeg') AND s3files_meta_deleteOn IS NULL", [$logo, $instanceId, $instanceId])) throw new BookingException("That logo was not found - upload a PNG or JPEG");
        return json_encode(["texts" => $clean, "logo" => $logo], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Notes that a job's crew bookings, periods or Crewmail texts changed - also for its sub-jobs that have periods, as
     * its bookings can be for those
     */
    public static function changed(int $projectId): void
    {
        global $DBLIB;
        // The database's clock, like the file's upload time it is compared with
        $DBLIB->rawQuery("UPDATE projects SET projects_crewChanged = NOW() WHERE projects_id = ?", [$projectId]);
        $DBLIB->rawQuery("UPDATE projects SET projects_crewChanged = NOW() WHERE projects_parent_project_id = ? AND projects_deleted = 0
            AND EXISTS (SELECT 1 FROM projectsPeriods WHERE projectsPeriods.projects_id = projects.projects_id AND projectsPeriods_deleted = 0)", [$projectId]);
    }

    /** The job's periods, in the order they were put in. One may not have its times yet */
    public static function periods(int $projectId): array
    {
        global $DBLIB;
        return $DBLIB->rawQuery("SELECT projectsPeriods_id, projectsPeriods_name, projectsPeriods_start, projectsPeriods_end FROM projectsPeriods WHERE projects_id = ? AND projectsPeriods_deleted = 0
            ORDER BY projectsPeriods_rank, projectsPeriods_start, projectsPeriods_id", [$projectId]);
    }

    /** The names of the periods a business's new jobs start with */
    public static function defaultPeriods(array $instance): array
    {
        $names = json_decode((string) ($instance['instances_defaultPeriods'] ?? ''), true);
        return is_array($names) ? array_values(array_filter($names, 'is_string')) : [];
    }

    /** Gives a new job its business's default periods, without times until prefillPeriods() knows them */
    public static function addDefaultPeriods(int $projectId, array $instance): void
    {
        global $DBLIB;
        foreach (self::defaultPeriods($instance) as $rank => $name) {
            if (!$DBLIB->insert("projectsPeriods", ["projects_id" => $projectId, "projectsPeriods_name" => $name, "projectsPeriods_rank" => $rank])) throw new BookingException("Could not add the periods");
        }
    }

    /**
     * Fills in the times of a job's periods from its dates, when it has three of them: delivery start to use start, the use,
     * and use end to delivery end. Only periods without any times are touched
     */
    public static function prefillPeriods(int $projectId): void
    {
        global $DBLIB;
        $periods = self::periods($projectId);
        if (count($periods) !== 3) return;
        $job = $DBLIB->rawQueryOne("SELECT projects_dates_use_start, projects_dates_use_end, projects_dates_deliver_start, projects_dates_deliver_end FROM projects WHERE projects_id = ?", [$projectId]);
        $spans = [
            [$job['projects_dates_deliver_start'], $job['projects_dates_use_start']],
            [$job['projects_dates_use_start'], $job['projects_dates_use_end']],
            [$job['projects_dates_use_end'], $job['projects_dates_deliver_end']],
        ];
        foreach ($periods as $index => $period) {
            [$start, $end] = $spans[$index];
            if ($period['projectsPeriods_start'] !== null or $period['projectsPeriods_end'] !== null or !$start or !$end or $end <= $start) continue;
            $DBLIB->rawQuery("UPDATE projectsPeriods SET projectsPeriods_start = ?, projectsPeriods_end = ? WHERE projectsPeriods_id = ?", [$start, $end, $period['projectsPeriods_id']]);
        }
    }

    /** The email that goes with the Crewmail: the business's subject and text with {job}, {date} and {manager} filled in */
    public static function email(array $settings, array $job): array
    {
        $day = fn($date) => $date ? date("d.m.Y", strtotime($date)) : "";
        $dates = $day($job['start']);
        if ($day($job['end']) !== "" and $day($job['end']) !== $dates) $dates = trim($dates . " - " . $day($job['end']), " -");
        $fill = ["{job}" => $job['heading'], "{date}" => $dates, "{manager}" => $job['projectLead']];
        return ["subject" => strtr($settings['texts']['emailSubject'], $fill), "text" => strtr($settings['texts']['emailText'], $fill)];
    }

    /** The job's text fields, in their order. A job without any starts with "Beschreibung Produktion" */
    public static function fields(int $projectId, array $settings): array
    {
        global $DBLIB;
        $fields = $DBLIB->rawQuery("SELECT projectsCrewmailFields_id, projectsCrewmailFields_title, projectsCrewmailFields_body FROM projectsCrewmailFields WHERE projects_id = ? AND projectsCrewmailFields_deleted = 0
            ORDER BY projectsCrewmailFields_rank, projectsCrewmailFields_id", [$projectId]);
        if (!$fields and !$DBLIB->rawQueryOne("SELECT 1 AS found FROM projectsCrewmailFields WHERE projects_id = ? LIMIT 1", [$projectId])) {
            $id = $DBLIB->insert("projectsCrewmailFields", ["projects_id" => $projectId, "projectsCrewmailFields_title" => $settings['texts']['firstField'], "projectsCrewmailFields_body" => ""]);
            if ($id) $fields = [["projectsCrewmailFields_id" => $id, "projectsCrewmailFields_title" => $settings['texts']['firstField'], "projectsCrewmailFields_body" => ""]];
        }
        return $fields;
    }

    /** The job's sub-jobs (not deleted), in the order they start */
    public static function subJobs(int $projectId, int $instanceId): array
    {
        global $DBLIB;
        return $DBLIB->rawQuery("SELECT projects_id, projects_name, projects_number, projects_crewChanged FROM projects WHERE projects_parent_project_id = ? AND instances_id = ? AND projects_deleted = 0
            ORDER BY COALESCE(projects_dates_deliver_start, projects_dates_use_start), projects_id", [$projectId, $instanceId]);
    }

    /** A sub-job's own part of its main job's Crewmail: its name, dates, venue and the texts it has */
    private static function section(int $projectId): array
    {
        global $DBLIB;
        $job = $DBLIB->rawQueryOne("SELECT projects.projects_id, projects_name, projects_number, COALESCE(projects_dates_deliver_start, projects_dates_use_start) AS start,
                COALESCE(projects_dates_deliver_end, projects_dates_use_end) AS end, locations_name, locations_address
            FROM projects LEFT JOIN locations ON locations.locations_id = projects.locations_id WHERE projects.projects_id = ?", [$projectId]);
        $fields = $DBLIB->rawQuery("SELECT projectsCrewmailFields_title AS title, projectsCrewmailFields_body AS body FROM projectsCrewmailFields
            WHERE projects_id = ? AND projectsCrewmailFields_deleted = 0 AND TRIM(projectsCrewmailFields_body) != '' ORDER BY projectsCrewmailFields_rank, projectsCrewmailFields_id", [$projectId]);
        return ["projects_id" => $projectId, "name" => ($job['projects_number'] ?: $job['projects_id']) . " | " . $job['projects_name'], "start" => $job['start'], "end" => $job['end'],
            "venue" => trim($job['locations_name'] . "\n" . $job['locations_address']), "fields" => $fields];
    }

    /** What the pages ask for: "0" none, a list of ids ("12,15"), anything else every sub-job */
    public static function chosenSubJobs($value)
    {
        $value = (string) ($value ?? '1');
        if ($value === '0') return false;
        if ($value === '1' or $value === '') return true;
        return array_map('intval', explode(",", $value));
    }

    /**
     * Everything the Crewmail shows. The sub-jobs in $withSubJobs (true: all) have their crew, vehicles and periods in
     * the schedule too, in a group of their own each, their crew among the recipients, and a section of their own
     * @param bool|int[] $withSubJobs
     * @return array{settings: array, job: array, fields: array, sections: array, timeline: array, recipients: array, changedSinceLast: bool}
     */
    public static function data(int $projectId, array $instance, bool $showOpen = true, $withSubJobs = true): array
    {
        global $DBLIB;
        $settings = self::settings($instance);
        $texts = $settings['texts'];
        $project = $DBLIB->rawQueryOne("SELECT projects.projects_id, projects.projects_name, projects.projects_number, projects.projects_dates_deliver_start, projects.projects_dates_deliver_end,
                projects.projects_dates_use_start, projects.projects_dates_use_end, projects.projects_parent_project_id, projects.projects_useParentPeriods,
                projects.projects_crewChanged, clients.clients_name, locations.locations_name, locations.locations_address, manager.users_name1 AS manager1, manager.users_name2 AS manager2
            FROM projects LEFT JOIN clients ON clients.clients_id = projects.clients_id LEFT JOIN locations ON locations.locations_id = projects.locations_id
            LEFT JOIN users AS manager ON manager.users_userid = projects.projects_manager
            WHERE projects.projects_id = ? AND projects.instances_id = ? AND projects_deleted = 0", [$projectId, $instance['instances_id']]);
        if (!$project) throw new BookingException("Job not found");
        $number = $project['projects_number'] ?: (string) $project['projects_id'];
        $job = [
            "number" => $number, "name" => $project['projects_name'], "heading" => $number . " | " . $project['projects_name'],
            "projectLead" => trim($project['manager1'] . " " . $project['manager2']),
            "start" => $project['projects_dates_deliver_start'] ?: $project['projects_dates_use_start'],
            "end" => $project['projects_dates_deliver_end'] ?: $project['projects_dates_use_end'],
            "client" => $project['clients_name'], "venue" => trim($project['locations_name'] . "\n" . $project['locations_address']),
            "fileName" => self::fileName((string) ($instance['instances_name'] ?? ''), $number, $project['projects_name']),
        ];

        $recipients = [];
        $periods = array_values(array_filter(self::periods($projectId), fn($period) => $period['projectsPeriods_start'] and $period['projectsPeriods_end']));
        $timedPeriods = fn(array $list) => array_map(fn($period) => ["name" => $period['projectsPeriods_name'], "start" => $period['projectsPeriods_start'], "end" => $period['projectsPeriods_end']], $list);
        // A sub-job using its main job's periods shows those its bookings are for
        if (!$periods and $project['projects_parent_project_id'] and $project['projects_useParentPeriods']) {
            $booked = array_column($DBLIB->rawQuery("SELECT DISTINCT s.projectsPeriods_id FROM projectsResourcesPeriods AS s INNER JOIN projectsResources AS r ON r.projectsResources_id = s.projectsResources_id
                WHERE r.projects_id = ? AND r.projectsResources_deleted = 0 AND r.projectsResources_status != 'cancelled'", [$projectId]), 'projectsPeriods_id');
            $periods = array_values(array_filter(self::periods((int) $project['projects_parent_project_id']), fn($period) => in_array($period['projectsPeriods_id'], $booked) and $period['projectsPeriods_start'] and $period['projectsPeriods_end']));
        }
        $periods = $timedPeriods($periods);
        // A sub-job's schedule also has the main job's bookings for its periods
        $rows = self::scheduleRows($projectId, $instance, $texts, $showOpen, $recipients, $project['projects_parent_project_id'] ? $projectId : null);
        // When the job itself is on: delivery and use, whichever starts earlier and ends later
        $onSite = fn(array $dates) => ($starts = array_filter($dates)) ? $starts : [];
        $jobSpan = fn(array $row) => [
            "start" => ($from = $onSite([$row['projects_dates_deliver_start'], $row['projects_dates_use_start']])) ? min($from) : null,
            "end" => ($to = $onSite([$row['projects_dates_deliver_end'], $row['projects_dates_use_end']])) ? max($to) : null,
        ];

        $subJobs = self::subJobs($projectId, (int) $instance['instances_id']);
        $groups = [];
        $crewChanged = $project['projects_crewChanged'];
        $sections = [];
        $chosen = array_filter($subJobs, fn($subJob) => $withSubJobs === true or (is_array($withSubJobs) and in_array((int) $subJob['projects_id'], $withSubJobs)));
        foreach ($chosen as $subJob) {
            $sections[] = self::section((int) $subJob['projects_id']);
            $subNumber = $subJob['projects_number'] ?: (string) $subJob['projects_id'];
            $group = ["projects_id" => (int) $subJob['projects_id'], "name" => $subNumber . " | " . $subJob['projects_name'],
                "job" => $jobSpan($DBLIB->rawQueryOne("SELECT projects_dates_use_start, projects_dates_use_end, projects_dates_deliver_start, projects_dates_deliver_end FROM projects WHERE projects_id = ?", [$subJob['projects_id']])),
                "periods" => $timedPeriods(array_values(array_filter(self::periods((int) $subJob['projects_id']), fn($period) => $period['projectsPeriods_start'] and $period['projectsPeriods_end']))),
                "rows" => self::scheduleRows((int) $subJob['projects_id'], $instance, $texts, $showOpen, $recipients, (int) $subJob['projects_id'])];
            if ($group['rows'] or $group['periods']) $groups[] = $group;
            $crewChanged = max((string) $crewChanged, (string) $subJob['projects_crewChanged']);
        }

        // The timeline is zoomed to what is on it: the bookings and periods, or else the job's dates
        $spans = [];
        foreach (array_merge([["periods" => $periods, "rows" => $rows]], $groups) as $part) {
            $spans = array_merge($spans, $part['periods'], ...array_map(fn($row) => $row['bars'], $part['rows']));
        }
        if (!$spans and $job['start'] and $job['end']) $spans = [["start" => $job['start'], "end" => $job['end']]];
        $timeline = [
            "job" => $jobSpan($project),
            "from" => $spans ? min(array_column($spans, "start")) : null,
            "to" => $spans ? max(array_column($spans, "end")) : null,
            "periods" => $periods,
            "rows" => $rows,
            "groups" => $groups,
        ];

        $last = $DBLIB->rawQueryOne("SELECT MAX(s3files_meta_uploaded) AS uploaded, MAX(s3files_id) AS latest, COUNT(*) AS versions FROM s3files WHERE s3files_meta_type = 27 AND s3files_meta_subType = ? AND instances_id = ?", [$projectId, $instance['instances_id']]);
        return [
            "settings" => $settings, "job" => $job, "fields" => self::fields($projectId, $settings), "sections" => $sections, "timeline" => $timeline, "recipients" => array_values($recipients),
            "email" => self::email($settings, $job),
            "subJobs" => count($subJobs),
            "subJobList" => array_map(fn($subJob) => ["projects_id" => (int) $subJob['projects_id'], "name" => ($subJob['projects_number'] ?: $subJob['projects_id']) . " | " . $subJob['projects_name']], $subJobs),
            "versions" => (int) ($last['versions'] ?? 0),
            "latestFile" => isset($last['latest']) ? (int) $last['latest'] : null,
            "changedSinceLast" => $last && $last['uploaded'] && $crewChanged && $crewChanged > $last['uploaded'],
        ];
    }

    /**
     * A job's schedule: a row for each person, open place and vehicle booked, with a bar for each time they are there.
     * Those who can be emailed are added to $recipients. For a sub-job ($subJobId) the main job's bookings for its
     * periods are in it too, marked as such, on the same rows as its own
     */
    private static function scheduleRows(int $projectId, array $instance, array $texts, bool $showOpen, array &$recipients, ?int $subJobId = null): array
    {
        global $DBLIB;
        require_once __DIR__ . '/ResourcePeriods.php';
        // Crew and vehicle bookings that aren't cancelled, with the people on them. Day rates are never read
        $resources = $DBLIB->rawQuery("SELECT projectsResources.projectsResources_id, projectsResources_title, projectsResources_start, projectsResources_end, projectsResources_status,
                projectsResources_quantity, resourceTypes.resourceTypes_kind, resourceTypes.resourceTypes_name, resourceTypes.resourceTypes_colour, crewRoles.crewRoles_name, vehicles.vehicles_id, vehicles.vehicles_name, vehicles.vehicles_licensePlate
            FROM projectsResources INNER JOIN resourceTypes ON resourceTypes.resourceTypes_id = projectsResources.resourceTypes_id
            LEFT JOIN crewRoles ON crewRoles.crewRoles_id = projectsResources.crewRoles_id LEFT JOIN vehicles ON vehicles.vehicles_id = projectsResources.vehicles_id
            WHERE projectsResources.projects_id = ? AND projectsResources_deleted = 0 AND projectsResources_status != 'cancelled'
            ORDER BY projectsResources_start, projectsResources_id", [$projectId]);
        $slots = ResourcePeriods::slots(array_column($resources, 'projectsResources_id'));
        foreach ($resources as $index => $resource) $resources[$index]['slots'] = $slots[$resource['projectsResources_id']] ?? [];
        if ($subJobId) $resources = array_merge($resources, ResourcePeriods::fromMainJob($subJobId));
        $kinds = Modules::enabled($instance)['vehicles'] ? ['crew', 'vehicle'] : ['crew'];
        $resources = array_values(array_filter($resources, fn($resource) => in_array($resource['resourceTypes_kind'], $kinds, true)));
        $people = [];
        if ($resources) {
            foreach ($DBLIB->rawQuery("SELECT projectsResourcesPeople.projectsResources_id, projectsResourcesPeople.users_userid, projectsResourcesPeople.crewExternal_id,
                    users.users_name1, users.users_name2, users.users_email, crewExternal.crewExternal_name1, crewExternal.crewExternal_name2, crewExternal.crewExternal_email
                FROM projectsResourcesPeople LEFT JOIN users ON users.users_userid = projectsResourcesPeople.users_userid
                LEFT JOIN crewExternal ON crewExternal.crewExternal_id = projectsResourcesPeople.crewExternal_id
                WHERE projectsResources_id IN (" . implode(",", array_map('intval', array_column($resources, 'projectsResources_id'))) . ")
                ORDER BY projectsResourcesPeople_id") as $person) $people[$person['projectsResources_id']][] = $person;
        }

        $rows = [];
        $open = 0;
        foreach ($resources as $resource) {
            $isVehicle = $resource['resourceTypes_kind'] === 'vehicle';
            $label = $isVehicle ? ($resource['projectsResources_title'] ?: $texts['vehicle']) : ($resource['crewRoles_name'] ?: ($resource['projectsResources_title'] ?: $resource['resourceTypes_name']));
            if (isset($resource['main'])) $label .= " · from main job " . $resource['main'];
            $who = [];
            if ($isVehicle) {
                if ($resource['vehicles_id']) $who[] = ["key" => "v" . $resource['vehicles_id'], "name" => trim($resource['vehicles_name'] . ($resource['vehicles_licensePlate'] ? " (" . $resource['vehicles_licensePlate'] . ")" : "")), "vehicle" => true];
            } else {
                foreach ($people[$resource['projectsResources_id']] ?? [] as $person) {
                    $external = $person['crewExternal_id'] !== null;
                    $name = trim($external ? $person['crewExternal_name1'] . " " . $person['crewExternal_name2'] : $person['users_name1'] . " " . $person['users_name2']);
                    $key = $external ? "e" . $person['crewExternal_id'] : "u" . $person['users_userid'];
                    $who[] = ["key" => $key, "name" => $name, "vehicle" => false];
                    $email = $external ? $person['crewExternal_email'] : $person['users_email'];
                    if ($email) $recipients[$key] = ["key" => $key, "name" => $name, "email" => $email, "external" => $external, "users_userid" => $external ? null : (int) $person['users_userid']];
                }
                for ($i = count($who); $i < (int) $resource['projectsResources_quantity'] and $showOpen; $i++) $who[] = ["key" => "open" . ($open++), "name" => $texts['open'], "vehicle" => false, "open" => true];
            }
            // One bar for each period it is booked for, so the gaps between them show
            $bars = array_map(fn($time) => ["start" => $time['start'], "end" => $time['end'], "label" => $label,
                "colour" => $resource['resourceTypes_colour'], "planned" => $resource['projectsResources_status'] === 'planned'],
                ResourcePeriods::times($resource));
            foreach ($who as $person) {
                $rows[$person['key']] ??= ["name" => $person['name'], "vehicle" => $person['vehicle'], "open" => $person['open'] ?? false, "bars" => []];
                array_push($rows[$person['key']]['bars'], ...$bars);
            }
        }
        // People first, then open places, then vehicles
        uasort($rows, fn($a, $b) => [$a['vehicle'], $a['open']] <=> [$b['vehicle'], $b['open']]);
        return array_values($rows);
    }

    /** Like jEvents_Crewmail_2609-01_120_Jahre_Pauli_Jazznacht.pdf */
    public static function fileName(string $business, string $number, string $name): string
    {
        $clean = fn($text) => trim(preg_replace('/[^A-Za-z0-9-]+/', '_', self::ascii($text)), '_');
        return implode("_", array_filter([$clean($business), "Crewmail", $clean($number), $clean($name)], fn($part) => $part !== '')) . ".pdf";
    }

    private static function ascii(string $text): string
    {
        return strtr($text, ["ä" => "ae", "ö" => "oe", "ü" => "ue", "Ä" => "Ae", "Ö" => "Oe", "Ü" => "Ue", "ß" => "ss"]);
    }
}
