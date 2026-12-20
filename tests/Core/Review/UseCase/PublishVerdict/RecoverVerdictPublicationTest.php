<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\FlagProjectAsReplay;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\MarkReplay\FlagProjectAsReplayHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdictHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\QueuePublicationOfDecidedRound;
use Intakt\Core\Review\UseCase\PublishVerdict\RecoverVerdictPublication;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Plugin\Forge\RecordingStatusLabels;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Over the real stored rounds and a scripted GitHub, with the container's clock pinned, so every deadline is a moment the test names.
#[Group('persistence')]
#[CoversClass(RecoverVerdictPublication::class)]
#[CoversClass(ReviewRound::class)]
#[CoversClass(QueuePublicationOfDecidedRound::class)]
#[CoversClass(PublishVerdictHandler::class)]
#[CoversClass(PublishVerdict::class)]
#[UsesClass(ListedHeads::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ConfiguredProjectModes::class)]
#[UsesClass(OwnerAsks::class)]
#[UsesClass(VerdictForTheLoop::class)]
#[UsesClass(RoundLedgerReading::class)]
#[UsesClass(StoredVerdicts::class)]
#[UsesClass(FlagProjectAsReplayHandler::class)]
#[UsesClass(FlagProjectAsReplay::class)]
final class RecoverVerdictPublicationTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string API = 'https://api.github.com/repos/acme/widgets';
    private const string COMMENT = 'POST '.self::API.'/issues/7/comments';
    private const string STATUS = 'POST '.self::API.'/statuses/'.SampleIdentity::HEAD;
    private const string REPLACEMENT = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string START = '2026-12-20T10:00:00+00:00';

    private RoundFixture $fixture;
    private ScriptedGitHub $github;
    private PinnableClock $clock;
    private QueuedVerdictPublications $queue;
    private LockFactory $locks;
    private int $delivered = 0;
    private DateTimeImmutable $start;

    public function testAJudgedRoundWhoseStatusWasRefusedAfterItsCommentIsPublishedByTheRetryWithoutASecondComment(): void
    {
        $roundId = $this->judgedRound();
        $this->github->refuseOnce('/statuses/'.SampleIdentity::HEAD, 500);
        $this->deliver(new PublishVerdict($roundId));

        $this->passAfterMinutes(5);
        $this->deliverQueued();

        self::assertSame([1, 1, 1], [$this->writesOf(self::COMMENT), $this->writesOf(self::STATUS), count($this->queue->queued)]);
        self::assertInstanceOf(DateTimeImmutable::class, $this->fixture->transactions()->stored($roundId)->publishedAt());
    }

    public function testARoundWhoseQueueEntryWasLostByARestartAfterJudgmentIsPublishedFromTheStoredDeadline(): void
    {
        $roundId = $this->judgedRound();
        $this->restart();

        $this->passAfterMinutes(5);
        $this->deliverQueued();

        self::assertSame([1, 1], [$this->writesOf(self::COMMENT), $this->writesOf(self::STATUS)]);
        self::assertInstanceOf(DateTimeImmutable::class, $this->fixture->transactions()->stored($roundId)->publishedAt());
    }

    public function testNoRetryIsQueuedJustBeforeTheFirstDeadline(): void
    {
        $this->judgedRound();

        $this->passAfterSeconds(5 * 60 - 1);

        self::assertCount(0, $this->queue->queued);
    }

    public function testARoundJudgedByTheReleaseBeforeWithoutADeadlineIsRetriedAtOnce(): void
    {
        $roundId = $this->judgedRound();
        $this->entities()->getConnection()->executeStatement('UPDATE review_round SET publication_retry_at = NULL');
        $this->restart();

        $this->passAfterSeconds(0);
        $this->deliverQueued();

        self::assertInstanceOf(DateTimeImmutable::class, $this->fixture->transactions()->stored($roundId)->publishedAt());
    }

    public function testRepeatedPublicationFailuresWaitFiveFifteenFortyFiveSixtyAndSixtyMinutes(): void
    {
        $this->judgedRound();
        $elapsed = 0;
        $queued = [];

        foreach ([5, 15, 45, 60, 60] as $minutes) {
            $this->clock->pinAt($this->after($elapsed + $minutes * 60 - 1));
            $this->pass();
            $before = count($this->queue->queued);
            $this->clock->pinAt($this->after($elapsed + $minutes * 60));
            $this->pass();
            $this->github->refuseOnce('/statuses/'.SampleIdentity::HEAD, 500);
            $this->deliverQueued();
            $queued[] = [$before, count($this->queue->queued)];
            $elapsed += $minutes * 60;
        }

        self::assertSame([[0, 1], [1, 2], [2, 3], [3, 4], [4, 5]], $queued);
    }

    public function testAReplacementHeadListedBeforeAQueuedRetryRunsKeepsTheOldVerdictFromBeingWrittenOrScheduledAgain(): void
    {
        $this->judgedRound();
        $this->passAfterMinutes(5);
        $this->supersede();

        $this->deliverQueued();
        $this->passAfterMinutes(15 + 5, self::REPLACEMENT);

        self::assertSame([0, 0, 1], [$this->writesOf(self::COMMENT), $this->writesOf(self::STATUS), count($this->queue->queued)]);
    }

    public function testARetryDeliveredAfterAnotherWorkerRecordedThePublicationWritesNothing(): void
    {
        $roundId = $this->judgedRound();
        $this->passAfterMinutes(5);
        $rounds = $this->fixture->transactions();
        $rounds->recordPublication($rounds->stored($roundId), HeadStatus::Success, OwnerFindings::None);

        $this->deliverQueued();

        self::assertSame([0, 0], [$this->writesOf(self::COMMENT), $this->writesOf(self::STATUS)]);
    }

    public function testTwoPassesAtTheSameDeadlineQueueOneRetry(): void
    {
        $this->judgedRound();

        $this->passAfterMinutes(5);
        $this->pass();

        self::assertCount(1, $this->queue->queued);
    }

    public function testAnUnjudgedRoundGetsNoAutomaticRetry(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        $this->passAfterMinutes(60);

        self::assertCount(0, $this->queue->queued);
    }

    public function testARoundOfAReplayProjectGetsNoAutomaticRetry(): void
    {
        new FlagProjectAsReplayHandler($this->fixture->entities)(new FlagProjectAsReplay('alpha'));
        $this->judgedRound();

        $this->passAfterMinutes(60);

        self::assertCount(0, $this->queue->queued);
    }

    public function testAProjectInLiveModeGetsNoAutomaticRetry(): void
    {
        $this->judgedRound();

        $this->passAfterMinutes(60, SampleIdentity::HEAD, 'live');

        self::assertCount(0, $this->queue->queued);
    }

    public function testARoundOfAnEarlierHeadIsNotRetriedWhileTheChangeStandsAtAnotherHead(): void
    {
        $this->judgedRound();

        $this->passAfterMinutes(60, self::REPLACEMENT);

        self::assertCount(0, $this->queue->queued);
    }

    protected function setUp(): void
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        $clock->pinAt(self::START);
        $this->start = new MockClock(self::START)->now();
        $this->clock = $clock;
        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']));
        $this->github = new ScriptedGitHub();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->queue = new QueuedVerdictPublications();
        $entities = $this->entities();
        $entities->persist(new SeenChange('alpha', self::PULL, new OpenChange(new ChangeId(self::PULL), new CommitId(SampleIdentity::HEAD), $this->start)));
        $entities->flush();
    }

    private function judgedRound(): string
    {
        $vendor = new VerdictPerRole([]);
        $roundId = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        foreach ($this->fixture->bus->messages as $message) {
            $this->fixture->deliver($message, $vendor);
        }
        foreach ($this->fixture->judgings() as $judging) {
            $this->fixture->judge($vendor)($judging);
        }

        return $roundId;
    }

    // A refused write is swallowed here, because Messenger would bring the message back and the next pass queues the retry on its own anyway.
    private function deliver(PublishVerdict $publication): void
    {
        $handed = new HandedOverChanges($this->fixture->ledger());
        $protected = self::createStub(ProtectedHeads::class);
        $protected->method('of')->willReturn(ProtectedChanges::touching(new Paths()));
        $verdicts = new VerdictForTheLoop(new StoredVerdicts(self::getContainer()->get('serializer.stored')), $this->fixture->findingStore(), new RoundLedgerReading($this->fixture->ledger(), $this->fixture->ledgerPayloads(), new ConfiguredPrices([])), new ChangeDecision());
        $mirror = new RoundStatusMirror($this->fixture->latestStatus(), $this->locks, new NullLogger(), new RecordingStatusLabels(['status:in-review']));
        $handler = new PublishVerdictHandler($this->fixture->transactions(), new PublishedReviews(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']), $handed), $verdicts, new OwnerAsks($handed, $protected, $this->fixture->ledger()), $this->github->forge(), new ChangePublications($this->locks), $mirror, new NullLogger(), new EventDispatcher(), new ListedHeads($this->entities()));

        try {
            $handler($publication);
        } catch (ForgeWriteFailed) {
            return;
        }
    }

    private function passAfterMinutes(int $minutes, string $head = SampleIdentity::HEAD, string $mode = 'reviewer-for-loop'): void
    {
        $this->passAfterSeconds($minutes * 60, $head, $mode);
    }

    private function passAfterSeconds(int $seconds, string $head = SampleIdentity::HEAD, string $mode = 'reviewer-for-loop'): void
    {
        $this->clock->pinAt($this->after($seconds));
        $this->pass($head, $mode);
    }

    private function after(int $seconds): string
    {
        return $this->start->modify(sprintf('+%d seconds', $seconds))->format(DATE_ATOM);
    }

    private function pass(string $head = SampleIdentity::HEAD, string $mode = 'reviewer-for-loop'): void
    {
        $recovery = new RecoverVerdictPublication(new ConfiguredProjectModes(['alpha' => $mode]), $this->fixture->transactions(), $this->clock, $this->queue);

        $recovery->recoverFor('alpha', new OpenChange(new ChangeId(self::PULL), new CommitId($head), $this->clock->now()));
    }

    private function deliverQueued(): void
    {
        foreach (array_slice($this->queue->queued, $this->delivered) as $publication) {
            ++$this->delivered;
            $this->deliver($publication);
        }
    }

    private function writesOf(string $write): int
    {
        return count(array_keys($this->github->stored, $write, true));
    }

    // Fresh services over the same database, because a restarted worker has none of the earlier ones and its entity manager holds nothing.
    private function restart(): void
    {
        $this->entities()->clear();
        $this->queue = new QueuedVerdictPublications();
        $this->delivered = 0;
    }

    // As the watcher's listing records a push, because the retry reads the head the newest listing holds.
    private function supersede(): void
    {
        $seen = $this->entities()->find(SeenChange::class, ['project' => 'alpha', 'change' => self::PULL]);
        self::assertInstanceOf(SeenChange::class, $seen);
        $seen->see(new OpenChange(new ChangeId(self::PULL), new CommitId(self::REPLACEMENT), $this->clock->now()->modify('+1 second')));
        $this->entities()->flush();
    }

    private function entities(): EntityManagerInterface
    {
        $entities = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entities);

        return $entities;
    }
}
