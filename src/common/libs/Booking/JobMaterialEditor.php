<?php

require_once __DIR__ . "/../bCMS/dateFormat.php";
require_once __DIR__ . '/AssetInfo.php';
require_once __DIR__ . '/BookingAvailability.php';
require_once __DIR__ . '/JobTotals.php';
require_once __DIR__ . '/Cases.php';

/** Something the user can put right. The message is shown to them */
class BookingException extends RuntimeException
{
}

/** A unit is inside a case that isn't on the job: whoever asked has to say "book" (the case) or "takeout" (the unit alone) */
class CaseQuestion extends BookingException
{
    /** @param string[] $cases Their tags */
    public function __construct(public array $cases)
    {
        parent::__construct("In case " . implode(", ", $cases));
    }
}

/**
 * Every change to a job's material list. Use run(), so a change is saved completely, with the job's totals, or not at all.
 * The caller has checked the user's permissions, and that the job and the businesses' stock are theirs to use.
 */
class JobMaterialEditor
{
    public const MAX_QUANTITY = 10000;
    private const PREPARED_STEPS = ["prepared", "out"];

    private int $id;
    /** @var array<int, true> Lines given more units in this run, to tell whether they are short */
    private array $grown = [];
    /** @var string[] What came with a unit that was taken off, but stays because it is packed, out or missing */
    private array $kept = [];
    /** @var array<int, array{name: string, quantity: int, tags: string[]}> by type: what was booked because something else was */
    private array $brought = [];
    /** @var array<int, true> Bookings being taken off now, and lines being removed or resized by whoever asked */
    private array $releasing = [];
    private array $removing = [];
    private array $resized = [];
    /** @var array<int, int> Units being booked without their case: the case by unit */
    private array $takingOut = [];
    /** @var array<int, int> Case types a unit was taken out of a case of: the stock's business by type */
    private array $broken = [];

    /**
     * @param array $project A projects row
     * @param int[] $stockInstances The businesses whose stock may be booked
     */
    private function __construct(private array $project, private array $stockInstances, private array $instance, private string $userId)
    {
        $this->id = (int) $project['projects_id'];
    }

    /**
     * Makes changes to a job in one transaction: everything $changes does with the editor is kept, or nothing
     * @return array{result: mixed, short: array<int, int>, others: array<int, int>, kept: string[], came: string[]} For lines that got more units: how many of them are missing,
     *   and how many of the type are missing on other jobs now, because this job was booked before them. kept: see $kept. came: what came along with what was added
     * @throws BookingException
     */
    public static function run(int $projectId, callable $changes, bool $preview = false): array
    {
        global $DBLIB, $AUTH;
        // Reading what others saved while this waited for a lock, so two people can't book the same unit
        $DBLIB->rawQuery("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
        $DBLIB->startTransaction();
        try {
            $project = $DBLIB->rawQueryOne("SELECT * FROM projects WHERE projects_id = ? AND instances_id = ? AND projects_deleted = 0 FOR UPDATE", [$projectId, $AUTH->data['instance']['instances_id']]);
            if (!$project) throw new BookingException("Job not found");
            $editor = new self($project, array_map('intval', $AUTH->data['instance_ids']), $AUTH->data['instance'], (string) $AUTH->data['users_userid']);
            $result = $changes($editor);
            $cover = $editor->grown ? array_intersect_key(BookingAvailability::forProject($projectId), $editor->grown) : [];
            $short = array_filter(array_map(fn($line) => $line['short'], $cover));
            $others = array_filter(array_map(fn($line) => $line['others'], $cover));
            $without = $editor->casesShort();
            if (($short or $others) and $editor->instance['instances_blockOverbooking']) throw new BookingException("Not enough free: " . $editor->describe($short + $others) . ". This business doesn't allow overbooking.");
            if ($without and $editor->instance['instances_blockOverbooking']) throw new BookingException("Not enough free: " . implode(", ", array_keys($without)) . ". This business doesn't allow overbooking.");
            JobTotals::refresh($projectId);
            if ($editor->saved) JobTotals::changed($projectId);
            // A preview does everything and then takes it back, so it can't say anything else than the real thing
            $preview ? $DBLIB->rollback() : $DBLIB->commit();
            $came = array_values(array_map(fn($item) => $item['quantity'] . "× " . $item['name'] . ($item['tags'] ? " (" . implode(", ", $item['tags']) . ")" : ""), $editor->brought));
            if ($without) $others[0] = array_sum($without);
            return ["result" => $result, "short" => $short, "others" => $others, "kept" => array_values(array_unique($editor->kept)), "came" => $came];
        } catch (Throwable $error) {
            $DBLIB->rollback();
            throw $error;
        }
    }

    /** Case types that jobs are short of since a unit was taken out of one: how many, by name */
    private function casesShort(): array
    {
        global $DBLIB;
        $short = [];
        foreach ($this->broken as $typeId => $owner) {
            $type = BookingAvailability::ofType($typeId, $owner);
            $without = 0;
            foreach ($type['lines'] as $line) {
                if ($line['effect'] !== 'book' or $line['end'] < strtotime($this->project['projects_dates_deliver_start'] . ' UTC') or $line['start'] > strtotime($this->project['projects_dates_deliver_end'] . ' UTC')) continue;
                $without = max($without, $type['short'][$line['id']] ?? 0);
            }
            if ($without) $short[$without . "x " . $DBLIB->rawQueryOne("SELECT assetTypes_name FROM assetTypes WHERE assetTypes_id = ?", [$typeId])['assetTypes_name']] = $without;
        }
        return $short;
    }

    private function describe(array $short): string
    {
        global $DBLIB;
        $DBLIB->join("assetTypes", "projectsLines.assetTypes_id=assetTypes.assetTypes_id", "INNER");
        $DBLIB->where("projectsLines_id", array_keys($short), "IN");
        return implode(", ", array_map(fn($line) => $short[$line['projectsLines_id']] . "x " . $line['assetTypes_name'], $DBLIB->get("projectsLines", null, ["projectsLines_id", "assetTypes_name"])));
    }

    private function log(string $action, string $what, ?int $target = null): void
    {
        global $bCMS;
        $bCMS->auditLog($action, "projectsLines", $what, $this->userId, null, $this->id, $target);
    }

    /** Cases that aren't fixed are booked without their contents, as those are given on their own */
    public bool $bareCases = false;

    /** Whether anything was written, so documents made before are out of date */
    private bool $saved = false;

    private function save(bool $saved): void
    {
        global $DBLIB;
        $this->saved = true;
        if (!$saved) throw new RuntimeException("Could not save the material list: " . $DBLIB->getLastError());
    }

    /** @return array The line, checked to be on this job */
    private function line(int $lineId): array
    {
        global $DBLIB;
        $DBLIB->where("projectsLines_id", $lineId);
        $DBLIB->where("projects_id", $this->id);
        $DBLIB->where("projectsLines_deleted", 0);
        return $DBLIB->getOne("projectsLines") ?: throw new BookingException("This line isn't on the job any more. Please reload the page.");
    }

    private function lineName(array $line): string
    {
        global $DBLIB;
        if ($line['assetTypes_id'] === null) return (string) $line['projectsLines_name'];
        $type = $DBLIB->rawQueryOne("SELECT assetTypes_name FROM assetTypes WHERE assetTypes_id = ?", [$line['assetTypes_id']]);
        return $line['projectsLines_name'] ?: ($type['assetTypes_name'] ?? "This line");
    }

    /** Units on lines of this job, with the step they are in */
    private function unitsOf(array $lineIds): array
    {
        global $DBLIB;
        if (!$lineIds) return [];
        $DBLIB->join("assetsAssignmentsStatus", "assetsAssignments.assetsAssignmentsStatus_id=assetsAssignmentsStatus.assetsAssignmentsStatus_id", "LEFT");
        $DBLIB->where("assetsAssignments.projects_id", $this->id);
        $DBLIB->where("projectsLines_id", $lineIds, "IN");
        $DBLIB->where("assetsAssignments_deleted", 0);
        $DBLIB->orderBy("assetsAssignments_id", "DESC");
        return $DBLIB->get("assetsAssignments", null, ["assetsAssignments_id", "assets_id", "projectsLines_id", "assetsAssignmentsStatus_step", "assetsAssignments_missing"]);
    }

    private static function isInUse(array $unit): bool
    {
        return in_array($unit['assetsAssignmentsStatus_step'], self::PREPARED_STEPS) or $unit['assetsAssignments_missing'] !== null;
    }

    private function nextRank(string $table): int
    {
        global $DBLIB;
        return (int) $DBLIB->rawQueryValue("SELECT COALESCE(MAX({$table}_rank) + 1, 0) FROM $table WHERE projects_id = ? LIMIT 1", [$this->id]);
    }

    private function checkSection(?int $sectionId): void
    {
        global $DBLIB;
        if ($sectionId === null) return;
        $DBLIB->where("projectsSections_id", $sectionId);
        $DBLIB->where("projects_id", $this->id);
        $DBLIB->where("projectsSections_deleted", 0);
        if (!$DBLIB->has("projectsSections")) throw new BookingException("This section isn't on the job any more. Please reload the page.");
    }

    /** @return string[] The names of the sections a business's new jobs start with */
    public static function defaultSections(array $instance): array
    {
        $names = json_decode((string) ($instance['instances_defaultSections'] ?? ''), true);
        return is_array($names) ? array_values(array_filter($names, fn($name) => is_string($name) and $name !== '')) : [];
    }

    /**
     * The section new material goes into: the chosen one; 0 for explicitly none. Without a choice, the job's first
     * section, where the business gives its jobs sections to start with
     */
    private function sectionFor(?int $sectionId): ?int
    {
        global $DBLIB;
        if ($sectionId === 0) return null;
        if ($sectionId !== null) {
            $this->checkSection($sectionId);
            return $sectionId;
        }
        if (!self::defaultSections($this->instance)) return null;
        $first = $DBLIB->rawQueryOne("SELECT projectsSections_id FROM projectsSections WHERE projects_id = ? AND projectsSections_deleted = 0 ORDER BY projectsSections_rank, projectsSections_id LIMIT 1", [$this->id]);
        return $first ? (int) $first['projectsSections_id'] : null;
    }

    private static function checkQuantity(float $quantity, bool $whole): void
    {
        if ($quantity <= 0 or $quantity > self::MAX_QUANTITY) throw new BookingException("The quantity must be between 1 and " . self::MAX_QUANTITY);
        if ($whole and floor($quantity) != $quantity) throw new BookingException("The quantity must be a whole number");
    }

    /**
     * Adds a number of a type, together with its reference items. More of something already on the job with the same
     * price goes on its line
     * @param int[] $extras Reference items that aren't pre-ticked, to add as well, by their type
     * @param array|null $references Exactly the reference items to add instead of the pre-ticked ones:
     *   [["id" => type, "quantity" => in all, "items" => the same for its own reference items], ...]
     * @param int|null $price A fixed price for each, which then gets a line of its own; with $discount, for imports
     * @return int The line
     */
    public function addType(int $typeId, int $quantity, ?int $sectionId = null, ?int $stockInstance = null, array $extras = [], ?array $references = null, ?string $comment = null, ?int $price = null, ?float $discount = null): int
    {
        $sectionId = $this->sectionFor($sectionId);
        $stockInstance ??= (int) $this->project['instances_id'];
        $lineId = $this->putType($typeId, $quantity, $stockInstance, $sectionId, null, null, [], $references === null, false, false, $comment, $price, $discount);
        if ($references !== null) {
            $this->putChosen($references, $typeId, $stockInstance, $sectionId, $lineId, []);
            return $lineId;
        }
        $extras = array_values(array_unique(array_map('intval', $extras)));
        if ($extras) {
            $links = array_filter($this->referencesOf($typeId), fn($link) => !$link['preTicked'] and in_array($link['id'], $extras));
            if (count($links) !== count($extras)) throw new BookingException("That extra isn't offered with this type any more. Please reload the page.");
            foreach ($links as $link) $this->putLinked($link['id'], $quantity * $link['quantity'], $stockInstance, $sectionId, $lineId, [$typeId]);
        }
        return $lineId;
    }

    /** Books the reference items the user ticked under a line, each checked to be one of its parent type */
    private function putChosen(array $chosen, int $typeId, int $stockInstance, ?int $sectionId, int $parent, array $path): void
    {
        if (!$chosen) return;
        $path[] = $typeId;
        $offered = array_column($this->referencesOf($typeId), null, 'id');
        foreach ($chosen as $item) {
            $id = is_array($item) ? (int) ($item['id'] ?? 0) : 0;
            $quantity = is_array($item) ? filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT) : false;
            if (!isset($offered[$id]) or in_array($id, $path) or count($path) > 10) throw new BookingException("The reference items of this type have changed. Please try again.");
            if ($quantity === false) throw new BookingException("The quantity must be between 1 and " . self::MAX_QUANTITY);
            $line = $this->putType($id, $quantity, $this->linkedStock($id, $stockInstance), $sectionId, $parent, null, $path, false);
            $this->putChosen((array) ($item['items'] ?? []), $id, $stockInstance, $sectionId, $line, $path);
        }
    }

    /**
     * What a person picked when adding a type: the type with the ticked reference items, and other types booked for what
     * is short of it. Those are normal lines, with a note saying what they stand in for if wanted
     * @param array $alternatives [["id" => type, "quantity", "stockInstance" => whose stock, the same as the type's if absent], ...]
     * @param array{id: int, quantity: int}|null $case A case the type goes in, booked with it: see addInCase()
     * @return int[] The lines
     */
    public function addChoice(int $typeId, int $quantity, ?int $sectionId, array $references, array $alternatives, bool $note, ?int $stockInstance = null, ?array $case = null): array
    {
        global $DBLIB;
        $lines = [];
        if ($case and $quantity > 0) $lines = $this->addInCase($case, $typeId, $quantity, $sectionId, $references, $stockInstance ?? (int) $this->project['instances_id']);
        elseif ($quantity > 0 or !$alternatives) $lines[] = $this->addType($typeId, $quantity, $sectionId, $stockInstance, [], $references);
        $comment = null;
        if ($alternatives and $note) {
            $DBLIB->join("manufacturers", SharedLists::on("manufacturers", "assetTypes.manufacturers_id", (int) $this->project['instances_id']), "LEFT");
            $DBLIB->where("assetTypes_id", $typeId);
            $DBLIB->where("(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)", [$stockInstance ?? $this->project['instances_id']]);
            $type = $DBLIB->getOne("assetTypes", ["assetTypes.assetTypes_name", "manufacturers.manufacturers_id", "manufacturers.manufacturers_name"]);
            if (!$type) throw new BookingException("Asset type not found");
            require_once __DIR__ . '/JobMaterial.php';
            $comment = mb_substr("Alternative for " . JobMaterial::typeName($type), 0, 500);
        }
        foreach ($alternatives as $item) {
            $id = is_array($item) ? (int) ($item['id'] ?? 0) : 0;
            $amount = is_array($item) ? filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT) : false;
            $owner = is_array($item) && ($item['stockInstance'] ?? '') !== '' ? (int) $item['stockInstance'] : $stockInstance;
            // The same type is only another choice from another business
            if ($id < 1 or ($id === $typeId and ($owner ?? (int) $this->project['instances_id']) === ($stockInstance ?? (int) $this->project['instances_id'])) or $amount === false) throw new BookingException("Invalid alternative");
            $lines[] = $this->addType($id, $amount, $sectionId, $owner, [], null, $comment); // putType checks the business
        }
        return $lines;
    }

    /**
     * Books cases whose contents are chosen on the job, with as many of a type as wanted below them instead of what fits,
     * and the other things that belong into the cases
     * @return int[] The lines of the case and the type
     */
    private function addInCase(array $case, int $typeId, int $quantity, ?int $sectionId, array $references, int $stockInstance): array
    {
        $caseId = (int) ($case['id'] ?? 0);
        $cases = filter_var($case['quantity'] ?? null, FILTER_VALIDATE_INT);
        $type = Cases::type($caseId, $stockInstance);
        if (!$type or $type['fixed'] or !isset($type['contents'][$typeId])) throw new BookingException("The case has changed. Please try again.");
        if ($cases === false) throw new BookingException("The quantity must be between 1 and " . self::MAX_QUANTITY);
        $sectionId = $this->sectionFor($sectionId);
        [$before, $this->bareCases] = [$this->bareCases, true];
        $caseLine = $this->addType($caseId, $cases, $sectionId ?? 0, $stockInstance);
        $this->bareCases = $before;
        $free = $type['priceIncludes'];
        $line = null;
        foreach ($type['contents'] as $content => $perCase) {
            $child = $this->putType($content, $content === $typeId ? $quantity : $perCase * $cases, $stockInstance, $sectionId, $caseLine, $free ? [0, 0] : null, [], false, $free, true);
            if ($content === $typeId) $line = $child;
        }
        $this->putChosen($references, $typeId, $stockInstance, $sectionId, $line, []);
        return [$caseLine, $line];
    }

    /** @return array<int, array{id: int, name: string, quantity: int, preTicked: bool}> The reference items of a type, in this business */
    public static function references(int $typeId, int $instanceId): array
    {
        global $DBLIB;
        return array_map(fn($row) => ["id" => (int) $row['id'], "name" => $row['name'], "quantity" => (int) $row['quantity'], "preTicked" => (bool) $row['preTicked']],
            $DBLIB->rawQuery("SELECT assetTypes.assetTypes_id AS id, assetTypes.assetTypes_name AS name, assetTypesLinkedTypes_quantity AS quantity, assetTypesLinkedTypes_preTicked AS preTicked
                FROM assetTypesLinkedTypes INNER JOIN assetTypes ON assetTypes.assetTypes_id = assetTypesLinkedTypes.linkedAssetTypes_id
                WHERE assetTypesLinkedTypes.assetTypes_id = ? AND assetTypesLinkedTypes.instances_id = ? AND assetTypesLinkedTypes_deleted = 0 AND assetTypes_deleted = 0
                AND (assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?) ORDER BY assetTypes.assetTypes_name", [$typeId, $instanceId, $instanceId]));
    }

    private function referencesOf(int $typeId): array
    {
        return self::references($typeId, (int) $this->project['instances_id']);
    }

    /**
     * Adds a package: one line, with a line for each of its types below. With its own price the contents cost nothing,
     * otherwise the contents are charged. The contents can be changed for this job without changing the package
     * @return int The package's line
     */
    public function addPackage(int $packageId, int $quantity, ?int $sectionId = null): int
    {
        global $DBLIB;
        $sectionId = $this->sectionFor($sectionId);
        self::checkQuantity($quantity, true);
        $this->requireDates();
        $package = self::package($packageId, (int) $this->project['instances_id'], (int) $this->userId);
        if (!$package) throw new BookingException("Package not found");
        $lineId = $DBLIB->insert("projectsLines", ["projects_id" => $this->id, "projectsLines_kind" => "package", "packages_id" => $packageId, "projectsLines_name" => $package['packages_name'],
            "projectsLines_quantity" => $quantity, "projectsLines_dayRate" => $package['packages_dayRate'], "projectsLines_weekRate" => $package['packages_weekRate'],
            "projectsLines_discount" => (float) $this->project['projects_defaultDiscount'], "projectsSections_id" => $sectionId,
            "projectsLines_rank" => $this->nextRank("projectsLines"), "projectsLines_added" => date('Y-m-d H:i:s')]);
        $this->save((bool) $lineId);
        $this->log("ADD-LINE", $quantity . "x " . $package['packages_name'], $lineId);
        $ownPrice = ($package['packages_dayRate'] !== null || $package['packages_weekRate'] !== null);
        foreach ($package['items'] as $item) {
            $this->putType((int) $item['assetTypes_id'], $quantity * (int) $item['packagesItems_quantity'], (int) $this->project['instances_id'], $sectionId, $lineId, $ownPrice ? [0, 0] : null, [], true, false, true);
        }
        return $lineId;
    }

    /** A package the user may book, with its items, or null */
    public static function package(int $packageId, int $instanceId, int $userId): ?array
    {
        global $DBLIB;
        $package = $DBLIB->rawQueryOne("SELECT * FROM packages WHERE packages_id = ? AND instances_id = ? AND packages_deleted = 0 AND (users_userid IS NULL OR users_userid = ?)", [$packageId, $instanceId, $userId]);
        if (!$package) return null;
        $package['items'] = $DBLIB->rawQuery("SELECT packagesItems.assetTypes_id, packagesItems_quantity FROM packagesItems INNER JOIN assetTypes ON assetTypes.assetTypes_id = packagesItems.assetTypes_id
            WHERE packages_id = ? AND packagesItems_deleted = 0 AND assetTypes_deleted = 0 ORDER BY packagesItems_rank, packagesItems_id", [$packageId]);
        return $package;
    }

    /** The reference items that aren't pre-ticked of these types, by type */
    public static function extras(array $typeIds, int $instanceId): array
    {
        $extras = [];
        foreach ($typeIds as $typeId) {
            foreach (self::references((int) $typeId, $instanceId) as $item) {
                if (!$item['preTicked']) $extras[$typeId][] = ["id" => $item['id'], "name" => $item['name'], "quantity" => $item['quantity']];
            }
        }
        return $extras;
    }

    /**
     * @param array|null $rates A unit's own day and week rate, null for the type's
     * @param int[] $path Types being added, so types that come with each other don't go on forever
     */
    /** @param bool $content A package's content, priced like anything booked on its own rather than as a reference item */
    private function putType(int $typeId, int $quantity, int $stockInstance, ?int $sectionId, ?int $parent, ?array $rates, array $path, bool $withLinks = true, bool $included = false, bool $content = false, ?string $comment = null, ?int $price = null, ?float $discount = null): int
    {
        global $DBLIB;
        self::checkQuantity($quantity, true);
        if (!in_array($stockInstance, $this->stockInstances)) throw new BookingException("You can't book this business's stock");
        $this->requireDates();
        $DBLIB->where("assetTypes_id", $typeId);
        $DBLIB->where("(instances_id IS NULL OR instances_id = ?)", [$stockInstance]);
        $type = $DBLIB->setQueryOption("FOR UPDATE")->getOne("assetTypes", ["assetTypes_id", "assetTypes_name", "assetTypes_dayRate", "assetTypes_weekRate"]);
        if (!$type) throw new BookingException("Asset type not found");
        $values = [
            "projects_id" => $this->id, "projectsLines_kind" => "type", "assetTypes_id" => $typeId, "projectsLines_stockInstance" => $stockInstance, "projectsLines_parent" => $parent, "projectsLines_included" => (int) $included, "projectsSections_id" => $sectionId, "projectsLines_comment" => $comment,
            "projectsLines_dayRate" => $rates[0] ?? $type['assetTypes_dayRate'], "projectsLines_weekRate" => $rates[1] ?? $type['assetTypes_weekRate'],
            "projectsLines_discount" => (float) ($parent === null || $content ? $this->project['projects_defaultDiscount'] : $this->instance['instances_config_linkedDefaultDiscount']),
        ];
        if ($discount !== null) $values["projectsLines_discount"] = $discount;
        $values["projectsLines_perCase"] = null;
        $same = $price !== null ? null : $DBLIB->rawQueryOne("SELECT projectsLines_id, projectsLines_quantity FROM projectsLines WHERE projectsLines_deleted = 0 AND projectsLines_customPrice IS NULL AND projectsLines_bufferHours IS NULL AND "
            . implode(" AND ", array_map(fn($column) => "$column <=> ?", array_keys($values))) . " ORDER BY projectsLines_id LIMIT 1", array_values($values));
        if ($same) {
            $lineId = (int) $same['projectsLines_id'];
            self::checkQuantity($same['projectsLines_quantity'] + $quantity, true);
            $DBLIB->where("projectsLines_id", $lineId);
            $this->save($DBLIB->update("projectsLines", ["projectsLines_quantity" => $DBLIB->inc($quantity)]));
        } else {
            $lineId = $DBLIB->insert("projectsLines", $values + ["projectsLines_customPrice" => $price, "projectsLines_quantity" => $quantity, "projectsLines_rank" => $this->nextRank("projectsLines"), "projectsLines_added" => date('Y-m-d H:i:s')]);
            $this->save((bool) $lineId);
        }
        $this->grown[$lineId] = true;
        $this->log("ADD-LINE", $quantity . "x " . $type['assetTypes_name'], $lineId);
        $this->putContents($lineId, $quantity, $content && $rates === [0, 0]);
        if ($parent !== null and !$content) {
            $this->brought[$typeId] ??= ["name" => $type['assetTypes_name'], "quantity" => 0, "tags" => []];
            $this->brought[$typeId]['quantity'] += $quantity;
        }
        if ($withLinks) {
            foreach ($this->referencesOf($typeId) as $link) {
                if ($link['preTicked']) $this->putLinked($link['id'], $quantity * $link['quantity'], $stockInstance, $sectionId, $lineId, [...$path, $typeId]);
            }
        }
        return $lineId;
    }

    /** @return int|null The line, null if the type is already among the lines above */
    private function putLinked(int $typeId, int $quantity, int $stockInstance, ?int $sectionId, int $parent, array $path): ?int
    {
        if (in_array($typeId, $path) or count($path) > 10) return null;
        return $this->putType($typeId, $quantity, $this->linkedStock($typeId, $stockInstance), $sectionId, $parent, null, $path);
    }

    /** Whose stock a reference item comes from: the same as what it goes with, unless only the job's business has that type */
    private function linkedStock(int $typeId, int $stockInstance): int
    {
        global $DBLIB;
        $own = (int) $this->project['instances_id'];
        if ($stockInstance === $own) return $own;
        $type = $DBLIB->rawQueryOne("SELECT instances_id FROM assetTypes WHERE assetTypes_id = ?", [$typeId]);
        return (int) ($type['instances_id'] ?? 0) === $own ? $own : $stockInstance;
    }

    private function requireDates(): void
    {
        if ($this->project['projects_dates_deliver_start'] === null or $this->project['projects_dates_deliver_end'] === null or $this->project['projects_dates_deliver_start'] >= $this->project['projects_dates_deliver_end']) {
            throw new BookingException("Please set the job's dates before adding material");
        }
    }

    /**
     * Assets by id, checked that they can go out on this job
     * @return array<int, array>
     */
    /** @param int[] $with Units added together with these, so units inside one of them can go too */
    private function usableAssets(array $assetIds, array $with = []): array
    {
        global $DBLIB;
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        if (!$assetIds) return [];
        $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "INNER");
        $DBLIB->where("assets.assets_id", $assetIds, "IN");
        $DBLIB->where("assets.assets_deleted", 0);
        $DBLIB->where("assets.instances_id", $this->stockInstances, "IN");
        $DBLIB->orderBy("assets.assets_tag", "ASC");
        $assets = array_column($DBLIB->setQueryOption("FOR UPDATE")->get("assets", null, ["assets.assets_id", "assets.assets_tag", "assets.assetTypes_id", "assets.instances_id", "assets.assets_dayRate", "assets.assets_weekRate", "assets.assets_endDate", "assets.assets_linkedTo", "assets.assets_caseFixed", "assetTypes.assetTypes_name", "assetTypes.assetTypes_dayRate", "assetTypes.assetTypes_weekRate"]), null, 'assets_id');
        if (count($assets) < count($assetIds)) throw new BookingException("Asset not found");
        $refused = self::unavailable($assetIds, $this->project);
        foreach ($assets as $asset) if (isset($refused[$asset['assets_id']])) throw new BookingException($asset['assets_tag'] . " can't be used: " . $refused[$asset['assets_id']]);
        // An inspection that blocks when due mustn't be due before the job ends
        require_once __DIR__ . '/Inspections.php';
        foreach (Inspections::dueBefore(array_column($assets, 'assets_id'), $this->project['projects_dates_deliver_end'] ?? null) as $assetId => $due) {
            if ($due['dueEffect'] !== 'block') continue;
            $tag = array_column($assets, 'assets_tag', 'assets_id')[$assetId] ?? $assetId;
            throw new BookingException($tag . " can't be used: its " . $due['name'] . " inspection is due " . DateFormat::date($due['nextDue']) . ", before the job ends.");
        }
        // A unit inside a case goes with its case, unless it was said to take it out
        $ask = [];
        foreach ($assets as $asset) {
            if (!$asset['assets_caseFixed'] or !$asset['assets_linkedTo'] or isset($this->takingOut[$asset['assets_id']]) or in_array((int) $asset['assets_linkedTo'], array_map('intval', [...$with, ...$assetIds]))) continue;
            if ($this->onJob((int) $asset['assets_linkedTo'])) continue;
            $case = Cases::fixedIn((int) $asset['assets_id']);
            if ($case) $ask[$case['assets_id']] = $case['assets_tag'];
        }
        if ($ask) throw new CaseQuestion(array_values($ask));
        return $assets;
    }

    private function onJob(int $assetId): bool
    {
        global $DBLIB;
        return (bool) $DBLIB->rawQueryOne("SELECT assetsAssignments_id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0 AND projectsLines_id IS NOT NULL", [$this->id, $assetId]);
    }

    /**
     * Answers the case question for units inside cases that aren't on the job
     * @param string|null $inCase "book" = their cases instead of them, "takeout" = the units alone, null = not said yet
     * @return array{units: int[], cases: array<int, int[]>} units: to book as they are; cases: the units wanted of each case to book
     */
    private function sortByCase(array $assetIds, ?string $inCase): array
    {
        global $DBLIB;
        $sorted = ["units" => [], "cases" => []];
        $ask = [];
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        foreach ($assetIds as $id) {
            $case = Cases::fixedIn($id);
            // Only what the user may book at all is answered about; anything else is refused as usual
            if (!$case or in_array((int) $case['assets_id'], $assetIds) or $this->onJob((int) $case['assets_id']) or $this->onJob($id)
                or !$DBLIB->rawQueryOne("SELECT assets_id FROM assets WHERE assets_id = ? AND assets_deleted = 0 AND instances_id IN (" . implode(",", $this->stockInstances) . ")", [$id])) {
                $sorted['units'][] = $id;
                continue;
            }
            if ($inCase === 'book') $sorted['cases'][(int) Cases::topOf($id)['assets_id']][] = $id;
            elseif ($inCase === 'takeout') {
                $this->takingOut[$id] = (int) $case['assets_id'];
                $sorted['units'][] = $id;
            } else $ask[$case['assets_id']] = $case['assets_tag'];
        }
        if ($ask) throw new CaseQuestion(array_values($ask));
        return $sorted;
    }

    /**
     * Why assets can't be chosen for a job, for those that can't
     * @return array<int, string> by assets_id
     */
    public static function unavailable(array $assetIds, array $project): array
    {
        global $DBLIB;
        if (!$assetIds) return [];
        $reasons = [];
        foreach (AssetInfo::marks($assetIds) as $id => $marks) if ($marks['COUNT']['BLOCK']) $reasons[$id] = isset($marks['BLOCK'][0]['inspection']) ? "blocked, it failed its inspection (" . $marks['BLOCK'][0]['inspection']['name'] . ")"
            : "blocked by maintenance (" . $marks['BLOCK'][0]['maintenanceJobs_title'] . ")";
        $in = implode(",", array_map('intval', $assetIds));
        foreach ($DBLIB->rawQuery("SELECT assets_id FROM assets WHERE assets_id IN ($in) AND assets_endDate IS NOT NULL AND assets_endDate < ?", [$project['projects_dates_deliver_end']]) as $asset) $reasons[$asset['assets_id']] ??= "retired before the job ends";
        foreach ($DBLIB->rawQuery("SELECT assetsAssignments.assets_id, projects.projects_id, projects.projects_name, assetsAssignments_missing FROM assetsAssignments
            INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id
            INNER JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id
            WHERE assetsAssignments.assets_id IN ($in) AND assetsAssignments_deleted = 0 AND projectsLines_id IS NOT NULL AND projects_deleted = 0
            AND (projects.projects_id = ? OR assetsAssignments_missing IS NOT NULL OR (projectsStatuses_stockEffect = 'book' AND projects_dates_deliver_start <= ? AND projects_dates_deliver_end >= ?))",
            [$project['projects_id'], $project['projects_dates_deliver_end'], $project['projects_dates_deliver_start']]) as $use) {
            $reasons[$use['assets_id']] ??= $use['projects_id'] == $project['projects_id'] ? "already on this job" : ($use['assetsAssignments_missing'] !== null ? "missing since " : "booked on ") . $use['projects_name'];
        }
        return $reasons;
    }

    private function assign(array $asset, int $lineId): int
    {
        global $DBLIB, $bCMS;
        $takenOut = $this->takingOut[$asset['assets_id']] ?? null;
        $id = $DBLIB->insert("assetsAssignments", ["projects_id" => $this->id, "assets_id" => $asset['assets_id'], "projectsLines_id" => $lineId, "assetsAssignments_deleted" => 0, "assetsAssignments_timestamp" => date('Y-m-d H:i:s')]
            + ($takenOut === null ? [] : ["assetsAssignments_takenOut" => $takenOut]));
        $this->save((bool) $id);
        // The warehouse treats it as a case (contents move with it, units can be packed into it)
        $DBLIB->rawQuery("UPDATE assets INNER JOIN assetTypesCases ON assetTypesCases.instances_id = assets.instances_id AND assetTypesCases.assetTypes_id = assets.assetTypes_id SET assets_isCase = 1 WHERE assets.assets_id = ?", [$asset['assets_id']]);
        if ($takenOut !== null) {
            $case = $DBLIB->rawQueryOne("SELECT assetTypes_id, instances_id FROM assets WHERE assets_id = ?", [$takenOut]);
            $this->broken[(int) $case['assetTypes_id']] = (int) $case['instances_id'];
        }
        $bCMS->auditLog("ASSIGN-ASSET", "assetsAssignments", $id, $this->userId, null, $this->id);
        return $id;
    }

    /**
     * Adds particular units, together with what is linked to them
     * @param string|null $inCase For units inside a case, see sortByCase()
     * @return int[] The lines they are on
     */
    public function addUnits(array $assetIds, ?int $sectionId = null, ?string $inCase = null): array
    {
        $sectionId = $this->sectionFor($sectionId);
        $sorted = $this->sortByCase($assetIds, $inCase);
        return $this->putUnits([...$sorted['units'], ...array_keys($sorted['cases'])], $sectionId, null, []);
    }

    /** @param int|null $carrier The booking of the unit these come with */
    private function putUnits(array $assetIds, ?int $sectionId, ?int $parent, array $seen, ?int $carrier = null): array
    {
        $groups = [];
        foreach ($this->usableAssets($assetIds, $seen) as $asset) $groups[json_encode([$asset['assetTypes_id'], $asset['instances_id'], $asset['assets_dayRate'] ?? $asset['assetTypes_dayRate'], $asset['assets_weekRate'] ?? $asset['assetTypes_weekRate']])][] = $asset;
        $lines = [];
        $seen = [...$seen, ...$assetIds];
        foreach ($groups as $assets) {
            $first = $assets[0];
            $lineId = $this->putType((int) $first['assetTypes_id'], count($assets), (int) $first['instances_id'], $sectionId, $parent, [$first['assets_dayRate'] ?? $first['assetTypes_dayRate'], $first['assets_weekRate'] ?? $first['assetTypes_weekRate']], []);
            $lines[] = $lineId;
            foreach ($assets as $asset) {
                $assignment = $this->assign($asset, $lineId);
                if ($carrier !== null) {
                    $this->record($carrier, $lineId, 1, (int) $asset['assets_id']);
                    $this->brought[(int) $asset['assetTypes_id']]['tags'][] = $asset['assets_tag'];
                }
                $seen = $this->bringContents($asset, $assignment, $lineId, $sectionId, $seen);
            }
        }
        return $lines;
    }

    /**
     * Books what comes with a unit that was just chosen for a line: the items linked to it by type, and what is linked
     * into it, such as a case's contents. Each on its own line below the unit's
     * @return int[] $seen with the units added
     */
    private function bringContents(array $asset, int $assignment, int $lineId, ?int $sectionId, array $seen): array
    {
        global $DBLIB;
        $DBLIB->where("assets_id", $asset['assets_id']);
        $DBLIB->where("instances_id", $this->project['instances_id']);
        $DBLIB->where("assetsLinkedTypes_deleted", 0);
        foreach ($DBLIB->get("assetsLinkedTypes") as $link) {
            $left = (int) $link['assetsLinkedTypes_quantity'];
            foreach ($this->waiting($lineId, (int) $link['assetTypes_id']) as $waiting) {
                $take = min($left, (int) $waiting['projectsUnitContents_quantity']);
                if ($take < 1) break;
                $this->useWaiting($waiting, $assignment, $take);
                $left -= $take;
            }
            if ($left < 1) continue;
            $child = $this->putLinked((int) $link['assetTypes_id'], $left, (int) $asset['instances_id'], $sectionId, $lineId, [(int) $asset['assetTypes_id']]);
            if ($child !== null) $this->record($assignment, $child, $left);
        }
        if (Cases::type((int) $asset['assetTypes_id'], (int) $asset['instances_id'])) return $this->fillCase($asset, $assignment, $lineId, $sectionId, $seen);
        $DBLIB->where("assets_linkedTo", $asset['assets_id']);
        $DBLIB->where("assets_deleted", 0);
        $DBLIB->where("assets_id", $seen, "NOT IN");
        $linked = array_map('intval', array_column($DBLIB->get("assets", null, ["assets_id"]), 'assets_id'));
        // What is linked but already out somewhere is left off, as the main unit is still wanted
        $linked = array_values(array_diff($linked, array_keys(self::unavailable($linked, $this->project))));
        $rest = [];
        foreach ($this->usableAssets($linked, $seen) as $content) {
            $place = null;
            foreach ($this->waiting($lineId, (int) $content['assetTypes_id']) as $waiting) {
                if ($waiting['projectsLines_stockInstance'] == $content['instances_id'] and count($this->unitsOf([(int) $waiting['projectsLines_id']])) < $waiting['projectsLines_quantity']) {
                    $place = $waiting;
                    break;
                }
            }
            if (!$place) {
                $rest[] = (int) $content['assets_id'];
                continue;
            }
            $held = $this->assign($content, (int) $place['projectsLines_id']);
            $this->useWaiting($place, $assignment, 1, (int) $content['assets_id']);
            $seen = $this->bringContents($content, $held, (int) $place['projectsLines_id'], $sectionId, [...$seen, (int) $content['assets_id']]);
        }
        if ($rest) $this->putUnits($rest, $sectionId, $lineId, $seen, $assignment);
        return [...$seen, ...$linked];
    }

    /** The locked contents line of a case line for a type, if there is one */
    private function contentLines(int $caseLine): array
    {
        global $DBLIB;
        return $DBLIB->rawQuery("SELECT * FROM projectsLines WHERE projectsLines_parent = ? AND projects_id = ? AND projectsLines_deleted = 0 AND projectsLines_perCase IS NOT NULL ORDER BY projectsLines_perCase = 0, projectsLines_id", [$caseLine, $this->id]);
    }

    /** A locked line below a case line */
    private function putContent(array $caseLine, int $typeId, int $perCase, int $quantity, bool $free): int
    {
        global $DBLIB;
        $type = $DBLIB->rawQueryOne("SELECT assetTypes_name, assetTypes_dayRate, assetTypes_weekRate FROM assetTypes WHERE assetTypes_id = ?", [$typeId]);
        $lineId = $DBLIB->insert("projectsLines", [
            "projects_id" => $this->id, "projectsLines_kind" => "type", "assetTypes_id" => $typeId, "projectsLines_stockInstance" => $caseLine['projectsLines_stockInstance'],
            "projectsLines_parent" => $caseLine['projectsLines_id'], "projectsLines_perCase" => $perCase, "projectsSections_id" => $caseLine['projectsSections_id'],
            "projectsLines_dayRate" => $free ? 0 : $type['assetTypes_dayRate'], "projectsLines_weekRate" => $free ? 0 : $type['assetTypes_weekRate'],
            "projectsLines_discount" => (float) $this->project['projects_defaultDiscount'], "projectsLines_quantity" => $quantity,
            "projectsLines_rank" => $this->nextRank("projectsLines"), "projectsLines_added" => date('Y-m-d H:i:s')]);
        $this->save((bool) $lineId);
        return $lineId;
    }

    /** Adds the contents of $added more cases below a case line: more of those there, or from the type's list */
    private function putContents(int $caseLineId, int $added, bool $free, array $path = []): void
    {
        global $DBLIB;
        $caseLine = $this->line($caseLineId);
        $typeId = (int) $caseLine['assetTypes_id'];
        $case = Cases::type($typeId, (int) $caseLine['projectsLines_stockInstance']);
        if (!$case or count($path) > 5) return;
        if (!$case['fixed']) {
            // Ordinary lines: which units, and how many on this job, is up to the job
            if ($this->bareCases) return;
            $free = $free || $case['priceIncludes'];
            foreach ($case['contents'] as $content => $perCase) $this->putType($content, $perCase * $added, (int) $caseLine['projectsLines_stockInstance'],
                $caseLine['projectsSections_id'] === null ? null : (int) $caseLine['projectsSections_id'], $caseLineId, $free ? [0, 0] : null, [], false, $free, true);
            return;
        }
        $path[] = $typeId;
        $existing = array_values(array_filter($this->contentLines($caseLineId), fn($line) => $line['projectsLines_perCase'] > 0));
        if ($existing) {
            foreach ($existing as $line) {
                $more = (int) $line['projectsLines_perCase'] * $added;
                $DBLIB->where("projectsLines_id", $line['projectsLines_id']);
                $this->save($DBLIB->update("projectsLines", ["projectsLines_quantity" => $DBLIB->inc($more)]));
                $this->putContents((int) $line['projectsLines_id'], $more, $free, $path);
            }
            return;
        }
        foreach ($case['contents'] as $content => $perCase) {
            if (in_array($content, $path)) continue;
            $line = $this->putContent($caseLine, $content, $perCase, $perCase * $added, $free || $case['priceIncludes']);
            $this->putContents($line, $perCase * $added, $free || $case['priceIncludes'], $path);
        }
    }

    /**
     * Assigns what is in a case unit to the contents lines of the line it is chosen on. Units beyond the list get lines of their own
     * @return int[] $seen with the units added
     */
    private function fillCase(array $asset, int $assignment, int $lineId, ?int $sectionId, array $seen): array
    {
        global $DBLIB;
        $inside = array_keys(Cases::inside([(int) $asset['assets_id']])[(int) $asset['assets_id']] ?? []);
        $inside = array_values(array_diff($inside, $seen, array_keys(self::unavailable($inside, $this->project))));
        $caseLine = $this->line($lineId);
        $case = Cases::type((int) $asset['assetTypes_id'], (int) $asset['instances_id']);
        foreach ($this->usableAssets($inside, [(int) $asset['assets_id']]) as $content) {
            $lines = array_values(array_filter($this->contentLines($lineId), fn($line) => $line['assetTypes_id'] == $content['assetTypes_id']));
            $target = null;
            foreach ($lines as $line) {
                if ($line['projectsLines_perCase'] > 0 and count($this->unitsOf([(int) $line['projectsLines_id']])) < $line['projectsLines_quantity']) {
                    $target = (int) $line['projectsLines_id'];
                    break;
                }
            }
            if ($target === null) {
                $extra = array_values(array_filter($lines, fn($line) => $line['projectsLines_perCase'] == 0))[0] ?? null;
                if ($extra) {
                    $target = (int) $extra['projectsLines_id'];
                    $DBLIB->where("projectsLines_id", $target);
                    $this->save($DBLIB->update("projectsLines", ["projectsLines_quantity" => $DBLIB->inc(1)]));
                } else $target = $this->putContent($caseLine, (int) $content['assetTypes_id'], 0, 1, $case['priceIncludes'] or ($caseLine['projectsLines_dayRate'] === 0 and $caseLine['projectsLines_weekRate'] === 0 and $caseLine['projectsLines_parent'] !== null));
            }
            $held = $this->assign($content, $target);
            $this->record($assignment, $target, 1, (int) $content['assets_id']);
            $this->brought[(int) $content['assetTypes_id']] ??= ["name" => $content['assetTypes_name'], "quantity" => 0, "tags" => []];
            $this->brought[(int) $content['assetTypes_id']]['quantity']++;
            $this->brought[(int) $content['assetTypes_id']]['tags'][] = $content['assets_tag'];
            $seen = $this->bringContents($content, $held, $target, $sectionId, [...$seen, (int) $content['assets_id']]);
        }
        return $seen;
    }

    private function record(?int $carrier, int $lineId, int $quantity, ?int $assetId = null, ?int $for = null): void
    {
        global $DBLIB;
        $this->save((bool) $DBLIB->insert("projectsUnitContents", ["projects_id" => $this->id, "assetsAssignments_id" => $carrier, "projectsUnitContents_for" => $for,
            "projectsLines_id" => $lineId, "projectsUnitContents_quantity" => $quantity, "assets_id" => $assetId]));
    }

    /** Contents of a type that a copied job has below this line already, waiting for the unit they belong to */
    private function waiting(int $lineId, int $typeId): array
    {
        global $DBLIB;
        return $DBLIB->rawQuery("SELECT projectsUnitContents.*, projectsLines.projectsLines_stockInstance, projectsLines.projectsLines_quantity FROM projectsUnitContents
            INNER JOIN projectsLines ON projectsLines.projectsLines_id = projectsUnitContents.projectsLines_id AND projectsLines_deleted = 0
            WHERE projectsUnitContents.projects_id = ? AND projectsUnitContents_for = ? AND assetsAssignments_id IS NULL AND projectsLines.assetTypes_id = ? ORDER BY projectsUnitContents_id", [$this->id, $lineId, $typeId]);
    }

    private function useWaiting(array $waiting, int $carrier, int $quantity, ?int $assetId = null): void
    {
        global $DBLIB;
        $DBLIB->where("projectsUnitContents_id", $waiting['projectsUnitContents_id']);
        $this->save($waiting['projectsUnitContents_quantity'] > $quantity
            ? $DBLIB->update("projectsUnitContents", ["projectsUnitContents_quantity" => $DBLIB->dec($quantity)])
            : $DBLIB->delete("projectsUnitContents"));
        $this->record($carrier, (int) $waiting['projectsLines_id'], $quantity, $assetId);
    }

    /**
     * Takes off what came with units that are being taken off. What is packed, out or missing stays on the job as it is
     * @param int[] $carriers Their bookings
     */
    private function dropContents(array $carriers): void
    {
        global $DBLIB;
        $DBLIB->where("projects_id", $this->id);
        $DBLIB->where("assetsAssignments_id", $carriers, "IN");
        $rows = $DBLIB->get("projectsUnitContents");
        if (!$rows) return;
        $DBLIB->where("projectsUnitContents_id", array_column($rows, 'projectsUnitContents_id'), "IN");
        $this->save($DBLIB->delete("projectsUnitContents"));
        $less = [];
        foreach ($rows as $row) {
            $line = (int) $row['projectsLines_id'];
            if ($row['assets_id'] !== null) {
                $unit = $DBLIB->rawQueryOne("SELECT assetsAssignments_id, projectsLines_id, assetsAssignmentsStatus_step, assetsAssignments_missing, assets_tag FROM assetsAssignments
                    INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id
                    LEFT JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
                    WHERE assetsAssignments.projects_id = ? AND assetsAssignments.assets_id = ? AND assetsAssignments_deleted = 0 AND assetsAssignments.projectsLines_id IS NOT NULL", [$this->id, $row['assets_id']]);
                if ($unit and isset($this->releasing[$unit['assetsAssignments_id']])) {
                    if (isset($this->resized[$unit['projectsLines_id']])) continue; // Whoever asked lowers the quantity
                } elseif ($unit and self::isInUse($unit)) {
                    $this->kept[] = $unit['assets_tag'];
                    $this->record(null, $line, 1, (int) $row['assets_id']); // It stays booked, whatever happens to the line above
                    continue;
                } elseif ($unit) $this->takeOff([(int) $unit['assetsAssignments_id']]);
            }
            // A case's listed contents stay booked with the case line, whichever unit of it goes
            if (($DBLIB->rawQueryOne("SELECT projectsLines_perCase FROM projectsLines WHERE projectsLines_id = ?", [$line])['projectsLines_perCase'] ?? null) > 0) continue;
            $less[$line] = ($less[$line] ?? 0) + (int) $row['projectsUnitContents_quantity'];
        }
        foreach ($less as $lineId => $quantity) {
            if (isset($this->removing[$lineId])) continue;
            $line = $DBLIB->rawQueryOne("SELECT * FROM projectsLines WHERE projectsLines_id = ? AND projects_id = ? AND projectsLines_deleted = 0", [$lineId, $this->id]);
            if (!$line) continue;
            $inUse = count(array_filter($this->unitsOf([$lineId]), fn($unit) => !isset($this->releasing[$unit['assetsAssignments_id']]) and self::isInUse($unit)));
            $left = (int) $line['projectsLines_quantity'] - $quantity;
            if ($inUse > $left) {
                $this->kept[] = ($inUse - max(0, $left)) . "x " . $this->lineName($line);
                $this->record(null, $lineId, $inUse - max(0, $left));
                $left = $inUse;
            }
            if ($left >= $line['projectsLines_quantity']) continue;
            if ($left > 0) $this->setQuantity($lineId, $left, true);
            elseif (!array_filter($this->unitsOf($this->withChildren([$lineId])), fn($unit) => self::isInUse($unit))) $this->removeLines([$lineId], true);
            else $this->kept[] = $this->lineName($line);
        }
    }

    /** Chooses particular units for a line that still has some to choose */
    /** @return int[] The units now chosen for those asked for: a case in place of a unit inside it, where that was said */
    public function chooseUnits(int $lineId, array $assetIds, ?string $inCase = null): array
    {
        $line = $this->line($lineId);
        if ($line['projectsLines_kind'] !== 'type') throw new BookingException("Free text has no assets");
        if ($line['projectsLines_perCase'] !== null) {
            // Contents only take what is in a case chosen on the line above
            foreach ($assetIds as $id) {
                $case = Cases::fixedIn((int) $id);
                if (!$case or !$this->onJob((int) $case['assets_id'])) throw new BookingException("Choose the case");
            }
        }
        $sorted = $this->sortByCase($assetIds, $inCase);
        if ($sorted['cases']) $this->bookCases($sorted['cases'], $line);
        $assetIds = $sorted['units'];
        if (!$assetIds) return array_keys($sorted['cases']);
        $line = $this->line($lineId);
        $assets = $this->usableAssets($assetIds);
        $open = (int) $line['projectsLines_quantity'] - count($this->unitsOf([$lineId]));
        if (count($assets) > $open) throw new BookingException($open < 1 ? "All assets of this line are chosen already" : "Only " . $open . " more can be chosen for this line");
        $seen = array_map('intval', array_column($assets, 'assets_id'));
        $sectionId = $line['projectsSections_id'] === null ? null : (int) $line['projectsSections_id'];
        foreach ($assets as $asset) {
            if ($asset['assetTypes_id'] != $line['assetTypes_id'] or $asset['instances_id'] != $line['projectsLines_stockInstance']) throw new BookingException($asset['assets_tag'] . " is a " . $asset['assetTypes_name'] . ", not what this line books");
            $seen = $this->bringContents($asset, $this->assign($asset, $lineId), $lineId, $sectionId, $seen);
        }
        return [...array_map('intval', array_column($assets, 'assets_id')), ...array_keys($sorted['cases'])];
    }

    /**
     * Books cases in place of the units wanted from them: on an open line of the case's type, or as a new block. With a
     * line the units were wanted for, that line then books as many less as a new block brings of its type
     * @param array<int, int[]> $cases The wanted units by case
     */
    private function bookCases(array $cases, ?array $wantedOn): void
    {
        global $DBLIB;
        foreach (array_keys($cases) as $caseId) {
            $open = $this->openLine($caseId);
            if ($open) {
                $this->chooseUnits($open, [$caseId]);
                continue;
            }
            $sectionId = $wantedOn && $wantedOn['projectsSections_id'] !== null ? (int) $wantedOn['projectsSections_id'] : null;
            $lines = $this->putUnits([$caseId], $this->sectionFor($sectionId), null, []);
            if (!$wantedOn) continue;
            $line = $DBLIB->rawQueryOne("SELECT * FROM projectsLines WHERE projectsLines_id = ? AND projectsLines_deleted = 0 AND projectsLines_perCase IS NULL", [$wantedOn['projectsLines_id']]);
            if (!$line or in_array((int) $line['projectsLines_id'], $lines)) continue;
            $brought = array_sum(array_map(fn($content) => $content['assetTypes_id'] == $line['assetTypes_id'] ? (int) $content['projectsLines_quantity'] : 0, $this->contentLines($lines[0])));
            $less = min($brought, (int) $line['projectsLines_quantity'] - count($this->unitsOf([(int) $line['projectsLines_id']])));
            if ($less < 1) continue;
            if ($line['projectsLines_quantity'] > $less) $this->setQuantity((int) $line['projectsLines_id'], $line['projectsLines_quantity'] - $less);
            else $this->removeLines([(int) $line['projectsLines_id']]);
        }
    }

    /** The first line, not of contents, that still has to have a unit of this one's type chosen */
    private function openLine(int $assetId): ?int
    {
        global $DBLIB;
        $line = $DBLIB->rawQueryOne("SELECT projectsLines.projectsLines_id FROM projectsLines
            INNER JOIN assets ON assets.assetTypes_id = projectsLines.assetTypes_id AND assets.instances_id = projectsLines.projectsLines_stockInstance
            WHERE assets.assets_id = ? AND assets.assets_deleted = 0 AND projectsLines.projects_id = ? AND projectsLines_deleted = 0 AND projectsLines_perCase IS NULL
            AND projectsLines_quantity > (SELECT COUNT(*) FROM assetsAssignments WHERE assetsAssignments.projectsLines_id = projectsLines.projectsLines_id AND assetsAssignments_deleted = 0)
            ORDER BY projectsLines_rank, projectsLines_id LIMIT 1", [$assetId, $this->id]);
        return $line ? (int) $line['projectsLines_id'] : null;
    }

    /**
     * Finds the place of a scanned or typed unit on the job, choosing it for a line of its type if it isn't on the job yet.
     * A unit inside a case follows what the job says already: a line waiting for that case takes it, and a case with a
     * unit taken out here already gives this one up too. Otherwise a CaseQuestion
     * @return int|null The unit that is on the job now (the case, where that was booked), null if no line takes it
     */
    public function claim(int $assetId, ?string $inCase = null): ?int
    {
        global $DBLIB;
        if ($this->onJob($assetId)) return $assetId;
        $case = Cases::fixedIn($assetId);
        if ($case and $this->onJob((int) $case['assets_id'])) {
            $line = $DBLIB->rawQueryOne("SELECT content.projectsLines_id FROM assetsAssignments
                INNER JOIN projectsLines AS content ON content.projectsLines_parent = assetsAssignments.projectsLines_id AND content.projectsLines_deleted = 0 AND content.projectsLines_perCase IS NOT NULL
                INNER JOIN assets ON assets.assets_id = ? AND assets.assetTypes_id = content.assetTypes_id
                WHERE assetsAssignments.projects_id = ? AND assetsAssignments.assets_id = ? AND assetsAssignments_deleted = 0
                AND content.projectsLines_quantity > (SELECT COUNT(*) FROM assetsAssignments AS taken WHERE taken.projectsLines_id = content.projectsLines_id AND taken.assetsAssignments_deleted = 0) LIMIT 1", [$assetId, $this->id, $case['assets_id']]);
            if (!$line) return null;
            $this->chooseUnits((int) $line['projectsLines_id'], [$assetId]);
            return $assetId;
        }
        $line = $this->openLine($assetId);
        if ($case) {
            $top = (int) Cases::topOf($assetId)['assets_id'];
            $caseLine = $this->openLine($top);
            if ($inCase === null) {
                if ($caseLine and !self::unavailable([$top], $this->project)) $inCase = 'book';
                elseif ($DBLIB->rawQueryOne("SELECT assetsAssignments_id FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_takenOut = ? AND assetsAssignments_deleted = 0", [$this->id, $case['assets_id']])) $inCase = 'takeout';
            }
            // Nothing on the job asks for it: it isn't on the job, as any unit would be
            if (!$line and !$caseLine) return null;
            if ($inCase === 'book') {
                if ($caseLine) $this->chooseUnits($caseLine, [$top]);
                else $this->bookCases([$top => [$assetId]], $this->line($line));
                return $top;
            }
            if (!$line) {
                if ($inCase === 'takeout') return null;
                throw new CaseQuestion([$case['assets_tag']]);
            }
        }
        if (!$line) return null;
        $this->chooseUnits($line, [$assetId], $inCase);
        return $assetId;
    }

    /**
     * Takes chosen units off their lines, with what came with them. The lines keep their quantity, so others can be chosen instead
     * @param int[] $resized Lines the caller lowers by the units released from them
     */
    public function releaseUnits(array $assignmentIds, array $resized = []): void
    {
        global $DBLIB;
        if (!$assignmentIds) return;
        // Nobody would look for a unit that is out but on no job
        $DBLIB->join("assetsAssignmentsStatus", "assetsAssignments.assetsAssignmentsStatus_id=assetsAssignmentsStatus.assetsAssignmentsStatus_id", "LEFT");
        $DBLIB->where("assetsAssignments_id", array_map('intval', $assignmentIds), "IN");
        $DBLIB->where("(assetsAssignmentsStatus_step = 'out' OR assetsAssignments_missing IS NOT NULL)");
        if ($DBLIB->has("assetsAssignments")) throw new BookingException("Some of these assets are out or missing. Check them in first.");
        $in = implode(",", array_map('intval', $assignmentIds));
        $contents = $DBLIB->rawQuery("SELECT assetsAssignments.assetsAssignments_id, assetsAssignments.projectsLines_id, assetsAssignments.assets_id, projectsUnitContents.assetsAssignments_id AS carrier
            FROM assetsAssignments INNER JOIN projectsLines ON projectsLines.projectsLines_id = assetsAssignments.projectsLines_id AND projectsLines_perCase IS NOT NULL
            LEFT JOIN projectsUnitContents ON projectsUnitContents.projects_id = assetsAssignments.projects_id AND projectsUnitContents.assets_id = assetsAssignments.assets_id
            WHERE assetsAssignments.assetsAssignments_id IN ($in) AND assetsAssignments.projects_id = ? AND assetsAssignments_deleted = 0", [$this->id]);
        foreach ($contents as $content) {
            if (isset($this->removing[$content['projectsLines_id']])) continue;
            // Along with its case it goes, on its own it doesn't
            if (!in_array((int) $content['carrier'], array_map('intval', $assignmentIds))) throw new BookingException("Part of a case");
            $assignmentIds = array_values(array_filter($assignmentIds, fn($id) => (int) $id !== (int) $content['assetsAssignments_id']));
        }
        if (!$assignmentIds) return;
        $this->resized += array_fill_keys($resized, true);
        $this->takeOff($assignmentIds);
    }

    private function takeOff(array $assignmentIds): void
    {
        global $DBLIB;
        $DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "INNER");
        $DBLIB->where("assetsAssignments.projects_id", $this->id);
        $DBLIB->where("assetsAssignments_id", array_map('intval', $assignmentIds), "IN");
        $DBLIB->where("assetsAssignments_deleted", 0);
        $units = $DBLIB->get("assetsAssignments", null, ["assetsAssignments_id", "assets_tag"]);
        if (count($units) < count(array_unique($assignmentIds))) throw new BookingException("An asset isn't on the job any more. Please reload the page.");
        $this->releasing += array_fill_keys(array_column($units, 'assetsAssignments_id'), true);
        $this->dropContents(array_column($units, 'assetsAssignments_id'));
        $DBLIB->where("assetsAssignments_id", array_column($units, 'assetsAssignments_id'), "IN");
        $this->save($DBLIB->update("assetsAssignments", ["assetsAssignments_deleted" => 1]));
        $this->log("RELEASE-ASSETS", implode(", ", array_column($units, 'assets_tag')));
    }

    /** Takes an asset that is gone for good off every job that isn't over. The lines keep their quantity, so another can be chosen */
    public static function assetGone(int $assetId): void
    {
        global $DBLIB;
        $DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "INNER");
        $DBLIB->where("assets_id", $assetId);
        $DBLIB->where("assetsAssignments_deleted", 0);
        $DBLIB->where("assetsAssignments_missing IS NULL"); // The record of where it was lost stays
        $DBLIB->where("(projects_dates_deliver_end IS NULL OR projects_dates_deliver_end >= ?)", [date('Y-m-d H:i:s')]);
        $units = $DBLIB->get("assetsAssignments", null, ["assetsAssignments_id", "assetsAssignments.projects_id"]);
        if (!$units) return;
        $DBLIB->where("assetsAssignments_id", array_column($units, 'assetsAssignments_id'), "IN");
        $DBLIB->update("assetsAssignments", ["assetsAssignments_deleted" => 1]);
        // What came with it stays, for the unit chosen instead
        $in = implode(",", array_map('intval', array_column($units, 'assetsAssignments_id')));
        $DBLIB->rawQuery("UPDATE projectsUnitContents INNER JOIN assetsAssignments ON assetsAssignments.assetsAssignments_id = projectsUnitContents.assetsAssignments_id
            SET projectsUnitContents_for = assetsAssignments.projectsLines_id, projectsUnitContents.assetsAssignments_id = NULL WHERE projectsUnitContents.assetsAssignments_id IN ($in)");
        // A case brings its contents itself when the next unit is chosen
        $DBLIB->rawQuery("DELETE projectsUnitContents FROM projectsUnitContents INNER JOIN projectsLines ON projectsLines.projectsLines_id = projectsUnitContents.projectsLines_id
            WHERE projectsLines_perCase IS NOT NULL AND projectsUnitContents.assetsAssignments_id IS NULL AND projectsUnitContents_for IS NOT NULL");
        JobTotals::refresh(...array_map('intval', array_column($units, 'projects_id')));
    }

    /** Puts another unit of the same type in a unit's place, keeping the status it has in the warehouse */
    public function swapUnit(int $assignmentId, int $assetId, ?string $inCase = null): void
    {
        global $DBLIB;
        $DBLIB->where("assetsAssignments_id", $assignmentId);
        $DBLIB->where("projects_id", $this->id);
        $DBLIB->where("assetsAssignments_deleted", 0);
        $unit = $DBLIB->getOne("assetsAssignments");
        if (!$unit or $unit['projectsLines_id'] === null) throw new BookingException("This asset isn't on the job any more. Please reload the page.");
        if ($this->line((int) $unit['projectsLines_id'])['projectsLines_perCase'] !== null) throw new BookingException("Part of a case");
        $this->takeOff([$assignmentId]);
        $chosen = $this->chooseUnits((int) $unit['projectsLines_id'], [$assetId], $inCase);
        $assetId = $chosen[0];
        $DBLIB->where("projects_id", $this->id);
        $DBLIB->where("assets_id", $assetId);
        $DBLIB->where("assetsAssignments_deleted", 0);
        $this->save($DBLIB->update("assetsAssignments", ["assetsAssignmentsStatus_id" => $unit['assetsAssignmentsStatus_id']]));
    }

    /** Changes how many a line books. What comes with it follows in the same proportion */
    public function setQuantity(int $lineId, float $quantity, bool $contents = false): void
    {
        global $DBLIB;
        $line = $this->line($lineId);
        if ($line['projectsLines_perCase'] !== null and !$contents) throw new BookingException("Part of a case");
        $isType = $line['projectsLines_kind'] === 'type';
        self::checkQuantity($quantity, $line['projectsLines_kind'] !== 'text');
        $old = (float) $line['projectsLines_quantity'];
        if ($old === $quantity) return;
        if (!$isType) {
            require_once __DIR__ . '/DispatchList.php';
            $packed = max((int) $line['projectsLines_prepared'], (int) $line['projectsLines_out'], (int) $line['projectsLines_back']);
            if ($packed > 0 and DispatchList::textCount(["projectsLines_quantity" => $quantity] + $line) < $packed) throw new BookingException($packed . " of these are packed or out, so the quantity can't be lower than that");
        }
        if ($isType) {
            $units = $this->unitsOf([$lineId]);
            $tooMany = count($units) - (int) $quantity;
            if ($tooMany > 0) {
                $idle = array_filter($units, fn($unit) => !self::isInUse($unit));
                if (count($idle) < $tooMany) throw new BookingException((count($units) - count($idle)) . " of these are packed, out or missing, so the quantity can't be lower than that");
                $this->releaseUnits(array_column(array_slice($idle, 0, $tooMany), 'assetsAssignments_id'));
            }
            if ($quantity > $old) {
                $DBLIB->rawQuery("SELECT assetTypes_id FROM assetTypes WHERE assetTypes_id = ? FOR UPDATE", [$line['assetTypes_id']]);
                $this->grown[$lineId] = true;
            }
        }
        $DBLIB->where("projectsLines_id", $lineId);
        $this->save($DBLIB->update("projectsLines", ["projectsLines_quantity" => $quantity]));
        $this->log("EDIT-LINE", "Quantity " . ($old + 0) . " to " . ($quantity + 0), $lineId);
        $DBLIB->where("projectsLines_parent", $lineId);
        $DBLIB->where("projectsLines_deleted", 0);
        foreach ($DBLIB->get("projectsLines", null, ["projectsLines_id", "projectsLines_quantity", "projectsLines_perCase"]) as $child) {
            // A case's contents follow the number of cases; units beyond its list follow the units
            if ($child['projectsLines_perCase'] !== null) {
                if ($child['projectsLines_perCase'] > 0) $this->setQuantity((int) $child['projectsLines_id'], max($child['projectsLines_perCase'] * $quantity, count($this->unitsOf([(int) $child['projectsLines_id']]))), true);
                continue;
            }
            // What came with chosen units follows the units, not the quantity
            $fromUnits = (int) $DBLIB->rawQueryOne("SELECT COALESCE(SUM(projectsUnitContents_quantity), 0) AS n FROM projectsUnitContents
                LEFT JOIN assetsAssignments ON assetsAssignments.assetsAssignments_id = projectsUnitContents.assetsAssignments_id
                WHERE projectsUnitContents.projectsLines_id = ? AND ((projectsUnitContents.assetsAssignments_id IS NULL AND projectsUnitContents_for IS NULL)
                OR (assetsAssignments.projectsLines_id = ? AND assetsAssignments_deleted = 0))", [$child['projectsLines_id'], $lineId])['n'];
            $own = $child['projectsLines_quantity'] - $fromUnits;
            if ($own <= 0) continue;
            $scaled = $own / $old * $quantity;
            if ($scaled >= 1 and floor($scaled) == $scaled) $this->setQuantity((int) $child['projectsLines_id'], $scaled + $fromUnits);
        }
    }

    /** @return int The line */
    public function addText(string $name, float $quantity, int $unitPrice, float $discount = 0, ?string $comment = null, ?float $mass = null, ?int $sectionId = null, bool $dispatch = true): int
    {
        global $DBLIB;
        $sectionId = $this->sectionFor($sectionId);
        self::checkQuantity($quantity, false);
        $lineId = $DBLIB->insert("projectsLines", ["projects_id" => $this->id, "projectsLines_kind" => "text", "projectsLines_dispatch" => (int) $dispatch, "projectsLines_name" => $name, "projectsLines_quantity" => $quantity, "projectsLines_customPrice" => $unitPrice, "projectsLines_discount" => $discount,
            "projectsLines_comment" => $comment, "projectsLines_mass" => $mass, "projectsSections_id" => $sectionId, "projectsLines_rank" => $this->nextRank("projectsLines"), "projectsLines_added" => date('Y-m-d H:i:s')]);
        $this->save((bool) $lineId);
        $this->log("ADD-LINE", $name, $lineId);
        return $lineId;
    }

    /** @param array $values Any of name, customPrice, discount, comment, mass, dispatch and bufferHours, checked by the caller; null clears a value */
    public function editLine(int $lineId, array $values): void
    {
        global $DBLIB;
        $line = $this->line($lineId);
        $isText = $line['projectsLines_kind'] === 'text';
        if ($line['projectsLines_perCase'] !== null and array_diff(array_keys($values), ['comment'])) throw new BookingException("Part of a case");
        if (!$isText) unset($values['name'], $values['mass'], $values['dispatch']);
        // What was packed so far is forgotten with it
        if (isset($values['dispatch']) and !$values['dispatch']) {
            self::checkTextIn([$line]);
            $values += ["prepared" => 0, "out" => 0, "back" => 0];
        }
        if ($isText) unset($values['bufferHours']);
        if ($isText and array_key_exists('customPrice', $values)) $values['customPrice'] ??= 0; // Free text has no other price to fall back on
        if (!$values) return;
        $DBLIB->where("projectsLines_id", $lineId);
        $this->save($DBLIB->update("projectsLines", array_combine(array_map(fn($field) => "projectsLines_" . $field, array_keys($values)), array_values($values))));
        $this->log("EDIT-LINE", implode(", ", array_map(fn($field) => $field . ": " . ($values[$field] ?? "none"), array_keys($values))), $lineId);
    }

    /** These lines and everything that comes with them, at any depth */
    private function withChildren(array $lineIds): array
    {
        global $DBLIB;
        for ($level = $lineIds; $level; $lineIds = [...$lineIds, ...$level]) {
            $DBLIB->where("projectsLines_parent", $level, "IN");
            $DBLIB->where("projectsLines_deleted", 0);
            $level = array_diff(array_map('intval', array_column($DBLIB->get("projectsLines", null, ["projectsLines_id"]), 'projectsLines_id')), $lineIds);
        }
        return $lineIds;
    }

    /** Contents move and go with their case: refused on their own, left to it when picked together */
    private function withoutContents(array $lineIds): array
    {
        $kept = [];
        foreach ($lineIds as $id) {
            $line = $this->line((int) $id);
            if ($line['projectsLines_perCase'] === null) {
                $kept[] = (int) $id;
                continue;
            }
            for ($parent = $line; $parent['projectsLines_perCase'] !== null;) $parent = $this->line((int) $parent['projectsLines_parent']);
            if (!in_array($parent['projectsLines_id'], $lineIds)) throw new BookingException("Part of a case");
        }
        return $kept;
    }

    /** Moves lines, and what comes with them, to a section, or out of every section with null */
    public function moveLines(array $lineIds, ?int $sectionId): void
    {
        global $DBLIB;
        $this->checkSection($sectionId);
        $lineIds = $this->withoutContents($lineIds);
        $all = $this->withChildren(array_map(fn($id) => (int) $this->line($id)['projectsLines_id'], $lineIds));
        $DBLIB->where("projectsLines_id", $all, "IN");
        $this->save($DBLIB->update("projectsLines", ["projectsSections_id" => $sectionId]));
        // A line moved without the one it came with stands on its own from now on, no longer with a unit either
        $DBLIB->where("projectsLines_id", $lineIds, "IN");
        $DBLIB->where("projectsLines_parent", $all, "NOT IN");
        $detached = array_column($DBLIB->get("projectsLines", null, ["projectsLines_id"]), 'projectsLines_id');
        if ($detached) {
            $DBLIB->where("projectsLines_id", $detached, "IN");
            $this->save($DBLIB->delete("projectsUnitContents"));
        }
        $DBLIB->where("projectsLines_id", $lineIds, "IN");
        $DBLIB->where("projectsLines_parent", $all, "NOT IN");
        $this->save($DBLIB->update("projectsLines", ["projectsLines_parent" => null, "projectsLines_included" => 0]));
        $this->log("MOVE-LINES", implode(", ", $lineIds) . " to section " . ($sectionId ?? "none"));
    }

    /** Free text that is out has to come back first, like assets */
    private static function checkTextIn(array $lines): void
    {
        foreach ($lines as $line) if ($line['projectsLines_kind'] === 'text' and $line['projectsLines_out'] > $line['projectsLines_back']) throw new BookingException($line['projectsLines_name'] . " is still out");
    }

    /** Removes lines with their units and everything that comes with them */
    public function removeLines(array $lineIds, bool $contents = false): void
    {
        global $DBLIB;
        if (!$contents) $lineIds = $this->withoutContents($lineIds);
        $all = $this->withChildren(array_map(fn($id) => (int) $this->line($id)['projectsLines_id'], $lineIds));
        self::checkTextIn(array_map(fn($id) => $this->line($id), $all));
        $units = $this->unitsOf($all);
        $this->removing += array_fill_keys($all, true);
        $this->releaseUnits(array_column($units, 'assetsAssignments_id'));
        $DBLIB->where("projectsLines_id", $all, "IN");
        $this->save($DBLIB->delete("projectsUnitContents"));
        $DBLIB->where("projectsLines_id", $all, "IN");
        $this->save($DBLIB->update("projectsLines", ["projectsLines_deleted" => 1]));
        // Sub-hires were for these lines
        $DBLIB->where("projectsLines_id", $all, "IN");
        $DBLIB->where("projects_id", $this->id);
        $DBLIB->update("projectsSubHires", ["projectsSubHires_deleted" => 1]);
        $this->log("REMOVE-LINES", implode(", ", $all));
    }

    /**
     * Sub-hires units for a line, to cover a shortage. The client keeps paying the line's price; the cost is yours.
     * @param array $values quantity, clients_id (a supplier or null), cost (minor units), comment, and optionally reference, pickup and return, which stay as they are when left out
     * @return int The sub-hire
     */
    public function saveSubHire(?int $subHireId, int $lineId, array $values): int
    {
        global $DBLIB;
        $line = $this->line($lineId);
        if ($line['projectsLines_kind'] !== 'type') throw new BookingException("Only a line of an asset type can be sub-hired");
        if ($line['projectsLines_perCase'] !== null) throw new BookingException("Part of a case");
        $quantity = (int) ($values['quantity'] ?? 0);
        if ($quantity < 1 or $quantity > (int) $line['projectsLines_quantity']) throw new BookingException("Sub-hire between 1 and " . (int) $line['projectsLines_quantity'] . " for this line");
        $supplier = $values['clients_id'] ?? null;
        if ($supplier !== null) {
            $DBLIB->where("clients_id", (int) $supplier);
            $DBLIB->where("instances_id", $this->project['instances_id']);
            $DBLIB->where("clients_deleted", 0);
            if (!$DBLIB->getOne("clients", ["clients_id"])) throw new BookingException("Supplier not found");
        }
        $existing = $subHireId ? $this->subHire($subHireId) : null;
        $dates = [];
        foreach (["pickup", "return"] as $field) {
            if (!array_key_exists($field, $values)) {
                $dates[$field] = $existing["projectsSubHires_" . $field] ?? null;
                continue;
            }
            $value = $values[$field];
            if ($value !== null and $value !== '' and strtotime((string) $value) === false) throw new BookingException("Invalid " . $field . " date");
            $dates[$field] = ($value === null or $value === '') ? null : date("Y-m-d H:i:s", strtotime((string) $value));
        }
        if ($dates['pickup'] and $dates['return'] and $dates['return'] < $dates['pickup']) throw new BookingException("It can't be returned before it is picked up");
        $cost = (int) ($values['cost'] ?? 0);
        if ($cost < 0) throw new BookingException("The cost can't be negative");
        $row = ["projectsLines_id" => $lineId, "clients_id" => $supplier === null ? null : (int) $supplier, "projectsSubHires_quantity" => $quantity,
            "projectsSubHires_pickup" => $dates['pickup'], "projectsSubHires_return" => $dates['return'],
            "projectsSubHires_cost" => $cost, "projectsSubHires_comment" => trim((string) ($values['comment'] ?? '')) ?: null];
        if (array_key_exists('reference', $values)) $row["projectsSubHires_reference"] = mb_substr(trim((string) $values['reference']), 0, 200) ?: null;
        if ($subHireId) {
            if ($quantity < max($existing['projectsSubHires_prepared'], $existing['projectsSubHires_out'], $existing['projectsSubHires_back'])) throw new BookingException("More of it went through the warehouse already");
            $DBLIB->where("projectsSubHires_id", $subHireId);
            $this->save($DBLIB->update("projectsSubHires", $row));
        } else {
            $subHireId = $DBLIB->insert("projectsSubHires", $row + ["projects_id" => $this->id, "users_userid" => $this->userId, "projectsSubHires_added" => date("Y-m-d H:i:s")]);
            $this->save((bool) $subHireId);
        }
        $this->grown[$lineId] = true; // Others may be covered now, or this may still be short
        $this->log("SUB-HIRE", $quantity . "x for line " . $lineId, $subHireId);
        return (int) $subHireId;
    }

    public function removeSubHire(int $subHireId): void
    {
        global $DBLIB;
        $subHire = $this->subHire($subHireId);
        if ($subHire['projectsSubHires_out'] > $subHire['projectsSubHires_back'] or ($subHire['projectsSubHires_back'] > 0 and !$subHire['projectsSubHires_returned'])) {
            throw new BookingException("It is still out or not returned to the supplier yet");
        }
        $DBLIB->where("projectsSubHires_id", $subHireId);
        $this->save($DBLIB->update("projectsSubHires", ["projectsSubHires_deleted" => 1]));
        $this->grown[(int) $subHire['projectsLines_id']] = true;
        $this->log("REMOVE-SUB-HIRE", "line " . $subHire['projectsLines_id'], $subHireId);
    }

    /** A sub-hire of this job */
    private function subHire(int $subHireId): array
    {
        global $DBLIB;
        $DBLIB->where("projectsSubHires_id", $subHireId);
        $DBLIB->where("projects_id", $this->id);
        $DBLIB->where("projectsSubHires_deleted", 0);
        $subHire = $DBLIB->getOne("projectsSubHires");
        if (!$subHire) throw new BookingException("Sub-hire not found. Please reload the page.");
        return $subHire;
    }

    /** @return int The section */
    public function saveSection(?int $sectionId, string $name): int
    {
        global $DBLIB;
        $this->checkSection($sectionId);
        if ($sectionId === null) {
            $sectionId = $DBLIB->insert("projectsSections", ["projects_id" => $this->id, "projectsSections_name" => $name, "projectsSections_rank" => $this->nextRank("projectsSections")]);
            $this->save((bool) $sectionId);
        } else {
            $DBLIB->where("projectsSections_id", $sectionId);
            $this->save($DBLIB->update("projectsSections", ["projectsSections_name" => $name]));
        }
        $this->log("SAVE-SECTION", $name, $sectionId);
        return $sectionId;
    }

    /** Removes a section. What is in it stays on the job */
    public function deleteSection(int $sectionId): void
    {
        global $DBLIB;
        $this->checkSection($sectionId);
        $DBLIB->where("projectsSections_id", $sectionId);
        $this->save($DBLIB->update("projectsLines", ["projectsSections_id" => null]));
        $DBLIB->where("projectsSections_id", $sectionId);
        $this->save($DBLIB->update("projectsSections", ["projectsSections_deleted" => 1]));
        $this->log("DELETE-SECTION", (string) $sectionId, $sectionId);
    }

    /** @param int[] $sectionIds All sections in their new order */
    public function sortSections(array $sectionIds): void
    {
        global $DBLIB;
        foreach (array_values($sectionIds) as $rank => $sectionId) {
            $this->checkSection($sectionId);
            $DBLIB->where("projectsSections_id", $sectionId);
            $this->save($DBLIB->update("projectsSections", ["projectsSections_rank" => $rank]));
        }
    }

    /**
     * Copies another job's material list at today's rates: sections, lines, fixed prices and discounts, but not which units were chosen
     * @param int[]|null $only Only these sections of it (0 for the lines in none). A section of the same name that is
     *   here already and still empty is filled, rather than making a second one
     * @return int How many lines were copied
     */
    public function copyFrom(int $sourceId, ?array $only = null): int
    {
        global $DBLIB;
        $sections = [];
        $DBLIB->where("projects_id", $sourceId);
        $DBLIB->where("projectsSections_deleted", 0);
        $DBLIB->orderBy("projectsSections_rank", "ASC");
        $sourceSections = $DBLIB->get("projectsSections");
        $known = array_map(fn($section) => (int) $section['projectsSections_id'], $sourceSections);
        if ($only !== null and array_diff($only, [0, ...$known])) throw new BookingException("This section isn't on that job any more. Please try again.");
        foreach ($sourceSections as $section) {
            if ($only !== null and !in_array((int) $section['projectsSections_id'], $only)) continue;
            $empty = $only === null ? null : $DBLIB->rawQueryOne("SELECT projectsSections_id FROM projectsSections WHERE projects_id = ? AND projectsSections_deleted = 0 AND projectsSections_name = ?
                AND NOT EXISTS (SELECT 1 FROM projectsLines WHERE projectsLines.projectsSections_id = projectsSections.projectsSections_id AND projectsLines_deleted = 0) ORDER BY projectsSections_rank LIMIT 1", [$this->id, $section['projectsSections_name']]);
            $sections[$section['projectsSections_id']] = $empty ? (int) $empty['projectsSections_id'] : $this->saveSection(null, $section['projectsSections_name']);
        }
        $DBLIB->join("assetTypes", "projectsLines.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
        $DBLIB->where("projects_id", $sourceId);
        $DBLIB->where("projectsLines_deleted", 0);
        $DBLIB->where("(projectsLines_stockInstance IS NULL OR projectsLines_stockInstance IN (" . implode(",", $this->stockInstances) . "))");
        $DBLIB->orderBy("projectsLines_rank", "ASC");
        $DBLIB->orderBy("projectsLines_id", "ASC");
        $lines = $DBLIB->get("projectsLines", null, ["projectsLines.*", "assetTypes_dayRate AS projectsLines_dayRate", "assetTypes_weekRate AS projectsLines_weekRate",
            "projectsLines.projectsLines_dayRate AS bookedDayRate", "projectsLines.projectsLines_weekRate AS bookedWeekRate"]);
        // Units beyond a case's list come with whichever unit is chosen. Contents that cost nothing stay so
        $lines = array_values(array_filter($lines, fn($line) => $line['projectsLines_perCase'] !== 0));
        $lines = array_map(function ($line) {
            if (($line['projectsLines_perCase'] !== null or $line['projectsLines_included']) and $line['bookedDayRate'] === 0 and $line['bookedWeekRate'] === 0) $line = ["projectsLines_dayRate" => 0, "projectsLines_weekRate" => 0] + $line;
            unset($line['bookedDayRate'], $line['bookedWeekRate']);
            return $line;
        }, $lines);
        if ($only !== null) $lines = array_values(array_filter($lines, fn($line) => in_array(isset($sections[$line['projectsSections_id']]) ? (int) $line['projectsSections_id'] : 0, $only)));
        if (array_filter($lines, fn($line) => $line['projectsLines_kind'] !== 'text')) $this->requireDates();
        $rank = $this->nextRank("projectsLines");
        $copies = [];
        foreach ($lines as $line) {
            $values = ["projects_id" => $this->id, "projectsSections_id" => $sections[$line['projectsSections_id']] ?? null, "projectsLines_parent" => null, "projectsLines_added" => date('Y-m-d H:i:s'), "projectsLines_rank" => $rank++,
                "projectsLines_prepared" => 0, "projectsLines_out" => 0, "projectsLines_back" => 0] + $line;
            unset($values['projectsLines_id']);
            $copies[$line['projectsLines_id']] = $DBLIB->insert("projectsLines", $values);
            $this->save((bool) $copies[$line['projectsLines_id']]);
            if ($line['projectsLines_kind'] === 'type') $this->grown[$copies[$line['projectsLines_id']]] = true;
        }
        foreach ($lines as $line) {
            if (!isset($copies[$line['projectsLines_parent']])) continue;
            $DBLIB->where("projectsLines_id", $copies[$line['projectsLines_id']]);
            $this->save($DBLIB->update("projectsLines", ["projectsLines_parent" => $copies[$line['projectsLines_parent']]]));
        }
        // Units aren't copied, so what came with them waits for the ones chosen here
        $DBLIB->join("assetsAssignments", "assetsAssignments.assetsAssignments_id=projectsUnitContents.assetsAssignments_id AND assetsAssignments_deleted=0", "LEFT");
        $DBLIB->where("projectsUnitContents.projects_id", $sourceId);
        foreach ($DBLIB->get("projectsUnitContents", null, ["projectsUnitContents.*", "assetsAssignments.projectsLines_id AS carrierLine"]) as $row) {
            $for = $copies[$row['carrierLine'] ?? $row['projectsUnitContents_for']] ?? null;
            // A case brings its contents itself
            if (array_filter($lines, fn($line) => $line['projectsLines_id'] == $row['projectsLines_id'] and $line['projectsLines_perCase'] !== null)) continue;
            if ($for and isset($copies[$row['projectsLines_id']])) $this->record(null, $copies[$row['projectsLines_id']], (int) $row['projectsUnitContents_quantity'], null, $for);
        }
        $this->log("COPY-LINES", count($lines) . " lines from job " . $sourceId);
        return count($lines);
    }
}
