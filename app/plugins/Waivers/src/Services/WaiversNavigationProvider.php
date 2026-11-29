<?php
declare(strict_types=1);

namespace Waivers\Services;

use App\KMP\StaticHelpers;

/**
 * Waivers Navigation Provider
 *
 * Provides navigation menu items for the Waivers plugin.
 * Integrates with KMP's NavigationRegistry for dynamic menu generation.
 *
 * @see https://github.com/Ansteorra/KMP/blob/main/docs/5.7-waivers-plugin.md
 */
class WaiversNavigationProvider
{
    /**
     * Get Navigation Items
     *
     * Returns an array of navigation items for the Waivers plugin.
     * This method is called by the NavigationRegistry when building
     * the application menu.
     *
     * Navigation items use the KMP navigation format with:
     * - type: "link" for navigation links
     * - mergePath: Hierarchical path array for menu organization
     * - label: Display text
     * - order: Sort order within the mergePath
     * - url: CakePHP URL array
     * - icon: Canonical KMP icon ID
     * - badgeValue: Optional dynamic badge configuration
     * - activePaths: Optional array of paths that highlight this nav item
     *
     * @param mixed $user The current user identity (null if not logged in)
     * @param array $params Request parameters and context
     * @return array Array of navigation items in KMP format
     */
    public static function getNavigationItems($user, array $params = []): array
    {
        // Check if plugin is enabled
        if (!StaticHelpers::pluginEnabled('Waivers')) {
            return [];
        }

        $items = [];

        // Parent section for Waivers plugin navigation
        $items[] = [
            'type' => 'parent',
            'label' => 'Waivers',
            'icon' => 'file-text',
            'id' => 'navheader_waivers',
            'order' => 600,
        ];

        // Waiver Secretary Dashboard - primary navigation item
        if ($user !== null) {
            $items[] = [
                'type' => 'link',
                'mergePath' => ['Waivers'],
                'label' => 'Waivers Uploaded',
                'order' => 6,
                'url' => [
                    'controller' => 'GatheringWaivers',
                    'action' => 'index',
                    'plugin' => 'Waivers',
                    'model' => 'Waivers.GatheringWaivers',
                ],
                'icon' => 'list',
                'activePaths' => [
                    'waivers/GatheringWaivers/dashboard',
                ],
            ];
            $items[] = [
                'type' => 'link',
                'mergePath' => ['Waivers'],
                'label' => 'Waiver Dashboard',
                'order' => 5,
                'url' => [
                    'controller' => 'GatheringWaivers',
                    'action' => 'dashboard',
                    'plugin' => 'Waivers',
                ],
                'icon' => 'dashboard',
                'activePaths' => [
                    'waivers/GatheringWaivers/dashboard',
                ],
            ];
        }

        // Waiver Types menu item
        $items[] = [
            'type' => 'link',
            'mergePath' => ['Config'],
            'label' => 'Waiver Types',
            'order' => 100,
            'url' => [
                'controller' => 'WaiverTypes',
                'action' => 'index',
                'plugin' => 'Waivers',
                'model' => 'Waivers.WaiverTypes',
            ],
            'icon' => 'file-text',
            'activePaths' => [
                'waivers/WaiverTypes/view/*',
                'waivers/WaiverTypes/edit/*',
            ],
        ];

        // Add "Gatherings Needing Waivers" to Actions Parent if user is logged in
        if ($user !== null) {
            $items[] = [
                'type' => 'link',
                'mergePath' => ['Action Items'],
                'label' => 'Gatherings Needing Waivers',
                'order' => 25, // Order within Actions Parent section
                'url' => [
                    'controller' => 'GatheringWaivers',
                    'action' => 'needingWaivers',
                    'plugin' => 'Waivers',
                    'model' => 'Waivers.GatheringWaivers',
                ],
                'icon' => 'file-check',
                'badgeClass' => 'bg-danger',
                'badgeValue' => [
                    'class' => "Waivers\Model\Table\GatheringWaiversTable",
                    'method' => 'countGatheringsNeedingWaivers',
                    'argument' => $user->getIdentifier(),
                ],
                'activePaths' => [
                    'waivers/GatheringWaivers/needingWaivers',
                ],
            ];
        }

        return $items;
    }
}
