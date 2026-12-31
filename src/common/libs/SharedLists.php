<?php

/**
 * Manufacturers, asset categories and category groups: rows shared by every business on the server
 * (instances_id NULL) merged with each business's own. Copy on write: a business that edits a shared row gets
 * its own copy, and one that deletes it just hides it. Both are one row in sharedOverrides, so a business that
 * changes nothing costs nothing.
 *
 * Every list, picker and lookup of these three tables goes through this class.
 */
class SharedLists
{
    public const TABLES = ["manufacturers" => "manufacturers_id", "assetCategories" => "assetCategories_id", "assetCategoriesGroups" => "assetCategoriesGroups_id"];
    /** Which table points at each list, and with what column */
    private const REFERENCES = ["manufacturers" => "assetTypes", "assetCategories" => "assetTypes", "assetCategoriesGroups" => "assetCategories"];
    private static array $cache = [];

    /** The shared rows the business doesn't see: [shared id => id of its own copy, or null if it deleted it] */
    public static function overrides(string $table, int $instanceId): array
    {
        global $DBLIB;
        if (!isset(self::$cache[$instanceId])) {
            self::$cache[$instanceId] = array_fill_keys(array_keys(self::TABLES), []);
            // Read past the query builder: this is called while a query is being put together, which $DBLIB->rawQuery() would empty
            foreach ($DBLIB->mysqli()->query("SELECT * FROM sharedOverrides WHERE instances_id = " . $instanceId) as $row) {
                self::$cache[$instanceId][$row['sharedOverrides_table']][(int) $row['sharedOverrides_sharedId']] = $row['sharedOverrides_ownId'] === null ? null : (int) $row['sharedOverrides_ownId'];
            }
        }
        return self::$cache[$instanceId][$table];
    }

    /** SQL condition for the rows the business sees: shared ones it hasn't replaced or deleted, and its own */
    public static function visible(string $table, int $instanceId, ?string $alias = null): string
    {
        $alias ??= $table;
        $hidden = array_keys(self::overrides($table, $instanceId));
        $shared = "$alias.instances_id IS NULL" . ($hidden ? " AND $alias." . self::TABLES[$table] . " NOT IN (" . implode(",", $hidden) . ")" : "");
        return "(($shared) OR $alias.instances_id = " . $instanceId . ")";
    }

    /**
     * Join condition from a column holding an id to the row the business sees for it. Its own references point at its
     * copies already; this is for those it doesn't own, such as a shared category in a group it has renamed.
     */
    public static function on(string $table, string $column, int $instanceId): string
    {
        $cases = "";
        foreach (self::overrides($table, $instanceId) as $shared => $own) if ($own !== null) $cases .= " WHEN $shared THEN $own";
        return $table . "." . self::TABLES[$table] . " = " . ($cases ? "CASE $column$cases ELSE $column END" : $column);
    }

    /** For filtering on a column joined with on(): each id, or the business's copy of it */
    public static function current(string $table, int $instanceId, array $ids): array
    {
        $overrides = self::overrides($table, $instanceId);
        return array_map(fn($id) => $overrides[(int) $id] ?? (int) $id, $ids);
    }

    /** For filtering on a stored column: each id, plus the shared row it is a copy of, and its copy */
    public static function expand(string $table, int $instanceId, array $ids): array
    {
        $all = array_map('intval', $ids);
        foreach (self::overrides($table, $instanceId) as $shared => $own) {
            if ($own === null) continue;
            if (in_array($shared, $all)) $all[] = $own;
            elseif (in_array($own, $all)) $all[] = $shared;
        }
        return array_values(array_unique($all));
    }

    /**
     * The row the business means by $id: the row itself, or its copy if $id is a shared row it has replaced
     * (a page opened before the change). Null if it can't see it.
     */
    public static function find(string $table, int $instanceId, $id): ?array
    {
        global $DBLIB;
        if (!is_numeric($id)) return null;
        $id = self::current($table, $instanceId, [$id])[0];
        $DBLIB->where(self::TABLES[$table], $id);
        $DBLIB->where(self::visible($table, $instanceId));
        if ($table !== "manufacturers") $DBLIB->where($table . "_deleted", 0);
        return $DBLIB->getOne($table) ?: null;
    }

    /** Prepares a query on assetCategories for the categories the business sees, each with the group it is in there */
    public static function categories(int $instanceId): void
    {
        global $DBLIB;
        $DBLIB->join("assetCategoriesGroups", self::on("assetCategoriesGroups", "assetCategories.assetCategoriesGroups_id", $instanceId), "LEFT");
        $DBLIB->where(self::visible("assetCategories", $instanceId));
        $DBLIB->where("assetCategories.assetCategories_deleted", 0);
        $DBLIB->where(self::visible("assetCategoriesGroups", $instanceId));
        $DBLIB->where("assetCategoriesGroups.assetCategoriesGroups_deleted", 0);
    }

    /** Whether asset types of the business (or shared ones it has assets of) use a shared row, or its copy of one */
    public static function usedBy(string $table, int $id, int $instanceId): bool
    {
        global $DBLIB;
        $join = "";
        $ids = implode(",", self::expand($table, $instanceId, [$id])); // A shared type keeps pointing at the shared row
        $where = "t." . self::TABLES[$table] . " IN ($ids)";
        if ($table === "assetCategoriesGroups") {
            $join = "JOIN assetCategories c ON c.assetCategories_id = t.assetCategories_id";
            $where = "c.assetCategoriesGroups_id IN ($ids) AND c.assetCategories_deleted = 0 AND " . self::visible("assetCategories", $instanceId, "c");
        }
        return (bool) $DBLIB->rawQueryValue("SELECT EXISTS (SELECT 1 FROM assetTypes t $join WHERE $where AND t.assetTypes_deleted = 0
            AND (t.instances_id = ? OR (t.instances_id IS NULL AND EXISTS (SELECT 1 FROM assets a WHERE a.assetTypes_id = t.assetTypes_id AND a.instances_id = ? AND a.assets_deleted = 0)))) LIMIT 1", [$instanceId, $instanceId]);
    }

    /**
     * A business changes a shared row: it gets a copy with the changes, and everything of its own that pointed at
     * the shared row points at the copy. Returns the copy's id, or the shared row's if nothing changed.
     */
    public static function copy(string $table, array $row, array $changes, int $instanceId): int
    {
        global $DBLIB;
        $idColumn = self::TABLES[$table];
        $sharedId = (int) $row[$idColumn];
        // A category is shown (and copied) in the business's copy of its group, if it has one
        if ($table === "assetCategories") $row['assetCategoriesGroups_id'] = self::current("assetCategoriesGroups", $instanceId, [$row['assetCategoriesGroups_id']])[0];
        $changed = array_filter($changes, fn($value, $column) => (string) $value !== (string) $row[$column], ARRAY_FILTER_USE_BOTH);
        if (!$changed) return $sharedId;

        $DBLIB->startTransaction();
        $copy = array_merge($row, $changed, ["instances_id" => $instanceId]);
        unset($copy[$idColumn]);
        $copyId = $DBLIB->insert($table, $copy);
        // The primary key stops a second copy of the same row
        if (!$copyId or !self::record($table, $instanceId, $sharedId, (int) $copyId) or !self::repoint($table, $instanceId, $sharedId, (int) $copyId)) self::fail();
        $DBLIB->commit();
        return (int) $copyId;
    }

    /** A business deletes a shared row: it stays for everyone else */
    public static function hide(string $table, int $sharedId, int $instanceId): bool
    {
        return self::record($table, $instanceId, $sharedId, null);
    }

    /** The shared row a business's row is a copy of, or null */
    public static function originalOf(string $table, int $instanceId, int $ownId): ?int
    {
        $shared = array_search($ownId, self::overrides($table, $instanceId), true);
        return $shared === false ? null : $shared;
    }

    /**
     * Called before a business's manufacturer is deleted: if it was a copy, the shared row stays hidden, and asset
     * types the business has deleted go back to it (deleting a manufacturer would take them with it).
     */
    public static function beforeDelete(string $table, int $instanceId, int $ownId): void
    {
        global $DBLIB;
        $sharedId = self::originalOf($table, $instanceId, $ownId);
        if ($sharedId === null) return;
        $DBLIB->where("instances_id", $instanceId);
        $DBLIB->where(self::TABLES[$table], $ownId);
        $DBLIB->where("assetTypes_deleted", 1);
        $DBLIB->update(self::REFERENCES[$table], [self::TABLES[$table] => $sharedId]);
        self::record($table, $instanceId, $sharedId, null);
    }

    /** A shared row is gone for good: the businesses' copies of it become ordinary rows of their own */
    public static function forget(string $table, int $sharedId): void
    {
        global $DBLIB;
        $DBLIB->where("sharedOverrides_table", $table);
        $DBLIB->where("sharedOverrides_sharedId", $sharedId);
        $DBLIB->delete("sharedOverrides");
        self::$cache = [];
    }

    private static function record(string $table, int $instanceId, int $sharedId, ?int $ownId): bool
    {
        global $DBLIB;
        $sql = "INSERT INTO sharedOverrides (instances_id, sharedOverrides_table, sharedOverrides_sharedId, sharedOverrides_ownId) VALUES (?, ?, ?, ?)";
        // Only a copy that is being deleted changes an existing record
        if ($ownId === null) $sql .= " ON DUPLICATE KEY UPDATE sharedOverrides_ownId = NULL";
        $DBLIB->rawQuery($sql, [$instanceId, $table, $sharedId, $ownId]);
        unset(self::$cache[$instanceId]);
        return $DBLIB->getLastErrno() === 0;
    }

    private static function repoint(string $table, int $instanceId, int $from, int $to): bool
    {
        global $DBLIB;
        $DBLIB->where("instances_id", $instanceId);
        $DBLIB->where(self::TABLES[$table], $from);
        return (bool) $DBLIB->update(self::REFERENCES[$table], [self::TABLES[$table] => $to]);
    }

    private static function fail(): void
    {
        global $DBLIB;
        $DBLIB->rollback();
        self::$cache = [];
        finish(false, ["code" => "SAVE-FAIL", "message" => "Could not save the change. Reload the page and try again."]);
    }
}
