<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;

final readonly class JourneyDates
{
    private const string HACKATHON_YEAR = '2026';

    // The page's own year is left out because the hackathon runs inside it, as the hand-written page did.
    public static function short(DateTimeImmutable $moment): string
    {
        return self::HACKATHON_YEAR === $moment->format('Y') ? $moment->format('m-d') : $moment->format('Y-m-d');
    }

    public static function monday(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $moment->setTime(0, 0)->modify('monday this week');
    }

    /**
     * @return non-empty-list<DateTimeImmutable>
     */
    public static function weekEnds(DateTimeImmutable $first, DateTimeImmutable $last): array
    {
        $lastDay = $last->setTime(0, 0);
        $ends = [];

        for ($sunday = self::monday($first)->modify('+6 days'); $sunday < $lastDay; $sunday = $sunday->modify('+7 days')) {
            $ends[] = $sunday;
        }

        return [...$ends, $lastDay];
    }
}
