<?php
declare(strict_types=1);

namespace App\Services\Platform;

use Cake\Core\Plugin;
use Cake\Database\Connection;

/**
 * The one ordering of tenant migration streams, shared by every runner.
 *
 * Module streams are frozen: Activities, Officers, Awards, and Waivers keep the migrations they
 * have and receive no new ones. New tenant migrations go in `config/Migrations` only, so a core
 * migration written after the cutoff may depend on module tables.
 *
 * That needs a staged order on a database that is still below the cutoff (a new tenant, a test
 * database, or a restore of an old backup): core up to the cutoff, then the plugin streams, then
 * the rest of core. A database at or past the cutoff runs the plugin streams and then core.
 *
 * The staged step uses `migrate --target`, which ROLLS BACK when the database is already past
 * the target. {@see self::steps()} therefore only issues a target while the applied core
 * version is strictly below the cutoff, and nothing else in the application may pass one.
 */
final class TenantMigrationPlan
{
    /**
     * Last core migration written while module streams still received migrations.
     */
    public const CORE_CUTOFF = '20261116010200';

    /**
     * Frozen head of each module stream. A newer file in one of these folders is a mistake.
     */
    public const FROZEN_MODULE_HEADS = [
        'Activities' => '20260721120600',
        'Officers' => '20261116010000',
        'Awards' => '20261116010000',
        'Waivers' => '20261110010000',
    ];

    /**
     * Plugin streams in dependency order. Queue is an embedded upstream plugin and stays live.
     */
    private const ORDERED_STREAMS = ['Queue', 'Activities', 'Officers', 'Awards', 'Waivers'];

    private const CORE_HISTORY_TABLE = 'phinxlog';

    /**
     * Ordered migrate steps for a database.
     *
     * Each step is a `migrate` run: `plugin` null means core, `target` null means "to latest".
     *
     * @param string|null $appliedCoreVersion Highest applied core version, or null for none.
     * @param list<string> $pluginsWithMigrations Loaded plugins that ship migrations.
     * @return list<array{plugin: string|null, target: string|null}>
     */
    public static function steps(?string $appliedCoreVersion, array $pluginsWithMigrations): array
    {
        $steps = [];
        if (self::isBelowCutoff($appliedCoreVersion)) {
            $steps[] = ['plugin' => null, 'target' => self::CORE_CUTOFF];
        }
        foreach (self::orderedPlugins($pluginsWithMigrations) as $plugin) {
            $steps[] = ['plugin' => $plugin, 'target' => null];
        }
        $steps[] = ['plugin' => null, 'target' => null];

        return $steps;
    }

    /**
     * Ordered migrate steps for the database behind a connection.
     *
     * @param \Cake\Database\Connection $connection Tenant or test connection.
     * @param list<string> $pluginsWithMigrations Loaded plugins that ship migrations.
     * @return list<array{plugin: string|null, target: string|null}>
     */
    public static function forConnection(Connection $connection, array $pluginsWithMigrations): array
    {
        return self::steps(self::appliedCoreVersion($connection), $pluginsWithMigrations);
    }

    /**
     * Highest applied core migration version, or null when no core migration has run.
     */
    public static function appliedCoreVersion(Connection $connection): ?string
    {
        if (!in_array(self::CORE_HISTORY_TABLE, $connection->getSchemaCollection()->listTables(), true)) {
            return null;
        }
        $version = $connection->execute(
            'SELECT MAX(version) FROM ' . $connection->getDriver()->quoteIdentifier(self::CORE_HISTORY_TABLE),
        )->fetchColumn(0);

        return $version === null || $version === false ? null : (string)$version;
    }

    /**
     * Loaded plugins that ship tenant migrations, in load order.
     *
     * @return list<string>
     */
    public static function loadedPluginsWithMigrations(): array
    {
        $plugins = [];
        foreach (Plugin::getCollection() as $name => $plugin) {
            $path = $plugin->getPath() . 'config' . DS . 'Migrations';
            if (is_dir($path) && glob($path . DS . '*.php') !== []) {
                $plugins[] = (string)$name;
            }
        }

        return $plugins;
    }

    /**
     * Whether a targeted migrate to the cutoff would move the database forward.
     */
    public static function isBelowCutoff(?string $appliedCoreVersion): bool
    {
        return $appliedCoreVersion === null || strcmp($appliedCoreVersion, self::CORE_CUTOFF) < 0;
    }

    /**
     * Known streams first in dependency order, then any other plugin in the order given.
     *
     * @param list<string> $pluginsWithMigrations Loaded plugins that ship migrations.
     * @return list<string>
     */
    private static function orderedPlugins(array $pluginsWithMigrations): array
    {
        $known = array_values(array_intersect(self::ORDERED_STREAMS, $pluginsWithMigrations));
        $others = array_values(array_diff($pluginsWithMigrations, self::ORDERED_STREAMS));

        return array_merge($known, $others);
    }
}
