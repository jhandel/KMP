<?php
declare(strict_types=1);

namespace App\Services;

use App\KMP\TenantContext;
use App\Model\Table\AppSettingsTable;
use Cake\Database\Exception\DatabaseException;
use Cake\Database\Exception\MissingConnectionException;
use Cake\ORM\TableRegistry;
use PDOException;

/**
 * Answers whether a domain module is switched on for the current kingdom.
 *
 * The platform portal owns the answer: an explicit `modules.<name>` boolean in the tenant's
 * platform configuration, which arrives cached on the bound {@see \App\KMP\TenantMetadata}.
 * A kingdom the portal has not decided yet inherits its earlier `Plugin.<Name>.Active` app
 * setting, so adopting this never changes what a kingdom sees. Every module is on by default.
 */
final class ModuleAvailability
{
    public const MODULES = ['Activities', 'Officers', 'Awards', 'Waivers'];

    /**
     * Whether `$name` is one of the domain modules, compared case-insensitively.
     */
    public static function isModule(string $name): bool
    {
        return self::canonicalName($name) !== null;
    }

    /**
     * Whether the module is on for the current kingdom. Anything that is not a module is on.
     */
    public static function enabled(string $name): bool
    {
        $module = self::canonicalName($name);
        if ($module === null) {
            return true;
        }

        $explicit = self::platformDecision($module, TenantContext::tryCurrent()?->tenantConfig ?? []);

        return $explicit ?? self::inheritedSetting($module);
    }

    /**
     * The portal's explicit decision for a module, or null while the kingdom still inherits.
     *
     * @param string $name Module name in any case.
     * @param array<string, mixed> $tenantConfig Platform configuration of one tenant.
     */
    public static function platformDecision(string $name, array $tenantConfig): ?bool
    {
        $module = self::canonicalName($name);
        if ($module === null) {
            return null;
        }
        $modules = $tenantConfig['modules'] ?? null;
        $decision = is_array($modules) ? ($modules[self::configKey($module)] ?? null) : null;

        return is_bool($decision) ? $decision : null;
    }

    /**
     * What the kingdom's own `Plugin.<Name>.Active` app setting says; on when it was never set.
     */
    public static function inheritedSetting(string $name): bool
    {
        $module = self::canonicalName($name);
        if ($module === null) {
            return true;
        }

        try {
            $table = TableRegistry::getTableLocator()->get('AppSettings');
            assert($table instanceof AppSettingsTable);
            $value = $table->getSetting('Plugin.' . $module . '.Active');
        } catch (DatabaseException | MissingConnectionException | PDOException) {
            return true;
        }

        return $value === null || $value === 'yes';
    }

    /**
     * Key used for a module inside the platform `modules` configuration.
     */
    public static function configKey(string $module): string
    {
        return strtolower($module);
    }

    /**
     * Canonical module name for `$name`, or null when it is not a module.
     */
    public static function canonicalName(string $name): ?string
    {
        foreach (self::MODULES as $module) {
            if (strcasecmp($module, $name) === 0) {
                return $module;
            }
        }

        return null;
    }
}
