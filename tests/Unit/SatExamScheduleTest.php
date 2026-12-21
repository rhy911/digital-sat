<?php

namespace Tests\Unit;

use App\Support\SatExamSchedule;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class SatExamScheduleTest extends TestCase
{
    public function test_upcoming_dates_uses_curated_schedule_boundary_rollover_and_timezone(): void
    {
        // Exact curated test day is still included (>= today)
        $exactDay = SatExamSchedule::upcomingDates(CarbonImmutable::parse('2027-03-06', SatExamSchedule::TIMEZONE), 4);
        $this->assertSame(
            ['2027-03-06', '2027-05-01', '2027-06-05', '2027-08-28'],
            array_column($exactDay, 'date')
        );
        $this->assertSame('Mar 6', $exactDay[0]['short']);

        // Fall 2027 official anticipated schedule includes September & October dates
        $fall2027 = SatExamSchedule::upcomingDates(CarbonImmutable::parse('2027-08-29', SatExamSchedule::TIMEZONE), 4);
        $this->assertSame(
            ['2027-09-18', '2027-10-09', '2027-11-06', '2027-12-04'],
            array_column($fall2027, 'date')
        );

        // 2027 -> 2028 rollover blends remaining curated dates with dynamic Saturdays
        $rollover = SatExamSchedule::upcomingDates(CarbonImmutable::parse('2027-10-15', SatExamSchedule::TIMEZONE), 4);
        $this->assertSame(
            ['2027-11-06', '2027-12-04', '2028-03-04', '2028-05-06'],
            array_column($rollover, 'date')
        );

        // UTC instant corresponding to 2027-03-07 01:00 Asia/Ho_Chi_Minh must exclude 2027-03-06
        $utcCrossMidnight = CarbonImmutable::parse('2027-03-06 18:00:00', 'UTC');
        $afterCutoff = SatExamSchedule::upcomingDates($utcCrossMidnight, 2);
        $this->assertSame(['2027-05-01', '2027-06-05'], array_column($afterCutoff, 'date'));
    }

    public function test_countdown_summary_covers_all_six_boundary_states_and_mixed_timezones(): void
    {
        $today = CarbonImmutable::parse('2027-01-30', SatExamSchedule::TIMEZONE);
        $future = CarbonImmutable::parse('2027-03-06', 'UTC'); // mixed TZ input must not truncate diffInDays

        $this->assertNull(SatExamSchedule::countdownSummary(null, 1500, 1380, $today));

        $withGap = SatExamSchedule::countdownSummary($future, 1500, 1380, $today);
        $this->assertNotNull($withGap);
        $this->assertSame('upcoming', $withGap['state']);
        $this->assertSame(35, $withGap['days']);
        $this->assertSame('35 days to Mar SAT · +120 pts to 1500', $withGap['text']);

        $reached = SatExamSchedule::countdownSummary($future, 1500, 1520, $today);
        $this->assertNotNull($reached);
        $this->assertSame('35 days to Mar SAT · Target 1500 reached', $reached['text']);

        $noScore = SatExamSchedule::countdownSummary($future, 1500, null, $today);
        $this->assertNotNull($noScore);
        $this->assertSame('35 days to Mar SAT · Goal 1500', $noScore['text']);

        $dateOnly = SatExamSchedule::countdownSummary($future, null, 1380, $today);
        $this->assertNotNull($dateOnly);
        $this->assertSame('35 days to Mar SAT', $dateOnly['text']);

        $tomorrowMixedTz = SatExamSchedule::countdownSummary(
            CarbonImmutable::parse('2027-01-31', 'UTC'),
            1500,
            1450,
            CarbonImmutable::parse('2027-01-30 01:00:00', SatExamSchedule::TIMEZONE)
        );
        $this->assertNotNull($tomorrowMixedTz);
        $this->assertSame('upcoming', $tomorrowMixedTz['state']);
        $this->assertSame(1, $tomorrowMixedTz['days']);
        $this->assertSame('1 day to Jan SAT · +50 pts to 1500', $tomorrowMixedTz['text']);

        $testDay = SatExamSchedule::countdownSummary($today, 1500, 1450, $today);
        $this->assertNotNull($testDay);
        $this->assertSame('today', $testDay['state']);
        $this->assertSame(0, $testDay['days']);
        $this->assertSame('SAT test day · Jan SAT · +50 pts to 1500', $testDay['text']);

        $past = SatExamSchedule::countdownSummary(CarbonImmutable::parse('2026-12-05', 'UTC'), 1500, 1380, $today);
        $this->assertNotNull($past);
        $this->assertSame('past', $past['state']);
        $this->assertLessThan(0, $past['days']);
        $this->assertSame('Dec 2026 SAT passed', $past['text']);
    }
}
