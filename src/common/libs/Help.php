<?php
/**
 * Which page of the guide (docs/guide in the repository) explains the current page (v2). template.twig links to it at the
 * end of the path line, and buttons link to a page with guide('jobs/material.md'). The guide's address is the
 * LINKS_USERGUIDEURL setting. e2e/authenticated/help-links.spec.ts checks that every page and heading exists.
 */
class Help
{
    /** Script below src => guide page */
    public const PAGES = [
        "index.php" => "dashboard.md",
        "assets.php" => "assets/finding-assets.md",
        "assetTypes.php" => "assets/finding-assets.md#asset-types",
        "asset.php" => "assets/asset-page.md",
        "newAsset.php" => "assets/adding-assets.md",
        "packages.php" => "assets/packages.md",
        "clients.php" => "clients.md",
        "vehicles.php" => "vehicles.md",
        "ledger.php" => "payments.md",
        "manufacturers.php" => "business/asset-settings.md#manufacturers",
        "search.php" => "search.md",
        "user.php" => "account.md",
        "cms/index.php" => "pages.md",
        "cms/list.php" => "pages.md",
        "cms/edit.php" => "pages.md",
        "cms/log.php" => "pages.md",
        "cms/stats.php" => "pages.md",
        "cms/customDashboards.php" => "pages.md#custom-dashboards",
        "inspections/index.php" => "assets/inspections.md",
        "inspections/templates.php" => "assets/inspections.md#setting-up-a-check",
        "inspections/inspect.php" => "assets/inspections.md#inspecting",
        "inspections/record.php" => "assets/inspections.md#records",
        "instances/calendar.php" => "calendar.md",
        "instances/calendarSettings.php" => "business/calendar-display.md",
        "instances/crewRoles.php" => "business/crew-settings.md#crew-roles",
        "instances/externalCrew.php" => "business/crew-settings.md#external-crew",
        "instances/customCategories.php" => "business/asset-settings.md#categories",
        "instances/importAssets.php" => "assets/adding-assets.md#importing-a-list",
        "instances/jobSettings.php" => "business/job-settings.md",
        "instances/join.php" => "getting-started.md#joining-a-business",
        "instances/modules.php" => "business/general.md#modules",
        "instances/navigation.php" => "getting-started.md#setting-up-a-new-business",
        "instances/new.php" => "getting-started.md#setting-up-a-new-business",
        "instances/permissions.php" => "business/roles.md",
        "instances/projectStatuses.php" => "business/job-settings.md#project-statuses",
        "instances/projectTypes.php" => "business/job-settings.md#project-types",
        "instances/public.php" => "business/public-site.md",
        "instances/resourceTypes.php" => "business/job-settings.md#resource-types",
        "instances/settings.php" => "business/general.md",
        "instances/signupCodes.php" => "business/users.md#adding-somebody",
        "instances/stats.php" => "business/general.md#statistics",
        "instances/trustedDomains.php" => "business/users.md#adding-somebody",
        "instances/users.php" => "business/users.md",
        "instances/configuration/asset-status.php" => "business/asset-settings.md#asset-statuses",
        "instances/configuration/asset-tags.php" => "business/asset-settings.md#asset-tags",
        "instances/configuration/invoices.php" => "business/documents.md",
        "instances/configuration/logo.php" => "business/general.md#logo-and-email-header",
        "instances/configuration/pricing.php" => "business/pricing.md",
        "location/index.php" => "locations.md",
        "location/barcode.php" => "locations.md#barcodes-for-shelves",
        "location/warehouse.php" => "locations.md",
        "maintenance/index.php" => "assets/maintenance.md",
        "maintenance/job.php" => "assets/maintenance.md",
        "maintenance/barcode.php" => "assets/barcode-scanner.md",
        "maintenance/barcodeGenerator.php" => "assets/labels.md",
        "maintenance/barcodePrint.php" => "assets/labels.md",
        "maintenance/labelDesigner.php" => "assets/labels.md#designing",
        "project/index.php" => "jobs/jobs.md",
        "project/list.php" => "jobs/jobs.md#the-list-of-jobs",
        "project/new.php" => "jobs/jobs.md#creating-a-job",
        "project/crew/vacancies.php" => "jobs/open-crew-places.md",
        "project/crew/vacancy.php" => "jobs/open-crew-places.md#applying",
        "project/crew/applications.php" => "jobs/open-crew-places.md#advertising",
        "project/crew/vacantCrew.php" => "jobs/open-crew-places.md#advertising",
        "training/index.php" => "training.md",
        "training/module.php" => "training.md",
        "training/crew.php" => "training.md#crew",
        "server/config.php" => "server/settings.md",
        "server/users.php" => "server/users-and-businesses.md#users",
        "server/permissions.php" => "server/users-and-businesses.md#server-roles",
        "server/instances.php" => "server/users-and-businesses.md#businesses",
        "server/backups.php" => "install/backups.md",
        "server/updates.php" => "install/updating.md",
        "server/auditLog.php" => "server/settings.md#audit-log",
        "server/analytics/index.php" => "server/settings.md#analytics",
        "server/analytics/pageViews.php" => "server/settings.md#analytics",
        "server/analytics/tables.php" => "server/settings.md#analytics",
    ];

    /** The server settings' sections (ServerSettings::SECTIONS) */
    public const SECTIONS = [
        "general" => "server/settings.md#general",
        "branding" => "server/settings.md#branding",
        "email" => "server/email.md",
        "files" => "server/files.md",
        "signin" => "server/settings.md#sign-up-and-sessions",
        "providers" => "server/settings.md#sign-in-providers",
        "security" => "server/settings.md#security",
        "privacy" => "server/settings.md#telemetry-and-errors",
    ];

    /** The job page's tabs. Material has its button at the top of the list; Finance's and Crew's are far down the page */
    public const JOB_TABS = [
        "#details-view" => "jobs/jobs.md",
        "#assets-board" => "jobs/dispatch.md",
        "#file-view" => "jobs/documents.md",
        "#payments-view" => "jobs/finance.md",
        "#crew-view" => "jobs/crew.md",
        "#resources-view" => "jobs/resources.md",
        "#log-view" => "jobs/jobs.md#the-tabs",
    ];

    /** Pages with a Help button of their own, which don't get a second one */
    public const OWN_BUTTON = ["assets.php", "newAsset.php", "cms/list.php", "cms/customDashboards.php", "instances/settings.php",
        "instances/users.php", "maintenance/index.php", "maintenance/job.php", "project/new.php", "search.php"];

    public static function url(array $config, string $page = ''): string
    {
        return rtrim((string) ($config['LINKS_USERGUIDEURL'] ?? ''), '/') . '/' . $page;
    }

    /** → {url, tabs: job tab => address, for the job page} or null: no guide page, or the page has its own button */
    public static function current(array $config): ?array
    {
        $src = realpath(__DIR__ . '/../../');
        $script = str_replace('\\', '/', substr((string) realpath($_SERVER['SCRIPT_FILENAME'] ?? ''), strlen($src) + 1));
        if (($config['LINKS_USERGUIDEURL'] ?? '') === '' or !isset(self::PAGES[$script]) or in_array($script, self::OWN_BUTTON)) return null;
        $page = self::PAGES[$script];
        if ($script === 'server/config.php') $page = self::SECTIONS[is_string($_GET['section'] ?? null) ? $_GET['section'] : 'general'] ?? $page;
        return ["url" => self::url($config, $page), "tabs" => $script === 'project/index.php' ? array_map(fn($tab) => self::url($config, $tab), self::JOB_TABS) : null];
    }
}
