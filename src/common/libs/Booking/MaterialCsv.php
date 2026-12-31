<?php

require_once __DIR__ . '/JobMaterial.php';
require_once __DIR__ . '/JobMaterialEditor.php';

/** A job's material list as a CSV file, and back. Packages travel as their contents, so quantities and money stay the same */
class MaterialCsv
{
    public const COLUMNS = ["Section", "Kind", "Type", "Type ID", "Asset tags", "Quantity", "Price each", "Discount %", "Comment"];
    private const MAX_ROWS = 1000;

    public static function write(JobMaterial $material, bool $money): string
    {
        $file = fopen("php://temp", "r+");
        fwrite($file, "\xEF\xBB\xBF"); // So Excel reads the umlauts
        $columns = $money ? self::COLUMNS : array_values(array_diff(self::COLUMNS, ["Price each", "Discount %"]));
        fputcsv($file, $columns, ",", '"', "");
        $add = function (array $line, ?string $section, bool $included) use (&$add, $file, $columns) {
            if ($line['projectsLines_perCase'] !== null) return; // Booking the case books its contents
            $isPackage = $line['projectsLines_kind'] === 'package';
            $ownPrice = $isPackage && ($line['projectsLines_dayRate'] !== null || $line['projectsLines_weekRate'] !== null || $line['projectsLines_customPrice'] !== null);
            // A package without a price of its own is only a heading; one with a price is kept as a line of text
            if (!$isPackage or $ownPrice) {
                $price = "";
                if ($isPackage) $price = self::decimal($line['unitPrice']);
                elseif ($line['projectsLines_customPrice'] !== null) $price = self::decimal($line['unitPrice']);
                elseif ($included or ($line['projectsLines_included'] and !$line['projectsLines_dayRate'] and !$line['projectsLines_weekRate'])) $price = "0"; // Its package or case is charged
                $values = [
                    "Section" => $section, "Kind" => $line['projectsLines_kind'] === 'type' ? "type" : "text", "Type" => $line['name'], "Type ID" => $line['assetTypes_id'],
                    "Asset tags" => implode(" ", array_column($line['units'], 'assets_tag')), "Quantity" => $line['quantity'] + 0, "Price each" => $price,
                    "Discount %" => $line['projectsLines_discount'] > 0 ? $line['projectsLines_discount'] + 0 : "", "Comment" => $line['projectsLines_comment'],
                ];
                fputcsv($file, array_map(fn($column) => self::safe((string) $values[$column]), $columns), ",", '"', "");
            }
            foreach ($line['children'] as $child) $add($child, $section, $included || $ownPrice);
        };
        foreach ($material->sections as $section) foreach ($section['lines'] as $line) $add($line, $section['name'], false);
        rewind($file);
        return stream_get_contents($file);
    }

    private static function decimal(Money\Money $amount): string
    {
        return (new Money\Formatter\DecimalMoneyFormatter(new Money\Currencies\ISOCurrencies()))->format($amount);
    }

    /* A spreadsheet would run text that starts like a formula */
    private static function safe(string $value): string
    {
        return preg_match('/^([=+@\t\r]|-(?!\d))/', $value) ? "'" . $value : $value;
    }

    private static function unsafe(string $value): string
    {
        return preg_match("/^'[=+@\\-]/", $value) ? substr($value, 1) : $value;
    }

    /**
     * @param array{text: bool, comment: bool, price: bool, discount: bool} $may What the user may set
     * @return array[] One per row: line (in the file), section, kind, name, assetTypes_id, quantity, price, discount, comment, problem (null if it can be booked)
     * @throws BookingException when the file as a whole can't be read
     */
    public static function read(string $csv, int $instanceId, array $may): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        if (!mb_check_encoding($csv, "UTF-8")) throw new BookingException("This file isn't readable text");
        $heading = strtok($csv, "\n") ?: "";
        $separators = [",", ";", "\t"];
        usort($separators, fn($a, $b) => substr_count($heading, $b) <=> substr_count($heading, $a));
        $file = fopen("php://temp", "r+");
        fwrite($file, $csv);
        rewind($file);
        $known = ["section" => "section", "kind" => "kind", "type" => "name", "name" => "name", "type id" => "id", "quantity" => "quantity", "price each" => "price", "price" => "price", "discount %" => "discount", "discount" => "discount", "comment" => "comment"];
        $columns = [];
        foreach (fgetcsv($file, null, $separators[0], '"', "") ?: [] as $index => $title) {
            $field = $known[mb_strtolower(trim((string) $title))] ?? null;
            if ($field) $columns[$field] = $index;
        }
        if (!isset($columns['quantity']) or !(isset($columns['name']) or isset($columns['id']))) throw new BookingException("The first row must name the columns, with Quantity and Type or Type ID");

        [$byId, $byName] = self::types($instanceId);
        $rows = [];
        for ($number = 2; ($cells = fgetcsv($file, null, $separators[0], '"', "")) !== false; $number++) {
            if (!array_filter($cells, fn($cell) => trim((string) $cell) !== '')) continue;
            if (count($rows) >= self::MAX_ROWS) throw new BookingException("A file can have up to " . self::MAX_ROWS . " rows");
            $get = fn(string $field) => isset($columns[$field]) ? self::unsafe(trim((string) ($cells[$columns[$field]] ?? ''))) : '';
            $row = ["line" => $number, "section" => mb_substr($get('section'), 0, 100) ?: null, "kind" => "type", "name" => $get('name'), "assetTypes_id" => null,
                "quantity" => str_replace(',', '.', $get('quantity')), "price" => null, "discount" => null, "comment" => null, "problem" => null, "ignored" => []];
            foreach (["price", "discount", "comment"] as $field) {
                $value = $get($field);
                if ($value === '') continue;
                if (!$may[$field]) $row['ignored'][] = $field;
                else $row[$field] = $field === "comment" ? mb_substr($value, 0, 500) : str_replace(',', '.', $value);
            }
            $id = (int) $get('id');
            $matches = $byName[mb_strtolower($row['name'])] ?? [];
            if (isset($byId[$id])) $row['assetTypes_id'] = $id;
            elseif (mb_strtolower($get('kind')) === "text") $row['kind'] = "text";
            elseif (count($matches) === 1) $row['assetTypes_id'] = $matches[0];
            else $row['problem'] = count($matches) > 1 ? "Several types have this name: give the type ID" : "No type with this " . ($row['name'] === '' ? "ID" : "name");
            if ($row['assetTypes_id']) $row['name'] = $byId[$row['assetTypes_id']];

            $quantity = $row['quantity'];
            if (!preg_match('/^\d{1,5}(\.\d{1,2})?$/', $quantity) or $quantity <= 0 or $quantity > JobMaterialEditor::MAX_QUANTITY or ($row['kind'] === "type" and floor((float) $quantity) != (float) $quantity)) $row['problem'] ??= "The quantity isn't a number that can be booked";
            if ($row['price'] !== null and !preg_match('/^-?\d{1,9}(\.\d{1,4})?$/', $row['price'])) $row['problem'] ??= "The price isn't a number like 12.50";
            if ($row['discount'] !== null and (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $row['discount']) or $row['discount'] > 100)) $row['problem'] ??= "The discount must be between 0 and 100";
            if ($row['kind'] === "text") {
                if (!$may['text']) $row['problem'] ??= "You can't add free text lines";
                if ($row['name'] === '' or mb_strlen($row['name']) > 200) $row['problem'] ??= "A free text line needs a text of up to 200 characters";
            }
            $rows[] = $row;
        }
        if (!$rows) throw new BookingException("This file has no rows");
        return $rows;
    }

    /** @return array{0: array<int, string>, 1: array<string, int[]>} The business's types: name by id, and ids by every name they go by */
    private static function types(int $instanceId): array
    {
        global $DBLIB;
        $DBLIB->join("manufacturers", SharedLists::on("manufacturers", "assetTypes.manufacturers_id", $instanceId), "LEFT");
        $DBLIB->where("(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)", [$instanceId]);
        $DBLIB->where("assetTypes_deleted", 0);
        $byId = $byName = [];
        foreach ($DBLIB->get("assetTypes", null, ["assetTypes.assetTypes_id", "assetTypes.assetTypes_name", "manufacturers.manufacturers_id", "manufacturers.manufacturers_name"]) as $type) {
            $id = (int) $type['assetTypes_id'];
            $byId[$id] = JobMaterial::typeName($type);
            foreach (array_unique([mb_strtolower($type['assetTypes_name']), mb_strtolower($byId[$id])]) as $name) $byName[$name][] = $id;
        }
        return [$byId, $byName];
    }
}
