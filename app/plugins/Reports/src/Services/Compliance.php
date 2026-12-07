<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\Database\Expression\IdentifierExpression;
use Cake\Database\Expression\QueryExpression;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;
use InvalidArgumentException;
use Reports\Model\Entity\Obligation;

/**
 * Whether expected reports came in (design sections 4 and 10). "Overdue" and "filed late" are worked out
 * from dates, never stored: an obligation is overdue while it is open past `due_at`, and a report is late
 * when it was submitted after `due_at`. A returned report reopens its obligation, so it counts as open or
 * overdue again until it is resubmitted.
 *
 * One state is an exception rather than an outcome: a report removed whole while it was returned
 * (`Obligation::STATUS_REPORT_REMOVED`) can never be sent again, so it is listed as "Removed while returned"
 * and never as overdue or filed.
 */
final class Compliance
{
    use LocatorAwareTrait;

    public const NOT_DUE = 'not_due';
    public const OVERDUE = 'overdue';
    public const ON_TIME = 'on_time';
    public const LATE = 'late';
    public const EXCUSED = 'excused';
    public const REMOVED = 'removed';

    /** Status => label, in the order the compliance view shows them. */
    public const LABELS = [
        self::OVERDUE => 'Overdue',
        self::NOT_DUE => 'Not due yet',
        self::LATE => 'Filed late',
        self::ON_TIME => 'Filed on time',
        self::EXCUSED => 'Excused',
        self::REMOVED => 'Removed while returned',
    ];

    /** Bootstrap badge class per status; the label always says the status too. */
    public const BADGES = [
        self::OVERDUE => 'text-bg-danger',
        self::NOT_DUE => 'text-bg-secondary',
        self::LATE => 'text-bg-warning',
        self::ON_TIME => 'text-bg-success',
        self::EXCUSED => 'text-bg-light border',
        self::REMOVED => 'text-bg-dark',
    ];

    /**
     * The status of one obligation, with its submission's `submitted_at` when it has been filed.
     */
    public static function status(Obligation $obligation, ?DateTime $submittedAt, ?DateTime $now = null): string
    {
        $now ??= DateTime::now();

        return match ($obligation->status) {
            Obligation::STATUS_EXCUSED => self::EXCUSED,
            Obligation::STATUS_REPORT_REMOVED => self::REMOVED,
            Obligation::STATUS_SUBMITTED => $submittedAt !== null && $obligation->due_at !== null
                && $submittedAt > $obligation->due_at ? self::LATE : self::ON_TIME,
            default => $obligation->due_at !== null && $obligation->due_at < $now ? self::OVERDUE : self::NOT_DUE,
        };
    }

    /**
     * Limit an obligations query (alias `Obligations`, with `Submissions` contained) to one status.
     */
    public static function whereStatus(SelectQuery $query, string $status, ?DateTime $now = null): SelectQuery
    {
        $now ??= DateTime::now();

        return match ($status) {
            self::OVERDUE => $query->where([
                'Obligations.status IN' => [Obligation::STATUS_OPEN, Obligation::STATUS_UPCOMING],
                'Obligations.due_at <' => $now,
            ]),
            self::NOT_DUE => $query->where([
                'Obligations.status IN' => [Obligation::STATUS_OPEN, Obligation::STATUS_UPCOMING],
                'Obligations.due_at >=' => $now,
            ]),
            self::ON_TIME => $query->where([
                'Obligations.status' => Obligation::STATUS_SUBMITTED,
                fn(QueryExpression $exp) => $exp->lte(
                    'Submissions.submitted_at',
                    new IdentifierExpression('Obligations.due_at'),
                ),
            ]),
            self::LATE => $query->where([
                'Obligations.status' => Obligation::STATUS_SUBMITTED,
                fn(QueryExpression $exp) => $exp->gt(
                    'Submissions.submitted_at',
                    new IdentifierExpression('Obligations.due_at'),
                ),
            ]),
            self::EXCUSED => $query->where(['Obligations.status' => Obligation::STATUS_EXCUSED]),
            self::REMOVED => $query->where(['Obligations.status' => Obligation::STATUS_REPORT_REMOVED]),
            default => throw new InvalidArgumentException('Unknown compliance status: ' . $status),
        };
    }

    /**
     * Obligations the compliance view lists: scheduled and triggered reports, not cancelled ones, that
     * have opened.
     */
    public function baseQuery(?DateTime $now = null): SelectQuery
    {
        $now ??= DateTime::now();

        return $this->fetchTable('Reports.Obligations')->find()
            ->contain(['Forms', 'Offices', 'Branches', 'Submissions'])
            ->where([
                'Obligations.status !=' => Obligation::STATUS_CANCELLED,
                'Obligations.opens_at <=' => $now,
            ]);
    }

    /**
     * Count of obligations per status for a (scoped) query from `baseQuery()`.
     *
     * @return array<string, int>
     */
    public function counts(SelectQuery $query, ?DateTime $now = null): array
    {
        $now ??= DateTime::now();
        $counts = [];
        foreach (array_keys(self::LABELS) as $status) {
            $counts[$status] = self::whereStatus(clone $query, $status, $now)->count();
        }

        return $counts;
    }

    /**
     * Overdue reports per seat, for rosters: "office:branch" => count.
     *
     * @param list<array{0: int, 1: int}> $seats Office and branch ids.
     * @return array<string, int>
     */
    public function overdueBySeat(array $seats, ?DateTime $now = null): array
    {
        if ($seats === []) {
            return [];
        }
        $now ??= DateTime::now();
        $or = [];
        foreach ($seats as [$officeId, $branchId]) {
            $or[] = ['Obligations.office_id' => (int)$officeId, 'Obligations.branch_id' => (int)$branchId];
        }
        $rows = $this->fetchTable('Reports.Obligations')->find()
            ->select([
                'office_id' => 'Obligations.office_id',
                'branch_id' => 'Obligations.branch_id',
                'overdue' => $this->fetchTable('Reports.Obligations')->find()->func()->count('*'),
            ])
            ->where([
                'Obligations.status IN' => [Obligation::STATUS_OPEN, Obligation::STATUS_UPCOMING],
                'Obligations.due_at <' => $now,
                'OR' => $or,
            ])
            ->groupBy(['Obligations.office_id', 'Obligations.branch_id'])
            ->enableHydration(false)
            ->all();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int)$row['office_id'] . ':' . (int)$row['branch_id']] = (int)$row['overdue'];
        }

        return $counts;
    }

    /**
     * Reports of an office at a branch that came due between two instants and are still missing, oldest
     * first. Used to warn a warrant approver about an officer's term.
     *
     * @return list<\Reports\Model\Entity\Obligation>
     */
    public function missedBetween(int $officeId, int $branchId, DateTime $from, ?DateTime $until = null): array
    {
        $until ??= DateTime::now();

        return $this->fetchTable('Reports.Obligations')->find()
            ->contain(['Forms'])
            ->where([
                'Obligations.office_id' => $officeId,
                'Obligations.branch_id' => $branchId,
                'Obligations.status IN' => [Obligation::STATUS_OPEN, Obligation::STATUS_UPCOMING],
                'Obligations.due_at >=' => $from,
                'Obligations.due_at <' => $until,
            ])
            ->orderBy(['Obligations.due_at' => 'ASC'])
            ->all()
            ->toList();
    }
}
