<?php
declare(strict_types=1);

namespace App\Services;

use Cake\Database\Connection;

/**
 * Stored names that changed when the old report pages became Analytics.
 *
 * Policy class names and permission names live in each kingdom's data. The
 * `RenameReportPagesToAnalytics` migration renames them once; `apply()` repeats
 * that after a logical restore of a backup taken before the rename.
 */
final class AnalyticsRename
{
    /** @var array<string, string> Old policy class => new policy class. */
    public const POLICY_CLASSES = [
        'App\Policy\ReportsControllerPolicy' => 'App\Policy\AnalyticsControllerPolicy',
        'Activities\Policy\ReportsControllerPolicy' => 'Activities\Policy\AnalyticsControllerPolicy',
        'Officers\Policy\ReportsControllerPolicy' => 'Officers\Policy\AnalyticsControllerPolicy',
    ];

    /** @var array<string, string> Old permission name => new permission name. */
    public const PERMISSIONS = [
        'Can View Core Reports' => 'Can View Core Analytics',
        'Can View Activity Reports' => 'Can View Activity Analytics',
        'Can View Officer Reports' => 'Can View Officer Analytics',
    ];

    /**
     * Rename any old names still stored. Safe to run more than once.
     *
     * A permission keeps its old name when a permission with the new name already exists.
     *
     * @return array{analytics_policy_classes_renamed: int, analytics_permissions_renamed: int}
     */
    public static function apply(Connection $connection): array
    {
        $policies = 0;
        foreach (self::POLICY_CLASSES as $old => $new) {
            $policies += $connection->execute(
                'UPDATE permission_policies SET policy_class = ? WHERE policy_class = ?',
                [$new, $old],
            )->rowCount();
        }

        $permissions = 0;
        foreach (self::PERMISSIONS as $old => $new) {
            $permissions += $connection->execute(
                'UPDATE permissions SET name = ? WHERE name = ?'
                . ' AND NOT EXISTS (SELECT 1 FROM permissions taken WHERE taken.name = ?)',
                [$new, $old, $new],
            )->rowCount();
        }

        return [
            'analytics_policy_classes_renamed' => $policies,
            'analytics_permissions_renamed' => $permissions,
        ];
    }
}
