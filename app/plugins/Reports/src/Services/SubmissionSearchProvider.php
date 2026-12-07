<?php
declare(strict_types=1);

namespace Reports\Services;

use App\Model\Entity\Member;
use App\Services\Search\SearchHit;
use App\Services\Search\TableSearchProvider;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Reports\Model\Entity\Submission;

/**
 * Submitted reports, as the Submitted Reports list shows them.
 *
 * That list is open to every signed-in member and its `index` scope
 * (`SubmissionsTablePolicy::scopeIndex`) decides which reports remain; drafts are never
 * listed. Only the form, office, branch, and filer's SCA name are matched. Answers are
 * never searched or shown, including through `SubmissionAnswers::searchText()`.
 */
final class SubmissionSearchProvider extends TableSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'submitted-reports';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Submitted reports');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'clipboard-list';
    }

    /**
     * @inheritDoc
     */
    public function module(): ?string
    {
        return 'Reports';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'Reports.Submissions';
    }

    /**
     * @inheritDoc
     */
    protected function canSearch(Member $viewer, Table $table): bool
    {
        return $viewer->getIdentifier() !== null;
    }

    /**
     * @inheritDoc
     */
    protected function matchQuery(Table $table, string $term, Member $viewer): SelectQuery
    {
        $query = $table->find()
            ->select([
                'Submissions.id',
                'Submissions.form_id',
                'Submissions.office_id',
                'Submissions.branch_id',
                'Submissions.submitted_by_member_id',
                'Submissions.status',
                'Submissions.period_start',
                'Submissions.period_end',
                'Submissions.submitted_at',
            ])
            ->contain([
                'Forms' => ['fields' => ['Forms.id', 'Forms.name']],
                'Offices' => ['fields' => ['Offices.id', 'Offices.name']],
                'Branches' => ['fields' => ['Branches.id', 'Branches.name']],
                'SubmittedBy' => ['fields' => ['SubmittedBy.id', 'SubmittedBy.sca_name']],
            ])
            ->where([
                'Submissions.status !=' => Submission::STATUS_DRAFT,
                'OR' => [
                    $this->contains('Forms.name', $term),
                    $this->contains('Offices.name', $term),
                    $this->contains('Branches.name', $term),
                    ...$this->scaNameContains('SubmittedBy.sca_name', $term),
                ],
            ]);

        return $this->prefixFirst($query, 'Forms.name', $term)
            ->orderBy(['Submissions.submitted_at' => 'DESC', 'Submissions.id' => 'DESC']);
    }

    /**
     * @inheritDoc
     */
    protected function toHit(EntityInterface $row, Member $viewer): SearchHit
    {
        assert($row instanceof Submission);
        $where = implode(', ', array_filter([$row->office?->name, $row->branch?->name]));
        $details = array_filter([
            $where,
            ReportPeriods::label($row->period_start, $row->period_end),
            $row->submitted_by?->sca_name,
        ]);

        return new SearchHit(
            (string)$row->form?->name,
            $details === [] ? null : implode(' · ', $details),
            $viewer->checkCan('view', $row)
                ? ['plugin' => 'Reports', 'controller' => 'Submissions', 'action' => 'view', $row->id]
                : null,
        );
    }
}
