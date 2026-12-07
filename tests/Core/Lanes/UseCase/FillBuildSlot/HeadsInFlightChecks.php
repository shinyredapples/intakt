<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\DriverManager;
use Intakt\Core\Budget\Infrastructure\UnmeasuredExpiringRoom;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LedgerOpenPullRequestCounts;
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
        return new HeadsInFlightCheck($source, new LedgerOpenPullRequestCounts(new InMemoryLedger(), new NullLogger(), array_map(static fn (): int => 0, $shares), 1, self::slotsNeverRead()), new UnmeasuredExpiringRoom(), new NullLogger());
    }

    // A limit that is off never asks for the slots a start on expiring room holds, so they live in a database of their own that nothing opens.
    private static function slotsNeverRead(): BuildSlots
    {
        return new BuildSlots(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
    }
}
