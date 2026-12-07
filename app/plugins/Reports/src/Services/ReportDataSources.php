<?php
declare(strict_types=1);

namespace Reports\Services;

use Activities\Model\Entity\Authorization;
use App\KMP\KmpIdentityInterface;
use App\Model\Entity\Member;
use App\Model\Entity\WorkflowApprovalResponse;
use App\Services\ModuleAvailability;
use Awards\Model\Entity\Bestowal;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;
use Officers\Model\Entity\Officer;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Waivers\Services\GatheringWaiverSummaryService;

/**
 * The data block sources (design section 7). Each key is a stored identifier and is never renamed.
 *
 * A source returns rows, each naming the record it shows (entity type and id), its display cells and the
 * values it computed. Names and other plain details are always read live. Computed values (statuses,
 * dates, vacancy) are what a submission saves "as filed". Sources call core and the other modules
 * directly; nothing registers into this catalogue.
 */
final class ReportDataSources
{
    use LocatorAwareTrait;

    public const SCOPES = [
        'branch' => 'The report\'s branch',
        'branch_and_children' => 'The report\'s branch and the branches under it',
        'region' => 'The region the branch belongs to',
        'kingdom' => 'The whole kingdom',
    ];

    /** Extra scope for sources about gatherings, on reports filed about one gathering. */
    public const GATHERING_SCOPE = ['gathering' => 'The report\'s gathering'];

    public const PERIODS = [
        'report_period' => 'The report period',
        'rolling' => 'A number of days before filing',
        'as_of_submission' => 'As it is when filed',
    ];

    /**
     * Catalogue: label, module, stored entity type, whether scope and period apply, columns, value
     * columns (saved as filed), summaries, `with` options and filters.
     *
     * @var array<string, array<string, mixed>>
     */
    public const SOURCES = [
        'core.submitter' => [
            'label' => 'Filer details',
            'module' => null,
            'entity_type' => 'Members',
            'scoped' => false,
            'periodic' => false,
            'columns' => [
                'sca_name' => 'SCA name',
                'legal_name' => 'Legal name',
                'membership_number' => 'Membership number',
                'membership_expires_on' => 'Membership expires',
                'warrantable' => 'Warrantable',
            ],
            'values' => ['membership_expires_on', 'warrantable'],
            'pii' => ['legal_name', 'membership_number', 'membership_expires_on'],
            'summary' => [],
            'with' => [],
            'filters' => [],
        ],
        'core.report_context' => [
            'label' => 'Report details',
            'module' => null,
            'entity_type' => 'Branches',
            'scoped' => false,
            'periodic' => false,
            'columns' => [
                'office' => 'Office',
                'branch' => 'Branch',
                'region' => 'Region',
                'period' => 'Period',
                'due_on' => 'Due',
                'term_end' => 'Term ends',
                'warrant_expires_on' => 'Warrant expires',
            ],
            'values' => ['term_end', 'warrant_expires_on'],
            'pii' => [],
            'summary' => [],
            'with' => [],
            'filters' => [],
        ],
        'core.gatherings' => [
            'label' => 'Gatherings',
            'module' => null,
            'entity_type' => 'Gatherings',
            'scoped' => true,
            'periodic' => true,
            'columns' => [
                'name' => 'Gathering',
                'dates' => 'Dates',
                'branch' => 'Branch',
                'type' => 'Type',
                'location' => 'Location',
                'steward' => 'Steward',
                'activities' => 'Activities',
            ],
            'values' => [],
            'pii' => [],
            'summary' => ['count' => 'Gatherings', 'count_by:type' => 'By type'],
            'with' => ['steward', 'activities'],
            'filters' => ['gathering_type_ids', 'exclude_gathering_type_ids'],
            'gathering' => true,
        ],
        'waivers.gathering_compliance' => [
            'label' => 'Gathering waivers',
            'module' => 'Waivers',
            'entity_type' => 'Gatherings',
            'scoped' => true,
            'periodic' => true,
            'columns' => [
                'name' => 'Gathering',
                'dates' => 'Dates',
                'branch' => 'Branch',
                'waiver_status' => 'Waivers',
                'missing' => 'Missing',
            ],
            'values' => ['waiver_status', 'missing'],
            'pii' => [],
            'summary' => ['count' => 'Gatherings', 'count_by:waiver_status' => 'By waiver status'],
            'with' => [],
            'filters' => ['gathering_type_ids', 'exclude_gathering_type_ids'],
            'gathering' => true,
        ],
        'activities.authorizations' => [
            'label' => 'Current authorizations',
            'module' => 'Activities',
            'entity_type' => 'Activities.Authorizations',
            'scoped' => true,
            'periodic' => false,
            'columns' => ['member' => 'Member', 'activity' => 'Activity', 'expires_on' => 'Expires'],
            'values' => ['expires_on'],
            'pii' => [],
            'summary' => ['count' => 'Authorizations', 'count_by:activity' => 'By activity'],
            'with' => [],
            'filters' => ['activity_ids'],
        ],
        'activities.authorizations_approved' => [
            'label' => 'Authorizations approved',
            'module' => 'Activities',
            'entity_type' => 'Activities.Authorizations',
            'scoped' => true,
            'periodic' => true,
            'columns' => ['member' => 'Member', 'activity' => 'Activity', 'approved_on' => 'Approved'],
            'values' => ['approved_on'],
            'pii' => [],
            'summary' => ['count' => 'Approved', 'count_by:activity' => 'By activity'],
            'with' => [],
            'filters' => ['activity_ids', 'approved_by_filer'],
        ],
        'awards.bestowals' => [
            'label' => 'Awards given',
            'module' => 'Awards',
            'entity_type' => 'Awards.Bestowals',
            'scoped' => true,
            'periodic' => true,
            'columns' => [
                'member' => 'Recipient',
                'award' => 'Award',
                'gathering' => 'Gathering',
                'given_on' => 'Given',
            ],
            'values' => ['given_on'],
            'pii' => [],
            'summary' => ['count' => 'Awards given', 'count_by:award' => 'By award'],
            'with' => [],
            'filters' => ['award_domain_ids'],
            'gathering' => true,
        ],
        'officers.roster' => [
            'label' => 'Officers',
            'module' => 'Officers',
            'entity_type' => 'Officers.Officers',
            'scoped' => true,
            'periodic' => false,
            'columns' => [
                'office' => 'Office',
                'branch' => 'Branch',
                'member' => 'Officer',
                'term_end' => 'Term ends',
                'warrant_status' => 'Warrant',
            ],
            'values' => ['term_end', 'warrant_status'],
            'pii' => [],
            'summary' => ['count' => 'Officers', 'count_by:warrant_status' => 'By warrant'],
            'with' => [],
            'filters' => ['office_ids', 'department_ids', 'deputies_only', 'own_deputies'],
        ],
        'officers.vacancies' => [
            'label' => 'Vacant offices',
            'module' => 'Officers',
            'entity_type' => 'Officers.Offices',
            'scoped' => true,
            'periodic' => false,
            'columns' => ['office' => 'Office', 'branch' => 'Branch'],
            'values' => ['branch_id', 'vacant'],
            'pii' => [],
            'summary' => ['count' => 'Vacant offices'],
            'with' => [],
            'filters' => ['office_ids', 'department_ids'],
        ],
        'reports.child_submissions' => [
            'label' => 'Reports from offices below',
            'module' => null,
            'entity_type' => 'Reports.Obligations',
            'scoped' => true,
            'periodic' => true,
            'columns' => [
                'form' => 'Report',
                'branch' => 'Branch',
                'office' => 'Office',
                'period' => 'Period',
                'status' => 'Status',
                'submitted_on' => 'Filed',
            ],
            'values' => ['status', 'submitted_on'],
            'pii' => [],
            'summary' => ['count' => 'Expected reports', 'count_by:status' => 'By status'],
            'with' => [],
            'filters' => ['form_ids', 'office_ids', 'reports_to_own_office'],
        ],
        'reports.previous_submission' => [
            'label' => 'Previous report',
            'module' => null,
            'entity_type' => 'Reports.Submissions',
            'scoped' => false,
            'periodic' => false,
            'columns' => ['period' => 'Period', 'question' => 'Question', 'answer' => 'Answer'],
            'values' => [],
            'pii' => [],
            'summary' => [],
            'with' => [],
            'filters' => ['question_keys'],
        ],
    ];

    /**
     * Scopes a source offers: the branch scopes, plus the report's own gathering for gathering sources.
     *
     * @return array<string, string>
     */
    public static function scopesFor(string $key): array
    {
        return empty(self::SOURCES[$key]['gathering']) ? self::SCOPES : self::SCOPES + self::GATHERING_SCOPE;
    }

    /**
     * Whether a source exists.
     */
    public static function has(string $key): bool
    {
        return isset(self::SOURCES[$key]);
    }

    /**
     * Whether the source's module is on for this kingdom.
     */
    public function available(string $key): bool
    {
        $module = self::SOURCES[$key]['module'] ?? null;

        return $module === null || ModuleAvailability::enabled($module);
    }

    /**
     * Rows for a block in its report context, or for the given record ids (a filed report).
     *
     * @param array<string, mixed> $block Data block field from the schema.
     * @param array<string, mixed> $context office_id, branch_id, form_id, obligation_id, period_start, period_end,
     *   due_on, member_id, now, and `viewer` (the identity the rows are for). A source that shows another
     *   report returns it only when the viewer may read that report, so it needs the viewer.
     * @param list<int>|null $ids Only these records, ignoring scope and period.
     * @return list<array{entity_id: int, cells: array<string, string>, values: array<string, mixed>, member_id?: int|null}>
     */
    public function rows(array $block, array $context, ?array $ids = null): array
    {
        $key = (string)($block['source'] ?? '');

        return match ($key) {
            'core.submitter' => $this->submitter($context, $ids),
            'core.report_context' => $this->reportContext($context),
            'core.gatherings' => $this->gatherings($block, $context, $ids, false),
            'waivers.gathering_compliance' => $this->gatherings($block, $context, $ids, true),
            'activities.authorizations' => $this->authorizations($block, $context, $ids),
            'activities.authorizations_approved' => $this->approvals($block, $context, $ids),
            'awards.bestowals' => $this->bestowals($block, $context, $ids),
            'officers.roster' => $this->roster($block, $context, $ids),
            'officers.vacancies' => $this->vacancies($block, $context),
            'reports.child_submissions' => $this->childSubmissions($block, $context, $ids),
            'reports.previous_submission' => $this->previousSubmission($block, $context, $ids),
            default => [],
        };
    }

    /**
     * Summary values for rows (count and count by a value or cell).
     *
     * @param array<string, mixed> $block Data block field.
     * @param list<array{cells: array<string, string>, values: array<string, mixed>}> $rows Rows.
     * @return array<string, mixed>
     */
    public function summarize(array $block, array $rows): array
    {
        $source = self::SOURCES[(string)($block['source'] ?? '')] ?? null;
        $wanted = (array)($block['display']['summary'] ?? array_keys((array)($source['summary'] ?? [])));
        $summary = [];
        foreach ($wanted as $name) {
            if (!is_string($name) || !isset($source['summary'][$name])) {
                continue;
            }
            if ($name === 'count') {
                $summary['count'] = count($rows);
                continue;
            }
            $field = substr($name, strlen('count_by:'));
            $counts = [];
            foreach ($rows as $row) {
                $value = $row['values'][$field] ?? $row['cells'][$field] ?? '';
                $label = is_bool($value) ? ($value ? 'Yes' : 'No') : (string)$value;
                $counts[$label] = ($counts[$label] ?? 0) + 1;
            }
            ksort($counts);
            $summary[$name] = $counts;
        }

        return $summary;
    }

    /**
     * Branch ids a block covers, or null for the whole kingdom.
     *
     * @param array<string, mixed> $block Data block field.
     * @return list<int>|null
     */
    public function scopeBranches(array $block, int $branchId): ?array
    {
        $branches = $this->fetchTable('Branches');
        $scope = (string)($block['scope'] ?? 'branch');
        if ($scope === 'gathering') {
            $scope = 'branch';
        }
        if ($scope === 'kingdom') {
            return null;
        }
        if ($scope === 'region') {
            $type = (string)($block['region_type'] ?? 'Region');
            $current = $branchId;
            for ($i = 0; $i < 20 && $current !== null; $i++) {
                $row = $branches->find()->select(['id', 'type', 'parent_id'])
                    ->where(['id' => $current])->enableHydration(false)->first();
                if ($row === null) {
                    break;
                }
                if ($row['type'] === $type) {
                    $branchId = (int)$row['id'];
                    break;
                }
                $current = $row['parent_id'] === null ? null : (int)$row['parent_id'];
            }
            $scope = 'branch_and_children';
        }
        if ($scope === 'branch_and_children') {
            return array_values(array_unique(array_merge(
                [$branchId],
                array_map('intval', $branches->getAllDecendentIds($branchId)),
            )));
        }

        return [$branchId];
    }

    /**
     * Start and end dates a block covers, or null for "as it is now".
     *
     * @param array<string, mixed> $block Data block field.
     * @param array<string, mixed> $context Report context.
     * @return array{0: \Cake\I18n\Date, 1: \Cake\I18n\Date}|null
     */
    public function periodRange(array $block, array $context): ?array
    {
        $period = (string)($block['period'] ?? 'report_period');
        $now = $context['now'] instanceof DateTime ? $context['now'] : DateTime::now();
        if ($period === 'rolling') {
            $days = max(1, min(731, (int)($block['rolling_days'] ?? 90)));
            $today = new Date($now->format('Y-m-d'));

            return [$today->subDays($days), $today];
        }
        $start = $context['period_start'];
        $end = $context['period_end'];
        if ($period === 'report_period' && $start instanceof Date && $end instanceof Date) {
            return [$context['period_start'], $context['period_end']];
        }

        return null;
    }

    /**
     * Whether the viewer may see a member's personal data (legal name, membership details).
     */
    public function canSeePii(KmpIdentityInterface $viewer, ?int $memberId): bool
    {
        if ($memberId === null) {
            return false;
        }
        if ((int)$viewer->getIdentifier() === $memberId) {
            return true;
        }
        $member = $this->fetchTable('Members')->find()->where(['Members.id' => $memberId])->first();

        return $member instanceof Member && $viewer->checkCan('viewPii', $member);
    }

    /**
     * @param array<string, mixed> $context
     * @param list<int>|null $ids
     * @return list<array{entity_id: int, cells: array<string, string>, values: array<string, mixed>, member_id: int|null}>
     */
    private function submitter(array $context, ?array $ids): array
    {
        $memberId = $ids[0] ?? ($context['member_id'] ?? null);
        if ($memberId === null) {
            return [];
        }
        /** @var \App\Model\Entity\Member|null $member */
        $member = $this->fetchTable('Members')->find()->where(['Members.id' => $memberId])->first();
        if ($member === null) {
            return [];
        }
        $reasons = $member->getNonWarrantableReasons();
        $expires = $member->membership_expires_on?->format('Y-m-d');

        return [[
            'entity_id' => (int)$member->id,
            'member_id' => (int)$member->id,
            'cells' => [
                'sca_name' => (string)$member->sca_name,
                'legal_name' => trim($member->first_name . ' ' . $member->last_name),
                'membership_number' => (string)$member->membership_number,
                'membership_expires_on' => self::day($expires),
                'warrantable' => $reasons === [] ? 'Yes' : 'No: ' . implode('; ', $reasons),
            ],
            'values' => ['membership_expires_on' => $expires, 'warrantable' => $reasons === []],
        ]];
    }

    /**
     * @param array<string, mixed> $context
     * @return list<array{entity_id: int, cells: array<string, string>, values: array<string, mixed>}>
     */
    private function reportContext(array $context): array
    {
        $branchId = (int)($context['branch_id'] ?? 0);
        $branch = $this->fetchTable('Branches')->find()->where(['Branches.id' => $branchId])->first();
        if ($branch === null) {
            return [];
        }
        $office = $this->fetchTable('Officers.Offices')->find()
            ->where(['Offices.id' => (int)($context['office_id'] ?? 0)])->first();
        $region = $branch->parent_id !== null
            ? $this->fetchTable('Branches')->find()->where(['Branches.id' => $branch->parent_id])->first()
            : null;

        $termEnd = null;
        $warrantEnd = null;
        if (isset($context['member_id'])) {
            $officer = $this->fetchTable('Officers.Officers')->find('current')
                ->contain(['CurrentWarrants'])
                ->where([
                    'Officers.member_id' => $context['member_id'],
                    'Officers.office_id' => $context['office_id'] ?? 0,
                    'Officers.branch_id' => $branchId,
                ])
                ->first();
            $termEnd = $officer?->expires_on?->format('Y-m-d');
            $warrantEnd = $officer?->current_warrant?->expires_on?->format('Y-m-d');
        }
        $start = $context['period_start'] ?? null;
        $end = $context['period_end'] ?? null;

        return [[
            'entity_id' => $branchId,
            'cells' => [
                'office' => (string)($office->name ?? ''),
                'branch' => (string)$branch->name,
                'region' => (string)($region->name ?? ''),
                'period' => $start instanceof Date && $end instanceof Date
                    ? $start->format('j M Y') . ' – ' . $end->format('j M Y') : '',
                'due_on' => ($context['due_on'] ?? null) instanceof Date ? $context['due_on']->format('j M Y') : '',
                'term_end' => self::day($termEnd),
                'warrant_expires_on' => self::day($warrantEnd),
            ],
            'values' => ['term_end' => $termEnd, 'warrant_expires_on' => $warrantEnd],
        ]];
    }

    /**
     * Gatherings, optionally with each one's waiver status.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $context
     * @param list<int>|null $ids
     * @return list<array{entity_id: int, cells: array<string, string>, values: array<string, mixed>}>
     */
    private function gatherings(array $block, array $context, ?array $ids, bool $waivers): array
    {
        $with = (array)($block['with'] ?? []);
        $contain = ['Branches', 'GatheringTypes'];
        if ($waivers || in_array('activities', $with, true)) {
            $contain[] = 'GatheringActivities';
        }
        if (in_array('steward', $with, true)) {
            $contain['GatheringStaff'] = fn(SelectQuery $q) => $q->where(['GatheringStaff.is_steward' => true]);
        }
        $query = $this->fetchTable('Gatherings')->find()
            ->contain($contain)
            ->orderBy(['Gatherings.start_date' => 'ASC', 'Gatherings.id' => 'ASC']);
        if ($ids !== null) {
            $query->where(['Gatherings.id IN' => $ids ?: [0]]);
        } elseif (($block['scope'] ?? null) === 'gathering') {
            $query->where(['Gatherings.id' => (int)($context['gathering_id'] ?? 0)]);
        } else {
            $query->where(['Gatherings.cancelled_at IS' => null]);
            $this->limitBranches($query, 'Gatherings.branch_id', $block, $context);
            $range = $this->periodRange($block, $context);
            if ($range !== null) {
                $query->where([
                    'Gatherings.start_date <=' => $range[1]->format('Y-m-d') . ' 23:59:59',
                    'Gatherings.end_date >=' => $range[0]->format('Y-m-d'),
                ]);
            }
            $filters = (array)($block['filters'] ?? []);
            $types = array_values(array_filter((array)($filters['gathering_type_ids'] ?? []), 'is_int'));
            if ($types !== []) {
                $query->where(['Gatherings.gathering_type_id IN' => $types]);
            }
            $excluded = array_values(array_filter((array)($filters['exclude_gathering_type_ids'] ?? []), 'is_int'));
            if ($excluded !== []) {
                $query->where(['Gatherings.gathering_type_id NOT IN' => $excluded]);
            }
        }
        $gatherings = $query->all()->toList();
        $requiredTypes = [];
        if ($waivers && $gatherings !== []) {
            $summary = new GatheringWaiverSummaryService();
            $requiredTypes = $summary->getRequiredTypeIdsByGathering($gatherings);
            $summary->applyMissingWaiverStatus($gatherings);
        }

        $rows = [];
        foreach ($gatherings as $gathering) {
            $start = $gathering->start_date?->format('j M Y');
            $end = $gathering->end_date?->format('j M Y');
            $cells = [
                'name' => (string)$gathering->name,
                'dates' => $start === $end ? (string)$start : $start . ' – ' . $end,
                'branch' => (string)($gathering->branch->name ?? ''),
                'type' => (string)($gathering->gathering_type->name ?? ''),
                'location' => (string)$gathering->location,
                'steward' => implode(', ', array_map(
                    fn($s) => (string)$s->sca_name,
                    (array)($gathering->gathering_staff ?? []),
                )),
                'activities' => implode(', ', array_map(
                    fn($a) => (string)$a->name,
                    (array)($gathering->gathering_activities ?? []),
                )),
            ];
            $values = [];
            if ($waivers) {
                $status = !isset($requiredTypes[(int)$gathering->id])
                    ? 'Not required'
                    : ($gathering->is_waiver_complete ? 'Complete' : 'Missing');
                $values = [
                    'waiver_status' => $status,
                    'missing' => (array)$gathering->missing_waiver_names,
                ];
                $cells['waiver_status'] = $status;
                $cells['missing'] = implode(', ', (array)$gathering->missing_waiver_names);
            }
            $rows[] = ['entity_id' => (int)$gathering->id, 'cells' => $cells, 'values' => $values];
        }

        return $rows;
    }

    /**
     * Awards given at gatherings in scope during the period, or at the report's gathering.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $context
     * @param list<int>|null $ids
     * @return list<array{entity_id: int, cells: array<string, string>, values: array<string, mixed>, member_id: int|null}>
     */
    private function bestowals(array $block, array $context, ?array $ids): array
    {
        $query = $this->fetchTable('Awards.Bestowals')->find()
            ->contain([
                'Awards' => ['fields' => ['id', 'name', 'domain_id']],
                'Gatherings' => ['fields' => ['id', 'name', 'start_date', 'branch_id']],
            ])
            ->orderBy(['Gatherings.start_date' => 'ASC', 'Awards.name' => 'ASC', 'Bestowals.member_sca_name' => 'ASC']);
        if ($ids !== null) {
            $query->where(['Bestowals.id IN' => $ids ?: [0]]);
        } else {
            $query->where(['Bestowals.lifecycle_status' => Bestowal::LIFECYCLE_GIVEN]);
            if (($block['scope'] ?? null) === 'gathering') {
                $query->where(['Bestowals.gathering_id' => (int)($context['gathering_id'] ?? 0)]);
            } else {
                $this->limitBranches($query, 'Gatherings.branch_id', $block, $context);
                $range = $this->periodRange($block, $context);
                if ($range !== null) {
                    $query->where([
                        'Gatherings.start_date <=' => $range[1]->format('Y-m-d') . ' 23:59:59',
                        'Gatherings.end_date >=' => $range[0]->format('Y-m-d'),
                    ]);
                }
            }
            $domains = array_values(array_filter((array)($block['filters']['award_domain_ids'] ?? []), 'is_int'));
            if ($domains !== []) {
                $query->where(['Awards.domain_id IN' => $domains]);
            }
        }

        $rows = [];
        foreach ($query->all() as $bestowal) {
            $given = $bestowal->bestowed_at?->format('Y-m-d') ?? $bestowal->gathering?->start_date?->format('Y-m-d');
            $rows[] = [
                'entity_id' => (int)$bestowal->id,
                'member_id' => $bestowal->member_id === null ? null : (int)$bestowal->member_id,
                'cells' => [
                    'member' => (string)$bestowal->member_sca_name,
                    'award' => (string)($bestowal->award->name ?? ''),
                    'gathering' => (string)($bestowal->gathering->name ?? ''),
                    'given_on' => self::day($given),
                ],
                'values' => ['given_on' => $given],
            ];
        }

        return $rows;
    }

    /**
     * Current approved authorizations of members whose home branch is in scope.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $context
     * @param list<int>|null $ids
     * @return list<array{entity_id: int, cells: array<string, string>, values: array<string, mixed>}>
     */
    private function authorizations(array $block, array $context, ?array $ids): array
    {
        $query = $this->fetchTable('Activities.Authorizations')->find()
            ->contain(['Members' => ['fields' => ['id', 'sca_name', 'branch_id']], 'Activities'])
            ->orderBy(['Activities.name' => 'ASC', 'Members.sca_name' => 'ASC']);
        if ($ids !== null) {
            $query->where(['Authorizations.id IN' => $ids ?: [0]]);
        } else {
            $query->find('current', effectiveDate: $context['now'] ?? null)
                ->where(['Authorizations.status' => Authorization::APPROVED_STATUS]);
            $this->limitBranches($query, 'Members.branch_id', $block, $context);
            $this->limitActivities($query, $block);
        }

        return $this->authorizationRows($query->all()->toList(), []);
    }

    /**
     * Authorizations approved in the period, optionally only by the filer.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $context
     * @param list<int>|null $ids
     * @return list<array{entity_id: int, cells: array<string, string>, values: array<string, mixed>}>
     */
    private function approvals(array $block, array $context, ?array $ids): array
    {
        $responses = $this->fetchTable('WorkflowApprovalResponses')->find()
            ->select([
                'authorization_id' => 'WorkflowInstances.entity_id',
                'responded_at' => 'WorkflowApprovalResponses.responded_at',
            ])
            ->innerJoinWith('WorkflowApprovals.WorkflowInstances')
            ->where([
                'WorkflowApprovalResponses.decision' => WorkflowApprovalResponse::DECISION_APPROVE,
                'WorkflowInstances.entity_type IN' => ['Activities', 'Activities.Authorizations'],
            ])
            ->enableHydration(false);
        if ($ids !== null) {
            $responses->where(['WorkflowInstances.entity_id IN' => $ids ?: [0]]);
        } else {
            $range = $this->periodRange($block, $context);
            if ($range !== null) {
                $responses->where([
                    'WorkflowApprovalResponses.responded_at >=' => $range[0]->format('Y-m-d'),
                    'WorkflowApprovalResponses.responded_at <=' => $range[1]->format('Y-m-d') . ' 23:59:59',
                ]);
            }
            if (!empty($block['filters']['approved_by_filer']) && isset($context['member_id'])) {
                $responses->where(['WorkflowApprovalResponses.member_id' => $context['member_id']]);
            }
        }
        $approvedOn = [];
        foreach ($responses as $row) {
            $id = (int)$row['authorization_id'];
            $date = $row['responded_at'] instanceof DateTime ? $row['responded_at']->format('Y-m-d') : null;
            if (!isset($approvedOn[$id]) || $date > $approvedOn[$id]) {
                $approvedOn[$id] = $date;
            }
        }
        if ($approvedOn === []) {
            return [];
        }

        $query = $this->fetchTable('Activities.Authorizations')->find()
            ->contain(['Members' => ['fields' => ['id', 'sca_name', 'branch_id']], 'Activities'])
            ->where(['Authorizations.id IN' => array_keys($approvedOn)])
            ->orderBy(['Activities.name' => 'ASC', 'Members.sca_name' => 'ASC']);
        if ($ids === null) {
            if (empty($block['filters']['approved_by_filer'])) {
                $this->limitBranches($query, 'Members.branch_id', $block, $context);
            }
            $this->limitActivities($query, $block);
        }

        return $this->authorizationRows($query->all()->toList(), $approvedOn);
    }

    /**
     * @param list<\Activities\Model\Entity\Authorization> $authorizations
     * @param array<int, string|null> $approvedOn Approval date by authorization id; empty for current authorizations.
     * @return list<array{entity_id: int, cells: array<string, string>, values: array<string, mixed>}>
     */
    private function authorizationRows(array $authorizations, array $approvedOn): array
    {
        $rows = [];
        foreach ($authorizations as $authorization) {
            $expires = $authorization->expires_on?->format('Y-m-d');
            $values = $approvedOn === []
                ? ['expires_on' => $expires]
                : ['approved_on' => $approvedOn[(int)$authorization->id] ?? null];
            $rows[] = [
                'entity_id' => (int)$authorization->id,
                'cells' => [
                    'member' => (string)($authorization->member->sca_name ?? ''),
                    'activity' => (string)($authorization->activity->name ?? ''),
                    'expires_on' => self::day($expires),
                    'approved_on' => self::day($values['approved_on'] ?? null),
                ],
                'values' => $values,
            ];
        }

        return $rows;
    }

    /**
     * Current officers in scope, with warrant status and term end.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $context
     * @param list<int>|null $ids
     * @return list<array{entity_id: int, cells: array<string, string>, values: array<string, mixed>}>
     */
    private function roster(array $block, array $context, ?array $ids): array
    {
        $query = $this->fetchTable('Officers.Officers')->find()
            ->contain([
                'Offices',
                'Branches',
                'Members' => ['fields' => ['id', 'sca_name']],
                'CurrentWarrants',
            ])
            ->orderBy(['Branches.name' => 'ASC', 'Offices.name' => 'ASC']);
        if ($ids !== null) {
            $query->where(['Officers.id IN' => $ids ?: [0]]);
        } else {
            $query->find('current', effectiveDate: $context['now'] ?? null);
            $this->limitBranches($query, 'Officers.branch_id', $block, $context);
            $this->limitOffices($query, $block, $context);
            if (!empty($block['filters']['deputies_only'])) {
                $query->where(['Offices.deputy_to_id IS NOT' => null]);
            }
        }

        $rows = [];
        foreach ($query->all() as $officer) {
            $termEnd = $officer->expires_on?->format('Y-m-d');
            $warrant = !$officer->office?->requires_warrant
                ? 'Not required'
                : ($officer->current_warrant !== null ? 'Current' : 'Missing');
            $rows[] = [
                'entity_id' => (int)$officer->id,
                'cells' => [
                    'office' => Officer::labelOfficeName(
                        (string)($officer->office->name ?? ''),
                        (bool)$officer->is_emergency_replacement,
                    ),
                    'branch' => (string)($officer->branch->name ?? ''),
                    'member' => (string)($officer->member->sca_name ?? ''),
                    'term_end' => self::day($termEnd),
                    'warrant_status' => $warrant,
                ],
                'values' => ['term_end' => $termEnd, 'warrant_status' => $warrant],
            ];
        }

        return $rows;
    }

    /**
     * Required offices with no current officer at each branch in scope where the office applies.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $context
     * @return list<array{entity_id: int, cells: array<string, string>, values: array<string, mixed>}>
     */
    private function vacancies(array $block, array $context): array
    {
        $branchQuery = $this->fetchTable('Branches')->find()->select(['id', 'name', 'type'])
            ->orderBy(['name' => 'ASC']);
        $scope = $this->scopeBranches($block, (int)($context['branch_id'] ?? 0));
        if ($scope !== null) {
            $branchQuery->where(['id IN' => $scope ?: [0]]);
        }
        $officeQuery = $this->fetchTable('Officers.Offices')->find()
            ->where(['Offices.required_office' => true])
            ->orderBy(['Offices.name' => 'ASC']);
        $this->limitOffices($officeQuery, $block, $context);
        $offices = $officeQuery->all()->toList();
        $branches = $branchQuery->all()->toList();
        if ($offices === [] || $branches === []) {
            return [];
        }

        $held = [];
        $current = $this->fetchTable('Officers.Officers')->find('current', effectiveDate: $context['now'] ?? null)
            ->select(['office_id', 'branch_id'])
            ->where([
                'Officers.office_id IN' => array_map(fn($o) => (int)$o->id, $offices),
                'Officers.branch_id IN' => array_map(fn($b) => (int)$b->id, $branches),
            ])
            ->enableHydration(false);
        foreach ($current as $row) {
            $held[$row['office_id'] . ':' . $row['branch_id']] = true;
        }

        $rows = [];
        foreach ($branches as $branch) {
            foreach ($offices as $office) {
                $types = $office->branch_types;
                if ($types !== [] && !in_array($branch->type, $types, true)) {
                    continue;
                }
                if (isset($held[$office->id . ':' . $branch->id])) {
                    continue;
                }
                $rows[] = [
                    'entity_id' => (int)$office->id,
                    'cells' => ['office' => (string)$office->name, 'branch' => (string)$branch->name],
                    'values' => ['branch_id' => (int)$branch->id, 'vacant' => true],
                ];
            }
        }

        return $rows;
    }

    /**
     * Expected reports of the other offices in scope for the period (a regional rollup), with whether each
     * came in. The report's own office at its own branch is left out.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $context
     * @param list<int>|null $ids
     * @return list<array{entity_id: int, cells: array<string, string>, values: array<string, mixed>}>
     */
    private function childSubmissions(array $block, array $context, ?array $ids): array
    {
        $now = $context['now'] instanceof DateTime ? $context['now'] : DateTime::now();
        $query = $this->fetchTable('Reports.Obligations')->find()
            ->contain([
                'Forms' => ['fields' => ['id', 'name']],
                'Offices' => ['fields' => ['id', 'name', 'department_id']],
                'Branches' => ['fields' => ['id', 'name']],
                'Submissions' => ['fields' => ['id', 'submitted_at']],
            ])
            ->orderBy(['Branches.name' => 'ASC', 'Offices.name' => 'ASC', 'Obligations.due_at' => 'ASC']);
        if ($ids !== null) {
            $query->where(['Obligations.id IN' => $ids ?: [0]]);
        } else {
            $query->where([
                'Obligations.status !=' => Obligation::STATUS_CANCELLED,
                'Obligations.opens_at <=' => $now,
                'NOT' => [
                    'Obligations.office_id' => (int)($context['office_id'] ?? 0),
                    'Obligations.branch_id' => (int)($context['branch_id'] ?? 0),
                ],
            ]);
            $this->limitBranches($query, 'Obligations.branch_id', $block, $context);
            $this->limitOffices($query, $block, $context);
            $forms = array_values(array_filter((array)($block['filters']['form_ids'] ?? []), 'is_int'));
            if ($forms !== []) {
                $query->where(['Obligations.form_id IN' => $forms]);
            }
            $range = $this->periodRange($block, $context);
            if ($range !== null) {
                [$start, $end] = $range;
                $query->where(['OR' => [
                    ['Obligations.period_start <=' => $end, 'Obligations.period_end >=' => $start],
                    [
                        'Obligations.period_start IS' => null,
                        'Obligations.due_at >=' => new DateTime($start->format('Y-m-d')),
                        'Obligations.due_at <' => new DateTime($end->addDays(1)->format('Y-m-d')),
                    ],
                ]]);
            }
        }

        $periods = new ReportPeriods();
        $rows = [];
        foreach ($query->all() as $obligation) {
            $submittedAt = $obligation->submission?->submitted_at;
            $status = Compliance::LABELS[Compliance::status($obligation, $submittedAt, $now)];
            $filedOn = $submittedAt === null ? null : $periods->localDate($submittedAt)->format('Y-m-d');
            $rows[] = [
                'entity_id' => (int)$obligation->id,
                'cells' => [
                    'form' => (string)($obligation->form->name ?? ''),
                    'branch' => (string)($obligation->branch->name ?? ''),
                    'office' => (string)($obligation->office->name ?? ''),
                    'period' => ReportPeriods::label($obligation->period_start, $obligation->period_end),
                    'status' => __($status),
                    'submitted_on' => self::day($filedOn),
                ],
                'values' => ['status' => $status, 'submitted_on' => $filedOn],
            ];
        }

        return $rows;
    }

    /**
     * Whether the viewer in the context may read another report a block would show: the report's own view
     * rule (`SubmissionPolicy::canView`), asked as that viewer. Without a viewer nothing is shown.
     *
     * @param array<string, mixed> $context Report context with `viewer`.
     */
    public function mayReadReport(array $context, Submission $report): bool
    {
        $viewer = $context['viewer'] ?? null;

        return $viewer instanceof KmpIdentityInterface && $viewer->checkCan('view', $report);
    }

    /**
     * Chosen answers of the last report this office filed at this branch on the same form, one row per
     * answered question. Shown only to someone who may read that report; sensitive answers are never shown.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $context
     * @param list<int>|null $ids
     * @return list<array{entity_id: int, cells: array<string, string>, values: array<string, mixed>}>
     */
    private function previousSubmission(array $block, array $context, ?array $ids): array
    {
        $submission = $this->previousReport($context, $ids);
        if ($submission === null || !$this->mayReadReport($context, $submission)) {
            return [];
        }

        $schema = (array)($submission->form_version->schema ?? []);
        $answers = (new SubmissionAnswers())->forExport($schema, (array)$submission->answers);
        $labels = [];
        foreach (FormSchema::fields($schema) as $entry) {
            $field = $entry['field'];
            if (
                is_string($field['key'] ?? null) && empty($field['sensitive'])
                && FormSchema::isInput((string)($field['type'] ?? ''))
            ) {
                $labels[$field['key']] = trim((string)($field['label'] ?? '')) ?: $field['key'];
            }
        }
        $wanted = array_values(array_filter((array)($block['filters']['question_keys'] ?? []), 'is_string'));
        $keys = $wanted === [] ? array_keys($labels) : array_values(array_intersect($wanted, array_keys($labels)));
        $period = ReportPeriods::label($submission->period_start, $submission->period_end);

        $rows = [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $answers) || $answers[$key] === null) {
                continue;
            }
            $rows[] = [
                'entity_id' => (int)$submission->id,
                'cells' => [
                    'period' => $period,
                    'question' => $labels[$key],
                    'answer' => SubmissionAnswerExport::cell($answers[$key] ?? null),
                ],
                'values' => [],
            ];
        }

        return $rows;
    }

    /**
     * The report a "previous report" block shows: the last one this office filed at this branch on the same
     * form before this one, or the saved one for a filed block. Finding it says nothing about who may read
     * it; see `mayReadReport()`.
     *
     * @param array<string, mixed> $context
     * @param list<int>|null $ids The saved report's id, for a filed block.
     */
    public function previousReport(array $context, ?array $ids): ?Submission
    {
        $submissions = $this->fetchTable('Reports.Submissions');
        $query = $submissions->find()
            ->contain(['FormVersions' => ['fields' => ['id', 'schema']]])
            ->where([
                'Submissions.status !=' => Submission::STATUS_DRAFT,
                'Submissions.submitted_at IS NOT' => null,
            ]);
        if ($ids !== null) {
            $query->where(['Submissions.id' => (int)($ids[0] ?? 0)]);
        } else {
            if (empty($context['form_id'])) {
                return null;
            }
            $query->where([
                'Submissions.form_id' => (int)$context['form_id'],
                'Submissions.office_id' => (int)($context['office_id'] ?? 0),
                'Submissions.branch_id' => (int)($context['branch_id'] ?? 0),
            ])->orderBy(['Submissions.submitted_at' => 'DESC', 'Submissions.id' => 'DESC']);
            if (!empty($context['obligation_id'])) {
                $query->where(['OR' => [
                    'Submissions.obligation_id IS' => null,
                    'Submissions.obligation_id !=' => (int)$context['obligation_id'],
                ]]);
            }
            if (!empty($context['submission_id'])) {
                $query->where(['Submissions.id !=' => (int)$context['submission_id']]);
            }
            if ($context['period_start'] instanceof Date) {
                $query->where(['OR' => [
                    'Submissions.period_start IS' => null,
                    'Submissions.period_start <' => $context['period_start'],
                ]]);
            }
        }
        /** @var \Reports\Model\Entity\Submission|null $submission */
        $submission = $query->first();

        return $submission;
    }

    /**
     * A stored ISO date as display text.
     */
    public static function day(?string $iso): string
    {
        if ($iso === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $iso)) {
            return (string)$iso;
        }

        return (new Date($iso))->format('j M Y');
    }

    /**
     * @param array<string, mixed> $block
     * @param array<string, mixed> $context
     */
    private function limitBranches(SelectQuery $query, string $column, array $block, array $context): void
    {
        $branches = $this->scopeBranches($block, (int)($context['branch_id'] ?? 0));
        if ($branches !== null) {
            $query->where([$column . ' IN' => $branches ?: [0]]);
        }
    }

    /**
     * @param array<string, mixed> $block
     */
    private function limitActivities(SelectQuery $query, array $block): void
    {
        $activities = array_values(array_filter((array)($block['filters']['activity_ids'] ?? []), 'is_int'));
        if ($activities !== []) {
            $query->where(['Authorizations.activity_id IN' => $activities]);
        }
    }

    /**
     * Office filters. `own_deputies` and `reports_to_own_office` follow the report's own office, so a
     * form can use them in any kingdom without naming offices by id.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $context
     */
    private function limitOffices(SelectQuery $query, array $block, array $context): void
    {
        $filters = (array)($block['filters'] ?? []);
        $ownOffice = (int)($context['office_id'] ?? 0);
        if (!empty($filters['own_deputies'])) {
            $query->where(['Offices.deputy_to_id' => $ownOffice]);
        }
        if (!empty($filters['reports_to_own_office'])) {
            $query->where(['Offices.reports_to_id' => $ownOffice]);
        }
        $offices = array_values(array_filter((array)($filters['office_ids'] ?? []), 'is_int'));
        if ($offices !== []) {
            $query->where(['Offices.id IN' => $offices]);
        }
        $departments = array_values(array_filter((array)($filters['department_ids'] ?? []), 'is_int'));
        if ($departments !== []) {
            $query->where(['Offices.department_id IN' => $departments]);
        }
    }
}
