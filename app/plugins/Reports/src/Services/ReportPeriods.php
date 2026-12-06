<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\TimezoneHelper;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use DateTimeZone;
use InvalidArgumentException;
use Reports\Model\Entity\Schedule;

/**
 * Report periods and their dates for a schedule, worked out in the kingdom's time zone and returned in UTC
 * (design section 8). A report due on the 10th is due at the end of the 10th, kingdom time.
 */
final class ReportPeriods
{
    private DateTimeZone $zone;

    /**
     * @param string|null $timezone Kingdom time zone; defaults to the app time zone.
     */
    public function __construct(?string $timezone = null)
    {
        $this->zone = new DateTimeZone($timezone ?? TimezoneHelper::getAppTimezone() ?? 'UTC');
    }

    /**
     * The period that contains a kingdom-local date.
     *
     * @return array{period_start: \Cake\I18n\Date, period_end: \Cake\I18n\Date, opens_at: \Cake\I18n\DateTime, due_at: \Cake\I18n\DateTime, due_on: \Cake\I18n\Date}
     */
    public function containing(Schedule $schedule, Date $day): array
    {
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
     * @return array{period_start: \Cake\I18n\Date, period_end: \Cake\I18n\Date, opens_at: \Cake\I18n\DateTime, due_at: \Cake\I18n\DateTime, due_on: \Cake\I18n\Date}|null
     */
    public function latestOpened(Schedule $schedule, ?DateTime $now = null): ?array
    {
        $now ??= DateTime::now();
        $months = Schedule::CADENCE_MONTHS[$schedule->cadence] ?? 1;
        $period = $this->containing($schedule, $this->localDate($now));
        // A period can open before it starts when the lead time is long, so look one ahead first.
        $next = $this->containing($schedule, $period['period_start']->addMonths($months));
        if ($next['opens_at'] <= $now) {
            $period = $next;
        }
        for ($i = 0; $i < 3 && $period['opens_at'] > $now; $i++) {
            $period = $this->containing($schedule, $period['period_start']->subDays(1));
        }
        if ($period['opens_at'] > $now) {
            return null;
        }
        if ($schedule->starts_on !== null && $period['period_end'] < $schedule->starts_on) {
            return null;
        }
        if ($schedule->ends_on !== null && $period['period_start'] > $schedule->ends_on) {
            return null;
        }

        return $period;
    }

    /**
     * The kingdom-local calendar date of an instant.
     */
    public function localDate(DateTime $instant): Date
    {
        return new Date($instant->setTimezone($this->zone)->format('Y-m-d'));
    }

    /**
     * Due and open instants for a period.
     *
     * @return array{period_start: \Cake\I18n\Date, period_end: \Cake\I18n\Date, opens_at: \Cake\I18n\DateTime, due_at: \Cake\I18n\DateTime, due_on: \Cake\I18n\Date}
     */
    private function datesFor(Schedule $schedule, Date $start, Date $end): array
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
        ];
    }
}
