<?php
declare(strict_types=1);

namespace Reports\Policy;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\BaseEntity;
use App\Policy\BasePolicy;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Table;
use Reports\Model\Entity\Submission;
use Reports\Services\OfficeReach;
use Reports\Services\OversightScope;
use Reports\Services\ReportEligibilityService;

/**
 * One report (design section 11). Readers are the filer, anyone who can file it, whoever holds its owning
 * office (officer or ER), officers above that office at its branch (`OfficeReach`, the rule officer
 * management uses), stewards of its gathering when its form allows them, and holders of "Can View All
 * Submitted Reports" at its branch. Drafts stay with the people who can file them; a catalog draft stays
 * with its filer. Sensitive answers show only to the filer and holders of "Can View Sensitive Report Fields".
 */
class SubmissionPolicy extends BasePolicy
{
    use LocatorAwareTrait;

    private ?OfficeReach $reach = null;

    private ?ReportEligibilityService $eligibility = null;

    private ?OversightScope $oversight = null;

    /**
     * @inheritDoc
     */
    public function canView(KmpIdentityInterface $user, BaseEntity|Table $entity, ...$optionalArgs): bool
    {
        if (!$entity instanceof Submission) {
            return false;
        }
        if ($this->isFiler($user, $entity) || $this->canFileIt($user, $entity)) {
            return true;
        }
        if ($entity->status === Submission::STATUS_DRAFT) {
            return false;
        }

        return $this->reach()->reaches($user, (int)$entity->office_id, (int)$entity->branch_id)
            || $this->oversight()->holds($user, (int)$entity->office_id, (int)$entity->branch_id)
            || $this->oversight()->isStewardReader($user, $entity)
            || $this->canViewAllSubmitted($user, $entity);
    }

    /**
     * Edit answers: a draft or returned report, by someone who can file it.
     */
    public function canFile(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        return $entity instanceof Submission && $entity->isEditable() && $this->canFileIt($user, $entity);
    }

    /**
     * Return a submitted report to its filer: officers above the office at that branch, and for a catalog
     * report also whoever holds the office that received it.
     */
    public function canReturn(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        if (!$entity instanceof Submission || $entity->status !== Submission::STATUS_SUBMITTED) {
            return false;
        }

        return $this->reach()->reaches($user, (int)$entity->office_id, (int)$entity->branch_id)
            || ($entity->isCatalog()
                && $this->oversight()->holds($user, (int)$entity->office_id, (int)$entity->branch_id));
    }

    /**
     * Mark a submitted report reviewed: the same people who can return it.
     */
    public function canMarkReviewed(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        return $this->canReturn($user, $entity);
    }

    /**
     * Read every submitted report at the branches the permission covers.
     */
    public function canViewAllSubmitted(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        return $this->_hasPolicy($user, __FUNCTION__, $entity);
    }

    /**
     * Read sensitive answers: the filer, or the permission at the report's branch.
     */
    public function canViewSensitive(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        if ($entity instanceof Submission && $this->isFiler($user, $entity)) {
            return true;
        }

        return $this->_hasPolicy($user, __FUNCTION__, $entity);
    }

    /**
     * Remove a section or the whole report early, with a reason (`Can Remove Report Data` at the report's
     * branch). Drafts are never removed this way.
     */
    public function canRemoveData(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        if ($entity instanceof Submission && $entity->submitted_at === null) {
            return false;
        }

        return $this->_hasPolicy($user, __FUNCTION__, $entity);
    }

    /**
     * Whether the member submitted the report.
     */
    private function isFiler(KmpIdentityInterface $user, Submission $submission): bool
    {
        return $submission->submitted_by_member_id !== null
            && (int)$submission->submitted_by_member_id === (int)$user->getIdentifier();
    }

    /**
     * Whether the member can file the report's obligation now. Only its filer changes a catalog report.
     */
    private function canFileIt(KmpIdentityInterface $user, Submission $submission): bool
    {
        if ($submission->isCatalog()) {
            return $this->isFiler($user, $submission);
        }
        $obligation = $submission->obligation
            ?? $this->fetchTable('Reports.Obligations')->get($submission->obligation_id, contain: ['Schedules']);

        return $this->eligibility()->capacityFor($user, $obligation) !== null;
    }

    /**
     * Upline reach, created on first use.
     */
    private function reach(): OfficeReach
    {
        return $this->reach ??= new OfficeReach();
    }

    /**
     * Own offices and stewardship, created on first use.
     */
    private function oversight(): OversightScope
    {
        return $this->oversight ??= new OversightScope($this->reach());
    }

    /**
     * Eligibility rules, created on first use.
     */
    private function eligibility(): ReportEligibilityService
    {
        return $this->eligibility ??= new ReportEligibilityService(null, $this->reach());
    }
}
