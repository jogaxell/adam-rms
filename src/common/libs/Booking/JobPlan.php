<?php

require_once __DIR__ . '/BookingAvailability.php';
require_once __DIR__ . '/JobMaterial.php';
require_once __DIR__ . '/JobMaterialEditor.php';
require_once __DIR__ . '/ResourcePeriods.php';
require_once __DIR__ . '/../bCMS/projectStatusHistory.php';

/** Changes of a job's dates and status, which decide what stock it gets */
class JobPlan
{
    /**
     * Changes dates or the status of jobs, all or none. If that leaves any of them short of more than before, or with units that
     * are out on another job then, nothing is changed until the user confirms it
     * @param array<int, array> $changes projects_id => projects columns and values. The caller has checked that the jobs belong to the user's business
     * @return array{changed: bool, blocked: bool, problems: string[]} blocked = the business doesn't allow overbooking, so confirming won't help
     */
    public static function change(array $changes, bool $confirmed): array
    {
        global $DBLIB, $AUTH;
        $DBLIB->rawQuery("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
        $DBLIB->startTransaction();
        try {
            $problems = [];
            $moved = [];
            foreach ($changes as $projectId => $values) {
                $project = $DBLIB->rawQueryOne("SELECT projects.*, projectsStatuses_stockEffect FROM projects LEFT JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id WHERE projects_id = ? FOR UPDATE", [$projectId]);
                if (isset($values['projectsStatuses_id'])) {
                    $DBLIB->where("projectsStatuses_id", $values['projectsStatuses_id']);
                    $values['projects_booked'] = BookingAvailability::bookedSince($project['projects_booked'], $project['projectsStatuses_stockEffect'], $DBLIB->getValue("projectsStatuses", "projectsStatuses_stockEffect"));
                }
                $before = self::problems($projectId);
                $DBLIB->where("projects_id", $projectId);
                if (!$DBLIB->update("projects", $values)) throw new RuntimeException("Could not change job " . $projectId);
                if (isset($values['projects_dates_deliver_start'])) $moved[] = $project;
                if (isset($values['projectsStatuses_id'])) ProjectStatusHistory::record((int) $projectId, (int) $project['instances_id'], $project['projectsStatuses_id'], $values['projectsStatuses_id'], $AUTH->data['users_userid'] ?? null);
                foreach (self::problems($projectId) as $key => [$amount, $text]) if ($amount > ($before[$key][0] ?? 0)) $problems[] = (count($changes) > 1 ? $project['projects_name'] . ": " : "") . $text;
            }
            $blocked = (bool) $AUTH->data['instance']['instances_blockOverbooking'];
            if ($problems and ($blocked or !$confirmed)) {
                $DBLIB->rollback();
                return ["changed" => false, "blocked" => $blocked, "problems" => $problems];
            }
            JobTotals::refresh(...array_keys($changes));
            foreach ($moved as $project) ResourcePeriods::followDates($project);
            $DBLIB->commit();
            return ["changed" => true, "blocked" => false, "problems" => $problems];
        } catch (Throwable $error) {
            $DBLIB->rollback();
            throw $error;
        }
    }

    /** @return array<string, array{0: int, 1: string}> what a job is short of and which chosen units are on another job too */
    private static function problems(int $projectId): array
    {
        global $DBLIB, $AUTH;
        $cover = array_filter(BookingAvailability::forProject($projectId), fn($line) => $line['short'] or $line['others'] or $line['taken']);
        if (!$cover) return [];
        $DBLIB->join("assetTypes", "projectsLines.assetTypes_id=assetTypes.assetTypes_id", "INNER");
        $DBLIB->join("manufacturers", SharedLists::on("manufacturers", "assetTypes.manufacturers_id", (int) $AUTH->data['instance']['instances_id']), "LEFT");
        $DBLIB->where("projectsLines_id", array_keys($cover), "IN");
        $problems = [];
        foreach ($DBLIB->get("projectsLines", null, ["projectsLines_id", "projectsLines.assetTypes_id", "assetTypes_name", "manufacturers.manufacturers_id", "manufacturers_name"]) as $line) {
            $state = $cover[$line['projectsLines_id']];
            $name = JobMaterial::typeName($line);
            if ($state['short']) $problems["short" . $line['projectsLines_id']] = [$state['short'], $state['short'] . "x " . $name . " short"];
            if ($state['others']) $problems["others" . $line['assetTypes_id']] = [$state['others'], "Other jobs are " . $state['others'] . "x " . $name . " short then, as this one was booked first"];
            foreach ($state['taken'] as $taken) $problems["taken" . $taken['assets_id']] = [1, $name . ": an asset chosen for this job is on " . $taken['projects_name'] . " then"];
        }
        return $problems;
    }
}
