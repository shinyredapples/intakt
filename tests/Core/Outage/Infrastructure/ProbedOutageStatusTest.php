<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Outage\Infrastructure;

use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Outage\Infrastructure\ProbedOutageStatus;
use Intakt\Tests\Support\ScriptedConnectivity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProbedOutageStatus::class)]
final class ProbedOutageStatusTest extends TestCase
{
    public function testTheStatusIsOfflineWhenNoProbeAnswers(): void
    {
        self::assertTrue(new ProbedOutageStatus(new ScriptedConnectivity(Reachability::Offline))->isOffline());
    }

    public function testTheStatusIsOnlineWhenAProbeAnswers(): void
    {
        self::assertFalse(new ProbedOutageStatus(new ScriptedConnectivity(Reachability::Online))->isOffline());
    }

    public function testTheStatusAsksTheProbesAgainEachTimeSoAReturnShowsAtOnce(): void
    {
        $connectivity = new ScriptedConnectivity(Reachability::Offline);
        $status = new ProbedOutageStatus($connectivity);
        self::assertTrue($status->isOffline());

        $connectivity->answer = Reachability::Online;

        self::assertFalse($status->isOffline());
        self::assertSame(2, $connectivity->asked);
    }
}
