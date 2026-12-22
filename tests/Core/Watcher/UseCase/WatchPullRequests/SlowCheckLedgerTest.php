<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\MeasuredHead;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PullRequestAttempt;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherEventNotRecorded;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

// Over the database ledger, because the two-heads rule rests on the order and the text search of the real store.
#[Group('persistence')]
#[CoversClass(SlowCheckLedger::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(PullRequestAttempt::class)]
#[UsesClass(SlowHeads::class)]
#[UsesClass(MeasuredHead::class)]
#[UsesClass(OpenChange::class)]
#[UsesClass(MainCiRun::class)]
#[UsesClass(MainCheckDuration::class)]
#[UsesClass(WatcherEventNotRecorded::class)]
final class SlowCheckLedgerTest extends KernelTestCase
{
    private const string CHANGE = 'https://github.com/acme/widgets/pull/8';

    private Ledger $store;

    private SlowCheckLedger $ledger;

    public function testTheMeasuredHeadsOfAPullRequestAreReadInTheOrderTheyWereMeasured(): void
    {
        $this->checkRecorded('alpha', 'b', 1500);
        $this->checkRecorded('alpha', 'a', null);
        $this->checkRecorded('alpha', 'c', 600);

        self::assertEquals([$this->measuredHead('b', 1500), $this->measuredHead('c', 600)], $this->ledger->measuredHeadsOf('alpha', self::CHANGE));
    }

    public function testTheHeadsAnotherProjectMeasuredOnTheSamePullRequestAreLeftOut(): void
    {
        $this->checkRecorded('beta', 'b', 1500);

        self::assertSame([], $this->ledger->measuredHeadsOf('alpha', self::CHANGE));
    }

    public function testASlowPairIsReadBackAndReportedOnceItsIssueIsRecorded(): void
    {
        $pair = $this->slowHeads();
        $this->ledger->slowPullRequestCheckMeasured('alpha', $pair);
        $before = $this->ledger->slowHeadsReported('alpha', $pair);

        $this->ledger->slowPullRequestCheckReported('alpha', $pair, 7);

        self::assertEquals($pair, $this->ledger->newestSlowHeads('alpha'));
        self::assertSame([false, true, 7], [$before, $this->ledger->slowHeadsReported('alpha', $pair), $this->ledger->newestSlowCheckIssue('alpha')]);
    }

    public function testASlowPairWithoutItsPreviousHeadIsNotReadBack(): void
    {
        $line = $this->store->append(new LedgerEvent(LedgerEventKind::SlowPullRequestCheckMeasured, '{"project":"alpha","change":"7","head":"b","run":62,"attempt":1,"completed_at":"2026-11-02T09:30:00+00:00","seconds":1500}', 'slow-pull-request-check:alpha'));

        self::assertTrue($line->succeeded());
        self::assertNull($this->ledger->newestSlowHeads('alpha'));
    }

    public function testALineTheLedgerRefusesIsAFailure(): void
    {
        $this->expectException(WatcherEventNotRecorded::class);

        new SlowCheckLedger(new InMemoryLedger(0))->slowPullRequestCheckMeasured('alpha', $this->slowHeads());
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $store = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $store);
        $this->store = $store;
        $this->ledger = new SlowCheckLedger($store);
    }

    private function checkRecorded(string $project, string $head, ?int $seconds): void
    {
        $attempt = new PullRequestAttempt($project, RecordedForge::change(self::CHANGE, $head, '2026-11-02T09:00:00Z'), new MainCiRun(ord($head[0]), 1));

        new WatcherLedger($this->store)->pullRequestCheckMeasured($attempt, null === $seconds ? null : $this->checkOf($seconds));
    }

    private function checkOf(int $seconds): MainCheckDuration
    {
        return new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), $seconds);
    }

    private function measuredHead(string $head, int $seconds): MeasuredHead
    {
        return new MeasuredHead(str_repeat($head, 40), new MainCiRun(ord($head[0]), 1), $this->checkOf($seconds));
    }

    private function slowHeads(): SlowHeads
    {
        return new SlowHeads(self::CHANGE, $this->measuredHead('b', 1500), $this->measuredHead('a', 1080));
    }
}
