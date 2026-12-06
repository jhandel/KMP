<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;

/**
 * A report: its answers, plus references and saved values for its data blocks.
 *
 * @property int $id
 * @property int $form_id
 * @property int $form_version_id
 * @property int|null $obligation_id
 * @property int|null $parent_submission_id
 * @property int|null $gathering_id The gathering a catalog report is about.
 * @property int|null $anchor_branch_id The branch a catalog report is about; null for scheduled reports.
 * @property int|null $office_id Null only while a catalog draft waits for the answer that routes it.
 * @property int|null $branch_id Null only while a catalog draft waits for the answer that routes it.
 * @property int|null $officer_id
 * @property int|null $submitted_by_member_id
 * @property string|null $submitted_capacity
 * @property string $status
 * @property array<string, mixed> $answers
 * @property \Cake\I18n\Date|null $period_start
 * @property \Cake\I18n\Date|null $period_end
 * @property \Cake\I18n\DateTime|null $submitted_at
 * @property int|null $reviewed_by_member_id
 * @property \Cake\I18n\DateTime|null $reviewed_at
 * @property int|null $created_by
 * @property int|null $modified_by
 * @property \Reports\Model\Entity\Form $form
 * @property \Reports\Model\Entity\FormVersion $form_version
 * @property \Reports\Model\Entity\Obligation|null $obligation
 * @property \Officers\Model\Entity\Office|null $office
 * @property \App\Model\Entity\Branch|null $branch
 * @property \App\Model\Entity\Branch|null $anchor_branch
 * @property \App\Model\Entity\Gathering|null $gathering
 * @property \App\Model\Entity\Member|null $submitted_by
 * @property \App\Model\Entity\Member|null $reviewed_by
 * @property array<\Reports\Model\Entity\SubmissionReference> $submission_references
 * @property array<\Reports\Model\Entity\SubmissionValue> $submission_values
 * @property array<\Reports\Model\Entity\SubmissionRevision> $submission_revisions
 */
class Submission extends BaseEntity
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_RETURNED = 'returned';

    public const CAPACITIES = [
        'officer' => 'Officer',
        'emergency_replacement' => 'Emergency Replacement',
        'deputy' => 'Deputy',
        'past_holder' => 'Past officer',
        'stand_in' => 'Stand-in',
        'upline' => 'Officer above the office',
        'responsible_staff' => 'Responsible staff',
        'authorized' => 'Authorized member',
        'member' => 'Member',
    ];

    /**
     * Whether the filer can still change the answers (a draft, or a report returned to them).
     */
    public function isEditable(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_RETURNED], true);
    }

    /**
     * Whether the report was filed from the catalog rather than for a scheduled or triggered obligation.
     */
    public function isCatalog(): bool
    {
        return $this->obligation_id === null;
    }

    /**
     * Written only by the Reports services.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];
}
