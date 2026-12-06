<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Rename the stored names of the old report pages, which are now Analytics.
 *
 * Grants are stored by policy class name, so `permission_policies` rows follow the
 * renamed `AnalyticsControllerPolicy` classes. The three "View ... Reports"
 * permissions are renamed unless the new name is already taken. Restores of older
 * backups get the same rename from `App\Services\AnalyticsRename`.
 */
class RenameReportPagesToAnalytics extends BaseMigration
{
    private const POLICY_CLASSES = [
        'App\Policy\ReportsControllerPolicy' => 'App\Policy\AnalyticsControllerPolicy',
        'Activities\Policy\ReportsControllerPolicy' => 'Activities\Policy\AnalyticsControllerPolicy',
        'Officers\Policy\ReportsControllerPolicy' => 'Officers\Policy\AnalyticsControllerPolicy',
    ];

    private const PERMISSIONS = [
        'Can View Core Reports' => 'Can View Core Analytics',
        'Can View Activity Reports' => 'Can View Activity Analytics',
        'Can View Officer Reports' => 'Can View Officer Analytics',
    ];

    /** Rename to the Analytics names. */
    public function up(): void
    {
        $this->rename(self::POLICY_CLASSES, self::PERMISSIONS);
    }

    /** Restore the Reports names. */
    public function down(): void
    {
        $this->rename(array_flip(self::POLICY_CLASSES), array_flip(self::PERMISSIONS));
    }

    /**
     * @param array<string, string> $policyClasses From => to.
     * @param array<string, string> $permissions From => to.
     */
    private function rename(array $policyClasses, array $permissions): void
    {
        foreach ($policyClasses as $from => $to) {
            $this->getQueryBuilder('update')
                ->update('permission_policies')
                ->set('policy_class', $to)
                ->where(['policy_class' => $from])
                ->execute();
        }

        foreach ($permissions as $from => $to) {
            $taken = $this->getQueryBuilder('select')
                ->select(['id'])
                ->from('permissions')
                ->where(['name' => $to])
                ->execute()
                ->fetch('assoc');
            if ($taken) {
                continue;
            }
            $this->getQueryBuilder('update')
                ->update('permissions')
                ->set('name', $to)
                ->where(['name' => $from])
                ->execute();
        }
    }
}
