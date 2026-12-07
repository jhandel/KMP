<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\StaticHelpers;
use App\Model\Entity\Member;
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
     * Choices already loaded for `allows`, by picker type and filter.
     *
     * @var array<string, array<int, string>>
     */
    private array $lists = [];

    /**
     * Records already checked for `allows`, by picker type, id and limit.
     *
     * @var array<string, bool>
     */
    private array $checked = [];

    /**
     * Whether a record can be a picker's answer: it exists, and it is one the picker offers. Branch, office
     * and activity pickers offer what their filter allows; member pickers offer members who are not
     * deactivated; a gathering picker limited to the report's branch offers that branch's gatherings.
     *
     * @param string $type Picker type.
     * @param array<string, mixed> $filter The picker's filter from the schema.
     * @param int|null $branchId The report's branch, for gathering pickers limited to it.
     */
    public function allows(string $type, array $filter, int $id, ?int $branchId = null): bool
    {
        if ($id < 1) {
            return false;
        }
        if (in_array($type, ['branch', 'office', 'activity'], true)) {
            $key = $type . ':' . json_encode($filter);
            $this->lists[$key] ??= match ($type) {
                'branch' => $this->branches($filter),
                'office' => $this->offices($filter),
                default => $this->activities($filter),
            };

            return isset($this->lists[$key][$id]);
        }
        $limited = $type === 'gathering' && !empty($filter['same_branch']) && $branchId !== null;
        $key = $type . ':' . $id . ':' . ($limited ? $branchId : '');

        return $this->checked[$key] ??= match ($type) {
            'member' => $this->fetchTable('Members')->exists([
                'Members.id' => $id,
                'Members.status <>' => Member::STATUS_DEACTIVATED,
            ]),
            'gathering' => $this->fetchTable('Gatherings')->exists(
                ['Gatherings.id' => $id] + ($limited ? ['Gatherings.branch_id' => $branchId] : []),
            ),
            default => false,
        };
    }

    /**
     * The member a member picker's posted value names. The member search hands the browser public ids; a
     * saved answer shown again posts the member's id.
     */
    public function memberId(string $value): ?int
    {
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int)$value;
        }
        $row = $this->fetchTable('Members')->find()
            ->select(['id'])
            ->where(['public_id' => $value])
            ->enableHydration(false)
            ->first();

        return $row === null ? null : (int)$row['id'];
    }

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
     * Gatherings whose name contains the search text, newest first. With a member, gatherings they are on the
     * staff of come first. With a branch, only gatherings that branch hosts (a picker limited to the report's
     * branch).
     *
     * @return list<array{id: int, name: string, start: \Cake\I18n\DateTime|null}>
     */
    public function searchGatherings(
        string $search,
        int $limit = 25,
        ?int $memberId = null,
        ?int $branchId = null,
    ): array {
        $search = trim($search);
        if ($search === '') {
            return [];
        }
        $query = fn() => $this->fetchTable('Gatherings')->find()
            ->select(['Gatherings.id', 'Gatherings.name', 'Gatherings.start_date'])
            ->where([
                'Gatherings.name ILIKE' => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%',
            ])
            ->where($branchId === null ? [] : ['Gatherings.branch_id' => $branchId])
            ->orderBy(['Gatherings.start_date' => 'DESC', 'Gatherings.id' => 'DESC'])
            ->limit($limit);
        $rows = [];
        if ($memberId !== null) {
            $staffed = $this->fetchTable('GatheringStaff')->find()
                ->select(['GatheringStaff.gathering_id'])
                ->where(['GatheringStaff.member_id' => $memberId]);
            foreach ($query()->where(['Gatherings.id IN' => $staffed])->all() as $row) {
                $rows[(int)$row->id] = $row;
            }
        }
        foreach ($query()->all() as $row) {
            $rows[(int)$row->id] ??= $row;
        }
        $found = [];
        foreach (array_slice($rows, 0, $limit, true) as $row) {
            $found[] = ['id' => (int)$row->id, 'name' => (string)$row->name, 'start' => $row->start_date];
        }

        return $found;
    }

    /**
     * Names of the members and gatherings already picked in a report, by field key, so the form can show them
     * again. Members show their SCA name only.
     *
     * @param array<string, mixed> $schema Decoded schema.
     * @param array<string, mixed> $answers Saved answers.
     * @return array<string, string>
     */
    public function selectedLabels(array $schema, array $answers): array
    {
        $wanted = ['member' => [], 'gathering' => []];
        foreach (FormSchema::fields($schema) as $entry) {
            $key = (string)($entry['field']['key'] ?? '');
            $type = (string)($entry['field']['type'] ?? '');
            if (isset($wanted[$type]) && is_int($answers[$key] ?? null)) {
                $wanted[$type][$key] = $answers[$key];
            }
        }
        $labels = [];
        if ($wanted['member'] !== []) {
            $names = $this->fetchTable('Members')->find('list', keyField: 'id', valueField: 'sca_name')
                ->where(['id IN' => array_values(array_unique($wanted['member']))])
                ->toArray();
            foreach ($wanted['member'] as $key => $id) {
                if (isset($names[$id])) {
                    $labels[$key] = (string)$names[$id];
                }
            }
        }
        if ($wanted['gathering'] !== []) {
            $rows = $this->fetchTable('Gatherings')->find()
                ->select(['id', 'name', 'start_date'])
                ->where(['id IN' => array_values(array_unique($wanted['gathering']))])
                ->all()
                ->indexBy('id')
                ->toArray();
            foreach ($wanted['gathering'] as $key => $id) {
                if (isset($rows[$id])) {
                    $start = $rows[$id]->start_date?->format('Y-m-d');
                    $labels[$key] = (string)$rows[$id]->name . ($start ? ' (' . $start . ')' : '');
                }
            }
        }

        return $labels;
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
