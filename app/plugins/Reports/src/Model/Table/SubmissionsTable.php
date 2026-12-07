<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Table\BaseTable;
use Reports\Model\Entity\Submission;

/**
 * Filed and draft reports (`reports_submissions`). Answers are keyed by field key.
 *
 * @method \Reports\Model\Entity\Submission get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Reports\Model\Entity\Submission newEmptyEntity()
 */
class SubmissionsTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_submissions');
        $this->setPrimaryKey('id');
        $this->setEntityClass(Submission::class);

        $this->addBehavior('Timestamp');
        $this->addBehavior('Muffin/Footprint.Footprint');

        $this->setDisplayField('id');

        $this->belongsTo('Forms', [
            'className' => 'Reports.Forms',
            'foreignKey' => 'form_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('FormVersions', [
            'className' => 'Reports.FormVersions',
            'foreignKey' => 'form_version_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('Obligations', [
            'className' => 'Reports.Obligations',
            'foreignKey' => 'obligation_id',
        ]);
        // A catalog draft has no owning office until the answer that routes it.
        $this->belongsTo('Offices', [
            'className' => 'Officers.Offices',
            'foreignKey' => 'office_id',
        ]);
        $this->belongsTo('Branches', [
            'className' => 'Branches',
            'foreignKey' => 'branch_id',
        ]);
        $this->belongsTo('AnchorBranches', [
            'className' => 'Branches',
            'foreignKey' => 'anchor_branch_id',
            'propertyName' => 'anchor_branch',
        ]);
        $this->belongsTo('Gatherings', [
            'className' => 'Gatherings',
            'foreignKey' => 'gathering_id',
        ]);
        $this->belongsTo('Officers', [
            'className' => 'Officers.Officers',
            'foreignKey' => 'officer_id',
        ]);
        $this->belongsTo('SubmittedBy', [
            'className' => 'Members',
            'foreignKey' => 'submitted_by_member_id',
            'propertyName' => 'submitted_by',
        ]);
        $this->belongsTo('ReviewedBy', [
            'className' => 'Members',
            'foreignKey' => 'reviewed_by_member_id',
            'propertyName' => 'reviewed_by',
        ]);
        $this->hasMany('SubmissionReferences', [
            'className' => 'Reports.SubmissionReferences',
            'foreignKey' => 'submission_id',
            'sort' => ['SubmissionReferences.position' => 'ASC'],
            'dependent' => true,
        ]);
        $this->hasMany('SubmissionValues', [
            'className' => 'Reports.SubmissionValues',
            'foreignKey' => 'submission_id',
            'dependent' => true,
        ]);
        $this->hasMany('SubmissionRevisions', [
            'className' => 'Reports.SubmissionRevisions',
            'foreignKey' => 'submission_id',
            'sort' => ['SubmissionRevisions.revision' => 'ASC'],
            'dependent' => true,
        ]);
        $this->hasMany('ViewLog', [
            'className' => 'Reports.ViewLog',
            'foreignKey' => 'submission_id',
            'dependent' => true,
        ]);
        $this->hasMany('SubmissionRemovals', [
            'className' => 'Reports.SubmissionRemovals',
            'foreignKey' => 'submission_id',
            'dependent' => true,
        ]);
        $this->hasMany('SubmissionRecipients', [
            'className' => 'Reports.SubmissionRecipients',
            'foreignKey' => 'submission_id',
            'dependent' => true,
        ]);
        $this->hasMany('SubmissionShares', [
            'className' => 'Reports.SubmissionShares',
            'foreignKey' => 'submission_id',
            'dependent' => true,
        ]);

        $this->setJsonColumnTypesIfPresent(['answers']);
    }

    /**
     * Read a report again and hold its row until the transaction ends, so two requests changing the same
     * report take turns. Call inside a transaction, after locking the report's obligation.
     */
    public function lock(int $id): ?Submission
    {
        /** @var \Reports\Model\Entity\Submission|null $submission */
        $submission = $this->find()->where(['Submissions.id' => $id])->epilog('FOR UPDATE')->first();

        return $submission;
    }

    /**
     * The report of an obligation, read and held the same way. A report belongs to its obligation through
     * `obligation_id` from its first draft; the obligation points back only once the report is submitted.
     * Call inside a transaction, after locking the obligation.
     */
    public function lockForObligation(int $obligationId): ?Submission
    {
        /** @var \Reports\Model\Entity\Submission|null $submission */
        $submission = $this->find()
            ->where(['Submissions.obligation_id' => $obligationId])
            ->orderBy(['Submissions.id' => 'ASC'])
            ->epilog('FOR UPDATE')
            ->first();

        return $submission;
    }
}
