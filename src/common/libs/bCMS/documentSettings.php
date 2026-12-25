<?php
require_once __DIR__ . '/../Booking/Crewmail.php';

/**
 * What a business's documents say and look like, beyond their texts (fork): instances_documentSettings, and the
 * reading of the document settings page's form, which saving and the live preview share.
 */
class DocumentSettings
{
    /** The one-line details: key => max length */
    public const DETAILS = ["vatId" => 40, "taxNumber" => 40, "managingDirector" => 200, "register" => 100, "bankHolder" => 100, "bankName" => 100, "iban" => 42, "bic" => 11];
    public const SMALL_BUSINESS_NOTE = "Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.";

    /** Every setting, empty where not set */
    public static function read(array $instance): array
    {
        $stored = json_decode((string) ($instance['instances_documentSettings'] ?? ''), true);
        if (!is_array($stored)) $stored = [];
        $settings = [];
        foreach (self::DETAILS as $key => $length) $settings[$key] = is_string($stored[$key] ?? null) ? $stored[$key] : '';
        $settings['taxNote'] = is_string($stored['taxNote'] ?? null) ? $stored['taxNote'] : '';
        $settings['accent'] = is_string($stored['accent'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $stored['accent']) ? $stored['accent'] : null;
        foreach (["paymentDays", "quoteDays"] as $key) $settings[$key] = is_int($stored[$key] ?? null) ? $stored[$key] : null;
        $settings['invoiceNumber'] = !empty($stored['invoiceNumber']);
        return $settings;
    }

    /** The stored JSON with the given settings changed; those not given stay */
    public static function encode(array $instance, array $submitted): ?string
    {
        $settings = self::read($instance);
        foreach (self::DETAILS as $key => $length) {
            if (!array_key_exists($key, $submitted)) continue;
            $value = bCMS::cleanDocumentText(self::string($submitted[$key]), false, 1000);
            if (mb_strlen($value) > $length) throw new InvalidArgumentException("A detail is too long");
            $settings[$key] = $value;
        }
        if (array_key_exists('taxNote', $submitted)) $settings['taxNote'] = bCMS::cleanDocumentText(self::string($submitted['taxNote']), true, 1000);
        if (array_key_exists('accent', $submitted)) {
            $accent = self::string($submitted['accent']);
            if ($accent !== '' and !preg_match('/^#[0-9a-fA-F]{6}$/', $accent)) throw new InvalidArgumentException("Choose a colour like #18E7D3");
            $settings['accent'] = $accent === '' ? null : strtoupper($accent);
        }
        foreach (["paymentDays" => "Days to pay", "quoteDays" => "Days a quote is valid"] as $key => $label) {
            if (!array_key_exists($key, $submitted)) continue;
            $value = trim(self::string($submitted[$key]));
            if ($value !== '' and (!ctype_digit($value) or (int) $value > 365)) throw new InvalidArgumentException($label . " must be a number from 0 to 365");
            $settings[$key] = $value === '' ? null : (int) $value;
        }
        if (array_key_exists('invoiceNumber', $submitted)) $settings['invoiceNumber'] = in_array($submitted['invoiceNumber'], ['1', 1, true, 'true'], true);
        $settings = array_filter($settings, fn($value) => $value !== null and $value !== '' and $value !== false);
        return $settings ? json_encode($settings, JSON_UNESCAPED_UNICODE) : null;
    }

    private static function string($value): string
    {
        if ($value === null) return '';
        if (!is_scalar($value)) throw new InvalidArgumentException("Invalid value");
        return (string) $value;
    }

    /**
     * instances_documentTexts with the submitted {type: {field: text}} taken in. Types not sent keep what they had, and
     * with $merge so do a sent type's fields that are not sent
     */
    public static function texts(array $instance, $submitted, bool $merge = false): ?string
    {
        global $bCMS;
        if (!is_array($submitted)) throw new InvalidArgumentException("Invalid document texts");
        foreach ($submitted as $type => $fields) {
            if (!array_key_exists($type, bCMS::PROJECT_DOCUMENT_TYPES) or !is_array($fields)) throw new InvalidArgumentException("Unknown document type");
            foreach ($fields as $field => $value) {
                if (!array_key_exists($field, bCMS::PROJECT_DOCUMENT_TEXTS) or !(is_string($value) or $value === null)) throw new InvalidArgumentException("Unknown document text");
                if (is_string($value) and mb_strlen(trim($value)) > bCMS::PROJECT_DOCUMENT_TEXTS[$field][4]) throw new InvalidArgumentException(bCMS::PROJECT_DOCUMENT_TYPES[$type] . ": " . bCMS::PROJECT_DOCUMENT_TEXTS[$field][1] . " can be up to " . bCMS::PROJECT_DOCUMENT_TEXTS[$field][4] . " characters");
            }
        }
        $current = $bCMS->projectDocumentTexts($instance, true);
        foreach ($submitted as $type => $fields) $current[$type] = $merge ? $fields + ($current[$type] ?? []) : $fields;
        $texts = array_filter($bCMS->projectDocumentTexts(["instances_documentTexts" => json_encode($current)], true));
        return $texts ? json_encode($texts) : null;
    }

    /** A stored footer (may hold HTML from before, and entities from the purifier) as the plain text it prints as */
    public static function plainTerms(?string $stored): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", (string) $stored);
        $text = strip_tags(str_replace(["</p>", "<br/>", "<br />", "<br>"], "\n", $text));
        return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5));
    }

    /**
     * The columns of the instance that the document settings form changes. Only what is in $post changes.
     * @return array column => new value
     * @throws InvalidArgumentException|BookingException when something is wrong
     */
    public static function fromForm(array $instance, array $post): array
    {
        global $bCMS;
        $changes = [];
        if (isset($post['business']) and is_array($post['business'])) {
            foreach (["name" => 200, "address" => 1000, "email" => 200, "phone" => 100, "website" => 200] as $key => $length) {
                if (!array_key_exists($key, $post['business'])) continue;
                $column = "instances_" . $key;
                $value = bCMS::cleanDocumentText(self::string($post['business'][$key]), $key === "address", 2000);
                if ($value === trim(str_replace("\r", "", (string) $instance[$column]))) continue; // Unchanged, so not checked either
                if (mb_strlen($value) > $length) throw new InvalidArgumentException("The business " . $key . " is too long");
                if ($key === "name" and $value === '') throw new InvalidArgumentException("The business needs a name");
                if ($key === "email" and $value !== '' and !filter_var($value, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException("That is not an email address");
                $changes[$column] = $value === '' ? null : $value;
            }
        }
        if (isset($post['details']) and is_array($post['details'])) $changes['instances_documentSettings'] = self::encode($instance, $post['details']);
        foreach (["invoice" => "instances_termsAndPayment", "quote" => "instances_quoteTerms"] as $type => $column) {
            if (!isset($post['terms'][$type])) continue;
            $value = bCMS::cleanDocumentText(self::string($post['terms'][$type]), true, 10000);
            if ($value === self::plainTerms($instance[$column])) continue;
            $changes[$column] = $value === '' ? null : $bCMS->cleanString($value);
        }
        if (isset($post['texts'])) $changes['instances_documentTexts'] = self::texts($instance, json_decode(self::string($post['texts']), true), true);
        if (isset($post['defaults'])) {
            $submitted = json_decode(self::string($post['defaults']), true);
            if (!is_array($submitted)) throw new InvalidArgumentException("Invalid document defaults");
            $current = $bCMS->projectDocumentDefaults($instance);
            foreach ($submitted as $type => $options) if (isset($current[$type]) and is_array($options)) $current[$type] = $options + $current[$type];
            $changes['instances_documentDefaults'] = json_encode($bCMS->projectDocumentDefaults(["instances_documentDefaults" => json_encode($current)]));
        }
        if (isset($post['crewmail']) and is_array($post['crewmail'])) {
            $settings = Crewmail::settings($instance);
            $logo = array_key_exists('logo', $post['crewmail']) ? self::string($post['crewmail']['logo']) : (string) $settings['logo'];
            $texts = $post['crewmail']['texts'] ?? [];
            if (!is_array($texts)) throw new InvalidArgumentException("Invalid texts");
            $changes['instances_crewmailSettings'] = Crewmail::encodeSettings((int) $instance['instances_id'], $texts, $logo === '' ? null : (int) $logo);
        }
        return $changes;
    }

    /** The accent colour, darkened until it can be read as text on white paper */
    public static function ink(string $accent): string
    {
        [$r, $g, $b] = array_map('hexdec', str_split(substr($accent, 1), 2));
        $luminance = function ($r, $g, $b) {
            [$r, $g, $b] = array_map(fn($c) => $c / 255 <= 0.03928 ? $c / 255 / 12.92 : (($c / 255 + 0.055) / 1.055) ** 2.4, [$r, $g, $b]);
            return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
        };
        while (1.05 / ($luminance($r, $g, $b) + 0.05) < 4.5) [$r, $g, $b] = [(int) ($r * 0.9), (int) ($g * 0.9), (int) ($b * 0.9)];
        return sprintf("#%02X%02X%02X", $r, $g, $b);
    }
}
