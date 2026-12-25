<?php

/** A client's editable fields (v2): the create and edit APIs take the same ones and check them alike */
class Clients
{
    /** column => [label, longest value the column holds] */
    private const TEXT = [
        "clients_name" => ["Name", 500],
        "clients_address" => ["Address", 500],
        "clients_website" => ["Website", 500],
        "clients_email" => ["Email", 500],
        "clients_phone" => ["Phone", 500],
        "clients_notes" => ["Notes", 16000],
    ];

    /**
     * The request's fields, as formData (name/value pairs, as the form sends them) or as plain parameters.
     */
    public static function input(array $post): array
    {
        if (!isset($post['formData']) or !is_array($post['formData'])) return $post;
        $input = [];
        foreach ($post['formData'] as $item) $input[$item['name']] = $item['value'] ?? '';
        return $input;
    }

    /**
     * The columns to write. Only the fields sent are returned, and nothing else in the request is taken: a client
     * can't be moved to another business, deleted or archived through here.
     *
     * @return array{0: array, 1: ?string} [columns, what is wrong with them]
     */
    public static function read(array $input): array
    {
        $columns = [];
        foreach (self::TEXT as $column => [$label, $max]) {
            if (!array_key_exists($column, $input)) continue;
            if (!is_scalar($input[$column])) return [[], $label . " is not a text"];
            // Browsers send line breaks as two characters, but the field counts them as one
            $value = trim(str_replace("\r\n", "\n", (string) $input[$column]));
            if (mb_strlen($value) > $max) return [[], $label . " can be " . $max . " characters at most"];
            $columns[$column] = $value;
        }
        if (isset($columns['clients_name']) and $columns['clients_name'] === '') return [[], "A client needs a name"];
        if (array_key_exists("clients_supplier", $input)) $columns["clients_supplier"] = $input["clients_supplier"] == "1" ? 1 : 0;
        return [$columns, null];
    }
}
