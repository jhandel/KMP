<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\StaticHelpers;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Choices for record pickers in a rendered form, and the filter choices the designer offers.
 *
 * Branch, office and activity pickers list every matching record, so they render as searchable
 * dropdowns. Member and gathering pickers search on the server instead.
 */
class PickerOptions
{
    use LocatorAwareTrait;

    /**
     * Choices by field key for every branch, office and activity picker in the schema, including
     * those in table columns.
     *
     * @param array<string, mixed> $schema Decoded schema.
     * @return array<string, array<int, string>>
     */
    public function forSchema(array $schema): array
    {
        $choices = [];
        foreach (FormSchema::fields($schema) as $entry) {
            $field = $entry['field'];
            $key = (string)($field['key'] ?? '');
            $filter = is_array($field['filter'] ?? null) ? $field['filter'] : [];
            $list = match ($field['type'] ?? null) {
                'branch' => $this->branches($filter),
                'office' => $this->offices($filter),
                'activity' => $this->activities($filter),
                default => null,
            };
            if ($list !== null) {
                $choices[$key] = $list;
            }
        }

        return $choices;
    }

    /**
     * @param array<string, mixed> $filter Picker filter (`branch_types`).
     * @return array<int, string>
     */
    public function branches(array $filter = []): array
    {
        $query = $this->fetchTable('Branches')->find()->select(['id', 'name'])->orderBy(['name' => 'ASC']);
        $types = array_values(array_filter((array)($filter['branch_types'] ?? []), 'is_string'));
        if ($types !== []) {
            $query->where(['type IN' => $types]);
        }

        return $this->list($query->all());
    }

    /**
     * @param array<string, mixed> $filter Picker filter (`department_ids`).
     * @return array<int, string>
     */
    public function offices(array $filter = []): array
    {
        $query = $this->fetchTable('Officers.Offices')->find()->select(['id', 'name'])->orderBy(['name' => 'ASC']);
        $departments = array_values(array_filter((array)($filter['department_ids'] ?? []), 'is_int'));
        if ($departments !== []) {
            $query->where(['department_id IN' => $departments]);
        }

        return $this->list($query->all());
    }

    /**
     * @param array<string, mixed> $filter Picker filter (`activity_group_ids`).
     * @return array<int, string>
     */
    public function activities(array $filter = []): array
    {
        $query = $this->fetchTable('Activities.Activities')->find()
            ->select(['id', 'name'])
            ->orderBy(['name' => 'ASC']);
        $groups = array_values(array_filter((array)($filter['activity_group_ids'] ?? []), 'is_int'));
        if ($groups !== []) {
            $query->where(['activity_group_id IN' => $groups]);
        }

        return $this->list($query->all());
    }

    /**
     * Gatherings whose name contains the search text, newest first.
     *
     * @return list<array{id: int, name: string, start: \Cake\I18n\DateTime|null}>
     */
    public function searchGatherings(string $search, int $limit = 25): array
    {
        $search = trim($search);
        if ($search === '') {
            return [];
        }
        $rows = $this->fetchTable('Gatherings')->find()
            ->select(['id', 'name', 'start_date'])
            ->where(['name ILIKE' => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%'])
            ->orderBy(['start_date' => 'DESC'])
            ->limit($limit)
            ->all();
        $found = [];
        foreach ($rows as $row) {
            $found[] = ['id' => (int)$row->id, 'name' => (string)$row->name, 'start' => $row->start_date];
        }

        return $found;
    }

    /**
     * Filter choices for the designer's picker settings.
     *
     * @return array{departments: array<int, string>, branch_types: list<string>, activity_groups: array<int, string>}
     */
    public function designerChoices(): array
    {
        $departments = $this->fetchTable('Officers.Departments')->find()
            ->select(['id', 'name'])
            ->orderBy(['name' => 'ASC'])
            ->all();
        $groups = $this->fetchTable('Activities.ActivityGroups')->find()
            ->select(['id', 'name'])
            ->orderBy(['name' => 'ASC'])
            ->all();
        $types = StaticHelpers::getAppSetting('Branches.Types');

        return [
            'departments' => $this->list($departments),
            'branch_types' => array_values(array_map('strval', is_array($types) ? $types : [])),
            'activity_groups' => $this->list($groups),
        ];
    }

    /**
     * @param iterable<\Cake\Datasource\EntityInterface> $rows Rows with id and name.
     * @return array<int, string>
     */
    private function list(iterable $rows): array
    {
        $list = [];
        foreach ($rows as $row) {
            $list[(int)$row->get('id')] = (string)$row->get('name');
        }

        return $list;
    }
}
