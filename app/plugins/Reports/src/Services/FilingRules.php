<?php
declare(strict_types=1);

namespace Reports\Services;

use Activities\Model\Entity\Authorization;
use App\KMP\KmpIdentityInterface;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Trigger;

/**
 * Who may file a catalog form (design section 12). A member who matches any of the form's filing rules sees it
 * under File a report, and the server checks again when they start and submit it. The first rule that matches
 * gives the capacity recorded on the report.
 */
final class FilingRules
{
    use LocatorAwareTrait;

    /**
     * Current positions by member, loaded on first use.
     *
     * @var array<int, list<array{office_id: int, branch_id: int, is_emergency_replacement: bool, deputy_to_id: int|null, department_id: int|null, requires_warrant: bool, branch_type: string|null, warranted: bool}>>
     */
    private array $positions = [];

    private ?ResponsibleStaff $staff = null;

    /**
     * Catalog forms the member can file now, by name, with the capacity each gives them.
     *
     * @return list<array{form: \Reports\Model\Entity\Form, capacity: string}>
     */
    public function catalogFor(KmpIdentityInterface $user, ?DateTime $now = null): array
    {
        $forms = $this->fetchTable('Reports.Forms')->find()
            ->where([
                'Forms.catalog_enabled' => true,
                'Forms.current_version_id IS NOT' => null,
                'Forms.retired_at IS' => null,
            ])
            ->orderBy(['Forms.category' => 'ASC', 'Forms.name' => 'ASC'])
            ->all();
        $result = [];
        foreach ($forms as $form) {
            $capacity = $this->capacityFor($user, $form, $now);
            if ($capacity !== null) {
                $result[] = ['form' => $form, 'capacity' => $capacity];
            }
        }

        return $result;
    }

    /**
     * Whether the member may file the form from the catalog, and as what: the capacity of the first rule that
     * matches, or null.
     *
     * @return string|null One of `Submission::CAPACITIES` keys.
     */
    public function capacityFor(KmpIdentityInterface $user, Form $form, ?DateTime $now = null): ?string
    {
        if (!$form->catalog_enabled || $form->current_version_id === null || $form->isRetired()) {
            return null;
        }
        foreach ((array)($form->filing_rules ?? []) as $rule) {
            $capacity = is_array($rule) ? $this->match($user, $rule, $now) : null;
            if ($capacity !== null) {
                return $capacity;
            }
        }

        return null;
    }

    /**
     * Offices the member can file a form with an office anchor as: their current positions that a
     * `holds_office` rule allows, or every current position when another rule let them in.
     *
     * @return list<array{office_id: int, branch_id: int}>
     */
    public function officeSeats(KmpIdentityInterface $user, Form $form, ?DateTime $now = null): array
    {
        $seats = [];
        foreach ($this->seatPositions($user, $form, $now) as $position) {
            $seats[$position['seat_office_id'] . ':' . $position['branch_id']] = [
                'office_id' => $position['seat_office_id'],
                'branch_id' => $position['branch_id'],
            ];
        }

        return array_values($seats);
    }

    /**
     * The capacity the member files an office-anchored form in as one seat (an office at a branch), or null
     * when that seat is not one of theirs: they never held it, or have left it since the report was started.
     *
     * @param array{office_id: int, branch_id: int} $seat The office and branch chosen when the report started.
     * @return string|null One of `Submission::CAPACITIES` keys.
     */
    public function seatCapacity(KmpIdentityInterface $user, Form $form, array $seat, ?DateTime $now = null): ?string
    {
        if ($this->capacityFor($user, $form, $now) === null) {
            return null;
        }
        foreach ($this->seatPositions($user, $form, $now) as $position) {
            if (
                $position['seat_office_id'] !== (int)$seat['office_id']
                || $position['branch_id'] !== (int)$seat['branch_id']
            ) {
                continue;
            }
            if ($position['is_emergency_replacement']) {
                return 'emergency_replacement';
            }

            return $position['deputy_to_id'] !== null ? 'deputy' : 'officer';
        }

        return null;
    }

    /**
     * The member's current positions that give them a seat on an office-anchored form, primary assignments
     * first. A deputy's seat is the office they deputise for.
     *
     * @return list<array{seat_office_id: int, branch_id: int, is_emergency_replacement: bool, deputy_to_id: int|null}>
     */
    private function seatPositions(KmpIdentityInterface $user, Form $form, ?DateTime $now): array
    {
        $memberId = (int)$user->getIdentifier();
        $rules = array_values(array_filter((array)($form->filing_rules ?? []), 'is_array'));
        $officeRules = array_values(array_filter($rules, fn(array $rule) => ($rule['type'] ?? '') === 'holds_office'));
        $anyPosition = $officeRules === [];
        foreach ($rules as $rule) {
            if (!$anyPosition && ($rule['type'] ?? '') !== 'holds_office') {
                $anyPosition = $this->match($user, $rule, $now) !== null;
            }
        }
        $positions = [];
        foreach ($this->positionsOf($memberId, $now) as $position) {
            $allowed = $anyPosition;
            foreach ($officeRules as $rule) {
                $allowed = $allowed || $this->holdsOffice($position, $rule);
            }
            if (!$allowed) {
                continue;
            }
            $positions[] = [
                'seat_office_id' => (int)($position['deputy_to_id'] ?? $position['office_id']),
                'branch_id' => $position['branch_id'],
                'is_emergency_replacement' => $position['is_emergency_replacement'],
                'deputy_to_id' => $position['deputy_to_id'],
            ];
        }

        return $positions;
    }

    /**
     * One rule's capacity for the member, or null when it doesn't match.
     *
     * @param array<string, mixed> $rule Stored rule.
     */
    private function match(KmpIdentityInterface $user, array $rule, ?DateTime $now): ?string
    {
        $memberId = (int)$user->getIdentifier();
        switch ($rule['type'] ?? null) {
            case 'holds_office':
                foreach ($this->positionsOf($memberId, $now) as $position) {
                    if ($this->holdsOffice($position, $rule)) {
                        if ($position['is_emergency_replacement']) {
                            return 'emergency_replacement';
                        }

                        return $position['deputy_to_id'] !== null ? 'deputy' : 'officer';
                    }
                }

                return null;
            case 'warranted_officer':
                $departments = array_map('intval', (array)($rule['department_ids'] ?? []));
                foreach ($this->positionsOf($memberId, $now) as $position) {
                    if (
                        $position['requires_warrant'] && $position['warranted']
                        && ($departments === [] || in_array($position['department_id'], $departments, true))
                    ) {
                        return 'officer';
                    }
                }

                return null;
            case 'authorized_for_activity':
                $activities = array_map('intval', (array)($rule['activity_ids'] ?? []));
                if ($activities === []) {
                    return null;
                }
                $authorized = $this->fetchTable('Activities.Authorizations')->find('current', effectiveDate: $now)
                    ->where([
                        'Authorizations.member_id' => $memberId,
                        'Authorizations.activity_id IN' => $activities,
                        'Authorizations.status' => Authorization::APPROVED_STATUS,
                    ])
                    ->count() > 0;

                return $authorized ? 'authorized' : null;
            case 'responsible_staff':
                $this->staff ??= new ResponsibleStaff();

                return $this->staff->matchesRule(
                    $memberId,
                    Trigger::ids($rule['gathering_activity_ids'] ?? []),
                    (int)($rule['days_after'] ?? CatalogSettings::RESPONSIBLE_DAYS_DEFAULT),
                    $now,
                ) ? 'responsible_staff' : null;
            case 'any_member':
                if (empty($rule['require_membership'])) {
                    return 'member';
                }
                $row = $this->fetchTable('Members')->find()
                    ->select(['membership_expires_on'])
                    ->where(['id' => $memberId])
                    ->enableHydration(false)
                    ->first();
                $expires = $row['membership_expires_on'] ?? null;
                $today = new Date(($now ?? DateTime::now())->format('Y-m-d'));

                return $expires !== null && new Date($expires->format('Y-m-d')) >= $today ? 'member' : null;
        }

        return null;
    }

    /**
     * Whether one position satisfies a `holds_office` rule.
     *
     * @param array<string, mixed> $position Current position.
     * @param array<string, mixed> $rule Stored rule.
     */
    private function holdsOffice(array $position, array $rule): bool
    {
        $offices = array_map('intval', (array)($rule['office_ids'] ?? []));
        $departments = array_map('intval', (array)($rule['department_ids'] ?? []));
        $deputies = !empty($rule['include_deputies']);
        $isDeputy = $position['deputy_to_id'] !== null;
        $matches = in_array($position['office_id'], $offices, true)
            || ($deputies && $isDeputy && in_array($position['deputy_to_id'], $offices, true))
            || (in_array($position['department_id'], $departments, true) && ($deputies || !$isDeputy));
        $types = array_map('strval', (array)($rule['branch_types'] ?? []));

        return $matches && ($types === [] || in_array($position['branch_type'], $types, true));
    }

    /**
     * The member's current positions with what the rules need.
     *
     * @return list<array{office_id: int, branch_id: int, is_emergency_replacement: bool, deputy_to_id: int|null, department_id: int|null, requires_warrant: bool, branch_type: string|null, warranted: bool}>
     */
    private function positionsOf(int $memberId, ?DateTime $now): array
    {
        if (isset($this->positions[$memberId]) && $now === null) {
            return $this->positions[$memberId];
        }
        $rows = $this->fetchTable('Officers.Officers')->find('current', effectiveDate: $now)
            ->contain([
                'Offices' => ['fields' => [
                    'Offices.id',
                    'Offices.deputy_to_id',
                    'Offices.department_id',
                    'Offices.requires_warrant',
                ]],
                'Branches' => ['fields' => ['Branches.id', 'Branches.type']],
                'CurrentWarrants' => ['fields' => ['CurrentWarrants.id', 'CurrentWarrants.entity_id']],
            ])
            ->select(['Officers.id', 'Officers.office_id', 'Officers.branch_id', 'Officers.is_emergency_replacement'])
            ->where(['Officers.member_id' => $memberId])
            ->orderBy(['Officers.is_emergency_replacement' => 'ASC', 'Officers.start_on' => 'ASC'])
            ->all();
        $positions = [];
        foreach ($rows as $row) {
            $positions[] = [
                'office_id' => (int)$row->office_id,
                'branch_id' => (int)$row->branch_id,
                'is_emergency_replacement' => (bool)$row->is_emergency_replacement,
                'deputy_to_id' => $row->office?->deputy_to_id === null ? null : (int)$row->office->deputy_to_id,
                'department_id' => $row->office?->department_id === null ? null : (int)$row->office->department_id,
                'requires_warrant' => (bool)($row->office->requires_warrant ?? false),
                'branch_type' => $row->branch->type ?? null,
                'warranted' => $row->get('current_warrant') !== null,
            ];
        }
        if ($now === null) {
            $this->positions[$memberId] = $positions;
        }

        return $positions;
    }
}
