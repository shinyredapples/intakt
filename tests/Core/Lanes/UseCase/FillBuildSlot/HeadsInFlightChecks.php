<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Infrastructure\LedgerOpenPullRequestCounts;
use Intakt\Core\Lanes\Infrastructure\UnmeasuredExpiringRoom;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\HeadsInFlightCheck;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Psr\Log\NullLogger;

// The limit off for every project of a fill, because the tests of the share order and the claims must not depend on a count of open pull requests.
final class HeadsInFlightChecks
{
    /**
     * @param array<int|string, int> $shares
     */
    public static function off(WorkSource $source, array $shares): HeadsInFlightCheck
    {
        $ledger = new InMemoryLedger();

        return new HeadsInFlightCheck($source, new LedgerOpenPullRequestCounts($ledger, new NullLogger(), array_map(static fn (): int => 0, $shares), 1), new NullLogger(), new UnmeasuredExpiringRoom(), $ledger);
    }
}
