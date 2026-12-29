<?php
require_once __DIR__ . '/Config/Config.php';

/**
 * The server's settings (v2): which page each setting is on, and the sidebar that lists those pages. Every setting is
 * on exactly one page: the config.php sections, or the page that already has its topic (backups, updates, businesses,
 * analytics).
 */
class ServerSettings
{
    /** page => [the cards on it: title => the settings' keys] */
    private const PAGES = [
        "general" => ["Server address & time" => ["ROOTURL", "TIMEZONE"], "Links" => ["LINKS_USERGUIDEURL", "LINKS_SUPPORTURL", "LINKS_TERMSOFSERVICEURL", "LINKS_SOURCECODEURL", "FOOTER_ANALYTICS"]],
        "branding" => ["Branding" => ["PROJECT_NAME", "BRANDING_TITLE", "BRANDING_ACCENT_COLOUR", "BRANDING_LOGO", "BRANDING_LOGIN_BACKGROUND"]],
        "email" => ["Email" => "Email"],
        "files" => ["File storage" => "File Storage"],
        "signin" => ["Sign-up & sessions" => ["AUTH_SIGNUP_ENABLED", "AUTH_SESSION_LIFETIME_DAYS", "AUTH_SESSION_BIND_IP"]],
        "providers" => ["Sign-in providers" => "Authentication"],
        "security" => ["Security" => ["AUTH_JWTKey", "AUTH_NEXTHASH", "CSP_ENABLED", "CSP_EXTRA_SOURCES"]],
        "privacy" => ["Telemetry" => ["TELEMETRY_MODE", "TELEMETRY_SHOW_URL", "TELEMETRY_NOTES", "TELEMETRY_NANOID"], "Error reporting" => "Error Handling"],
        "backups" => ["Backup settings" => ["BACKUPS_INTERVAL_HOURS", "BACKUPS_KEEP"]],
        "updates" => ["Update settings" => ["UPDATES_REPOSITORY", "UPDATES_WATCHTOWER_URL", "UPDATES_WATCHTOWER_TOKEN"]],
        "businesses" => ["New businesses" => "Businesses"],
        "analytics" => ["Analytics settings" => ["ANALYTICS_ENABLED", "ANALYTICS_RETENTION_DAYS"]],
    ];

    /** config.php's sections: id => title. The other pages of PAGES are pages of their own */
    public const SECTIONS = [
        "general" => "General", "branding" => "Branding", "email" => "Email", "files" => "Files & storage",
        "signin" => "Sign-up & sessions", "providers" => "Sign-in providers", "security" => "Security", "privacy" => "Telemetry & errors",
    ];

    /** Section names and anchors config.php had before, and where their settings are now */
    public const MOVED = [
        "accounts" => "server/config.php?section=signin", "backups" => "server/backups.php", "updates" => "server/updates.php",
        "businesses" => "server/instances.php", "analytics" => "server/analytics/",
    ];

    /** sidebar group => [label, address below the root, icon, permissions (any one), config.php section] */
    private const MENU = [
        "Server" => [
            ["General", "server/config.php?section=general", "fas fa-sliders-h", ["CONFIG:SET"], "general"],
            ["Branding", "server/config.php?section=branding", "fas fa-palette", ["CONFIG:SET"], "branding"],
            ["Email", "server/config.php?section=email", "fas fa-envelope", ["CONFIG:SET"], "email"],
            ["Files & storage", "server/config.php?section=files", "fas fa-folder-open", ["CONFIG:SET"], "files"],
        ],
        "Sign-in & security" => [
            ["Sign-up & sessions", "server/config.php?section=signin", "fas fa-user-clock", ["CONFIG:SET"], "signin"],
            ["Sign-in providers", "server/config.php?section=providers", "fas fa-sign-in-alt", ["CONFIG:SET"], "providers"],
            ["Security", "server/config.php?section=security", "fas fa-shield-alt", ["CONFIG:SET"], "security"],
        ],
        "People" => [
            ["Users", "server/users.php", "fas fa-users", ["USERS:VIEW"], null],
            ["Server roles", "server/permissions.php", "fas fa-unlock-alt", ["PERMISSIONS:VIEW"], null],
            ["Businesses", "server/instances.php", "fas fa-city", ["INSTANCES:VIEW", "CONFIG:SET"], null],
        ],
        "Maintenance" => [
            ["Backups", "server/backups.php", "fas fa-database", ["CONFIG:SET"], null],
            ["Updates", "server/updates.php", "fas fa-arrow-circle-up", ["CONFIG:SET"], null],
        ],
        "Privacy & logs" => [
            ["Telemetry & errors", "server/config.php?section=privacy", "fas fa-user-secret", ["CONFIG:SET"], "privacy"],
            ["Analytics", "server/analytics/", "far fa-chart-bar", ["VIEW-ANALYTICS", "CONFIG:SET"], null],
            ["Audit log", "server/auditLog.php", "fas fa-gavel", ["VIEW-AUDIT-LOG"], null],
        ],
    ];

    /** The settings shown on a page: card title => key => field. A setting no page names lands on General */
    private static function groups(Config $config, string $page, array $errors): array
    {
        $form = $config->formArrayBuild();
        $secretName = '/SECRET|PASSWORD|PRIVATEKEY|APIKEY|JWT|SENTRY|TOKEN|^AWS_S3_KEY$/i';
        $groups = [];
        foreach (self::keys($config, $page) as $title => $keys) {
            foreach ($keys as $key) {
                $field = $form[$key];
                if (!empty($field["form"]["hidden"])) continue;
                $field["key"] = $key;
                $field["secret"] = $field["form"]["type"] == "secret" || preg_match($secretName, $key);
                $groups[$title][$key] = $field;
            }
        }
        return $groups;
    }

    /** card title => the keys on it */
    private static function keys(Config $config, string $page): array
    {
        $cards = [];
        $placed = [];
        foreach (self::PAGES as $id => $definition) {
            foreach ($definition as $title => $keys) {
                // A string names a group of configStructureArray, so settings added to it come along
                if (is_string($keys)) $keys = array_keys(array_filter($config->CONFIG_STRUCTURE, fn($setting) => $setting["form"]["group"] === $keys));
                $placed = array_merge($placed, $keys);
                if ($id === $page) $cards[$title] = array_values(array_filter($keys, fn($key) => isset($config->CONFIG_STRUCTURE[$key])));
            }
        }
        $rest = array_values(array_diff(array_keys($config->CONFIG_STRUCTURE), $placed));
        if ($page === "general" and $rest) $cards["Other"] = $rest;
        return $cards;
    }

    /**
     * A page's settings form, saving it first when it was submitted (which redirects back to the page). Only for
     * users with CONFIG:SET - the caller checks. $action is the page's address below the root, for server/settingsForm.twig
     */
    public static function form(Config $config, string $page, string $rootUrl, string $action): array
    {
        $errors = [];
        if (($_POST['changingConfigUsingConfigFormTwig'] ?? null) === "true") {
            $keys = array_merge([], ...array_values(self::keys($config, $page)));
            $update = $config->formArrayProcess($_POST, $keys);
            if (!is_array($update)) {
                header("Location: " . $rootUrl . "/" . $action);
                exit;
            }
            $errors = $update;
        }
        return ["groups" => self::groups($config, $page, $errors), "errors" => $errors, "action" => $rootUrl . "/" . $action];
    }

    /** → {open: the current page is a server settings page, url: where "Server settings" leads, groups: group => [{label, url, icon, current}]} */
    public static function menu(bID $auth, array $config, string $requestUri): array
    {
        $path = (string) parse_url($requestUri, PHP_URL_PATH);
        parse_str((string) parse_url($requestUri, PHP_URL_QUERY), $query);
        $section = is_string($query['section'] ?? null) && isset(self::SECTIONS[$query['section']]) ? $query['section'] : "general";
        $open = false;
        $url = null;
        $groups = [];
        foreach (self::MENU as $group => $items) {
            foreach ($items as [$label, $page, $icon, $permissions, $pageSection]) {
                $file = strtok($page, "?");
                $current = str_ends_with($file, "/") ? str_contains($path, "/" . $file) : str_ends_with($path, "/" . $file);
                if ($current and $pageSection !== null) $current = $pageSection === $section;
                if (!array_filter($permissions, fn($permission) => $auth->serverPermissionCheck($permission))) continue;
                if ($current) $open = true;
                $url ??= $config['ROOTURL'] . "/" . $page;
                $groups[$group][] = ["label" => $label, "url" => $config['ROOTURL'] . "/" . $page, "icon" => $icon, "current" => $current];
            }
        }
        return ["open" => $open, "url" => $url, "groups" => $groups];
    }
}
