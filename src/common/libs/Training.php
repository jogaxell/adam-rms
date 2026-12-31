<?php

/**
 * Who has done which training module, and who still has to (v2).
 *
 * A module is done by working through its steps (online), by being signed off (in person), or both (hybrid, where the
 * sign-off counts). It can be required for roles and people, with days to do it in, and be valid for some months only.
 * Everything is limited to one business. Every page and endpoint of the training goes through here.
 */
class Training
{
    const ONLINE = 1, HYBRID = 2, IN_PERSON = 3;
    const TYPES = [1 => "Online", 2 => "Online, then signed off", 3 => "In person, signed off"];
    /** state => [label, badge class, icon] */
    const STATES = [
        "done" => ["Done", "badge-success", "fas fa-check"],
        "signoff" => ["Waiting for sign-off", "badge-info", "fas fa-signature"],
        "started" => ["Started", "badge-info", "fas fa-play"],
        "expired" => ["Expired", "badge-danger", "fas fa-history"],
        "none" => ["Not started", "badge-secondary", "far fa-circle"],
    ];
    /** From how many days before it expires a module can be repeated and is pointed out */
    const EXPIRING_DAYS = 30;

    private static function ids(?string $list): array
    {
        return array_values(array_filter(array_map('intval', explode(",", (string) $list))));
    }

    /**
     * The business's modules, each with "steps" (the visible ones: id => minutes), "minutes", "visibleTo", "requiredGroups" and "requiredUsers" (id lists)
     * @param bool|null $published true: published ones, false: drafts, null: both
     */
    public static function modules(int $instanceId, ?bool $published = true, ?int $moduleId = null): array
    {
        global $DBLIB;
        $rows = $DBLIB->rawQuery("SELECT * FROM modules WHERE instances_id = ? AND modules_deleted = 0"
            . ($published === null ? "" : " AND modules_show = " . ($published ? 1 : 0)) . ($moduleId ? " AND modules_id = " . $moduleId : "") . " ORDER BY modules_name, modules_id", [$instanceId]);
        $modules = [];
        foreach ($rows as $row) {
            $modules[(int) $row['modules_id']] = $row + ["steps" => [], "minutes" => 0, "visibleTo" => self::ids($row['modules_visibleToGroups']),
                "requiredGroups" => self::ids($row['modules_requiredGroups']), "requiredUsers" => self::ids($row['modules_requiredUsers'])];
        }
        if (!$modules) return [];
        foreach ($DBLIB->rawQuery("SELECT modulesSteps_id, modules_id, modulesSteps_completionTime FROM modulesSteps WHERE modules_id IN (" . implode(",", array_keys($modules)) . ")
            AND modulesSteps_deleted = 0 AND modulesSteps_show = 1 ORDER BY modulesSteps_order, modulesSteps_id") as $step) {
            $modules[(int) $step['modules_id']]['steps'][(int) $step['modulesSteps_id']] = (int) $step['modulesSteps_completionTime'];
            $modules[(int) $step['modules_id']]['minutes'] += (int) $step['modulesSteps_completionTime'];
        }
        return $modules;
    }

    /** The people of the business: users_userid => name, positions (id list), role, created */
    public static function crew(int $instanceId, ?int $userId = null): array
    {
        global $DBLIB;
        $rows = $DBLIB->rawQuery("SELECT users.users_userid, users_name1, users_name2, users_created, userInstances_label, instancePositions.instancePositions_id, instancePositions_displayName
            FROM userInstances INNER JOIN instancePositions ON instancePositions.instancePositions_id = userInstances.instancePositions_id
            INNER JOIN users ON users.users_userid = userInstances.users_userid
            WHERE instancePositions.instances_id = ? AND instancePositions_deleted = 0 AND userInstances_deleted = 0 AND users_deleted = 0
                AND (userInstances_archived IS NULL OR userInstances_archived >= ?)" . ($userId ? " AND users.users_userid = " . $userId : "") . "
            ORDER BY users_name1, users_name2, users.users_userid, instancePositions_rank", [$instanceId, date("Y-m-d H:i:s")]);
        $crew = [];
        foreach ($rows as $row) {
            $id = (int) $row['users_userid'];
            $crew[$id] ??= ["users_userid" => $id, "name" => trim($row['users_name1'] . " " . $row['users_name2']), "role" => $row['userInstances_label'] ?: $row['instancePositions_displayName'], "created" => $row['users_created'], "positions" => []];
            $crew[$id]['positions'][] = (int) $row['instancePositions_id'];
        }
        return $crew;
    }

    public static function requiredFor(array $module, array $person): bool
    {
        return in_array($person['users_userid'], $module['requiredUsers'], true) or (bool) array_intersect($person['positions'], $module['requiredGroups']);
    }

    /** Whether it's offered to them: to everyone, to their role, or as it is required */
    public static function offeredTo(array $module, array $person): bool
    {
        return !$module['visibleTo'] or (bool) array_intersect($person['positions'], $module['visibleTo']) or self::requiredFor($module, $person);
    }

    /**
     * Where each person is with each module: [users_userid][modules_id] => state (see STATES), required, offered, stepsDone (ids), stepsTotal,
     * percent, date (when it was last done), expires, expiring (soon), due, overdue, started, repeating, repeatable, certifications, todo (it's required and not done)
     */
    public static function progress(array $modules, array $crew): array
    {
        global $DBLIB;
        if (!$modules or !$crew) return [];
        $in = "modules_id IN (" . implode(",", array_keys($modules)) . ") AND users_userid IN (" . implode(",", array_keys($crew)) . ")";
        $runs = $certifications = [];
        foreach ($DBLIB->rawQuery("SELECT * FROM userModules WHERE " . $in . " ORDER BY userModules_id") as $row) $runs[$row['users_userid']][$row['modules_id']][] = $row;
        foreach ($DBLIB->rawQuery("SELECT c.*, TRIM(CONCAT_WS(' ', u.users_name1, u.users_name2)) AS approver FROM userModulesCertifications AS c LEFT JOIN users AS u ON u.users_userid = c.userModulesCertifications_approvedBy
            WHERE c." . str_replace(" AND users_userid", " AND c.users_userid", $in) . " ORDER BY c.userModulesCertifications_timestamp DESC, c.userModulesCertifications_id DESC") as $row) $certifications[$row['users_userid']][$row['modules_id']][] = $row;
        $progress = [];
        foreach ($crew as $userId => $person) {
            foreach ($modules as $moduleId => $module) $progress[$userId][$moduleId] = self::state($module, $person, $runs[$userId][$moduleId] ?? [], $certifications[$userId][$moduleId] ?? []);
        }
        return $progress;
    }

    private static function state(array $module, array $person, array $runs, array $certifications): array
    {
        $type = (int) $module['modules_type'] ?: self::ONLINE; // 0: made before there were types
        $steps = $type === self::IN_PERSON ? [] : array_keys($module['steps']);
        // The steps done since it was last started over, and when everything was done, then or before
        $done = [];
        $started = $updated = $completed = $repeating = null;
        foreach ($runs as $run) {
            if ($run['userModules_repeat']) {
                $done = [];
                $started = null;
                $repeating = true;
            }
            $done = array_merge($done, self::ids($run['userModules_stepsCompleted']));
            $started ??= $run['userModules_started'];
            $updated = $run['userModules_updated'];
        }
        $stepsDone = array_values(array_intersect($steps, $done));
        $allSteps = ($steps and count($stepsDone) === count($steps));
        $last = end($runs);
        if ($allSteps) $completed = $last['userModules_completed'] ?: $updated;
        elseif ($repeating) $completed = max(array_map(fn($run) => (string) $run['userModules_completed'], $runs)) ?: null; // Still counts while it is being repeated

        $signed = null;
        foreach ($certifications as $certification) {
            if ($certification['userModulesCertifications_revoked']) continue;
            $signed = $certification['userModulesCertifications_timestamp'];
            break; // The newest
        }
        // Online: done by the steps, or by being signed off without them. The others need the sign-off
        $date = $type === self::ONLINE ? (max((string) $completed, (string) $signed) ?: null) : $signed;
        $expires = ($date and $module['modules_validMonths']) ? self::addMonths($date, (int) $module['modules_validMonths']) : null;
        $expired = ($expires and strtotime($expires) < time());
        $signedSince = ($type === self::HYBRID and $allSteps and $completed and $expired and strtotime($completed) > strtotime($date));
        $state = match (true) {
            $date and !$expired => "done",
            $type === self::HYBRID and $allSteps and (!$date or $signedSince) => "signoff",
            $repeating and $stepsDone and !$allSteps => "started",
            (bool) $expired => "expired",
            (bool) $stepsDone => "started",
            default => "none",
        };
        $required = self::requiredFor($module, $person);
        $due = null;
        if ($required and $state !== "done") {
            if ($expired) $due = $expires;
            elseif ($module['modules_dueDays'] !== null) $due = date("Y-m-d 23:59:59", strtotime("+" . (int) $module['modules_dueDays'] . " days", strtotime(max((string) $module['modules_requiredSince'], (string) $person['created']) ?: "now")));
        }
        $expiring = ($state === "done" and $expires and strtotime($expires) < strtotime("+" . self::EXPIRING_DAYS . " days"));
        return [
            "state" => $state, "required" => $required, "offered" => self::offeredTo($module, $person), "todo" => $required and $state !== "done",
            "stepsDone" => $stepsDone, "stepsTotal" => count($steps), "percent" => $steps ? (int) floor(count($stepsDone) / count($steps) * 100) : ($date && !$expired ? 100 : 0),
            "date" => $date, "expires" => $expires, "expiring" => $expiring, "due" => $due, "overdue" => $due and strtotime($due) < time(), "started" => $started,
            // Everything is ticked, but it has expired or soon will: the steps can be started over
            "repeatable" => $allSteps and ($expired or $expiring) and !$signedSince, "certifications" => $certifications,
        ];
    }

    /** The same day some months on, or that month's last day (31 January + 1 month: 28 February) */
    private static function addMonths(string $date, int $months): string
    {
        $from = new DateTime($date);
        $to = (clone $from)->modify("first day of +" . $months . " months");
        return $to->setDate((int) $to->format("Y"), (int) $to->format("n"), min((int) $from->format("j"), (int) $to->format("t")))->format("Y-m-d H:i:s");
    }

    /** The signed-in user as one of crew(). Server admins without a role in the business have no positions */
    public static function me(array $auth): array
    {
        $id = (int) $auth['users_userid'];
        return self::crew((int) $auth['instance']['instances_id'], $id)[$id] ?? ["users_userid" => $id, "name" => trim($auth['users_name1'] . " " . $auth['users_name2']), "role" => "", "created" => $auth['users_created'] ?? null, "positions" => []];
    }

    /** How many required modules the signed-in user still has to do: the sidebar's number */
    public static function todoCount(array $auth): int
    {
        global $DBLIB;
        $instanceId = (int) $auth['instance']['instances_id'];
        // On every page, so a business that requires nothing costs one small query
        if (!$DBLIB->rawQueryOne("SELECT 1 AS found FROM modules WHERE instances_id = ? AND modules_deleted = 0 AND modules_show = 1 AND (modules_requiredGroups IS NOT NULL OR modules_requiredUsers IS NOT NULL) LIMIT 1", [$instanceId])) return 0;
        $me = self::me($auth);
        $modules = array_filter(self::modules($instanceId), fn($module) => self::requiredFor($module, $me));
        return count(array_filter(self::progress($modules, [$me['users_userid'] => $me])[$me['users_userid']] ?? [], fn($progress) => $progress['todo']));
    }

    /**
     * A step was worked through. Records when everything was done
     * @return string|null what went wrong
     */
    public static function completeStep(array $module, int $stepId, int $userId): ?string
    {
        global $DBLIB;
        if (!isset($module['steps'][$stepId])) return "Can't find step";
        $runs = $DBLIB->rawQuery("SELECT * FROM userModules WHERE users_userid = ? AND modules_id = ? ORDER BY userModules_id", [$userId, $module['modules_id']]);
        $done = [];
        foreach ($runs as $run) $done = array_merge($run['userModules_repeat'] ? [] : $done, self::ids($run['userModules_stepsCompleted']));
        if (in_array($stepId, $done, true)) return null; // Keeps the date it was done
        $done[] = $stepId;
        $now = date("Y-m-d H:i:s");
        $completed = array_diff(array_keys($module['steps']), $done) ? null : $now;
        $last = end($runs);
        if (!$last) return $DBLIB->insert("userModules", ["userModules_stepsCompleted" => $stepId, "users_userid" => $userId, "modules_id" => $module['modules_id'], "userModules_started" => $now, "userModules_updated" => $now, "userModules_completed" => $completed]) ? null : "Could not add progress";
        $DBLIB->where("userModules_id", $last['userModules_id']);
        return $DBLIB->update("userModules", ["userModules_stepsCompleted" => implode(",", array_merge(self::ids($last['userModules_stepsCompleted']), [$stepId])), "userModules_updated" => $now, "userModules_completed" => $completed]) ? null : "Could not update progress";
    }

    /** Starts a module's steps over, keeping when it was done before. Only once it has expired or soon will */
    public static function repeat(array $module, array $person): bool
    {
        global $DBLIB;
        $userId = $person['users_userid'];
        $progress = self::progress([(int) $module['modules_id'] => $module], [$userId => $person])[$userId][(int) $module['modules_id']];
        if (!$progress['repeatable']) return false;
        // Rows from before the date was kept: the last change was the last step
        $DBLIB->rawQuery("UPDATE userModules SET userModules_completed = userModules_updated WHERE users_userid = ? AND modules_id = ? AND userModules_completed IS NULL ORDER BY userModules_id DESC LIMIT 1", [$userId, $module['modules_id']]);
        $now = date("Y-m-d H:i:s");
        return (bool) $DBLIB->insert("userModules", ["userModules_stepsCompleted" => "", "users_userid" => $userId, "modules_id" => $module['modules_id'], "userModules_started" => $now, "userModules_updated" => $now, "userModules_repeat" => 1]);
    }

    /** Cards and rows in the order they matter: overdue, required, started, to do, done; then by name */
    public static function rank(array $progress): int
    {
        return match (true) {
            $progress['overdue'] => 0, $progress['todo'] => 1, $progress['expiring'] and $progress['required'] => 2,
            in_array($progress['state'], ["started", "expired", "signoff"], true) => 3, $progress['state'] === "none" => 4, default => 5,
        };
    }

    /**
     * What a module's form posted, checked: only its own columns, and roles and people of this business
     * @return array{error?: string, values?: array}
     */
    public static function input(array $formData, int $instanceId, ?array $current): array
    {
        global $DBLIB;
        $posted = [];
        $lists = ["modules_visibleToGroups" => [], "modules_requiredGroups" => [], "modules_requiredUsers" => []];
        foreach ($formData as $item) {
            if (!is_string($item['name'] ?? null) or !is_scalar($item['value'] ?? "")) continue;
            $value = ($item['value'] ?? '') === '' ? null : $item['value'];
            if (isset($lists[$item['name']])) $lists[$item['name']][] = (int) $value;
            else $posted[$item['name']] = $value;
        }
        $values = array_intersect_key($posted, array_flip(["modules_name", "modules_description", "modules_learningObjectives", "modules_type", "modules_thumbnail", "modules_deleted"]));
        $values['modules_show'] = !empty($posted['modules_show']) ? 1 : 0;
        if (array_key_exists('modules_name', $values) and trim((string) $values['modules_name']) === '') return ["error" => "Please enter a name"];
        if (isset($values['modules_type']) and !isset(self::TYPES[(int) $values['modules_type']])) return ["error" => "Please choose a type"];

        $positions = array_map('intval', array_column($DBLIB->rawQuery("SELECT instancePositions_id FROM instancePositions WHERE instances_id = ?", [$instanceId]), 'instancePositions_id'));
        $values['modules_visibleToGroups'] = implode(",", array_unique(array_intersect($lists['modules_visibleToGroups'], $positions))) ?: null;
        // Only a form that has them changes what is required
        if (!empty($posted['requirements'])) {
            $people = array_keys(self::crew($instanceId));
            // People who have left for now keep their place on the list
            $keep = array_merge($people, self::ids($current['modules_requiredUsers'] ?? null));
            $values['modules_requiredGroups'] = implode(",", array_unique(array_intersect($lists['modules_requiredGroups'], $positions))) ?: null;
            $values['modules_requiredUsers'] = implode(",", array_unique(array_intersect($lists['modules_requiredUsers'], $keep))) ?: null;
            foreach (["modules_dueDays" => 3650, "modules_validMonths" => 600] as $column => $most) {
                $number = $posted[$column] ?? null;
                if ($number !== null and (!ctype_digit((string) $number) or (int) $number > $most or (int) $number < 1)) return ["error" => "Please enter a whole number from 1 to " . $most];
                $values[$column] = $number === null ? null : (int) $number;
            }
            $required = ($values['modules_requiredGroups'] or $values['modules_requiredUsers']);
            $values['modules_requiredSince'] = $required ? ($current['modules_requiredSince'] ?? date("Y-m-d H:i:s")) : null;
        }
        return ["values" => $values];
    }

    /** The code of a YouTube video, from its link or the code itself; null when it's neither */
    public static function youtube(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('#^[A-Za-z0-9_-]{6,20}$#', $value)) return $value;
        if (preg_match('#(?:youtu\.be/|youtube(?:-nocookie)?\.com/(?:watch\?(?:[^\#]*&)?v=|embed/|shorts/|live/))([A-Za-z0-9_-]{6,20})#', $value, $match)) return $match[1];
        return null;
    }
}
