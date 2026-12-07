<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\TimezoneHelper;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use DateTimeZone;
use InvalidArgumentException;
use Reports\Model\Entity\Schedule;

/**
 * Report periods and their dates for a schedule, worked out in the kingdom's time zone and returned in UTC
 * (design section 8). A report due on the 10th is due at the end of the 10th, kingdom time.
 *
 * Calendar cadences count months from the schedule's anchor month. The per-warrant-period cadence uses the
 * kingdom's warrant periods, which are entered by hand: where none covers a date, there is no period.
 *
 * @phpstan-type Period array{period_start: \Cake\I18n\Date, period_end: \Cake\I18n\Date, opens_at: \Cake\I18n\DateTime, due_at: \Cake\I18n\DateTime, due_on: \Cake\I18n\Date, warrant_period_id: int|null}
 */
final class ReportPeriods
{
    use LocatorAwareTrait;

    private DateTimeZone $zone;

    /**
     * @var list<array{id: int, start: \Cake\I18n\Date, end: \Cake\I18n\Date}>|null
     */
    private ?array $warrantPeriods = null;

    /**
     * @param string|null $timezone Kingdom time zone; defaults to the app time zone.
     */
    public function __construct(?string $timezone = null)
    {
        $this->zone = new DateTimeZone($timezone ?? TimezoneHelper::getAppTimezone() ?? 'UTC');
    }

    /**
     * The kingdom time zone periods are worked out in.
     */
    public function timezone(): DateTimeZone
    {
        return $this->zone;
    }

    /**
     * The period that contains a kingdom-local date. Null only for the per-warrant-period cadence when no
     * warrant period covers the date.
     *
     * @return Period|null
     */
    public function containing(Schedule $schedule, Date $day): ?array
    {
        if ($schedule->cadence === Schedule::PER_WARRANT_PERIOD) {
            $covering = null;
            foreach ($this->warrantPeriods() as $period) {
                if ($period['start'] <= $day && $period['end'] >= $day) {
                    $covering = $period;
                }
            }

            return $covering === null ? null
                : $this->datesFor($schedule, $covering['start'], $covering['end'], $covering['id']);
        }

        $months = Schedule::CADENCE_MONTHS[$schedule->cadence]
            ?? throw new InvalidArgumentException('Unknown cadence: ' . $schedule->cadence);
        $anchor = $months === 1 ? 1 : max(1, min(12, (int)$schedule->period_anchor_month));

        // Months since the anchor month of year 0, then back to the start of the period holding $day.
        $index = (int)$day->format('Y') * 12 + (int)$day->format('n') - $anchor;
        $startIndex = $index - (($index % $months) + $months) % $months + $anchor;
        $start = new Date(sprintf('%04d-%02d-01', intdiv($startIndex - 1, 12), ($startIndex - 1) % 12 + 1));

        return $this->datesFor($schedule, $start, $start->addMonths($months)->subDays(1));
    }

    /**
     * The latest period whose report has opened by `$now`, or null before the first one opens.
     *
     * Each period opens `todo_lead_days` before it is due, so in early December a monthly report
     * due on the 10th opens November's report, not December's.
     *
     * @return Period|null
     */
    public function latestOpened(Schedule $schedule, ?DateTime $now = null): ?array
    {
        $opened = $this->openedSince($schedule, null, $now, 1);

        return $opened[0] ?? null;
    }

    /**
     * Periods that opened after `$since` and by `$now`, newest first. With `$since` null, only the latest.
     * Periods outside the schedule's start and end dates are left out.
     *
     * @return list<Period>
     */
    public function openedSince(Schedule $schedule, ?DateTime $since, ?DateTime $now = null, int $limit = 12): array
    {
        $now ??= DateTime::now();
        $result = [];
        foreach ($this->sequence($schedule, $this->localDate($now)->addDays(400), 'back', 60) as $period) {
            if ($period['opens_at'] > $now) {
                continue;
            }
            if ($since !== null && $period['opens_at'] <= $since) {
                break;
            }
            if ($this->outsideSchedule($schedule, $period)) {
                if ($schedule->starts_on !== null && $period['period_end'] < $schedule->starts_on) {
                    break;
                }
                continue;
            }
            $result[] = $period;
            if (count($result) >= $limit || $since === null) {
                break;
            }
        }

        return $result;
    }

    /**
     * The next periods from `$now`: the latest opened one (if any) and those after it, oldest first. For the
     * designer's calendar preview.
     *
     * @return list<Period>
     */
    public function upcoming(Schedule $schedule, int $count = 6, ?DateTime $now = null): array
    {
        $now ??= DateTime::now();
        $latest = $this->latestOpened($schedule, $now);
        $from = $latest['period_start'] ?? $this->localDate($now)->subDays(400);
        $result = [];
        foreach ($this->sequence($schedule, $from, 'forward', 60) as $period) {
            if ($period['period_start'] < $from || $this->outsideSchedule($schedule, $period)) {
                if ($schedule->ends_on !== null && $period['period_start'] > $schedule->ends_on) {
                    break;
                }
                continue;
            }
            $result[] = $period;
            if (count($result) >= $count) {
                break;
            }
        }

        return $result;
    }

    /**
     * The kingdom-local calendar date of an instant.
     */
    public function localDate(DateTime $instant): Date
    {
        return new Date($instant->setTimezone($this->zone)->format('Y-m-d'));
    }

    /**
     * The last second of a kingdom-local date, in UTC: when a report due that day becomes overdue.
     */
    public function endOfDay(Date $day): DateTime
    {
        return (new DateTime($day->format('Y-m-d') . ' 23:59:59', $this->zone))->setTimezone('UTC');
    }

    /**
     * A short name for a period: "November 2026", "Jan–Mar 2026", "1 Jul 2026 – 31 Jan 2027".
     */
    public static function label(?Date $start, ?Date $end): string
    {
        if ($start === null || $end === null) {
            return '';
        }
        if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
            return $start->format('j M Y');
        }
        $wholeMonths = (int)$start->format('j') === 1 && $end->addDays(1)->format('j') === '1';
        if ($wholeMonths && $start->format('Y-m') === $end->format('Y-m')) {
            return $start->format('F Y');
        }
        if ($wholeMonths && $start->format('Y') === $end->format('Y')) {
            return $start->format('M') . '–' . $end->format('M Y');
        }
        if ($wholeMonths) {
            return $start->format('M Y') . ' – ' . $end->format('M Y');
        }

        return $start->format('j M Y') . ' – ' . $end->format('j M Y');
    }

    /**
     * Periods in order from the one holding (or nearest) `$from`, going back or forward.
     *
     * @return iterable<Period>
     */
    private function sequence(Schedule $schedule, Date $from, string $direction, int $max): iterable
    {
        if ($schedule->cadence === Schedule::PER_WARRANT_PERIOD) {
            $periods = $this->warrantPeriods();
            if ($direction === 'back') {
                $periods = array_reverse(array_filter($periods, fn($p) => $p['start'] <= $from));
            } else {
                $periods = array_filter($periods, fn($p) => $p['end'] >= $from);
            }
            foreach (array_slice(array_values($periods), 0, $max) as $period) {
                yield $this->datesFor($schedule, $period['start'], $period['end'], $period['id']);
            }

            return;
        }

        $months = Schedule::CADENCE_MONTHS[$schedule->cadence]
            ?? throw new InvalidArgumentException('Unknown cadence: ' . $schedule->cadence);
        $period = $this->containing($schedule, $from);
        for ($i = 0; $i < $max && $period !== null; $i++) {
            yield $period;
            $period = $direction === 'back'
                ? $this->containing($schedule, $period['period_start']->subDays(1))
                : $this->containing($schedule, $period['period_start']->addMonths($months));
        }
    }

    /**
     * Whether a period falls outside the schedule's start and end dates.
     *
     * @param Period $period
     */
    private function outsideSchedule(Schedule $schedule, array $period): bool
    {
        return ($schedule->starts_on !== null && $period['period_end'] < $schedule->starts_on)
            || ($schedule->ends_on !== null && $period['period_start'] > $schedule->ends_on);
    }

    /**
     * The kingdom's warrant periods, oldest first. Overlapping periods keep their order by start date.
     *
     * @return list<array{id: int, start: \Cake\I18n\Date, end: \Cake\I18n\Date}>
     */
    private function warrantPeriods(): array
    {
        if ($this->warrantPeriods === null) {
            $this->warrantPeriods = [];
            $rows = $this->fetchTable('WarrantPeriods')->find()
                ->select(['id', 'start_date', 'end_date'])
                ->orderBy(['start_date' => 'ASC', 'id' => 'ASC'])
                ->enableHydration(false)
                ->all();
            foreach ($rows as $row) {
                if ($row['start_date'] === null || $row['end_date'] === null) {
                    continue;
                }
                $this->warrantPeriods[] = [
                    'id' => (int)$row['id'],
                    'start' => new Date($row['start_date']->format('Y-m-d')),
                    'end' => new Date($row['end_date']->format('Y-m-d')),
                ];
            }
        }

        return $this->warrantPeriods;
    }

    /**
     * Due and open instants for a period.
     *
     * @return Period
     */
    private function datesFor(Schedule $schedule, Date $start, Date $end, ?int $warrantPeriodId = null): array
    {
        $dueDay = $end->addDays((int)$schedule->due_offset_days);
        $dueAt = (new DateTime($dueDay->format('Y-m-d') . ' 23:59:59', $this->zone))->setTimezone('UTC');
        $opensDay = $dueDay->subDays((int)$schedule->todo_lead_days);
        $opensAt = (new DateTime($opensDay->format('Y-m-d') . ' 00:00:00', $this->zone))->setTimezone('UTC');

        return [
            'period_start' => $start,
            'period_end' => $end,
            'opens_at' => $opensAt,
            'due_at' => $dueAt,
            'due_on' => $dueDay,
            'warrant_period_id' => $warrantPeriodId,
        ];
    }
}
