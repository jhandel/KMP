<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\Services\AnalyticsRename;
use App\Test\TestCase\BaseTestCase;
use Cake\Datasource\ConnectionManager;

/**
 * Restores of backups taken before the Analytics rename.
 */
class AnalyticsRenameTest extends BaseTestCase
{
    public function testRenamesOldPolicyClassesAndPermissionsOnce(): void
    {
        $connection = ConnectionManager::get('test');
        $connection->execute(
            'UPDATE permission_policies SET policy_class = ? WHERE policy_class = ?',
            ['App\Policy\ReportsControllerPolicy', 'App\Policy\AnalyticsControllerPolicy'],
        );
        $connection->execute(
            'UPDATE permissions SET name = ? WHERE name = ?',
            ['Can View Core Reports', 'Can View Core Analytics'],
        );

        $first = AnalyticsRename::apply($connection);
        $second = AnalyticsRename::apply($connection);

        $this->assertGreaterThan(0, $first['analytics_policy_classes_renamed']);
        $this->assertSame(1, $first['analytics_permissions_renamed']);
        $this->assertSame(
            ['analytics_policy_classes_renamed' => 0, 'analytics_permissions_renamed' => 0],
            $second,
        );
        $this->assertSame(0, $this->countWhere('permission_policies', 'policy_class', 'App\Policy\ReportsControllerPolicy'));
        $this->assertSame(1, $this->countWhere('permissions', 'name', 'Can View Core Analytics'));
    }

    public function testKeepsOldPermissionNameWhenNewNameIsTaken(): void
    {
        $connection = ConnectionManager::get('test');
        $connection->execute(
            'UPDATE permissions SET name = ? WHERE name = ?',
            ['Can View Core Reports', 'Can View Core Analytics'],
        );
        $connection->execute(
            'UPDATE permissions SET name = ? WHERE name = ?',
            ['Can View Core Analytics', 'Can View Activity Analytics'],
        );

        $stats = AnalyticsRename::apply($connection);

        $this->assertSame(0, $stats['analytics_permissions_renamed']);
        $this->assertSame(1, $this->countWhere('permissions', 'name', 'Can View Core Reports'));
    }

    public function testCurrentDataUsesAnalyticsNames(): void
    {
        foreach (AnalyticsRename::POLICY_CLASSES as $old => $new) {
            $this->assertSame(0, $this->countWhere('permission_policies', 'policy_class', $old), $old);
            $this->assertTrue(class_exists($new), $new);
        }
        foreach (AnalyticsRename::PERMISSIONS as $old => $new) {
            $this->assertSame(0, $this->countWhere('permissions', 'name', $old), $old);
            $this->assertSame(1, $this->countWhere('permissions', 'name', $new), $new);
        }
    }

    private function countWhere(string $table, string $column, string $value): int
    {
        $row = ConnectionManager::get('test')
            ->execute("SELECT COUNT(*) AS n FROM {$table} WHERE {$column} = ?", [$value])
            ->fetch('assoc');

        return (int)$row['n'];
    }
}
