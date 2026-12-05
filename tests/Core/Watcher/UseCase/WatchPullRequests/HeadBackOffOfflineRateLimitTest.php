<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\FailedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\HeadBackOff;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\ScriptedConnectivity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(HeadBackOff::class)]
#[UsesClass(FailedHeads::class)]
#[UsesClass(PendingHeads::class)]
final class HeadBackOffOfflineRateLimitTest extends KernelTestCase
{
    public function testACachedForgePauseDoesNotDelayAHeadWhileTheNetworkIsOffline(): void
    {
        $container = self::getContainer();
        EmptyDatabase::rowsIn($container);
        $pending = $container->get(PendingHeads::class);
        $head = RecordedForge::change('1', 'a', '2026-11-04T09:00:00Z');
        $pending->enqueue('alpha', [$head]);
        $network = new ScriptedConnectivity();
        $boundary = new HeadBackOff($container->get(FailedHeads::class), $pending, $container->get('doctrine'), new RecordingLogger(), $network);

        $boundary->tryAlone('alpha', $head, static function () use ($network): never {
            $network->answer = Reachability::Offline;

            throw new ForgeRateLimited(new DateTimeImmutable('2030-01-01T00:00:00Z'));
        });

        self::assertContainsEquals($head, $pending->dueFor('alpha'));
    }
}
