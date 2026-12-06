<?php
declare(strict_types=1);

namespace Reports\Services;

use App\Model\Entity\Member;

/**
 * Navigation for the Reports module. Links are hidden per user by the navigation
 * authorization check, and for the whole kingdom while the module is off.
 */
class ReportsNavigationProvider
{
    /**
     * @param \App\Model\Entity\Member $user Current member.
     * @param array<string, mixed> $params Unused.
     * @return array<int, array<string, mixed>>
     */
    public static function getNavigationItems(Member $user, array $params = []): array
    {
        return [
            [
                'type' => 'link',
                'mergePath' => ['Config'],
                'label' => 'Report Forms',
                'order' => 45,
                'url' => [
                    'plugin' => 'Reports',
                    'controller' => 'Forms',
                    'action' => 'index',
                    'model' => 'Reports.Forms',
                ],
                'icon' => 'clipboard-list',
                'activePaths' => [
                    'reports/Forms/view/*',
                    'reports/Forms/designer/*',
                    'reports/Forms/add',
                    'reports/Schedules/*',
                ],
            ],
            [
                'type' => 'link',
                'mergePath' => ['Action Items'],
                'label' => 'My Reports',
                'order' => 20,
                'url' => [
                    'plugin' => 'Reports',
                    'controller' => 'Submissions',
                    'action' => 'mine',
                ],
                'icon' => 'clipboard-list',
                'activePaths' => [
                    'reports/Submissions/mine',
                    'reports/Submissions/file/*',
                    'reports/Submissions/view/*',
                ],
            ],
            [
                'type' => 'link',
                'mergePath' => ['Action Items'],
                'label' => 'File a Report',
                'order' => 21,
                'url' => [
                    'plugin' => 'Reports',
                    'controller' => 'Submissions',
                    'action' => 'catalog',
                ],
                'icon' => 'clipboard-plus',
                'activePaths' => [
                    'reports/Submissions/catalog',
                    'reports/Submissions/start/*',
                    'reports/Submissions/fill/*',
                ],
            ],
            [
                'type' => 'link',
                'mergePath' => ['Analytics'],
                'label' => 'Report Compliance',
                'order' => 30,
                'url' => [
                    'plugin' => 'Reports',
                    'controller' => 'Obligations',
                    'action' => 'index',
                ],
                'icon' => 'clipboard-list',
                'activePaths' => [
                    'reports/Obligations/*',
                    'reports/Submissions/index',
                ],
            ],
        ];
    }
}
