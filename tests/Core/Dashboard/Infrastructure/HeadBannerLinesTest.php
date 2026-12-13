<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Domain\FailingHead;
use Intakt\Core\Dashboard\Domain\HeadFault;
use Intakt\Core\Dashboard\Infrastructure\HeadBannerChain;
use Intakt\Core\Dashboard\Infrastructure\HeadBannerLines;
use Intakt\Core\Dashboard\Infrastructure\HeadBannerSeek;
use Intakt\Core\Dashboard\Infrastructure\LedgerFailingHeads;
use Intakt\Core\Dashboard\Infrastructure\LedgerWaitingHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Watcher\Contract\WatcherLineSubject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(HeadBannerLines::class)]
#[CoversClass(HeadBannerChain::class)]
#[CoversClass(HeadBannerSeek::class)]
#[UsesClass(LedgerFailingHeads::class)]
#[UsesClass(LedgerWaitingHeads::class)]
#[UsesClass(WatcherLineSubject::class)]
#[UsesClass(FailingHead::class)]
#[UsesClass(HeadFault::class)]
final class HeadBannerLinesTest extends TestCase
{
    /** @var list<RecordedEvent> */
    private array $lines = [];

    private DateTimeImmutable $at;

    public function testOldFailingAndWaitingHistoryAddsNoLineTheBannersRead(): void
    {
        $this->oldHistory(20);
        $this->currentBanners();
        $short = new HeadBannerLines()->of($this->ledger());
        $this->lines = [];
        $this->oldHistory(2000);
        $this->currentBanners();

        $long = new HeadBannerLines()->of($this->ledger());

        self::assertCount(count([...$short]), [...$long]);
        self::assertCount(9, [...$long]);
        self::assertGreaterThan(10000, count($this->lines));
    }

    public function testPickingTakesTimeInLineWithTheSettledPullRequestsNotItsSquare(): void
    {
        for ($change = 1; $change <= 40000; ++$change) {
            $this->line(LedgerEventKind::HeadRed, $this->about('alpha', (string) $change) + ['head' => 'a']);
        }

        $start = hrtime(true);
        new LedgerWaitingHeads()->in($this->ledger());
        $oneRead = hrtime(true) - $start;
        $start = hrtime(true);
        $lines = new HeadBannerLines()->of($this->ledger());
        $picking = hrtime(true) - $start;

        self::assertSame([], $this->idsOf($lines));
        // Measured against one linear read of the same lines on the same machine, so a slow runner slows both alike while a square walk stays hundreds of times slower.
        self::assertLessThan(20 * $oneRead, $picking);
    }

    public function testAHandOverOfAnotherHeadBeforeTheFailureIsNotCarriedOn(): void
    {
        $this->line(LedgerEventKind::HeadHandedOver, $this->failure('a'));
        $this->line(LedgerEventKind::HeadHandedOver, $this->failure('b'));
        $this->line(LedgerEventKind::HeadPending, $this->about('alpha', '7') + ['head' => 'a']);
        $this->line(LedgerEventKind::HeadFailed, $this->failure('a'));

        $lines = new HeadBannerLines()->of($this->ledger());

        self::assertEquals($this->failing($this->ledger()), $this->failing($lines));
        self::assertFalse($this->failing($lines)[0]->handedOver);
    }

    public function testAQuietLineWhosePayloadNamesNoPullRequestLeavesTheFetchWaitShowing(): void
    {
        $this->line(LedgerEventKind::HeadPending, $this->wait('a'));
        $this->record(LedgerEventKind::HeadForgotten, [], WatcherLineSubject::of('alpha', '7'));

        $lines = new HeadBannerLines()->of($this->ledger());

        self::assertCount(1, $this->notFetched($lines));
        self::assertEquals($this->notFetched($this->ledger()), $this->notFetched($lines));
    }

    public function testAProjectsFirstLineIsTheFirstThatNamesItsPullRequest(): void
    {
        $this->record(LedgerEventKind::HeadForgotten, [], WatcherLineSubject::of('alpha', '1'));
        $this->line(LedgerEventKind::HeadRed, $this->about('alpha', '2') + ['head' => 'a']);
        $this->line(LedgerEventKind::HeadFailed, $this->about('beta', '1') + $this->failure('a'));
        $this->line(LedgerEventKind::HeadRed, $this->about('alpha', '1') + ['head' => 'a']);
        $this->line(LedgerEventKind::HeadFailed, $this->about('alpha', '3') + $this->failure('a'));

        $lines = new HeadBannerLines()->of($this->ledger());

        self::assertEquals($this->failing($this->ledger()), $this->failing($lines));
        self::assertSame(['alpha', 'beta'], array_map(static fn (FailingHead $head): string => $head->project, $this->failing($lines)));
    }

    public function testTheBannersKeepTheirOrderAcrossProjects(): void
    {
        $this->line(LedgerEventKind::HeadPending, $this->about('alpha', '1') + $this->wait('a'));
        $this->line(LedgerEventKind::HeadPending, $this->about('beta', '1') + $this->wait('a'));
        $this->line(LedgerEventKind::HeadPending, $this->about('alpha', '1') + $this->wait('b'));
        $this->line(LedgerEventKind::HeadFailed, $this->about('beta', '2') + $this->failure('a'));
        $this->line(LedgerEventKind::HeadFailed, $this->about('alpha', '2') + $this->failure('a'));

        $lines = new HeadBannerLines()->of($this->ledger());

        self::assertSame(['alpha', 'beta'], array_column($this->notFetched($lines), 'project'));
        self::assertSame(['alpha', 'beta'], array_map(static fn (FailingHead $head): string => $head->project, $this->failing($lines)));
        self::assertEquals($this->notFetched($this->ledger()), $this->notFetched($lines));
    }

    public function testAFailingProjectKeepsItsPlaceFromAPullRequestThatSettledLongAgo(): void
    {
        $this->line(LedgerEventKind::HeadFailed, $this->about('alpha', '1') + $this->failure('a'));
        $this->line(LedgerEventKind::HeadFailed, $this->about('beta', '1') + $this->failure('a'));
        $this->line(LedgerEventKind::RoundQueued, $this->about('alpha', '1') + ['head' => 'a']);
        $this->line(LedgerEventKind::HeadFailed, $this->about('beta', '2') + $this->failure('a'));
        $this->line(LedgerEventKind::HeadFailed, $this->about('alpha', '2') + $this->failure('a'));

        $lines = new HeadBannerLines()->of($this->ledger());

        self::assertEquals($this->failing($this->ledger()), $this->failing($lines));
        self::assertSame(['alpha', 'beta', 'beta'], array_map(static fn (FailingHead $head): string => $head->project, $this->failing($lines)));
    }

    public function testTheBannersFromTheLinesMatchTheBannersFromTheWholeLedger(): void
    {
        $this->oldHistory(200);
        $this->currentBanners();

        $lines = new HeadBannerLines()->of($this->ledger());

        self::assertEquals($this->notFetched($this->ledger()), $this->notFetched($lines));
        self::assertEquals($this->failing($this->ledger()), $this->failing($lines));
        self::assertSame([true, false], array_map(static fn (FailingHead $head): bool => $head->handedOver, $this->failing($lines)));
        self::assertCount(1, $this->notFetched($lines));
    }

    public function testAFetchWaitThatContinuesOnTheSameHeadKeepsItsFirstLineAndItsNewest(): void
    {
        $first = $this->line(LedgerEventKind::HeadPending, $this->wait('a') + ['read_again_at' => '2026-12-01T08:01:00+00:00']);
        $this->line(LedgerEventKind::HeadPending, $this->wait('a') + ['read_again_at' => '2026-12-01T08:02:00+00:00']);
        $newest = $this->line(LedgerEventKind::HeadPending, $this->wait('a') + ['read_again_at' => '2026-12-01T08:03:00+00:00']);

        $lines = new HeadBannerLines()->of($this->ledger());

        self::assertSame([$first, $newest], $this->idsOf($lines));
        self::assertEquals([['project' => 'alpha', 'change' => '7', 'waiting_since' => new DateTimeImmutable('2026-12-01T08:00:00Z'), 'read_again_at' => '2026-12-01T08:03:00+00:00']], $this->notFetched($lines));
    }

    public function testAFetchWaitOfANewHeadStartsAtItsOwnFirstLine(): void
    {
        $this->line(LedgerEventKind::HeadPending, $this->wait('a'));
        $this->line(LedgerEventKind::HeadPending, $this->wait('b'));

        $waits = $this->notFetched(new HeadBannerLines()->of($this->ledger()));

        self::assertEquals(new DateTimeImmutable('2026-12-01T08:01:00Z'), $waits[0]['waiting_since']);
    }

    public function testAFetchWaitBackOnAnEarlierHeadStartsAtItsOwnFirstLine(): void
    {
        $this->line(LedgerEventKind::HeadPending, $this->wait('a'));
        $this->line(LedgerEventKind::HeadPending, $this->wait('b'));
        $this->line(LedgerEventKind::HeadPending, $this->wait('a'));
        $this->line(LedgerEventKind::HeadPending, $this->wait('a'));

        $lines = new HeadBannerLines()->of($this->ledger());

        self::assertEquals($this->notFetched($this->ledger()), $this->notFetched($lines));
        self::assertEquals(new DateTimeImmutable('2026-12-01T08:02:00Z'), $this->notFetched($lines)[0]['waiting_since']);
    }

    public function testAFetchWaitAfterAPendingReadStartsAtItsOwnFirstLine(): void
    {
        $this->line(LedgerEventKind::HeadPending, $this->wait('a'));
        $this->line(LedgerEventKind::HeadPending, $this->about('alpha', '7') + ['head' => 'a']);
        $this->line(LedgerEventKind::HeadPending, $this->wait('a'));

        $waits = $this->notFetched(new HeadBannerLines()->of($this->ledger()));

        self::assertEquals(new DateTimeImmutable('2026-12-01T08:02:00Z'), $waits[0]['waiting_since']);
    }

    public function testAFailureWhoseHandOverPersistsOnTheSameHeadKeepsTheHandOverLine(): void
    {
        $handOver = $this->line(LedgerEventKind::HeadHandedOver, $this->failure('a'));
        $this->line(LedgerEventKind::HeadPending, $this->about('alpha', '7') + ['head' => 'a']);
        $this->line(LedgerEventKind::HeadRed, $this->about('alpha', '7') + ['head' => 'a']);
        $failure = $this->line(LedgerEventKind::HeadFailed, $this->failure('a'));

        $lines = new HeadBannerLines()->of($this->ledger());

        self::assertSame([$handOver, $failure], $this->idsOf($lines));
        self::assertTrue($this->failing($lines)[0]->handedOver);
    }

    public function testAFailureOfAMovedHeadIsNotHandedOver(): void
    {
        $this->line(LedgerEventKind::HeadHandedOver, $this->failure('a'));
        $this->line(LedgerEventKind::HeadFailed, $this->failure('b'));

        self::assertFalse($this->failing(new HeadBannerLines()->of($this->ledger()))[0]->handedOver);
    }

    public function testARoundQueuedSinceTheHandOverEndsIt(): void
    {
        $this->line(LedgerEventKind::HeadHandedOver, $this->failure('a'));
        $this->line(LedgerEventKind::RoundQueued, $this->about('alpha', '7') + ['head' => 'a']);
        $this->line(LedgerEventKind::HeadFailed, $this->failure('a'));

        self::assertFalse($this->failing(new HeadBannerLines()->of($this->ledger()))[0]->handedOver);
    }

    public function testAPullRequestWhoseNewestLineIsQuietKeepsNoLine(): void
    {
        $this->line(LedgerEventKind::HeadFailed, $this->failure('a'));
        $this->line(LedgerEventKind::HeadRed, $this->about('alpha', '7') + ['head' => 'a']);

        self::assertSame([], $this->idsOf(new HeadBannerLines()->of($this->ledger())));
    }

    public function testALineWithoutASubjectMeetsTheNewerLinesOfItsPullRequest(): void
    {
        $this->lineWithoutSubject(LedgerEventKind::HeadFailed, $this->failure('a'));
        $this->line(LedgerEventKind::HeadForgotten, $this->about('alpha', '7') + ['head' => 'a']);

        self::assertSame([], $this->idsOf(new HeadBannerLines()->of($this->ledger())));
    }

    public function testALineWithoutItsPullRequestLeavesTheOlderLineToDecide(): void
    {
        $failure = $this->lineWithoutSubject(LedgerEventKind::HeadFailed, $this->failure('a'));
        $this->lineWithoutSubject(LedgerEventKind::HeadForgotten, ['change' => '7', 'head' => 'a']);

        self::assertSame([$failure], $this->idsOf(new HeadBannerLines()->of($this->ledger())));
    }

    public function testTheSamePullRequestNumberInTwoProjectsKeepsTheLinesOfEach(): void
    {
        $alpha = $this->line(LedgerEventKind::HeadFailed, $this->failure('a'));
        $beta = $this->line(LedgerEventKind::HeadFailed, ['project' => 'beta'] + $this->failure('a'));

        self::assertSame([$alpha, $beta], $this->idsOf(new HeadBannerLines()->of($this->ledger())));
    }

    protected function setUp(): void
    {
        $this->at = new DateTimeImmutable('2026-12-01T08:00:00Z');
    }

    // Only settled history, so the lines the banners read cannot grow with it: settled pull requests, every third without a subject as lines written before 2026-12-10, then earlier settled lines of the pull requests that show a banner now.
    private function oldHistory(int $pullRequests): void
    {
        for ($change = 100; $change < 100 + $pullRequests; ++$change) {
            $about = $this->about('widgets', (string) $change);
            $record = 0 === $change % 3 ? $this->lineWithoutSubject(...) : $this->line(...);
            $record(LedgerEventKind::HeadPending, $about + $this->wait('a'));
            $record(LedgerEventKind::HeadFailed, $about + $this->failure('a'));
            $record(LedgerEventKind::HeadHandedOver, $about + $this->failure('a'));
            $record(LedgerEventKind::HeadRed, $about + ['head' => 'a']);
            $this->line(0 === $change % 2 ? LedgerEventKind::RoundQueued : LedgerEventKind::HeadForgotten, $about + ['head' => 'a']);
        }

        foreach (['1', '2', '3'] as $change) {
            $about = $this->about('widgets', $change);
            $this->line(LedgerEventKind::HeadPending, $about + $this->wait('z'));
            $this->line(LedgerEventKind::HeadHandedOver, $about + $this->failure('z'));
            $this->line(LedgerEventKind::RoundQueued, $about + ['head' => 'z']);
        }
    }

    // One of each banner, so every rule of the picked lines has a current pull request to keep: a failure handed over earlier on its commit, a backing-off head and a fetch wait that goes on.
    private function currentBanners(): void
    {
        $this->line(LedgerEventKind::HeadHandedOver, $this->about('widgets', '1') + $this->failure('a'));
        $this->line(LedgerEventKind::HeadPending, $this->about('widgets', '1') + ['head' => 'a']);
        $this->line(LedgerEventKind::HeadFailed, $this->about('widgets', '1') + $this->failure('a'));
        $this->line(LedgerEventKind::HeadFailed, $this->about('widgets', '2') + $this->failure('a'));
        $this->line(LedgerEventKind::HeadPending, $this->about('widgets', '3') + $this->wait('a'));
        $this->line(LedgerEventKind::HeadPending, $this->about('widgets', '3') + $this->wait('a'));
    }

    private function ledger(): RecordedEvents
    {
        return new RecordedEvents($this->lines);
    }

    /**
     * @return array{project: string, change: string}
     */
    private function about(string $project, string $change): array
    {
        return ['project' => $project, 'change' => $change];
    }

    /**
     * @return array<string, int|string>
     */
    private function failure(string $head): array
    {
        return $this->about('alpha', '7') + ['head' => $head, 'cause' => 'RuntimeException: commit '.$head.' not fetched', 'failures' => 3, 'retry_at' => '2026-12-01T09:00:00+00:00'];
    }

    /**
     * @return array<string, string>
     */
    private function wait(string $head): array
    {
        return $this->about('alpha', '7') + ['head' => $head, 'cause' => 'head_not_fetched'];
    }

    /**
     * @param array<string, int|string> $fields
     */
    private function line(LedgerEventKind $kind, array $fields): string
    {
        return $this->record($kind, $fields, WatcherLineSubject::of((string) $fields['project'], (string) $fields['change']));
    }

    /**
     * @param array<string, int|string> $fields
     */
    private function lineWithoutSubject(LedgerEventKind $kind, array $fields): string
    {
        return $this->record($kind, $fields, null);
    }

    /**
     * @param array<string, int|string> $fields
     */
    private function record(LedgerEventKind $kind, array $fields, ?string $subject): string
    {
        $id = Uuid::v7();
        $this->lines[] = new RecordedEvent($id, new LedgerEvent($kind, json_encode($fields, JSON_THROW_ON_ERROR), $subject), $this->at);
        $this->at = $this->at->modify('+1 minute');

        return $id->toRfc4122();
    }

    /**
     * @return list<string>
     */
    private function idsOf(RecordedEvents $events): array
    {
        return array_map(static fn (RecordedEvent $recorded): string => $recorded->id->toRfc4122(), [...$events]);
    }

    /**
     * @return list<array{project: string, change: string, waiting_since: DateTimeImmutable, read_again_at: ?string}>
     */
    private function notFetched(RecordedEvents $events): array
    {
        return new LedgerWaitingHeads()->notFetchedIn($events);
    }

    /**
     * @return list<FailingHead>
     */
    private function failing(RecordedEvents $events): array
    {
        return new LedgerFailingHeads(self::createStub(Ledger::class))->in($events);
    }
}
