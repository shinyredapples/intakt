<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use DateTimeImmutable;

// Red CI uses no review cycle, but two red-CI send-backs in a row are free per cycle and the third counts as one: see docs/plan.md, T57. A row ends at every counted cycle, so the allowance starts again after a request for changes and after a third send-back.
final readonly class CycleTally
{
    private const int FREE_RED_CI_SEND_BACKS = 2;

    /**
     * @param list<DateTimeImmutable> $changeRequests
     * @param list<DateTimeImmutable> $redCiSendBacks
     */
    public static function of(array $changeRequests, array $redCiSendBacks): int
    {
        $cycles = 0;
        $inARow = 0;
        foreach (self::inOrder($changeRequests, $redCiSendBacks) as $isRedCi) {
            ++$inARow;
            if (!$isRedCi || self::FREE_RED_CI_SEND_BACKS < $inARow) {
                ++$cycles;
                $inARow = 0;
            }
        }

        return $cycles;
    }

    // At the same moment a request for changes goes first, because a send-back recorded with it is the reworked head's and starts the next row.
    /**
     * @param list<DateTimeImmutable> $changeRequests
     * @param list<DateTimeImmutable> $redCiSendBacks
     *
     * @return list<bool>
     */
    private static function inOrder(array $changeRequests, array $redCiSendBacks): array
    {
        $moments = [
            ...array_map(static fn (DateTimeImmutable $at): array => [$at, false], $changeRequests),
            ...array_map(static fn (DateTimeImmutable $at): array => [$at, true], $redCiSendBacks),
        ];
        usort($moments, static fn (array $one, array $other): int => $one <=> $other);

        return array_column($moments, 1);
    }
}
