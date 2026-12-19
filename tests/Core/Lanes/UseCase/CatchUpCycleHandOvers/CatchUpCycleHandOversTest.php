<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\CatchUpCycleHandOvers;

use Doctrine\DBAL\Connection;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\CatchUpCycleHandOvers\CatchUpCycleHandOvers;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\LoopReviewComment;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishReviewCyclesHandOverHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Lanes\UseCase\AdmitToReviewLane\QueuedCycleHandOvers;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Over the install's SQLite database and ledger, the publication handler and a scripted GitHub, so each pass is the watcher's catch-up followed by a worker delivering what it queued.
#[Group('persistence')]
#[CoversClass(CatchUpCycleHandOvers::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(PublishReviewCyclesHandOver::class)]
#[UsesClass(PublishReviewCyclesHandOverHandler::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(LoopReviewComment::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ConfiguredProjectModes::class)]
final class CatchUpCycleHandOversTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string HEAD = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string FOUR_OF_FOUR = 'Review cycles used up (4 of 4); handed over to the Maintainer';

    private Ledger $ledger;
    private ScriptedGitHub $github;
    private QueuedCycleHandOvers $queue;
    private LockFactory $locks;
    private BufferingLogger $log;

    public function testAHeadHandedOverWithNothingPublishedGetsOneCommentAndOneStatusAndTheNextPassWritesNeither(): void
    {
        $this->handedOver(['cycles' => 6, 'limit' => 4]);

        self::assertSame([[1, 1], [0, 0]], [$this->pass(), $this->pass()]);
        self::assertSame(self::FOUR_OF_FOUR, $this->github->writes[1][1]['description'] ?? null);
    }

    public function testTwoPassesOverAHandOverTheForgeAlreadyShowsWriteNeitherACommentNorAStatus(): void
    {
        $this->handedOver(['cycles' => 4, 'limit' => 4]);
        $this->publishedWithoutARecord();

        self::assertSame([[0, 0], [0, 0]], [$this->pass(), $this->pass()]);
    }

    public function testAnOlderHandOverWithoutARecordedLimitIsPublishedWithTheConfirmedOne(): void
    {
        $this->handedOver(['cycles' => 5]);

        $this->pass(confirmed: 4);

        self::assertSame(self::FOUR_OF_FOUR, $this->github->writes[1][1]['description'] ?? null);
    }

    public function testAnOlderHandOverWithoutARecordedOrConfirmedLimitIsLoggedAndWritesNothing(): void
    {
        $this->handedOver(['cycles' => 5]);

        self::assertSame([0, 0], $this->pass());
        $logs = $this->log->cleanLogs();
        self::assertSame(['warning'], array_column($logs, 0));
        self::assertSame([true], array_map(static fn (mixed $message): bool => is_string($message) && str_contains($message, 'INTAKT_UNRECORDED_REVIEW_CYCLE_LIMIT'), array_column($logs, 1)));
    }

    public function testAHandOverRecordingALimitBelowOneIsLoggedAndWritesNothing(): void
    {
        $this->handedOver(['cycles' => 5, 'limit' => 0]);

        self::assertSame([0, 0], $this->pass(confirmed: 4));
        self::assertSame(['warning'], array_column($this->log->cleanLogs(), 0));
    }

    public function testAHeadHandedOverBecauseItsCiNeverStartedGetsNoPublication(): void
    {
        $this->queueHandedOver();
        $this->append(LedgerEventKind::CiStartHandedOver, ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, 'cause' => 'ci_never_started']);

        self::assertSame([[0, 0], []], [$this->pass(), $this->queue->queued]);
    }

    public function testAHeadWhoseLaterHandOverIsForAMissedCiStartGetsNoPublication(): void
    {
        $this->handedOver(['cycles' => 4, 'limit' => 4]);
        $this->append(LedgerEventKind::CiStartHandedOver, ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, 'cause' => 'ci_never_started']);

        self::assertSame([0, 0], $this->pass());
    }

    public function testAPublicationInterruptedAfterTheCommentGetsOnlyItsStatusOnTheNextPass(): void
    {
        $this->handedOver(['cycles' => 4, 'limit' => 4]);
        $this->github->refuseOnce('/statuses/'.self::HEAD, 502);
        try {
            $this->pass();
            self::fail('A refused status must fail the delivery.');
        } catch (ForgeWriteFailed) {
            $this->queue->queued = [];
        }

        self::assertSame([[0, 1], [0, 0]], [$this->pass(), $this->pass()]);
        self::assertSame(1, $this->writesEndingIn('/comments'));
    }

    public function testAHeadThatMovedOnIsQueuedAgainButWritesNothing(): void
    {
        $this->handedOver(['cycles' => 4, 'limit' => 4]);
        $this->github->pull = ['head' => ['sha' => str_repeat('b', 40)]];

        self::assertSame([[0, 0], [0, 0]], [$this->pass(), $this->pass()]);
        self::assertSame(['info', 'info'], array_column($this->github->log->cleanLogs(), 0));
    }

    public function testAHandOverOfAnotherProjectIsLeftToThatProjectsPass(): void
    {
        $this->handedOver(['cycles' => 4, 'limit' => 4]);

        $this->catchUp()->catchUpIn('beta');

        self::assertSame([], $this->queue->queued);
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $this->ledger = self::getContainer()->get(Ledger::class);
        $this->github = new ScriptedGitHub();
        $this->github->pull = ['head' => ['sha' => self::HEAD]];
        $this->queue = new QueuedCycleHandOvers();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->log = new BufferingLogger();
    }

    /**
     * @param array<string, int> $numbers
     */
    private function handedOver(array $numbers): void
    {
        $this->queueHandedOver();
        $this->append(LedgerEventKind::ReviewCyclesHandedOver, ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, 'cause' => 'review_cycles', ...$numbers]);
    }

    // Set as a hand-over sets it, so the row is what the lane lists as handed over.
    private function queueHandedOver(): void
    {
        $at = new MockClock('2026-12-18 10:00:00 UTC')->now();
        self::getContainer()->get(ReviewLaneHeads::class)->queue(new PushedHead('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD)), $at);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        self::assertSame(1, $connection->executeStatement('UPDATE review_lane_head SET handed_over_at = look_again_at WHERE change_id = ?', [self::PULL]));
    }

    /**
     * @param array<string, int|string> $payload
     */
    private function append(LedgerEventKind $kind, array $payload): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR), 'alpha'))->succeeded());
    }

    // Through a ledger of its own, because part 1 published hand-overs before the ledger kept a record of the publication.
    private function publishedWithoutARecord(): void
    {
        $earlier = new InMemoryLedger();
        self::assertTrue($earlier->append(new LedgerEvent(LedgerEventKind::ReviewCyclesHandedOver, json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD], JSON_THROW_ON_ERROR), 'alpha'))->succeeded());
        $this->handler($earlier)(new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 4));
    }

    // Comments and statuses counted apart, because a pass must write neither again and one cut off owes only its status.
    /**
     * @return array{int, int}
     */
    private function pass(int $confirmed = 0): array
    {
        $before = [$this->writesEndingIn('/comments'), $this->writesEndingIn('/statuses/'.self::HEAD)];
        $this->catchUp($confirmed)->catchUpIn('alpha');
        $queued = $this->queue->queued;
        $this->queue->queued = [];
        foreach ($queued as $handOver) {
            $this->handler($this->ledger)($handOver);
        }

        return [$this->writesEndingIn('/comments') - $before[0], $this->writesEndingIn('/statuses/'.self::HEAD) - $before[1]];
    }

    private function catchUp(int $confirmed = 0): CatchUpCycleHandOvers
    {
        return new CatchUpCycleHandOvers(self::getContainer()->get(ReviewLaneHeads::class), $this->ledger, $this->queue, $this->log, $confirmed);
    }

    private function handler(Ledger $ledger): PublishReviewCyclesHandOverHandler
    {
        $published = new PublishedReviews(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']), new HandedOverChanges(new InMemoryLedger()));

        return new PublishReviewCyclesHandOverHandler($published, $this->github->forge(), new ChangePublications($this->locks), self::getContainer()->get(ReviewRounds::class), $ledger, $this->log);
    }

    private function writesEndingIn(string $ending): int
    {
        return count(array_filter($this->github->writes, static fn (array $write): bool => str_ends_with($write[0], $ending)));
    }
}
