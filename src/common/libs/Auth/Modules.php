<?php
/**
 * Modules (v2): parts of AdamRMS a business switches on or off under its settings. A module that is off takes its
 * permissions away from everyone in the business, so its pages and API refuse like for anyone without them, and its
 * parts of other screens hide. Nothing is deleted: switching it back on brings everything back.
 */
class Modules
{
    /** key => [name, description, permission prefixes it owns, on for new businesses] */
    public const MODULES = [
        "crew" => ["Crew and resources", "Crew bookings, crew roles, external crew, resource types, the Resources tab and the Crewmail", ["PROJECTS:PROJECT_CREW:", "PROJECTS:RESOURCES:", "BUSINESS:CREW_ROLES:", "BUSINESS:EXTERNAL_CREW:", "BUSINESS:RESOURCE_TYPES:"], true],
        "crewApplications" => ["Crew applications", "Crew can apply for open places on jobs, and places can be advertised. Switched off, the open places are still listed", [], true],
        "vehicles" => ["Vehicles", "Vans and trucks with transport costs and drivers", ["BUSINESS:VEHICLES:"], true],
        "finance" => ["Finance", "Prices, the Finance tab, payments, invoices and quotes, costs and margins", ["PROJECTS:PROJECT_PAYMENTS:", "PROJECTS:PROJECT_COSTS:", "FINANCE:"], true],
        "scanning" => ["Barcodes and scanning", "Barcodes on assets and locations, the barcode scanner page and scanning on jobs", ["ASSETS:ASSET_BARCODES:", "LOCATIONS:LOCATION_BARCODES"], true],
        "maintenance" => ["Maintenance", "Maintenance jobs, blocking and flagging assets", ["MAINTENANCE_JOBS:"], true],
        "inspections" => ["Inspections", "Inspection templates, the due list and records", ["INSPECTIONS:"], true],
        "training" => ["Training", "Training modules for your users", ["TRAINING:"], false],
        "cmsPages" => ["Pages", "Your own pages for users (a wiki or notice board)", ["CMS:"], false],
    ];

    /** Which modules the business has on. A business that never chose has them all on, as before v2 */
    public static function enabled(array $instance): array
    {
        $stored = json_decode((string) ($instance['instances_modules'] ?? ''), true);
        $modules = [];
        foreach (self::MODULES as $key => $module) $modules[$key] = is_array($stored) && array_key_exists($key, $stored) ? (bool) $stored[$key] : true;
        return $modules;
    }

    /** Whether a business, by its id, has a module on - for code that only knows the id */
    public static function on(int $instanceId, string $key): bool
    {
        global $DBLIB;
        $DBLIB->where("instances_id", $instanceId);
        return self::enabled($DBLIB->getOne("instances", ["instances_modules"]) ?: [])[$key] ?? true;
    }

    /** What a new business starts with */
    public static function forNewBusiness(): string
    {
        return json_encode(array_map(fn($module) => $module[3], self::MODULES));
    }

    /** Whether a permission is usable with these modules */
    public static function permits(string $permission, array $enabled): bool
    {
        foreach (self::MODULES as $key => $module) {
            if ($enabled[$key] ?? true) continue;
            foreach ($module[2] as $prefix) if (str_starts_with($permission, $prefix)) return false;
        }
        return true;
    }

    /** The module a permission belongs to, or null */
    public static function ofPermission(string $permission): ?string
    {
        foreach (self::MODULES as $key => $module) foreach ($module[2] as $prefix) if (str_starts_with($permission, $prefix)) return $key;
        return null;
    }
}
