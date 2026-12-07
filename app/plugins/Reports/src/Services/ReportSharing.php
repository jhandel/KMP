<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\Member;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Submission;

/**
 * Who a report is shared with beyond its own office tree (design sections 10 and 11): the members its people
 * chose to tell (`reports_submission_shares`), and whoever holds an office the submitted report was sent to
 * (`reports_submission_recipients`). Both get the submitted email and read the report in KMP, without its
 * sensitive answers, and only while it is submitted: not a draft, and not while it is back with the filer
 * for changes. `SubmissionPolicy` and the reports list ask here, so a page and the list agree.
 */
final class ReportSharing
{
    use LocatorAwareTrait;

    /** Most members one report can be shared with. */
    public const MAX_MEMBERS = 20;

    /** Recipient record: a member told after the report was submitted. */
    public const EVENT_SHARED = 'shared';

    /** Recipient record: a member someone chose to tell. */
    public const REASON_ADDED = 'added';

    public const ADDED = 'added';
    public const ALREADY = 'already';
    public const FULL = 'full';

    /**
     * Member ids for the public ids a member search posts: members that exist and are not deactivated, in
     * the order given, without repeats and at most `MAX_MEMBERS`. Row ids are not taken, so a member can
     * only be named by someone who found them in the search.
     *
     * @param mixed $posted Posted list.
     * @param int|null $exceptMemberId A member to leave out (the filer, who is told anyway).
     * @return list<int>
     */
    public function resolve(mixed $posted, ?int $exceptMemberId = null): array
    {
        $values = [];
        foreach (is_array($posted) ? $posted : [$posted] as $value) {
            if (is_scalar($value) && trim((string)$value) !== '') {
                $values[] = trim((string)$value);
            }
        }
        if ($values === []) {
            return [];
        }
        $byValue = [];
        $rows = $this->fetchTable('Members')->find()
            ->select(['Members.id', 'Members.public_id'])
            ->where([
                'Members.status <>' => Member::STATUS_DEACTIVATED,
                'Members.public_id IN' => array_values(array_unique($values)),
            ])
            ->enableHydration(false)
            ->all();
        foreach ($rows as $row) {
            $byValue[(string)$row['public_id']] = (int)$row['id'];
        }
        $resolved = [];
        foreach ($values as $value) {
            $id = $byValue[$value] ?? null;
            if ($id !== null && $id !== $exceptMemberId) {
                $resolved[$id] = $id;
            }
        }

        return array_slice(array_values($resolved), 0, self::MAX_MEMBERS);
    }

    /**
     * Ids of the members a report is shared with, oldest first.
     *
     * @return list<int>
     */
    public function memberIds(int $submissionId): array
    {
        return array_map('intval', $this->fetchTable('Reports.SubmissionShares')->find()
            ->select(['member_id'])
            ->where(['submission_id' => $submissionId])
            ->orderBy(['id' => 'ASC'])
            ->all()
            ->extract('member_id')
            ->toList());
    }

    /**
     * The members a report is shared with, for showing and for email.
     *
     * @param list<int>|null $memberIds Show these members instead (a list posted but not saved yet).
     * @return list<array{id: int, public_id: string, name: string, email: string, added_by: string|null, added_on: \Cake\I18n\DateTime|null}>
     */
    public function members(int $submissionId, ?array $memberIds = null): array
    {
        if ($memberIds !== null) {
            if ($memberIds === []) {
                return [];
            }
            $rows = $this->fetchTable('Members')->find()
                ->select(['id', 'public_id', 'sca_name', 'email_address'])
                ->where(['id IN' => $memberIds])
                ->all()
                ->indexBy('id')
                ->toArray();
            $members = [];
            foreach ($memberIds as $id) {
                if (isset($rows[$id])) {
                    $members[] = $this->describe($rows[$id], null, null);
                }
            }

            return $members;
        }
        $shares = $this->fetchTable('Reports.SubmissionShares')->find()
            ->contain([
                'Members' => ['fields' => ['id', 'public_id', 'sca_name', 'email_address']],
                'AddedByMembers' => ['fields' => ['id', 'sca_name']],
            ])
            ->where(['SubmissionShares.submission_id' => $submissionId])
            ->orderBy(['SubmissionShares.id' => 'ASC'])
            ->all();
        $members = [];
        foreach ($shares as $share) {
            $members[] = $this->describe($share->member, $share->added_by_member?->sca_name, $share->created);
        }

        return $members;
    }

    /**
     * Make the report's shared members exactly this list (a filing page's list on save or submit). Members
     * already there keep who added them and when.
     *
     * @param list<int> $memberIds From `resolve()`.
     */
    public function replace(Submission $submission, array $memberIds, int $actorId): void
    {
        $table = $this->fetchTable('Reports.SubmissionShares');
        $current = $this->memberIds((int)$submission->id);
        $gone = array_values(array_diff($current, $memberIds));
        if ($gone !== []) {
            $table->deleteAll(['submission_id' => $submission->id, 'member_id IN' => $gone]);
        }
        foreach (array_diff($memberIds, $current) as $memberId) {
            $this->insert($submission, (int)$memberId, $actorId);
        }
    }

    /**
     * Share a report with one more member.
     *
     * @return string `ADDED`, `ALREADY` when they are on the list, or `FULL` when the list is at its limit.
     */
    public function add(Submission $submission, int $memberId, int $actorId): string
    {
        $current = $this->memberIds((int)$submission->id);
        if (in_array($memberId, $current, true)) {
            return self::ALREADY;
        }
        if (count($current) >= self::MAX_MEMBERS) {
            return self::FULL;
        }
        $this->insert($submission, $memberId, $actorId);

        return self::ADDED;
    }

    /**
     * Stop sharing a report with a member.
     *
     * @return bool Whether they were on the list.
     */
    public function remove(Submission $submission, int $memberId): bool
    {
        return $this->fetchTable('Reports.SubmissionShares')
            ->deleteAll(['submission_id' => $submission->id, 'member_id' => $memberId]) > 0;
    }

    /**
     * Whether a filed report was shared with the member: someone chose to tell them, or they hold an office
     * the submitted report was sent to. Only a submitted report is shared: a draft is private, and a report
     * returned for changes is a working copy again until it is sent back in.
     */
    public function isToldAbout(KmpIdentityInterface $user, Submission $submission, OversightScope $scope): bool
    {
        if ($submission->status !== Submission::STATUS_SUBMITTED) {
            return false;
        }
        $shared = $this->fetchTable('Reports.SubmissionShares')->exists([
            'submission_id' => $submission->id,
            'member_id' => (int)$user->getIdentifier(),
        ]);
        if ($shared) {
            return true;
        }
        $seats = $this->seatConditions($scope->heldSeats($user), 'SubmissionRecipients');

        return $seats !== [] && $this->fetchTable('Reports.SubmissionRecipients')->exists([
            'SubmissionRecipients.submission_id' => $submission->id,
            'SubmissionRecipients.event' => 'submitted',
            'OR' => $seats,
        ]);
    }

    /**
     * Conditions matching the reports shared with the member, for a submissions query: submitted reports
     * only, as in `isToldAbout()`.
     *
     * @param string $alias Submissions alias.
     * @return list<array<string, mixed>>
     */
    public function conditions(KmpIdentityInterface $user, string $alias, OversightScope $scope): array
    {
        $submitted = [$alias . '.status' => Submission::STATUS_SUBMITTED];
        $conditions = [$submitted + [
            $alias . '.id IN' => $this->fetchTable('Reports.SubmissionShares')->find()
                ->select(['SubmissionShares.submission_id'])
                ->where(['SubmissionShares.member_id' => (int)$user->getIdentifier()]),
        ]];
        $seats = $this->seatConditions($scope->heldSeats($user), 'SubmissionRecipients');
        if ($seats !== []) {
            $conditions[] = $submitted + [
                $alias . '.id IN' => $this->fetchTable('Reports.SubmissionRecipients')->find()
                    ->select(['SubmissionRecipients.submission_id'])
                    ->where(['SubmissionRecipients.event' => 'submitted', 'OR' => $seats]),
            ];
        }

        return $conditions;
    }

    /**
     * Who was told the report was submitted, newest record of each recipient, in the order they were told.
     *
     * @return list<array{reason: string, label: string, emailed: bool, told_on: \Cake\I18n\DateTime, member_id: int|null}>
     */
    public function told(int $submissionId): array
    {
        $rows = $this->fetchTable('Reports.SubmissionRecipients')->find()
            ->contain([
                'Offices' => ['fields' => ['id', 'name']],
                'Branches' => ['fields' => ['id', 'name']],
                'Members' => ['fields' => ['id', 'sca_name']],
            ])
            ->where([
                'SubmissionRecipients.submission_id' => $submissionId,
                'SubmissionRecipients.event IN' => ['submitted', self::EVENT_SHARED],
            ])
            ->orderBy(['SubmissionRecipients.id' => 'ASC'])
            ->all();
        $told = [];
        foreach ($rows as $row) {
            if ($row->member_id !== null) {
                $key = 'member:' . $row->member_id;
                $label = (string)($row->member->sca_name ?? '');
            } elseif ($row->office_id !== null) {
                $key = 'seat:' . $row->office_id . ':' . $row->branch_id;
                $label = ($row->office->name ?? '') . ', ' . ($row->branch->name ?? '');
            } else {
                $key = 'address:' . strtolower((string)$row->fixed_address);
                $label = (string)$row->fixed_address;
            }
            // A later record replaces an earlier one in place, so a resubmitted report keeps its order.
            $told[$key] = [
                'reason' => (string)$row->reason,
                'label' => $label,
                'emailed' => (bool)$row->emailed,
                'told_on' => $row->created,
                'member_id' => $row->member_id === null ? null : (int)$row->member_id,
            ];
        }

        return array_values($told);
    }

    /**
     * One member as the pages and the notifier use them.
     *
     * @return array{id: int, public_id: string, name: string, email: string, added_by: string|null, added_on: \Cake\I18n\DateTime|null}
     */
    private function describe(Member $member, ?string $addedBy, mixed $addedOn): array
    {
        return [
            'id' => (int)$member->id,
            'public_id' => (string)$member->public_id,
            'name' => (string)$member->sca_name,
            'email' => (string)$member->email_address,
            'added_by' => $addedBy,
            'added_on' => $addedOn,
        ];
    }

    /**
     * Add one share row.
     */
    private function insert(Submission $submission, int $memberId, int $actorId): void
    {
        $table = $this->fetchTable('Reports.SubmissionShares');
        $share = $table->newEmptyEntity();
        $share->patch([
            'submission_id' => $submission->id,
            'member_id' => $memberId,
            'added_by' => $actorId > 0 ? $actorId : null,
        ], ['guard' => false]);
        $table->saveOrFail($share);
    }

    /**
     * One condition per office seat.
     *
     * @param list<array{office_id: int, branch_id: int}> $seats
     * @return list<array<string, int>>
     */
    private function seatConditions(array $seats, string $alias): array
    {
        return array_map(fn(array $seat): array => [
            $alias . '.office_id' => $seat['office_id'],
            $alias . '.branch_id' => $seat['branch_id'],
        ], $seats);
    }
}
