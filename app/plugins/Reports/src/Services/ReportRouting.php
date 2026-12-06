<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Officers\Services\ReportingChain;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Submission;

/**
 * Where a catalog report belongs (design section 12): the branch it is about (its anchor) and the office that
 * owns it. Once a report has an owning office and branch it is routed, notified and shown exactly like a
 * scheduled one.
 *
 * An office is found at the anchor branch, or at the nearest branch above it whose type the office applies to.
 * With a list of offices, each branch from the anchor up is tried with every listed office in turn, so the first
 * office that can exist nearest the anchor wins. A vacant office still owns the report.
 */
final class ReportRouting
{
    use LocatorAwareTrait;

    /** Guard against a branch tree that loops. */
    private const MAX_LEVELS = 20;

    private ReportingChain $chain;

    /**
     * Branches loaded so far.
     *
     * @var array<int, array{id: int, name: string, type: string|null, parent_id: int|null}|null>
     */
    private array $branches = [];

    /**
     * Branch types each office applies to (empty = any).
     *
     * @var array<int, list<string>|null>
     */
    private array $officeTypes = [];

    /**
     * @param \Officers\Services\ReportingChain|null $chain Reporting chain.
     */
    public function __construct(?ReportingChain $chain = null)
    {
        $this->chain = $chain ?? new ReportingChain();
    }

    /**
     * The gathering a report is about: the anchor question's answer, or the gathering chosen when it started.
     *
     * @param array<string, mixed> $answers Answers so far.
     */
    public function gatheringId(Form $form, Submission $submission, array $answers): ?int
    {
        $anchor = (array)($form->anchor ?? []);
        if (($anchor['type'] ?? null) !== 'gathering') {
            return null;
        }
        $field = (string)($anchor['field'] ?? '');
        if ($field !== '') {
            return $this->positiveInt($answers[$field] ?? null);
        }

        return $submission->gathering_id === null ? null : (int)$submission->gathering_id;
    }

    /**
     * The branch a report is about, or null until the filer has said.
     *
     * Gathering: the branch question's answer when the anchor names one, otherwise the gathering's host branch.
     * Branch: the branch question's answer, or the branch chosen when it started. Office: the branch of the
     * office the filer chose.
     *
     * @param array<string, mixed> $answers Answers so far.
     */
    public function anchorBranchId(Form $form, Submission $submission, array $answers): ?int
    {
        $anchor = (array)($form->anchor ?? []);
        switch ($anchor['type'] ?? null) {
            case 'gathering':
                $branchField = (string)($anchor['branch_field'] ?? '');
                $picked = $branchField !== '' ? $this->positiveInt($answers[$branchField] ?? null) : null;
                if ($picked !== null && $this->branch($picked) !== null) {
                    return $picked;
                }
                $gatheringId = $this->gatheringId($form, $submission, $answers);
                if ($gatheringId === null) {
                    return null;
                }
                $gathering = $this->fetchTable('Gatherings')->find()
                    ->select(['branch_id'])
                    ->where(['id' => $gatheringId])
                    ->enableHydration(false)
                    ->first();

                return $gathering === null ? null : (int)$gathering['branch_id'];
            case 'branch':
                $field = (string)($anchor['field'] ?? '');
                if ($field !== '') {
                    $picked = $this->positiveInt($answers[$field] ?? null);

                    return $picked !== null && $this->branch($picked) !== null ? $picked : null;
                }

                return $submission->anchor_branch_id === null ? null : (int)$submission->anchor_branch_id;
            case 'office':
                return $submission->anchor_branch_id === null ? null : (int)$submission->anchor_branch_id;
        }

        return null;
    }

    /**
     * The office and branch that own a catalog report, or null when they can't be worked out yet.
     *
     * @param array<string, mixed> $answers Answers so far.
     * @param array{office_id: int, branch_id: int}|null $seat The office the filer chose, for an office anchor.
     * @return array{office_id: int, branch_id: int}|null
     */
    public function owner(Form $form, ?int $anchorBranchId, array $answers, ?array $seat = null): ?array
    {
        $route = (array)($form->route_to ?? []);
        if ($route === [] || ($route['by'] ?? '') === '') {
            return $seat;
        }
        if ($anchorBranchId === null) {
            return null;
        }
        $owner = match ($route['by']) {
            'office' => $this->resolve((array)($route['office_ids'] ?? []), $anchorBranchId),
            'answer' => $this->byAnswer($route, $anchorBranchId, $answers),
            'picked_office' => $this->byPickedOffice($route, $anchorBranchId, $answers),
            default => null,
        };

        return $owner ?? $this->resolve((array)($route['fallback_office_ids'] ?? []), $anchorBranchId);
    }

    /**
     * The first listed office found at the branch or the nearest branch above where it applies.
     *
     * @param array<mixed> $officeIds Offices, in order of preference.
     * @return array{office_id: int, branch_id: int}|null
     */
    public function resolve(array $officeIds, int $branchId): ?array
    {
        $officeIds = array_values(array_filter(array_map([$this, 'positiveInt'], $officeIds)));
        if ($officeIds === []) {
            return null;
        }
        foreach ($this->lineage($branchId) as $branch) {
            foreach ($officeIds as $officeId) {
                $types = $this->typesOf($officeId);
                if ($types === null) {
                    continue;
                }
                if ($types === [] || in_array((string)$branch['type'], $types, true)) {
                    return ['office_id' => $officeId, 'branch_id' => $branch['id']];
                }
            }
        }

        return null;
    }

    /**
     * The branch and the branches above it, nearest first.
     *
     * @return list<array{id: int, name: string, type: string|null, parent_id: int|null}>
     */
    public function lineage(int $branchId): array
    {
        $lineage = [];
        $current = $branchId;
        for ($i = 0; $i < self::MAX_LEVELS && $current !== null; $i++) {
            $branch = $this->branch($current);
            if ($branch === null || isset($lineage[$branch['id']])) {
                break;
            }
            $lineage[$branch['id']] = $branch;
            $current = $branch['parent_id'];
        }

        return array_values($lineage);
    }

    /**
     * One branch's id, name, type and parent, or null when it doesn't exist.
     *
     * @return array{id: int, name: string, type: string|null, parent_id: int|null}|null
     */
    public function branch(int $branchId): ?array
    {
        if (!array_key_exists($branchId, $this->branches)) {
            $row = $this->fetchTable('Branches')->find()
                ->select(['id', 'name', 'type', 'parent_id'])
                ->where(['id' => $branchId])
                ->enableHydration(false)
                ->first();
            $this->branches[$branchId] = $row === null ? null : [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'type' => $row['type'] === null ? null : (string)$row['type'],
                'parent_id' => $row['parent_id'] === null ? null : (int)$row['parent_id'],
            ];
        }

        return $this->branches[$branchId];
    }

    /**
     * Whether someone holds the office at the branch now.
     */
    public function isFilled(int $officeId, int $branchId, ?DateTime $now = null): bool
    {
        return $this->fetchTable('Officers.Officers')->find('current', effectiveDate: $now)
            ->where(['Officers.office_id' => $officeId, 'Officers.branch_id' => $branchId])
            ->count() > 0;
    }

    /**
     * The owning office from an answer: an option's office, or an activity's office by activity or group.
     *
     * @param array<string, mixed> $route Stored route.
     * @param array<string, mixed> $answers
     * @return array{office_id: int, branch_id: int}|null
     */
    private function byAnswer(array $route, int $branchId, array $answers): ?array
    {
        $value = $answers[(string)($route['field'] ?? '')] ?? null;
        if ($value === null || is_array($value)) {
            return null;
        }
        $key = is_bool($value) ? ($value ? 'yes' : 'no') : trim((string)$value);
        $map = (array)($route['map'] ?? []);
        if (isset($map[$key])) {
            return $this->resolve((array)$map[$key], $branchId);
        }
        $groups = (array)($route['group_map'] ?? []);
        $activityId = $this->positiveInt($value);
        if ($groups !== [] && $activityId !== null) {
            $activity = $this->fetchTable('Activities.Activities')->find()
                ->select(['activity_group_id'])
                ->where(['id' => $activityId])
                ->enableHydration(false)
                ->first();
            $group = (string)($activity['activity_group_id'] ?? '');
            if ($group !== '' && isset($groups[$group])) {
                return $this->resolve((array)$groups[$group], $branchId);
            }
        }

        return null;
    }

    /**
     * The owning office from an office picker: that office at the picked (or anchor) branch, or the office
     * directly above it in the reporting chain.
     *
     * @param array<string, mixed> $route Stored route.
     * @param array<string, mixed> $answers
     * @return array{office_id: int, branch_id: int}|null
     */
    private function byPickedOffice(array $route, int $branchId, array $answers): ?array
    {
        $officeId = $this->positiveInt($answers[(string)($route['field'] ?? '')] ?? null);
        if ($officeId === null || $this->typesOf($officeId) === null) {
            return null;
        }
        $branchField = (string)($route['branch_field'] ?? '');
        $picked = $branchField !== '' ? $this->positiveInt($answers[$branchField] ?? null) : null;
        $at = $picked !== null && $this->branch($picked) !== null ? $picked : $branchId;
        $seat = $this->resolve([$officeId], $at);
        if ($seat === null || ($route['target'] ?? 'office') === 'office') {
            return $seat;
        }

        return $this->chain->upline($seat['office_id'], $seat['branch_id']);
    }

    /**
     * Branch types an office applies to: empty for any, null when the office doesn't exist.
     *
     * @return list<string>|null
     */
    private function typesOf(int $officeId): ?array
    {
        if (!array_key_exists($officeId, $this->officeTypes)) {
            /** @var \Officers\Model\Entity\Office|null $office */
            $office = $this->fetchTable('Officers.Offices')->find()
                ->select(['id', 'applicable_branch_types'])
                ->where(['id' => $officeId])
                ->first();
            $this->officeTypes[$officeId] = $office === null
                ? null
                : array_values(array_map('strval', (array)$office->branch_types));
        }

        return $this->officeTypes[$officeId];
    }

    /**
     * A positive whole number from an answer or setting, or null.
     */
    private function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit($value) && (int)$value > 0) {
            return (int)$value;
        }

        return null;
    }
}
