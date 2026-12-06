<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Services;

use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\TestSuite\TestCase;
use Reports\Model\Entity\Schedule;
use Reports\Services\ReportPeriods;

class ReportPeriodsTest extends TestCase
{
    private function schedule(string $cadence, int $anchor = 1, int $due = 10, int $lead = 14): Schedule
    {
        $schedule = new Schedule();
        $schedule->patch([
            'cadence' => $cadence,
            'period_anchor_month' => $anchor,
            'due_offset_days' => $due,
            'todo_lead_days' => $lead,
            'starts_on' => null,
            'ends_on' => null,
            'active' => true,
        ], ['guard' => false]);

        return $schedule;
    }

    public function testMonthlyPeriodIsTheCalendarMonthDueAtTheEndOfTheDueDayKingdomTime(): void
    {
        $period = (new ReportPeriods('America/Chicago'))
            ->containing($this->schedule('monthly'), new Date('2026-02-14'));

        $this->assertSame('2026-02-01', $period['period_start']->format('Y-m-d'));
        $this->assertSame('2026-02-28', $period['period_end']->format('Y-m-d'));
        $this->assertSame('2026-03-10', $period['due_on']->format('Y-m-d'));
        // 23:59:59 on 10 March is 04:59:59 UTC on 11 March (DST starts 8 March: CDT, UTC-5).
        $this->assertSame('2026-03-11 04:59:59', $period['due_at']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-24 06:00:00', $period['opens_at']->format('Y-m-d H:i:s'));
    }

    public function testQuartersFollowTheAnchorMonthAcrossTheYearEnd(): void
    {
        $periods = new ReportPeriods('UTC');
        $smo = $this->schedule('quarterly', 12);

        $january = $periods->containing($smo, new Date('2027-01-20'));
        $this->assertSame('2026-12-01', $january['period_start']->format('Y-m-d'));
        $this->assertSame('2027-02-28', $january['period_end']->format('Y-m-d'));

        $march = $periods->containing($smo, new Date('2027-03-01'));
        $this->assertSame('2027-03-01', $march['period_start']->format('Y-m-d'));
        $this->assertSame('2027-05-31', $march['period_end']->format('Y-m-d'));
    }

    public function testHalfYearlyAndAnnualPeriods(): void
    {
        $periods = new ReportPeriods('UTC');

        $half = $periods->containing($this->schedule('half_yearly', 1), new Date('2026-09-30'));
        $this->assertSame('2026-07-01', $half['period_start']->format('Y-m-d'));
        $this->assertSame('2026-12-31', $half['period_end']->format('Y-m-d'));

        $annual = $periods->containing($this->schedule('annual', 5), new Date('2026-03-01'));
        $this->assertSame('2025-05-01', $annual['period_start']->format('Y-m-d'));
        $this->assertSame('2026-04-30', $annual['period_end']->format('Y-m-d'));
    }

    public function testLatestOpenedIsLastMonthUntilThisMonthsReportOpens(): void
    {
        $periods = new ReportPeriods('UTC');
        $monthly = $this->schedule('monthly');

        $early = $periods->latestOpened($monthly, new DateTime('2026-12-06 12:00:00'));
        $this->assertSame('2026-11-01', $early['period_start']->format('Y-m-d'));

        // December's report is due 10 January and opens 14 days earlier, on 27 December.
        $late = $periods->latestOpened($monthly, new DateTime('2026-12-27 00:00:00'));
        $this->assertSame('2026-12-01', $late['period_start']->format('Y-m-d'));
    }

    public function testLatestOpenedRespectsTheScheduleWindow(): void
    {
        $periods = new ReportPeriods('UTC');
        $monthly = $this->schedule('monthly');
        $monthly->starts_on = new Date('2026-12-01');

        $this->assertNull($periods->latestOpened($monthly, new DateTime('2026-12-06 12:00:00')));
        $this->assertNotNull($periods->latestOpened($monthly, new DateTime('2026-12-28 12:00:00')));
    }
}
