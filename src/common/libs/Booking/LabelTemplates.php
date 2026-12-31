<?php

require_once __DIR__ . '/AssetBarcodes.php';

/** Label templates and what is printed with them. The drawing itself is static-assets/js/labels.js; docs/labels.md has the format */
class LabelTemplates
{
    public const CODES = ["CODE_128", "CODE_39", "CODE_93", "EAN_13", "EAN_8", "UPC_A", "QR_CODE", "MICRO_QR_CODE", "DATA_MATRIX"];
    public const LAYOUTS = ["full" => "Barcode, QR code and text", "qr" => "QR code and text", "tiny" => "Tiny codes", "cable" => "Cable with length colour", "empty" => "Empty"];
    public const DPI = [203, 300, 600];
    private const MOST_ELEMENTS = 40;
    private const MOST_BYTES = 1500000;

    /** Common sizes: [name, width, height] for rolls; sheets have [name, columns, rows, width, height, left, top, gap x, gap y] on A4 */
    public const ROLLS = [
        ["Label printers", [["57 × 32 mm (also Dymo 11354)", 57, 32], ["57 × 19 mm", 57, 19], ["50 × 25 mm", 50, 25], ["50 × 30 mm", 50, 30], ["76 × 51 mm", 76, 51], ["100 × 50 mm", 100, 50], ["102 × 152 mm (4 × 6 in)", 102, 152]]],
        ["Brother QL", [["62 × 29 mm (DK-11209)", 62, 29], ["90 × 29 mm (DK-11201)", 90, 29], ["90 × 38 mm (DK-11208)", 90, 38], ["54 × 17 mm (DK-11204)", 54, 17], ["100 × 62 mm (DK-11202)", 100, 62], ["23 × 23 mm (DK-11221)", 23, 23], ["62 mm roll, 40 mm long", 62, 40], ["29 mm roll, 60 mm long", 60, 29]]],
        ["Brother P-touch", [["24 mm tape, 50 mm long", 50, 24], ["18 mm tape, 45 mm long", 45, 18], ["12 mm tape, 40 mm long", 40, 12]]],
        ["Dymo LabelWriter", [["89 × 36 mm (99012)", 89, 36], ["89 × 28 mm (99010)", 89, 28], ["54 × 25 mm (11352)", 54, 25]]],
    ];
    public const SHEETS = [
        ["2 × 4, 99.1 × 67.7 mm (Avery L7165)", 2, 4, 99.1, 67.7, 4.7, 13, 2.5, 0], ["2 × 7, 99.1 × 38.1 mm (Avery L7163)", 2, 7, 99.1, 38.1, 4.7, 15.1, 2.5, 0],
        ["3 × 7, 63.5 × 38.1 mm (Avery L7160)", 3, 7, 63.5, 38.1, 7.2, 15.1, 2.5, 0], ["5 × 13, 38.1 × 21.2 mm (Avery L7651)", 5, 13, 38.1, 21.2, 4.7, 10.7, 2.5, 0],
    ];

    /** The business's templates. One that never had any gets the starting ones */
    public static function all(int $instanceId): array
    {
        global $DBLIB;
        $rows = fn() => $DBLIB->rawQuery("SELECT labelTemplates_id, labelTemplates_name, labelTemplates_design FROM labelTemplates WHERE instances_id = ? AND labelTemplates_deleted = 0 ORDER BY labelTemplates_id", [$instanceId]);
        $found = $rows();
        if (!$found and !$DBLIB->rawQueryOne("SELECT labelTemplates_id FROM labelTemplates WHERE instances_id = ? LIMIT 1", [$instanceId])) {
            foreach (self::starting() as $name => $design) $DBLIB->insert("labelTemplates", ["instances_id" => $instanceId, "labelTemplates_name" => $name, "labelTemplates_design" => json_encode($design, JSON_UNESCAPED_UNICODE)]);
            $found = $rows();
        }
        return array_map(fn($row) => ["id" => (int) $row['labelTemplates_id'], "name" => $row['labelTemplates_name'], "design" => json_decode($row['labelTemplates_design'], true)], $found);
    }

    public static function one(int $id, int $instanceId): ?array
    {
        foreach (self::all($instanceId) as $template) if ($template['id'] === $id) return $template;
        return null;
    }

    private static function starting(): array
    {
        [$sheet, $cables] = [self::SHEETS[0], self::SHEETS[2]];
        return [
            "Asset label 57 × 32" => self::layout("full", 57, 32),
            "Asset label 32 × 57" => self::layout("full", 32, 57),
            "Tiny codes, 24 on 57 × 32" => self::layout("tiny", 57, 32),
            "A4 sheet, 8 labels" => self::layout("qr", $sheet[3], $sheet[4], $sheet),
            "A4 sheet, 21 cable labels" => self::layout("cable", $cables[3], $cables[4], $cables),
        ];
    }

    /** A new design of this size to start from. With $sheet (an entry of SHEETS) for a sheet of them on A4 */
    public static function layout(string $layout, float $w, float $h, ?array $sheet = null): array
    {
        $n = fn($value) => round($value, 1);
        $element = fn(string $kind, $x, $y, $wide, $tall, array $more = []) => ["kind" => $kind, "x" => $n($x), "y" => $n($y), "w" => $n($wide), "h" => $n($tall), "turn" => 0] + $more;
        $text = fn($x, $y, $wide, $tall, string $text, $size, bool $bold = false, string $align = "center", array $more = []) =>
            $more + $element("text", $x, $y, $wide, $tall, ["text" => $text, "size" => max(4, round($size * 2) / 2), "bold" => $bold, "align" => $align, "colour" => "black"]);
        $code = fn($x, $y, $wide, $tall, string $format, bool $stretch = false) => $element("code", $x, $y, $wide, $tall, ["format" => $format, "content" => "{Code}", "stretch" => $stretch]);
        $page = ["w" => $w, "h" => $h];
        $grid = ["cols" => 1, "rows" => 1, "left" => 0, "top" => 0, "gapX" => 0, "gapY" => 0];
        if ($sheet) {
            $page = ["w" => 210, "h" => 297];
            $grid = ["cols" => $sheet[1], "rows" => $sheet[2], "left" => $sheet[5], "top" => $sheet[6], "gapX" => $sheet[7], "gapY" => $sheet[8]];
        }
        $elements = [];
        if ($layout === "full" and $w >= $h) {
            [$x, $y, $f] = [$w / 57, $h / 32, min($w / 57, $h / 32)];
            $side = min(8 * $x, 8 * $y);
            $elements = [
                $code(2 * $x, 2.5 * $y, 53 * $x, 9 * $y, "CODE_128"),
                $text(2 * $x, 12 * $y, 53 * $x, 4 * $y, "{Asset ID}", 8 * $f), $text(2 * $x, 16.5 * $y, 53 * $x, 6 * $y, "{Asset type}", 10 * $f, true),
                $element("image", 2 * $x, 23 * $y, 6 * $x, 8 * $y, ["source" => "logo", "mono" => true]),
                $text(9 * $x, 26.5 * $y, $w - 11 * $x - $side - 1, 4 * $y, "{Business} | {Storage location}", 8 * $f),
                $code($w - 2 * $x - $side, 31 * $y - $side, $side, $side, "QR_CODE"),
            ];
        } elseif ($layout === "full") {
            [$x, $y, $f] = [$w / 32, $h / 57, min($w / 32, $h / 57)];
            $side = min(6.5 * $x, 6.5 * $y);
            $elements = [
                // On a portrait label the bars are only as wide as it, so they use all of that
                $code(1 * $x, 1 * $y, 30 * $x, 45 * $y, "CODE_128", true),
                $text(8 * $x, 46.5 * $y, 16 * $x, 2.5 * $y, "{Asset ID}", 6 * $f), $text(7.2 * $x, 49 * $y, 17 * $x, 4 * $y, "{Asset type}", 7 * $f, true),
                $element("image", 1 * $x, 47 * $y, 6 * $x, 6 * $y, ["source" => "logo", "mono" => true]),
                $text(1 * $x, 53.5 * $y, 30 * $x, 2.7 * $y, "{Business} | {Storage location}", 6 * $f),
                $code($w - 1 * $x - $side, 46.7 * $y, $side, $side, "QR_CODE"),
            ];
        } elseif ($layout === "qr" and $w >= $h) {
            $m = min(4, $h * .08);
            $side = min($h - 2 * $m, $w * .45);
            $left = $m * 2 + $side;
            $wide = $w - $left - $m;
            $f = min($h / 32, $wide / 27);
            $tall = $h - 2 * $m;
            $elements = [$code($m, ($h - $side) / 2, $side, $side, "QR_CODE"), $text($left, $m, $wide, $tall * .3, "{Asset ID}", 13 * $f, true, "left"),
                $text($left, $m + $tall * .32, $wide, $tall * .4, "{Asset type}", 9 * $f, false, "left"), $text($left, $m + $tall * .75, $wide, $tall * .22, "{Business}", 7 * $f, false, "left")];
        } elseif ($layout === "qr") {
            $m = min(4, $w * .08);
            $side = min($w - 2 * $m, $h * .6);
            $top = $m * 2 + $side;
            $tall = $h - $top - $m;
            $f = $w / 32;
            $elements = [$code(($w - $side) / 2, $m, $side, $side, "QR_CODE"), $text($m, $top, $w - 2 * $m, $tall * .4, "{Asset ID}", 11 * $f, true), $text($m, $top + $tall * .42, $w - 2 * $m, $tall * .55, "{Asset type}", 8 * $f)];
        } elseif ($layout === "tiny") {
            if (!$sheet) {
                $grid['cols'] = max(1, (int) floor($w / 9));
                $grid['rows'] = max(1, (int) floor($h / 8));
                [$w, $h] = [$w / $grid['cols'], $h / $grid['rows']];
            }
            $side = min($w - 2, $h - 3);
            $elements = [$code(($w - $side) / 2, .7, $side, $side, "MICRO_QR_CODE"), $text(.4, $side + .9, $w - .8, $h - $side - 1.3, "{Asset ID}", 4.5)];
        } elseif ($layout === "cable") {
            $strip = min(9, $w * .16);
            $side = min($h - 4, ($w - $strip) * .4);
            $left = $strip + $side + 5;
            $elements = [["fill" => "length"] + $element("box", 0, 0, $strip, $h, ["fill" => "length", "border" => 0]), ["turn" => 90, "colour" => "length"] + $text(0, 0, $strip, $h, "{Length}   {Length}   {Length}", $strip * 1.6, true),
                $code($strip + 3, ($h - $side) / 2, $side, $side, "QR_CODE"), $text($left, 3, $w - $left - 2, $h * .28, "{Asset ID}", 11, true, "left"),
                $text($left, $h * .4, $w - $left - 2, $h * .32, "{Asset type}", 8, false, "left"), $text($left, $h * .76, $w - $left - 2, $h * .16, "{Business}", 7, false, "left")];
        }
        return ["page" => $page, "cell" => ["w" => round($w, 3), "h" => round($h, 3)], "grid" => $grid, "dpi" => $sheet ? 600 : 203, "elements" => $elements];
    }

    /** The design as it may be stored: known keys and sane numbers only. Throws an InvalidArgumentException that says what is wrong */
    public static function clean($design): array
    {
        $fail = fn(string $message) => throw new InvalidArgumentException($message);
        if (!is_array($design)) $fail("This template can't be read");
        $number = function ($value, float $least, float $most, string $name, int $decimals = 2) use ($fail) {
            if (!is_numeric($value) or $value < $least or $value > $most) $fail($name . " has to be between " . $least . " and " . $most);
            return round((float) $value, $decimals);
        };
        $choice = fn($value, array $choices) => in_array($value, $choices, true) ? $value : $choices[0];
        $page = ["w" => $number($design['page']['w'] ?? null, 5, 1000, "The width"), "h" => $number($design['page']['h'] ?? null, 5, 1000, "The height")];
        $grid = ["cols" => (int) $number($design['grid']['cols'] ?? null, 1, 50, "The number of columns", 0), "rows" => (int) $number($design['grid']['rows'] ?? null, 1, 50, "The number of rows", 0)];
        foreach (["left", "top", "gapX", "gapY"] as $key) $grid[$key] = $number($design['grid'][$key] ?? 0, 0, 200, "The margin");
        $cell = ["w" => $number($design['cell']['w'] ?? null, 2, 1000, "The label's width", 3), "h" => $number($design['cell']['h'] ?? null, 2, 1000, "The label's height", 3)];
        if ($grid['left'] + $grid['cols'] * $cell['w'] + ($grid['cols'] - 1) * $grid['gapX'] > $page['w'] + .1 or $grid['top'] + $grid['rows'] * $cell['h'] + ($grid['rows'] - 1) * $grid['gapY'] > $page['h'] + .1) $fail("The labels don't fit on the page");
        $given = $design['elements'] ?? [];
        if (!is_array($given) or count($given) > self::MOST_ELEMENTS) $fail("A label can have up to " . self::MOST_ELEMENTS . " elements");
        $elements = [];
        foreach ($given as $one) {
            if (!is_array($one)) continue;
            $kind = $one['kind'] ?? null;
            if (!in_array($kind, ["code", "text", "image", "box"], true)) $fail("Unknown element");
            $clean = ["kind" => $kind, "x" => $number($one['x'] ?? null, -100, 1000, "A position"), "y" => $number($one['y'] ?? null, -100, 1000, "A position"),
                "w" => $number($one['w'] ?? null, .1, 1000, "A width"), "h" => $number($one['h'] ?? null, .1, 1000, "A height"), "turn" => $choice((int) ($one['turn'] ?? 0), [0, 90, 180, 270])];
            $words = fn($value, int $most) => mb_substr(str_replace("\r", "", preg_replace('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/u', '', is_string($value) ? $value : '') ?? ''), 0, $most);
            if ($kind === "code") $clean += ["format" => $choice($one['format'] ?? null, self::CODES), "content" => $words($one['content'] ?? '', 500) ?: "{Code}", "stretch" => !empty($one['stretch'])];
            elseif ($kind === "text") $clean += ["text" => $words($one['text'] ?? '', 500), "size" => $number($one['size'] ?? null, 3, 300, "The text size", 1), "bold" => !empty($one['bold']),
                "align" => $choice($one['align'] ?? null, ["center", "left", "right"]), "colour" => $choice($one['colour'] ?? null, ["black", "white", "length"])];
            elseif ($kind === "box") $clean += ["fill" => $choice($one['fill'] ?? null, ["none", "black", "white", "length"]), "border" => $number($one['border'] ?? 0, 0, 50, "The line")];
            else {
                $source = $one['source'] ?? null;
                if ($source !== "logo" and !(is_string($source) and strlen($source) < 400000 and preg_match('#^data:image/(png|jpeg);base64,[A-Za-z0-9+/]+=*$#D', $source))) $fail("The image has to be a PNG or JPEG of up to 300 KB");
                $clean += ["source" => $source, "mono" => !empty($one['mono'])];
            }
            $elements[] = $clean;
        }
        $result = ["page" => $page, "cell" => $cell, "grid" => $grid, "dpi" => $choice((int) ($design['dpi'] ?? 203), self::DPI), "elements" => $elements];
        if (strlen(json_encode($result)) > self::MOST_BYTES) $fail("The images on this label are too big");
        return $result;
    }

    /** Why the business can't add images of its own to labels, or null: an image is an upload like any other file */
    public static function noImages(array $instance): ?string
    {
        global $DBLIB, $CONFIG, $bCMS;
        if ($CONFIG['FILES_ENABLED'] !== "Enabled" or $instance['instances_storageEnabled'] != 1) return "File uploads are turned off";
        $limit = (int) ($DBLIB->rawQueryOne("SELECT instances_storageLimit FROM instances WHERE instances_id = ?", [$instance['instances_id']])['instances_storageLimit'] ?? 0);
        return ($limit > 0 and $bCMS->s3StorageUsed($instance['instances_id']) > $limit) ? "Storage limit reached" : null;
    }

    /** Whether a design has an image that none of the business's templates has yet */
    public static function hasNewImage(array $design, int $instanceId): bool
    {
        $sources = fn(array $design) => array_diff(array_column($design['elements'] ?? [], 'source'), ["logo"]);
        $new = $sources($design);
        if ($new) foreach (self::all($instanceId) as $template) $new = array_diff($new, $sources($template['design']));
        return (bool) $new;
    }

    /* ---- What is printed ---- */

    /**
     * The values of these assets, in the order given. $types are the code types on the label: codes says each one's value.
     * With $create, an asset that has no code of a type gets it, so that what is printed can be scanned
     * @return array[] what labels.js calls values, plus id
     */
    public static function values(array $assetIds, array $types, bool $create, array $instance, int $userId): array
    {
        global $DBLIB;
        $instanceId = (int) $instance['instances_id'];
        $assetIds = array_values(array_unique(array_filter(array_map('intval', $assetIds))));
        $types = array_values(array_intersect(self::CODES, $types));
        if (!$assetIds) return [];
        $rows = $DBLIB->rawQuery("SELECT assets.*, assetTypes.assetTypes_name, assetTypes.assetTypes_definableFields, assetTypes.assetTypes_mass, manufacturers.manufacturers_name, assetCategories.assetCategories_name
            FROM assets INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
            LEFT JOIN manufacturers ON " . SharedLists::on("manufacturers", "assetTypes.manufacturers_id", $instanceId) . "
            LEFT JOIN assetCategories ON " . SharedLists::on("assetCategories", "assetTypes.assetCategories_id", $instanceId) . "
            WHERE assets.instances_id = ? AND assets.assets_deleted = 0 AND (assets.assets_endDate IS NULL OR assets.assets_endDate >= CURRENT_TIMESTAMP()) AND assets.assets_id IN (" . implode(",", $assetIds) . ")", [$instanceId]);
        $rows = array_column($rows, null, 'assets_id');
        $stored = [];
        foreach ($rows ? $DBLIB->rawQuery("SELECT assets_id, assetsBarcodes_value, assetsBarcodes_type, assetsBarcodes_main FROM assetsBarcodes WHERE assetsBarcodes_deleted = 0 AND assets_id IN (" . implode(",", array_keys($rows)) . ")
            ORDER BY assetsBarcodes_main DESC, assetsBarcodes_added DESC, assetsBarcodes_id DESC") : [] as $code) $stored[$code['assets_id']][] = $code;
        $locations = array_column($DBLIB->rawQuery("SELECT locations_id, locations_name, locations_subOf FROM locations WHERE instances_id = ? AND locations_deleted = 0", [$instanceId]), null, 'locations_id');

        $all = [];
        foreach ($assetIds as $id) {
            if (!$asset = $rows[$id] ?? null) continue;
            $tag = (string) $asset['assets_tag'];
            $codes = [];
            foreach ($types as $type) $codes[$type] = self::code($asset, $type, $stored[$id] ?? [], $create, $instanceId, $userId);
            $path = [];
            for ($at = $asset['assets_storageLocation']; $at and isset($locations[$at]) and count($path) < 20; $at = $locations[$at]['locations_subOf']) array_unshift($path, $locations[$at]['locations_name']);
            $mass = $asset['assets_mass'] ?: $asset['assetTypes_mass'];
            $values = ["id" => $id, "Code" => $tag !== '' ? $tag : ($stored[$id][0]['assetsBarcodes_value'] ?? ''), "codes" => $codes, "Asset ID" => $tag, "Asset type" => $asset['assetTypes_name'], "Manufacturer" => trim((string) $asset['manufacturers_name']),
                "Category" => $asset['assetCategories_name'], "Storage location" => $path ? end($path) : '', "Storage path" => implode(" › ", $path), "Weight" => (float) $mass ? (float) $mass . " kg" : '', "Business" => $instance['instances_name']];
            for ($i = 1; $i <= 5; $i++) $values["Field " . $i] = (string) ($asset['asset_definableFields_' . $i] ?? '');
            // A cable's length is its field with that name, otherwise its first one
            $at = array_key_first(array_filter(explode(",", (string) $asset['assetTypes_definableFields']), fn($name) => preg_match('/length|länge/iu', $name))) ?? 0;
            if (preg_match('/^(\d+(?:[.,]\d+)?)\s*m?$/', trim((string) ($asset['asset_definableFields_' . ($at + 1)] ?? '')), $length)) $values = self::lengthColour($instance['instances_cableColours'] ?? null, (float) str_replace(",", ".", $length[1])) + ["Length" => $length[1] . " m"] + $values;
            $all[] = $values;
        }
        return $all;
    }

    /**
     * The colours of a cable length: its own, otherwise those of its digits (1 m yellow and 5 m blue make 15 m yellow and
     * blue), otherwise the nearest length's. colours has them all, colour and ink the first
     */
    private static function lengthColour(?string $stored, float $length): array
    {
        $listed = [];
        foreach ((array) json_decode((string) $stored, true) as $key => $item) if (is_numeric($number = str_replace(",", ".", (string) $key)) and is_array($item)) $listed[(string) (float) $number] = $item;
        if (!$listed) return [];
        $digits = str_split((string) $length);
        if (isset($listed[(string) $length])) $chosen = [$listed[(string) $length]];
        elseif (ctype_digit((string) $length) and !array_diff($digits, array_map('strval', array_keys($listed)))) $chosen = array_map(fn($digit) => $listed[$digit], $digits);
        else {
            uksort($listed, fn($a, $b) => abs((float) $a - $length) <=> abs((float) $b - $length));
            $chosen = [reset($listed)];
        }
        $hex = fn($value, string $default) => preg_match('/^#[0-9a-f]{6}$/i', (string) $value) ? $value : $default;
        $colours = array_map(fn($item) => $hex($item['background'] ?? null, "#000000"), $chosen);
        return ["colour" => $colours[0], "ink" => $hex($chosen[0]['text'] ?? null, "#ffffff"), "colours" => $colours];
    }

    /** The asset's code of a type: its main code if it is one, otherwise the one that is its tag, otherwise the newest. Or its tag, as a new one */
    private static function code(array $asset, string $type, array $stored, bool $create, int $instanceId, int $userId): string
    {
        global $DBLIB;
        $tag = (string) $asset['assets_tag'];
        $mine = array_values(array_filter($stored, fn($code) => $code['assetsBarcodes_type'] === $type));
        if ($mine) {
            if ($mine[0]['assetsBarcodes_main']) return $mine[0]['assetsBarcodes_value'];
            foreach ($mine as $code) if ($code['assetsBarcodes_value'] === $tag) return $tag;
            return $mine[0]['assetsBarcodes_value'];
        }
        $free = fn(string $value) => !AssetBarcodes::usedBy($value, $instanceId, (int) $asset['assets_id']);
        $digits = ["EAN_13" => 12, "EAN_8" => 7, "UPC_A" => 11][$type] ?? null;
        if ($digits) $value = (ctype_digit($tag) and strlen($tag) === $digits + 1 and self::checked(substr($tag, 0, $digits)) === $tag) ? $tag : '';
        else $value = $tag;
        while ($value === '' or !$free($value)) $value = $digits ? self::checked(($type === "UPC_A" ? "4" : "2") . str_pad((string) random_int(0, 10 ** ($digits - 1) - 1), $digits - 1, "0", STR_PAD_LEFT)) : (string) random_int(100000, 999999);
        if ($create) {
            $DBLIB->insert("assetsBarcodes", ["assetsBarcodes_value" => $value, "assetsBarcodes_type" => $type, "assets_id" => $asset['assets_id'], "users_userid" => $userId, "assetsBarcodes_added" => date("Y-m-d H:i:s")]);
            AssetBarcodes::fixMain((int) $asset['assets_id']);
        }
        return $value;
    }

    /** Digits with the check digit of EAN and UPC codes */
    private static function checked(string $digits): string
    {
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $i => $digit) $sum += $digit * ($i % 2 ? 1 : 3);
        return $digits . (10 - $sum % 10) % 10;
    }
}
