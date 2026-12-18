<?php
/*
 * The people of a crew booking (fork), shared by resources/save.php and resources/people.php. A person is a user of
 * the business ("12" or "u12") or one of its external crew ("e5").
 */

/**
 * Checks a list of people for a crew booking of $quantity: each a current member or external crew member of the
 * business, no one twice, no more than the number. @return ["people" => ["u12", "e5", ...]] or ["error" => message]
 */
function resourcePeopleInput($input, $quantity, $instanceId)
{
    global $bCMS, $DBLIB;
    if ($input === null or $input === '') return ["people" => []];
    if (!is_array($input)) $input = explode(',', (string) $input);
    $people = [];
    foreach ($input as $person) {
        $person = strtolower(trim((string) $person));
        if ($person === '') continue;
        if (preg_match('/^u?(\d{1,10})$/', $person, $m)) {
            $key = "u" . (int) $m[1];
            if (in_array($key, $people, true)) continue;
            if (!$bCMS->userIsInInstance((int) $m[1], $instanceId)) return ["error" => "That person isn't in this business"];
        } elseif (preg_match('/^e(\d{1,10})$/', $person, $m)) {
            $key = "e" . (int) $m[1];
            if (in_array($key, $people, true)) continue;
            $DBLIB->where("instances_id", $instanceId);
            $DBLIB->where("crewExternal_deleted", 0);
            $DBLIB->where("crewExternal_id", (int) $m[1]);
            if ($DBLIB->getValue("crewExternal", "COUNT(*)") < 1) return ["error" => "That person isn't in this business's external crew"];
        } else return ["error" => "Please choose people from this business"];
        $people[] = $key;
    }
    if (count($people) > $quantity) return ["error" => "This booking is for " . $quantity . " " . ($quantity == 1 ? "person" : "people") . " - raise the number to assign more"];
    return ["people" => $people];
}

/** Makes $people (keys from resourcePeopleInput) the booking's people, keeping those already on it. */
function resourcePeopleSave($resourceId, $people)
{
    global $DBLIB, $bCMS;
    $current = array_column($bCMS->resourcePeople([$resourceId])[$resourceId] ?? [], 'key');
    foreach (array_diff($current, $people) as $gone) {
        $DBLIB->where("projectsResources_id", $resourceId);
        if ($gone[0] === 'e') $DBLIB->where("crewExternal_id", (int) substr($gone, 1));
        else $DBLIB->where("users_userid", (int) substr($gone, 1));
        if (!$DBLIB->delete("projectsResourcesPeople")) return false;
    }
    foreach (array_diff($people, $current) as $new) {
        $row = ["projectsResources_id" => $resourceId, "users_userid" => null, "crewExternal_id" => null];
        $row[$new[0] === 'e' ? "crewExternal_id" : "users_userid"] = (int) substr($new, 1);
        if (!$DBLIB->insert("projectsResourcesPeople", $row)) return false;
    }
    return true;
}

/** The people of an existing booking who can still be assigned (members and external crew the business still has). */
function resourcePeopleKept($resourceId, $instanceId)
{
    global $bCMS;
    $kept = [];
    foreach ($bCMS->resourcePeople([$resourceId])[$resourceId] ?? [] as $person) {
        if (!isset(resourcePeopleInput([$person['key']], 1, $instanceId)['error'])) $kept[] = $person['key'];
    }
    return $kept;
}
