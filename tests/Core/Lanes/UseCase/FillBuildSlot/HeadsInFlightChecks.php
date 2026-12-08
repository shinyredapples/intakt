<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\DriverManager;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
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

        // A limit that is off never reaches the expiring room, so the slots it would count are never read and an empty database stands in for them.
        $slots = new BuildSlots(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));

        return new HeadsInFlightCheck($source, new LedgerOpenPullRequestCounts($ledger, $slots, new NullLogger(), array_map(static fn (): int => 0, $shares), 1), new NullLogger(), new UnmeasuredExpiringRoom(), $ledger, $slots);
    }
}
