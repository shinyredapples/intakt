<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

// Red CI uses no review cycle, but two red-CI send-backs in a row are free per cycle and the third counts as one: see docs/plan.md, T57. A row ends at every counted cycle, so the allowance starts again after a request for changes and after a third send-back.
final readonly class CycleTally
{
    private const int FREE_RED_CI_SEND_BACKS = 2;

    // Placed by the requests each send-back saw published, never by time, because a publication and a send-back recorded in the same instant would otherwise have no order.
    /**
     * @param list<int> $redCiSendBacks the published requests for changes before each send-back, in the order the send-backs were recorded
     */
    public static function of(int $changeRequests, array $redCiSendBacks): int
    {
        $before = $redCiSendBacks;
        sort($before);

        $cycles = 0;
        $inARow = 0;
        $counted = 0;
        foreach ($before as $requestsBefore) {
            $passed = min($requestsBefore, $changeRequests) - $counted;
            if (0 < $passed) {
                $cycles += $passed;
                $counted += $passed;
                $inARow = 0;
            }

            if (self::FREE_RED_CI_SEND_BACKS < ++$inARow) {
                ++$cycles;
                $inARow = 0;
            }
        }

        return $cycles + $changeRequests - $counted;
    }
}
