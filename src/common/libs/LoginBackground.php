<?php

/**
 * The server's own background for the login pages (config BRANDING_LOGIN_BACKGROUND), shown instead of the moving heads:
 * an uploaded image, kept as a data: URL, or a path on this server. Only read by the login pages, as it can be large.
 */
class LoginBackground
{
    /** Never an SVG: background.php hands the image out from this site's own address */
    const TYPE = '#^data:image/(png|jpeg|webp);base64$#';
    const PATH = '#^/(?!/)[^\s"\'<>\\\\()]*$#';

    private static function value(): string
    {
        global $CONFIGCLASS;
        return trim((string) $CONFIGCLASS->get('BRANDING_LOGIN_BACKGROUND'));
    }

    /** What the settings form accepts */
    public static function valid(string $value): bool
    {
        if (preg_match(self::PATH, $value)) return true;
        $parts = explode(',', $value, 2);
        return count($parts) === 2 and preg_match(self::TYPE, $parts[0]) and $parts[1] !== '' and base64_decode($parts[1], true) !== false;
    }

    /** The image's address, or null for the moving heads */
    public static function url(): ?string
    {
        global $CONFIG;
        $value = self::value();
        if ($value === '') return null;
        if (preg_match(self::PATH, $value)) return $CONFIG['ROOTURL'] . $value;
        if (str_starts_with($value, 'data:')) return $CONFIG['ROOTURL'] . '/login/background.php?v=' . substr(md5($value), 0, 12);
        return null;
    }

    /** @return array{type: string, body: string}|null the uploaded image */
    public static function image(): ?array
    {
        $value = self::value();
        $comma = strpos($value, ',');
        // Taken apart by hand: a pattern over the whole image could run into PCRE's limits
        if (!$comma or !preg_match(self::TYPE, substr($value, 0, $comma), $match)) return null;
        $body = base64_decode(substr($value, $comma + 1), true);
        return $body ? ["type" => "image/" . $match[1], "body" => $body] : null;
    }
}
