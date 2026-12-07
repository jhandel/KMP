<?php
declare(strict_types=1);

namespace Reports\Policy;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\BaseEntity;
use App\Policy\BasePolicy;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Table;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Reports\Services\OfficeReach;
use Reports\Services\OversightScope;
use Reports\Services\ReportEligibilityService;
use Reports\Services\ReportSharing;
use Reports\Services\RetentionService;

/**
 * One report (design section 11). Readers are the filer, anyone who can file it, whoever holds its owning
 * office (officer or ER), officers above that office at its branch (`OfficeReach`, the rule officer
 * management uses), stewards of its gathering when its form allows them, holders of "Can View All
 * Submitted Reports" at its branch, and everyone the report is shared with (`ReportSharing`): members its
 * people chose to tell, and whoever holds an office it was sent to. Drafts stay with the people who can
 * file them; a catalog draft stays with its filer. Sensitive answers show only to holders of "Can View Sensitive Report Fields" and to the
 * filer, as long as nobody else has ever submitted the report: someone who resubmits a report another member
 * filed doesn't get to read that member's sensitive answers. A report whose contents were removed can't be
 * changed, returned or reviewed.
 */
class SubmissionPolicy extends BasePolicy
{
    use LocatorAwareTrait;

    private ?OfficeReach $reach = null;

    private ?ReportEligibilityService $eligibility = null;

    private ?OversightScope $oversight = null;

    private ?ReportSharing $sharing = null;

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
            || $this->sharing()->isToldAbout($user, $entity, $this->oversight())
            || $this->canViewAllSubmitted($user, $entity);
    }

    /**
     * Tell another member about a submitted report, which lets them read it: the filer, anyone who can file
     * it, whoever holds its owning office, and officers above that office. Someone who only reads the report
     * can't pass it on.
     */
    public function canShare(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        if (!$entity instanceof Submission || $entity->status !== Submission::STATUS_SUBMITTED) {
            return false;
        }
        $allowed = $this->isFiler($user, $entity)
            || $this->canFileIt($user, $entity)
            || $this->oversight()->holds($user, (int)$entity->office_id, (int)$entity->branch_id)
            || $this->reach()->reaches($user, (int)$entity->office_id, (int)$entity->branch_id);

        return $allowed && !$this->contentsRemoved($entity);
    }

    /**
     * Edit answers: a draft or returned report, by someone who can file it, while its obligation has opened
     * and still takes a report, and unless its contents were removed.
     */
    public function canFile(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        if (!$entity instanceof Submission || !$entity->isEditable() || !$this->canFileIt($user, $entity)) {
            return false;
        }
        if (!$entity->isCatalog()) {
            $obligation = $this->obligationOf($entity);
            if (!$obligation->acceptsFiling() || !$obligation->hasOpened()) {
                return false;
            }
        }

        return !$this->contentsRemoved($entity);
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
        $allowed = $this->reach()->reaches($user, (int)$entity->office_id, (int)$entity->branch_id)
            || ($entity->isCatalog()
                && $this->oversight()->holds($user, (int)$entity->office_id, (int)$entity->branch_id));

        return $allowed && !$this->contentsRemoved($entity);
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
     * Read sensitive answers: the permission at the report's branch, or the filer when they are the only
     * member who ever submitted the report. After someone else resubmits it, the answers the first filer
     * gave stay hidden from the new filer.
     */
    public function canViewSensitive(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        if ($entity instanceof Submission && $this->isFiler($user, $entity) && $this->isOnlyFiler($user, $entity)) {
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
     * Whether nobody but the member has submitted or resubmitted the report.
     */
    private function isOnlyFiler(KmpIdentityInterface $user, Submission $submission): bool
    {
        return !$this->fetchTable('Reports.SubmissionRevisions')->exists([
            'submission_id' => $submission->id,
            'action IN' => ['submitted', 'resubmitted'],
            'actor_member_id IS NOT' => null,
            'actor_member_id !=' => (int)$user->getIdentifier(),
        ]);
    }

    /**
     * Whether the whole report's contents were removed (retention, or an early removal).
     */
    private function contentsRemoved(Submission $submission): bool
    {
        return $submission->submitted_at !== null
            && (new RetentionService())->removed((int)$submission->id)['whole'];
    }

    /**
     * Whether the member can file the report's obligation now. Only its filer changes a catalog report.
     */
    private function canFileIt(KmpIdentityInterface $user, Submission $submission): bool
    {
        if ($submission->isCatalog()) {
            return $this->isFiler($user, $submission);
        }

        return $this->eligibility()->capacityFor($user, $this->obligationOf($submission)) !== null;
    }

    /**
     * The report's obligation, with its schedule.
     */
    private function obligationOf(Submission $submission): Obligation
    {
        return $submission->obligation
            ?? $this->fetchTable('Reports.Obligations')->get($submission->obligation_id, contain: ['Schedules']);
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
     * Who the report is shared with, created on first use.
     */
    private function sharing(): ReportSharing
    {
        return $this->sharing ??= new ReportSharing();
    }

    /**
     * Eligibility rules, created on first use.
     */
    private function eligibility(): ReportEligibilityService
    {
        return $this->eligibility ??= new ReportEligibilityService(null, $this->reach());
    }
}
