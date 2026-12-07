<?php
declare(strict_types=1);

namespace Reports\Policy;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\BaseEntity;
use App\Policy\BasePolicy;
use Reports\Model\Entity\Obligation;
use Reports\Services\OfficeReach;
use Reports\Services\ReportEligibilityService;

/**
 * An expected report. Filing it follows `ReportEligibilityService` (design section 9).
 */
class ObligationPolicy extends BasePolicy
{
    private ?ReportEligibilityService $eligibility = null;

    private ?OfficeReach $reach = null;

    /**
     * Start or continue the report: anyone who can file it, once it has opened and while it still takes a
     * report. Before its opening time nobody files it, whatever its status says.
     */
    public function canFile(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        return $entity instanceof Obligation
            && $entity->acceptsFiling()
            && $entity->hasOpened()
            && ($this->eligibility ??= new ReportEligibilityService())->capacityFor($user, $entity) !== null;
    }

    /**
     * Excuse a missing report, or undo an excuse: officers above the office at that branch.
     */
    public function canExcuse(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        return $entity instanceof Obligation
            && ($this->reach ??= new OfficeReach())->reaches($user, (int)$entity->office_id, (int)$entity->branch_id);
    }
}
