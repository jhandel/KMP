<?php
declare(strict_types=1);

namespace Reports\KMP\GridColumns;

use App\KMP\GridColumns\BaseGridColumns;

/**
 * Columns of the report forms grid (Reports\Controller\FormsController::gridData()).
 */
class FormsGridColumns extends BaseGridColumns
{
    /**
     * @inheritDoc
     */
    public static function getColumns(): array
    {
        return [
            'name' => [
                'key' => 'name',
                'label' => __('Name'),
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'searchable' => true,
                'defaultVisible' => true,
                'required' => true,
                'width' => '260px',
                'alignment' => 'left',
                'clickAction' => 'navigate:/reports/forms/view/:id',
            ],
            'department_id' => [
                'key' => 'department_id',
                'label' => __('Department'),
                'type' => 'relation',
                'sortable' => false,
                'filterable' => true,
                'filterType' => 'dropdown',
                'filterOptionsSource' => 'Officers.Departments',
                'searchable' => false,
                'defaultVisible' => true,
                'renderField' => 'department.name',
                'queryField' => 'Departments.id',
                'width' => '180px',
                'alignment' => 'left',
            ],
            'category' => [
                'key' => 'category',
                'label' => __('Category'),
                'type' => 'string',
                'sortable' => true,
                'filterable' => false,
                'searchable' => true,
                'defaultVisible' => true,
                'width' => '160px',
                'alignment' => 'left',
            ],
            'status_label' => [
                'key' => 'status_label',
                'label' => __('Status'),
                'type' => 'string',
                'sortable' => false,
                'filterable' => false,
                'searchable' => false,
                'defaultVisible' => true,
                'width' => '160px',
                'alignment' => 'left',
                'exportable' => false,
            ],
            'modified' => [
                'key' => 'modified',
                'label' => __('Modified'),
                'type' => 'datetime',
                'sortable' => true,
                'filterable' => false,
                'searchable' => false,
                'defaultVisible' => true,
                'width' => '160px',
                'alignment' => 'left',
            ],
        ];
    }
}
