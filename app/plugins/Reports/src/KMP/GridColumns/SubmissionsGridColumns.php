<?php
declare(strict_types=1);

namespace Reports\KMP\GridColumns;

use App\KMP\GridColumns\BaseGridColumns;
use Cake\Database\Expression\IdentifierExpression;
use Cake\Database\Expression\QueryExpression;
use Cake\ORM\Query\SelectQuery;
use Reports\Model\Entity\Submission;
use Reports\Services\ReportPeriods;

/**
 * Columns of the submitted reports grid (Reports\Controller\SubmissionsController::gridData()). Answers are
 * never columns, so sensitive answers can't be searched, sorted or exported here.
 */
class SubmissionsGridColumns extends BaseGridColumns
{
    public const TIMING_LATE = 'late';
    public const TIMING_ON_TIME = 'on_time';

    /**
     * @inheritDoc
     */
    public static function getColumns(): array
    {
        return [
            'form_id' => [
                'key' => 'form_id',
                'label' => __('Report'),
                'type' => 'relation',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'dropdown',
                'filterOptionsSource' => 'Reports.Forms',
                'searchable' => true,
                'defaultVisible' => true,
                'required' => true,
                'renderField' => 'form.name',
                'queryField' => 'Forms.name',
                'filterQueryField' => 'Submissions.form_id',
                'width' => '240px',
                'alignment' => 'left',
                'clickAction' => 'navigate:/reports/submissions/view/:id',
            ],
            'period_start' => [
                'key' => 'period_start',
                'label' => __('Period'),
                'type' => 'date',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'date-range',
                'searchable' => false,
                'defaultVisible' => true,
                'width' => '160px',
                'alignment' => 'left',
                'cellRenderer' => fn($value, $row) => h(ReportPeriods::label($row->period_start, $row->period_end)),
                'exportValue' => fn($row) => ReportPeriods::label($row->period_start, $row->period_end),
            ],
            'office_id' => [
                'key' => 'office_id',
                'label' => __('Office'),
                'type' => 'relation',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'dropdown',
                'filterOptionsSource' => 'Officers.Offices',
                'searchable' => true,
                'defaultVisible' => true,
                'renderField' => 'office.name',
                'queryField' => 'Offices.name',
                'filterQueryField' => 'Submissions.office_id',
                'width' => '180px',
                'alignment' => 'left',
            ],
            'branch_id' => [
                'key' => 'branch_id',
                'label' => __('Branch'),
                'type' => 'relation',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'dropdown',
                'filterOptionsSource' => 'Branches',
                'searchable' => true,
                'defaultVisible' => true,
                'renderField' => 'branch.name',
                'queryField' => 'Branches.name',
                'filterQueryField' => 'Submissions.branch_id',
                'width' => '180px',
                'alignment' => 'left',
            ],
            'submitted_by_member_id' => [
                'key' => 'submitted_by_member_id',
                'label' => __('Filed by'),
                'type' => 'relation',
                'sortable' => true,
                'filterable' => false,
                'searchable' => true,
                'defaultVisible' => true,
                'renderField' => 'submitted_by.sca_name',
                'queryField' => 'SubmittedBy.sca_name',
                'width' => '180px',
                'alignment' => 'left',
            ],
            'submitted_at' => [
                'key' => 'submitted_at',
                'label' => __('Filed'),
                'type' => 'datetime',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'date-range',
                'searchable' => false,
                'defaultVisible' => true,
                'width' => '170px',
                'alignment' => 'left',
            ],
            'timing' => [
                'key' => 'timing',
                'label' => __('On time'),
                'type' => 'string',
                'sortable' => false,
                'filterable' => true,
                'filterType' => 'dropdown',
                'filterOptions' => [
                    ['value' => self::TIMING_ON_TIME, 'label' => __('Filed on time')],
                    ['value' => self::TIMING_LATE, 'label' => __('Filed late')],
                ],
                'skipAutoFilter' => true,
                'customFilterHandler' => ['class' => self::class, 'method' => 'filterByTiming'],
                'searchable' => false,
                'defaultVisible' => true,
                'width' => '130px',
                'alignment' => 'left',
                'cellRenderer' => fn($value, $row) => self::isLate($row)
                    ? '<span class="badge text-bg-warning">' . h(__('Filed late')) . '</span>'
                    : h(__('On time')),
                'exportValue' => fn($row) => self::isLate($row) ? __('Filed late') : __('On time'),
            ],
            'status' => [
                'key' => 'status',
                'label' => __('Status'),
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'dropdown',
                'filterOptions' => [
                    ['value' => Submission::STATUS_SUBMITTED, 'label' => __('Submitted')],
                    ['value' => Submission::STATUS_RETURNED, 'label' => __('Returned for changes')],
                ],
                'searchable' => false,
                'defaultVisible' => true,
                'width' => '150px',
                'alignment' => 'left',
                'cellRenderer' => fn($value, $row) => h(self::statusLabel(
                    (string)$value,
                    ($row->submission_removals ?? []) !== [],
                )),
            ],
            'reviewed_at' => [
                'key' => 'reviewed_at',
                'label' => __('Reviewed'),
                'type' => 'datetime',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'is-populated',
                'searchable' => false,
                'defaultVisible' => false,
                'width' => '170px',
                'alignment' => 'left',
            ],
        ];
    }

    /**
     * A filed report's status in words. A report removed whole while it was returned can't be sent again, so
     * it doesn't read as waiting for changes.
     */
    public static function statusLabel(string $status, bool $removedWhole): string
    {
        if ($status !== Submission::STATUS_RETURNED) {
            return __('Submitted');
        }

        return $removedWhole ? __('Returned, then removed') : __('Returned for changes');
    }

    /**
     * Whether a submission was filed after its obligation's due date.
     */
    public static function isLate(mixed $row): bool
    {
        $due = $row->obligation->due_at ?? null;

        return $due !== null && $row->submitted_at !== null && $row->submitted_at > $due;
    }

    /**
     * Filter on whether the report was filed by its due date.
     *
     * @param array<string, mixed> $context Grid context.
     */
    public static function filterByTiming(SelectQuery $query, mixed $filterValue, array $context): SelectQuery
    {
        $values = array_values(array_filter((array)$filterValue, 'is_string'));
        if (count($values) !== 1) {
            return $query;
        }
        $late = $values[0] === self::TIMING_LATE;

        return $query->where(function (QueryExpression $exp) use ($late) {
            $filed = new IdentifierExpression('Submissions.submitted_at');
            $due = new IdentifierExpression('Obligations.due_at');

            return $late
                ? $exp->add([$exp->gt($filed, $due)])
                : $exp->add([$exp->lte($filed, $due)]);
        });
    }
}
