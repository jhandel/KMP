<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\ORM\Locator\LocatorAwareTrait;
use Officers\Services\OfficeContactAddress;
use Officers\Services\ReportingChain;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Submission;

/**
 * Who receives a submitted report, other than its filer and the members its people chose to tell (design
 * section 10): the owning office, the office directly above it (and every office above that when the schedule
 * says `immediate`), then the schedule's and the form's extra recipients whose conditions hold. An office
 * above that has no address to write to, such as a vacant one, is passed over for the next one up
 * (`uplines`). The notifier sends to this list, and the filer's preview and the designer's routing tester
 * show it, so all three agree.
 */
final class ReportRecipients
{
    use LocatorAwareTrait;

    private ReportRouting $routing;

    private OfficeContactAddress $addresses;

    private ReportingChain $chain;

    /**
     * Office names by id.
     *
     * @var array<int, string>
     */
    private array $officeNames = [];

    /**
     * @param \Reports\Services\ReportRouting|null $routing Branch lookups.
     * @param \Officers\Services\OfficeContactAddress|null $addresses Office addresses.
     * @param \Officers\Services\ReportingChain|null $chain Reporting chain.
     */
    public function __construct(
        ?ReportRouting $routing = null,
        ?OfficeContactAddress $addresses = null,
        ?ReportingChain $chain = null,
    ) {
        $this->chain = $chain ?? new ReportingChain();
        $this->routing = $routing ?? new ReportRouting($this->chain);
        $this->addresses = $addresses ?? new OfficeContactAddress();
    }

    /**
     * Everyone the report goes to, in order, without repeats of the same office or mailbox.
     *
     * Each entry has a `reason` (owning, upline, extra or conditional), a `label` for people, an `address`
     * (null when the office has none) and either an office seat or a `fixed_address`.
     *
     * @param array{office_id: int, branch_id: int} $owner Owning office and branch.
     * @param string $uplineNotice `immediate`, `digest` or `none`, for offices above the direct upline.
     * @param list<array<string, mixed>> $extras Stored extra recipients (the schedule's, then the form's).
     * @param array<string, mixed> $answers The report's answers.
     * @return list<array{reason: string, label: string, address: string|null, office_id?: int, branch_id?: int, fixed_address?: string}>
     */
    public function forReport(array $owner, string $uplineNotice, array $extras, array $answers): array
    {
        $recipients = [];
        $this->addSeat($recipients, 'owning', $owner['office_id'], $owner['branch_id']);
        $uplines = $this->uplines($owner['office_id'], $owner['branch_id']);
        $above = $uplineNotice === 'immediate'
            ? array_merge($uplines['direct'], $uplines['higher'])
            : $uplines['direct'];
        foreach ($above as $seat) {
            $this->addSeat($recipients, 'upline', $seat['office_id'], $seat['branch_id']);
        }
        foreach ($extras as $extra) {
            if (!is_array($extra)) {
                continue;
            }
            $conditional = isset($extra['when']);
            if ($conditional && !$this->holds($extra['when'], $owner['branch_id'], $answers)) {
                continue;
            }
            $reason = $conditional ? 'conditional' : 'extra';
            if (isset($extra['address'])) {
                $address = trim((string)$extra['address']);
                $key = 'address:' . strtolower($address);
                if ($address !== '' && !isset($recipients[$key])) {
                    $recipients[$key] = [
                        'reason' => $reason,
                        'label' => (string)($extra['label'] ?? $address),
                        'address' => $address,
                        'fixed_address' => $address,
                    ];
                }
                continue;
            }
            $seat = $this->extraSeat($extra, $owner['branch_id'], $answers);
            if ($seat !== null) {
                $this->addSeat($recipients, $reason, $seat['office_id'], $seat['branch_id']);
            }
        }

        return array_values($recipients);
    }

    /**
     * The offices above an office at a branch, split by how they hear about its reports. `direct` runs from
     * the office directly above up to the first office with an address to write to, so a vacant office
     * never leaves a report with nobody above told. `higher` is every office above that: the daily digest's
     * readers.
     *
     * @return array{direct: list<array{office_id: int, branch_id: int}>, higher: list<array{office_id: int, branch_id: int}>}
     */
    public function uplines(int $officeId, int $branchId): array
    {
        $chain = $this->chain->above($officeId, $branchId);
        foreach ($chain as $i => $seat) {
            if ($this->addresses->forSeat($seat['office_id'], $seat['branch_id']) !== null) {
                return ['direct' => array_slice($chain, 0, $i + 1), 'higher' => array_slice($chain, $i + 1)];
            }
        }

        return ['direct' => $chain, 'higher' => []];
    }

    /**
     * Where a catalog report would go with these answers: its owning office (null when it can't be worked out
     * yet) and everyone it would be sent to.
     *
     * @param array<string, mixed> $answers Answers so far.
     * @return array{owner: array{office_id: int, branch_id: int}|null, recipients: list<array<string, mixed>>}
     */
    public function previewCatalog(Form $form, Submission $submission, array $answers): array
    {
        $seat = ($form->anchor['type'] ?? null) === 'office' && $submission->office_id !== null
            ? ['office_id' => (int)$submission->office_id, 'branch_id' => (int)$submission->branch_id]
            : null;

        return $this->previewAt($form, $this->routing->anchorBranchId($form, $submission, $answers), $answers, $seat);
    }

    /**
     * Where a catalog report about a branch would go with these answers, as the routing tester shows it.
     *
     * @param array<string, mixed> $answers Sample answers.
     * @param array{office_id: int, branch_id: int}|null $seat The office filed as, for an office anchor.
     * @return array{owner: array{office_id: int, branch_id: int}|null, recipients: list<array<string, mixed>>}
     */
    public function previewAt(Form $form, ?int $anchorBranchId, array $answers, ?array $seat = null): array
    {
        $owner = $this->routing->owner($form, $anchorBranchId, $answers, $seat);
        if ($owner === null) {
            return ['owner' => null, 'recipients' => []];
        }
        $extras = array_values(array_filter((array)($form->extra_recipients ?? []), 'is_array'));

        return ['owner' => $owner, 'recipients' => $this->forReport($owner, 'digest', $extras, $answers)];
    }

    /**
     * Whether an extra recipient's condition holds for a report.
     *
     * @param mixed $when Stored condition.
     * @param array<string, mixed> $answers
     */
    public function holds(mixed $when, int $owningBranchId, array $answers): bool
    {
        if (!is_array($when) || array_is_list($when)) {
            return false;
        }
        if (isset($when['all'])) {
            foreach ((array)$when['all'] as $member) {
                if (!$this->holds($member, $owningBranchId, $answers)) {
                    return false;
                }
            }

            return true;
        }
        if (isset($when['any'])) {
            foreach ((array)$when['any'] as $member) {
                if ($this->holds($member, $owningBranchId, $answers)) {
                    return true;
                }
            }

            return false;
        }
        if (isset($when['branch_type_in']) || isset($when['under_branch'])) {
            $branchId = $this->baseBranch($when, $owningBranchId, $answers);
            if ($branchId === null) {
                return false;
            }
            if (isset($when['branch_type_in'])) {
                $type = $this->routing->branch($branchId)['type'] ?? null;

                return $type !== null && in_array($type, array_map('strval', (array)$when['branch_type_in']), true);
            }
            $under = (int)$when['under_branch'];
            foreach ($this->routing->lineage($branchId) as $branch) {
                if ($branch['id'] === $under) {
                    return true;
                }
            }

            return false;
        }

        return AnswerValidator::evaluate($when, fn(string $key) => $answers[$key] ?? null);
    }

    /**
     * Where an office recipient is found, or null when its branch rule finds nowhere.
     *
     * @param array<string, mixed> $extra Stored recipient.
     * @param array<string, mixed> $answers
     * @return array{office_id: int, branch_id: int}|null
     */
    public function extraSeat(array $extra, int $owningBranchId, array $answers): ?array
    {
        $officeId = (int)($extra['office_id'] ?? 0);
        $base = $this->baseBranch($extra, $owningBranchId, $answers);
        if ($officeId < 1 || $base === null) {
            return null;
        }
        $lineage = $this->routing->lineage($base);
        switch ($extra['branch'] ?? 'same_branch') {
            case 'nearest_filled_ancestor':
                foreach ($lineage as $branch) {
                    if ($this->routing->isFilled($officeId, $branch['id'])) {
                        return ['office_id' => $officeId, 'branch_id' => $branch['id']];
                    }
                }

                return null;
            case 'ancestor_of_type':
                foreach ($lineage as $branch) {
                    if ($branch['type'] === ($extra['branch_type'] ?? null)) {
                        return ['office_id' => $officeId, 'branch_id' => $branch['id']];
                    }
                }

                return null;
            case 'kingdom':
                $top = end($lineage);

                return $top === false ? null : ['office_id' => $officeId, 'branch_id' => $top['id']];
        }

        return ['office_id' => $officeId, 'branch_id' => $base];
    }

    /**
     * The branch a recipient or condition starts from: a branch question's answer, or the owning branch.
     *
     * @param array<string, mixed> $entry Stored recipient or condition.
     * @param array<string, mixed> $answers
     */
    private function baseBranch(array $entry, int $owningBranchId, array $answers): ?int
    {
        $field = (string)($entry['field'] ?? '');
        if ($field === '') {
            return $owningBranchId;
        }
        $picked = $answers[$field] ?? null;
        if (is_string($picked) && ctype_digit($picked)) {
            $picked = (int)$picked;
        }

        return is_int($picked) && $picked > 0 && $this->routing->branch($picked) !== null ? $picked : null;
    }

    /**
     * Add an office seat once.
     *
     * @param array<string, array<string, mixed>> $recipients
     */
    private function addSeat(array &$recipients, string $reason, int $officeId, int $branchId): void
    {
        $key = 'seat:' . $officeId . ':' . $branchId;
        if (isset($recipients[$key])) {
            return;
        }
        $recipients[$key] = [
            'reason' => $reason,
            'label' => $this->officeName($officeId) . ', ' . ($this->routing->branch($branchId)['name'] ?? ''),
            'address' => $this->addresses->forSeat($officeId, $branchId),
            'office_id' => $officeId,
            'branch_id' => $branchId,
        ];
    }

    /**
     * An office's name.
     */
    private function officeName(int $officeId): string
    {
        if (!isset($this->officeNames[$officeId])) {
            $row = $this->fetchTable('Officers.Offices')->find()
                ->select(['name'])
                ->where(['id' => $officeId])
                ->enableHydration(false)
                ->first();
            $this->officeNames[$officeId] = (string)($row['name'] ?? '');
        }

        return $this->officeNames[$officeId];
    }
}
