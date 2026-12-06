<?php
declare(strict_types=1);

namespace Officers\Policy;

use App\KMP\KmpIdentityInterface;
use App\Policy\BasePolicy;

/**
 * Officers Analytics Controller Authorization Policy
 *
 * Provides URL-based authorization control for the Officers AnalyticsController.
 * Implements controller-level access control for officer reporting operations
 * including departmental roster reports and organizational analytics.
 *
 * @see https://github.com/Ansteorra/KMP/blob/main/docs/5.1-officers-plugin.md
 */
class AnalyticsControllerPolicy extends BasePolicy
{
    /**
     * Check if user can access departmental officer roster reports.
     *
     * @param \App\KMP\KmpIdentityInterface $user The authenticated user
     * @param array $urlProps URL properties providing departmental context
     * @return bool
     */
    public function canDepartmentOfficersRoster(
        KmpIdentityInterface $user,
        array $urlProps,
    ): bool {
        $method = __FUNCTION__;

        return $this->_hasPolicyForUrl($user, $method, $urlProps);
    }
}
