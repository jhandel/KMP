<?php
declare(strict_types=1);

namespace Reports\KMP\GridColumns;

use App\KMP\GridColumns\BaseGridColumns;
use Cake\ORM\Query\SelectQuery;
use Reports\Model\Entity\Obligation;
use Reports\Services\Compliance;
use Reports\Services\ReportPeriods;

/**
 * Columns of the compliance grid (Reports\Controller\ObligationsController::gridData()): expected reports
 * with whether they came in.
 */
class ObligationsGridColumns extends BaseGridColumns
{
    /**
     * @inheritDoc
     */
    public static function getColumns(): array
    {
        $statusOptions = [];
        foreach (Compliance::LABELS as $value => $label) {
            $statusOptions[] = ['value' => $value, 'label' => __($label)];
        }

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
                'filterQueryField' => 'Obligations.form_id',
                'width' => '240px',
                'alignment' => 'left',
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
                'filterQueryField' => 'Obligations.office_id',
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
                'filterQueryField' => 'Obligations.branch_id',
                'width' => '180px',
                'alignment' => 'left',
            ],
            'due_at' => [
                'key' => 'due_at',
                'label' => __('Due'),
                'type' => 'date',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'date-range',
                'searchable' => false,
                'defaultVisible' => true,
                'width' => '130px',
                'alignment' => 'left',
                'cellRenderer' => fn($value, $row) => h(self::dueOn($row)),
                'exportValue' => fn($row) => self::dueOn($row),
            ],
            'compliance' => [
                'key' => 'compliance',
                'label' => __('Status'),
                'type' => 'string',
                'sortable' => false,
                'filterable' => true,
                'filterType' => 'dropdown',
                'filterOptions' => $statusOptions,
                'skipAutoFilter' => true,
                'customFilterHandler' => ['class' => self::class, 'method' => 'filterByStatus'],
                'searchable' => false,
                'defaultVisible' => true,
                'width' => '140px',
                'alignment' => 'left',
                'cellRenderer' => function ($value, $row) {
                    $status = self::statusOf($row);

                    return '<span class="badge ' . Compliance::BADGES[$status] . '">'
                        . h(__(Compliance::LABELS[$status])) . '</span>';
                },
                'exportValue' => fn($row) => __(Compliance::LABELS[self::statusOf($row)]),
            ],
            'submitted_at' => [
                'key' => 'submitted_at',
                'label' => __('Filed'),
                'type' => 'datetime',
                'sortable' => true,
                'filterable' => false,
                'searchable' => false,
                'defaultVisible' => true,
                'renderField' => 'submission.submitted_at',
                'queryField' => 'Submissions.submitted_at',
                'width' => '170px',
                'alignment' => 'left',
            ],
            'excused_reason' => [
                'key' => 'excused_reason',
                'label' => __('Why excused'),
                'type' => 'string',
                'sortable' => false,
                'filterable' => false,
                'searchable' => false,
                'defaultVisible' => false,
                'width' => '220px',
                'alignment' => 'left',
            ],
            'actions' => [
                'key' => 'actions',
                'label' => __('Actions'),
                'type' => 'html',
                'sortable' => false,
                'filterable' => false,
                'searchable' => false,
                'defaultVisible' => true,
                'exportable' => false,
                'width' => '200px',
                'alignment' => 'left',
                'cellRenderer' => fn($value, $row, $view) => self::actions($row, $view),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public static function getSystemViews(array $options = []): array
    {
        $view = fn(string $id, string $name, ?string $status) => [
            'id' => $id,
            'name' => $name,
            'description' => '',
            'canManage' => false,
            'config' => [
                'filters' => $status === null ? [] : [
                    ['field' => 'compliance', 'operator' => 'eq', 'value' => $status],
                ],
            ],
        ];

        return [
            'sys-compliance-overdue' => $view('sys-compliance-overdue', __('Overdue'), Compliance::OVERDUE),
            'sys-compliance-late' => $view('sys-compliance-late', __('Filed late'), Compliance::LATE),
            'sys-compliance-excused' => $view('sys-compliance-excused', __('Excused'), Compliance::EXCUSED),
            'sys-compliance-removed' => $view(
                'sys-compliance-removed',
                __('Removed while returned'),
                Compliance::REMOVED,
            ),
            'sys-compliance-all' => $view('sys-compliance-all', __('All'), null),
        ];
    }

    /**
     * Filter on the worked-out status.
     *
     * @param array<string, mixed> $context Grid context.
     */
    public static function filterByStatus(SelectQuery $query, mixed $filterValue, array $context): SelectQuery
    {
        $values = array_values(array_filter(
            (array)$filterValue,
            fn($v) => is_string($v) && isset(Compliance::LABELS[$v]),
        ));
        if (count($values) !== 1) {
            return $query;
        }

        return Compliance::whereStatus($query, $values[0]);
    }

    /**
     * The worked-out status of a row.
     */
    public static function statusOf(Obligation $row): string
    {
        return Compliance::status($row, $row->submission?->submitted_at);
    }

    /**
     * The due date in the kingdom's time zone.
     */
    private static function dueOn(Obligation $row): string
    {
        return $row->due_at === null ? '' : (new ReportPeriods())->localDate($row->due_at)->format('j M Y');
    }

    /**
     * Links for a row: open the filed report, excuse a missing one, or undo an excuse.
     */
    private static function actions(Obligation $row, mixed $view): string
    {
        $identity = $view->getRequest()->getAttribute('identity');
        $links = [];
        $filed = [Obligation::STATUS_SUBMITTED, Obligation::STATUS_REPORT_REMOVED];
        if ($row->submission_id !== null && in_array($row->status, $filed, true)) {
            $links[] = $view->Html->link(
                __('View report'),
                ['plugin' => 'Reports', 'controller' => 'Submissions', 'action' => 'view', $row->submission_id],
                ['class' => 'btn btn-sm btn-outline-secondary', 'data-turbo-frame' => '_top'],
            );
        }
        if ($identity !== null && $row->acceptsFiling() && $identity->checkCan('excuse', $row)) {
            $links[] = $view->Html->link(
                __('Excuse'),
                ['plugin' => 'Reports', 'controller' => 'Obligations', 'action' => 'excuse', $row->id],
                [
                    'class' => 'btn btn-sm btn-outline-secondary',
                    'data-turbo-frame' => '_top',
                    'aria-label' => __('Excuse {0}, {1}', $row->form?->name, $row->branch?->name),
                ],
            );
        }
        if ($identity !== null && $row->status === Obligation::STATUS_EXCUSED && $identity->checkCan('excuse', $row)) {
            // Outside Turbo: the redirect after the post has no grid frame to fill.
            $links[] = '<div data-turbo="false" style="display:contents;">' . $view->Form->postLink(
                __('Undo excuse'),
                ['plugin' => 'Reports', 'controller' => 'Obligations', 'action' => 'reinstate', $row->id],
                [
                    'class' => 'btn btn-sm btn-outline-secondary',
                    'confirm' => __('Expect this report again? Its to-do comes back.'),
                    'aria-label' => __('Undo excuse for {0}, {1}', $row->form?->name, $row->branch?->name),
                ],
            ) . '</div>';
        }

        return implode(' ', $links);
    }
}
