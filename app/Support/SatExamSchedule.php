<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

class SatExamSchedule
{
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';

    /** @var list<string> */
    private const CURATED_DATES = [
        '2026-03-14',
        '2026-05-02',
        '2026-06-06',
        '2026-08-15',
        '2026-09-12',
        '2026-10-03',
        '2026-11-07',
        '2026-12-05',
        '2027-03-06',
        '2027-05-01',
        '2027-06-05',
        '2027-08-28',
        '2027-09-18',
        '2027-10-09',
        '2027-11-06',
        '2027-12-04',
    ];

    /**
     * @return list<array{date: string, short: string}>
     */
    public static function upcomingDates(?CarbonInterface $today = null, int $limit = 4): array
    {
        $base = ($today
            ? CarbonImmutable::instance($today)->timezone(self::TIMEZONE)
            : CarbonImmutable::today(self::TIMEZONE)
        )->startOfDay();

        $candidates = [];
        foreach (self::CURATED_DATES as $iso) {
            $date = CarbonImmutable::parse($iso, self::TIMEZONE)->startOfDay();
            if ($date->gte($base)) {
                $candidates[] = $date;
            }
        }

        $year = max(2028, $base->year);
        while (count($candidates) < $limit) {
            foreach ([3 => 'first', 5 => 'first', 6 => 'first', 8 => 'fourth', 10 => 'first', 11 => 'first', 12 => 'first'] as $month => $ordinal) {
                $date = CarbonImmutable::parse(sprintf('%s saturday of %d-%02d', $ordinal, $year, $month), self::TIMEZONE)->startOfDay();
                if ($date->gte($base)) {
                    $candidates[] = $date;
                }
            }
            $year++;
        }

        return array_map(
            fn (CarbonImmutable $date): array => [
                'date' => $date->toDateString(),
                'short' => $date->format('M j'),
            ],
            array_slice($candidates, 0, $limit)
        );
    }

    /**
     * @return array{state: 'upcoming'|'today'|'past', days: int, text: string}|null
     */
    public static function countdownSummary(
        ?CarbonInterface $examDate,
        ?int $targetScore,
        ?int $latestScore,
        ?CarbonInterface $today = null
    ): ?array {
        if ($examDate === null) {
            return null;
        }

        $base = ($today
            ? CarbonImmutable::instance($today)->timezone(self::TIMEZONE)
            : CarbonImmutable::today(self::TIMEZONE)
        )->startOfDay();
        $target = CarbonImmutable::parse($examDate->format('Y-m-d'), self::TIMEZONE)->startOfDay();
        $days = (int) $base->diffInDays($target, false);

        if ($days < 0) {
            return [
                'state' => 'past',
                'days' => $days,
                'text' => $target->format('M Y').' SAT passed',
            ];
        }

        $datePart = $days === 0
            ? 'SAT test day · '.$target->format('M').' SAT'
            : $days.' '.Str::plural('day', $days).' to '.$target->format('M').' SAT';

        $scorePart = null;
        if ($targetScore !== null) {
            if ($latestScore !== null && $latestScore >= $targetScore) {
                $scorePart = "Target {$targetScore} reached";
            } elseif ($latestScore !== null) {
                $scorePart = '+'.($targetScore - $latestScore)." pts to {$targetScore}";
            } else {
                $scorePart = "Goal {$targetScore}";
            }
        }

        return [
            'state' => $days === 0 ? 'today' : 'upcoming',
            'days' => $days,
            'text' => $scorePart !== null ? "{$datePart} · {$scorePart}" : $datePart,
        ];
    }
}
