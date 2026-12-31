<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\FlagProjectAsReplay;
use Intakt\Core\Review\Contract\MarkVerdictsStale;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\WithdrawalCause;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\DecideRound\UnjudgedRounds;
use Intakt\Core\Review\UseCase\MarkReplay\FlagProjectAsReplayHandler;
use Intakt\Core\Review\UseCase\MarkVerdictsStale\MarkVerdictsStaleHandler;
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
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\ClockThatOpensARoundWhenFirstRead;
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
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;

// Over the real stored rounds and a scripted GitHub, with the container's clock pinned, so every deadline is a moment the test names.
#[Group('persistence')]
#[CoversClass(RecoverVerdictPublication::class)]
#[CoversClass(ReviewRound::class)]
#[CoversClass(QueuePublicationOfDecidedRound::class)]
#[CoversClass(PublishVerdictHandler::class)]
#[CoversClass(PublishVerdict::class)]
#[UsesClass(ListedHeads::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(UnjudgedRounds::class)]
#[UsesClass(WatcherLedger::class)]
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
#[UsesClass(MarkVerdictsStaleHandler::class)]
#[UsesClass(MarkVerdictsStale::class)]
final class RecoverVerdictPublicationTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string API = 'https://api.github.com/repos/acme/widgets';
    private const string COMMENT = 'POST '.self::API.'/issues/7/comments';
    private const string STATUS = 'POST '.self::API.'/statuses/'.SampleIdentity::HEAD;
    private const string REPLACEMENT = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string START = '2026-12-20T10:00:00+00:00';
    // Three hours, because each of the two reviewers and the judge has one before a round without a judgment is given up on.
    private const int CEILING = 3 * 3600;
    private RoundFixture $fixture;
    private ?DoctrineTransport $doctrineQueue = null;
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

    public function testAStaleMarkThatLandsWhileARetriedApprovalIsOnTheWayIsWithdrawnByThatSameRetry(): void
    {
        $roundId = $this->judgedRound();
        $this->passAfterMinutes(5);
        $published = [];
        $forge = self::createStub(ForgeWrites::class);
        $forge->method('publishVerdict')->willReturnCallback(function (string $project, ChangeId $change, PublishedVerdict $verdict) use ($roundId, &$published): bool {
            // Marked here, because only a mark that commits after the retry was admitted and before its status is written forces the race.
            if ([] === $published) {
                $this->markStale($roundId);
            }

            $published[] = [$verdict->status, $verdict->description];

            return true;
        });

        $this->deliverQueued($forge);

        self::assertSame([[HeadStatus::Success, 'Intakt approves this head.'], [HeadStatus::Failure, 'Intakt withdrew its review: this head failed a check after its round started (boot or CI).']], $published);
    }

    public function testAPublicationQueuedByTheReleaseBeforeIsPublishedAsAFirstPublication(): void
    {
        $roundId = $this->judgedRound();
        $payload = sprintf('O:%d:"%s":1:{s:7:"roundId";s:%d:"%s";}', strlen(PublishVerdict::class), PublishVerdict::class, strlen($roundId), $roundId);
        $publication = unserialize($payload);
        self::assertInstanceOf(PublishVerdict::class, $publication);

        $this->deliver($publication);

        self::assertSame([false, 1], [$publication->isRetry(), $this->writesOf(self::STATUS)]);
    }

    public function testAnAcceptedErrorStatusForAnUnreviewableHeadLeavesTheRoundUnpublishedAndRetriedAtTheNextDeadline(): void
    {
        $roundId = $this->judgedRound(new Verdict(Decision::Blocked, [], [], []));
        $this->passAfterMinutes(5);
        $this->deliverQueued();

        $this->passAfterMinutes(5 + 15);
        $this->deliverQueued();

        self::assertSame([2, 2], [count($this->queue->queued), $this->writesOf(self::STATUS)]);
        self::assertNull($this->fixture->transactions()->stored($roundId)->publishedAt());
    }

    public function testARetryIsQueuedInsideTheTransactionThatClaimsIt(): void
    {
        $this->judgedRound();

        $this->passAfterMinutes(5);

        self::assertSame([true], $this->queue->inTransaction);
    }

    public function testAQueueEntryTheTransportRefusesLeavesTheRetryDueForTheNextPass(): void
    {
        $this->judgedRound();
        $this->queue->refuseNext = true;

        try {
            $this->passAfterMinutes(5);
            self::fail('The refused queue entry was not reported.');
        } catch (TransportException) {
        }
        $this->pass();

        self::assertCount(1, $this->queue->queued);
    }

    public function testARetryQueuedOnTheApplicationsDoctrineTransportIsStoredWithItsClaim(): void
    {
        $roundId = $this->judgedRound();

        $this->clock->pinAt($this->after(5 * 60));
        $this->pass(commands: $this->commands());

        self::assertSame([$roundId], $this->retriesOnTheTransport());
        self::assertFalse($this->storedRound($roundId)->publicationRetryIsDue($this->clock->now()));
    }

    public function testAFailureAfterTheRetryReachedTheDoctrineTransportRollsBackTheQueueEntryAndTheClaim(): void
    {
        $roundId = $this->judgedRound();
        $this->clock->pinAt($this->after(5 * 60));

        try {
            $this->pass(commands: new FailingAfterQueueing($this->commands()));
            self::fail('The failure after the queue entry was not reported.');
        } catch (TransportException) {
        }

        self::assertSame([], $this->retriesOnTheTransport());
        self::assertTrue($this->storedRound($roundId)->publicationRetryIsDue($this->clock->now()));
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

    public function testTwoPassesAtTheDeadlineOfALostWithdrawalQueueOneRetryAndAnEarlierPassNone(): void
    {
        $roundId = $this->withdrawnUnjudgedRound(self::CEILING);

        $this->passAfterSeconds(5 * 60 - 1);
        $early = count($this->queue->queued);
        $this->passAfterMinutes(5);
        $this->pass();

        self::assertSame([0, [$roundId], [true]], [$early, $this->retriedRounds(), $this->queue->inTransaction]);
    }

    public function testALostWithdrawalOfAPullRequestHandedToIntaktIsRetriedInLiveMode(): void
    {
        $roundId = $this->withdrawnUnjudgedRound(self::CEILING);
        new WatcherLedger($this->fixture->ledger())->changeHandedToIntakt('alpha', $this->listedAt(SampleIdentity::HEAD));

        $this->passAfterMinutes(5, SampleIdentity::HEAD, 'live');

        self::assertSame([$roundId], $this->retriedRounds());
    }

    // The deadline is left as it was too, because the round recovery takes the round up only while it is due.
    public function testAWithdrawnRoundThatCanStillBeReviewedKeepsItsDeadlineForTheRoundRecovery(): void
    {
        $roundId = $this->withdrawnUnjudgedRound(self::CEILING - 1);

        $this->passAfterMinutes(5);

        self::assertSame([], $this->retriedRounds());
        self::assertTrue($this->storedRound($roundId)->publicationRetryIsDue($this->clock->now()));
    }

    public function testARoundThatEndedWithoutAJudgmentAndWasNotWithdrawnGetsNoRetry(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->fixture->clock->sleep(self::CEILING);

        $this->passAfterMinutes(5);

        self::assertSame([], $this->retriedRounds());
    }

    public function testAWithdrawnUnjudgedRoundOfAReplayProjectGetsNoRetry(): void
    {
        new FlagProjectAsReplayHandler($this->fixture->entities)(new FlagProjectAsReplay('alpha'));
        $this->withdrawnUnjudgedRound(self::CEILING);

        $this->passAfterMinutes(60);

        self::assertSame([], $this->retriedRounds());
    }

    public function testANewerJudgmentOfTheHeadReplacesAnOlderLostWithdrawal(): void
    {
        $this->withdrawnUnjudgedRound(self::CEILING);
        $this->deliver(new PublishVerdict($this->judgedRound()));

        $this->passAfterMinutes(60);

        self::assertSame([], $this->retriedRounds());
    }

    public function testARecordedWithdrawalOfANewerRoundLeavesAnOlderLostOneAlone(): void
    {
        $this->withdrawnUnjudgedRound(self::CEILING);
        $newer = $this->withdrawnUnjudgedRound(self::CEILING);
        $this->deliver(new PublishVerdict($newer));

        $this->passAfterMinutes(60);

        self::assertSame([], $this->retriedRounds());
    }

    public function testALostWithdrawalIsRetriedWhileANewerReviewOfTheHeadStillRuns(): void
    {
        $lost = $this->withdrawnUnjudgedRound(self::CEILING);
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        $this->passAfterMinutes(5);

        self::assertSame([$lost], $this->retriedRounds());
    }

    public function testALostWithdrawalOfAnEarlierHeadIsNotRetriedWhileTheChangeStandsAtAnotherHead(): void
    {
        $this->withdrawnUnjudgedRound(self::CEILING);

        $this->passAfterMinutes(60, self::REPLACEMENT);

        self::assertSame([], $this->retriedRounds());
    }

    // Recorded between the read and the claim, because only that order needs the second look under the lock.
    public function testAWithdrawalRecordedBetweenTheReadAndTheClaimQueuesNoRetry(): void
    {
        $roundId = $this->withdrawnUnjudgedRound(self::CEILING);

        $this->passAtTheDeadlineWhile(fn () => $this->recordWithdrawalOf($roundId));

        self::assertSame([], $this->retriedRounds());
        self::assertTrue($this->storedRound($roundId)->publicationRetryIsDue($this->clock->now()));
    }

    public function testANewerRoundJudgedBetweenTheReadAndTheClaimLeavesTheOlderLostWithdrawalAlone(): void
    {
        $lost = $this->withdrawnUnjudgedRound(self::CEILING);

        $this->passAtTheDeadlineWhile(fn () => $this->judgedRound());

        self::assertSame([], $this->retriedRounds());
        self::assertTrue($this->storedRound($lost)->publicationRetryIsDue($this->clock->now()));
    }

    public function testANewerWithdrawalRecordedBetweenTheReadAndTheClaimLeavesTheOlderLostOneAlone(): void
    {
        $lost = $this->withdrawnUnjudgedRound(self::CEILING);

        $this->passAtTheDeadlineWhile(fn () => $this->recordWithdrawalOf($this->withdrawnUnjudgedRound(self::CEILING)));

        self::assertSame([], $this->retriedRounds());
        self::assertTrue($this->storedRound($lost)->publicationRetryIsDue($this->clock->now()));
    }

    // The other side of the look under the lock, because a round that only started has not changed the head's status yet.
    public function testANewerRoundThatOnlyStartedBetweenTheReadAndTheClaimLeavesTheLostWithdrawalToBeClaimed(): void
    {
        $lost = $this->withdrawnUnjudgedRound(self::CEILING);

        $this->passAtTheDeadlineWhile(fn () => $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD));

        self::assertSame([$lost], $this->retriedRounds());
        self::assertFalse($this->storedRound($lost)->publicationRetryIsDue($this->clock->now()));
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
        $this->queue = $this->freshQueue();
        $entities = $this->entities();
        $entities->persist(new SeenChange('alpha', self::PULL, new OpenChange(new ChangeId(self::PULL), new CommitId(SampleIdentity::HEAD), $this->start)));
        $entities->flush();
    }

    // Armed on the pinned clock, because the fixture opens a round and measures its age on its own.
    private function withdrawnUnjudgedRound(int $ageInSeconds): string
    {
        $roundId = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $rounds = $this->fixture->transactionsAt($this->clock);
        $rounds->lookAgainSoon($rounds->stored($roundId));
        $this->fixture->clock->sleep($ageInSeconds);
        $this->markStale($roundId);

        return $roundId;
    }

    private function recordWithdrawalOf(string $roundId): void
    {
        $rounds = $this->fixture->transactions();
        $rounds->recordPublication($rounds->stored($roundId), HeadStatus::Failure, OwnerFindings::None);
    }

    // The recovery reads its clock first after it chose the round and before it takes the row lock, so the step lands exactly between the two.
    /**
     * @param Closure(): mixed $step
     */
    private function passAtTheDeadlineWhile(Closure $step): void
    {
        $this->clock->pinAt($this->after(5 * 60));
        $clock = new ClockThatOpensARoundWhenFirstRead($this->clock, $step);

        $this->recovery('reviewer-for-loop', $clock, $this->queue)->recoverFor('alpha', $this->listedAt(SampleIdentity::HEAD));
    }

    /**
     * @return list<string>
     */
    private function retriedRounds(): array
    {
        return array_map(static fn (PublishVerdict $retry): string => $retry->roundId, $this->queue->queued);
    }

    private function judgedRound(Verdict $every = new Verdict(Decision::Approve, [], [], [])): string
    {
        $vendor = new VerdictPerRole([], null, $every);
        $sent = count($this->fixture->bus->messages);
        $roundId = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        foreach (array_slice($this->fixture->bus->messages, $sent) as $message) {
            $this->fixture->deliver($message, $vendor);
        }
        foreach ($this->fixture->judgings() as $judging) {
            $this->fixture->judge($vendor)($judging);
        }

        return $roundId;
    }

    // A refused write is swallowed here, because Messenger would bring the message back and the next pass queues the retry on its own anyway.
    private function deliver(PublishVerdict $publication, ?ForgeWrites $forge = null): void
    {
        $handed = new HandedOverChanges($this->fixture->ledger());
        $verdicts = new VerdictForTheLoop(new StoredVerdicts(self::getContainer()->get('serializer.stored')), $this->fixture->findingStore(), new RoundLedgerReading($this->fixture->ledger(), $this->fixture->ledgerPayloads(), new ConfiguredPrices([])), new ChangeDecision());
        $mirror = new RoundStatusMirror($this->fixture->latestStatus(), $this->locks, new NullLogger(), new RecordingStatusLabels(['status:in-review']));
        $handler = new PublishVerdictHandler($this->fixture->transactions(), new PublishedReviews(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']), $handed), $verdicts, $this->ownerAsks(), $forge ?? $this->github->forge(), new ChangePublications($this->locks), $mirror, new NullLogger(), new EventDispatcher(), new ListedHeads($this->entities()));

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

    private function pass(string $head = SampleIdentity::HEAD, string $mode = 'reviewer-for-loop', ?MessageBusInterface $commands = null): void
    {
        $this->recovery($mode, $this->clock, $commands ?? $this->queue)->recoverFor('alpha', $this->listedAt($head));
    }

    private function recovery(string $mode, ClockInterface $clock, MessageBusInterface $commands): RecoverVerdictPublication
    {
        $published = new PublishedReviews(new ConfiguredProjectModes(['alpha' => $mode]), new HandedOverChanges($this->fixture->ledger()));
        $asks = $this->ownerAsks();

        return new RecoverVerdictPublication($published, $this->fixture->transactions(), $this->fixture->unjudgedRounds(), $asks, $clock, $commands, ReadinessWorld::owedRequests($this->fixture, $asks));
    }

    private function listedAt(string $head): OpenChange
    {
        return new OpenChange(new ChangeId(self::PULL), new CommitId($head), $this->clock->now());
    }

    // No path is protected, because these tests follow a verdict nobody has to be asked about.
    private function ownerAsks(): OwnerAsks
    {
        $protected = self::createStub(ProtectedHeads::class);
        $protected->method('of')->willReturn(ProtectedChanges::touching(new Paths()));

        return new ReadinessWorld()->asks($this->fixture, $protected);
    }

    private function deliverQueued(?ForgeWrites $forge = null): void
    {
        foreach (array_slice($this->queue->queued, $this->delivered) as $publication) {
            ++$this->delivered;
            $this->deliver($publication, $forge);
        }
    }

    // The application's command bus, so the withdrawal the mark queues stays out of the retries this test counts.
    private function markStale(string $roundId): void
    {
        $commands = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $commands);

        new MarkVerdictsStaleHandler($this->fixture->transactions(), $commands)(new MarkVerdictsStale($roundId, WithdrawalCause::FailedCheck));
    }

    private function freshQueue(): QueuedVerdictPublications
    {
        return new QueuedVerdictPublications($this->entities()->getConnection());
    }

    private function writesOf(string $write): int
    {
        return count(array_keys($this->github->stored, $write, true));
    }

    // Fresh services over the same database, because a restarted worker has none of the earlier ones and its entity manager holds nothing.
    private function restart(): void
    {
        $this->entities()->clear();
        $this->queue = $this->freshQueue();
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

    private function commands(): MessageBusInterface
    {
        return new SendingTo($this->transport());
    }

    // Built by the application's transport factory from the production DSN and the async transport's options, because the test environment's own async transport is in memory and the round fixture needs it.
    private function transport(): DoctrineTransport
    {
        if (!$this->doctrineQueue instanceof DoctrineTransport) {
            $factory = self::getContainer()->get('messenger.transport_factory');
            self::assertInstanceOf(TransportFactoryInterface::class, $factory);
            $transport = $factory->createTransport('doctrine://default', ['auto_setup' => false], new PhpSerializer());
            self::assertInstanceOf(DoctrineTransport::class, $transport);
            $transport->setup();
            $this->doctrineQueue = $transport;
        }

        return $this->doctrineQueue;
    }

    /**
     * @return list<string>
     */
    private function retriesOnTheTransport(): array
    {
        $retries = [];
        foreach ($this->transport()->all() as $queued) {
            $message = $queued->getMessage();
            if ($message instanceof PublishVerdict && $message->isRetry()) {
                $retries[] = $message->roundId;
            }
        }

        return $retries;
    }

    // Read from the database, because the claim changed the loaded round even when its transaction rolled back.
    private function storedRound(string $roundId): ReviewRound
    {
        $this->entities()->clear();

        return $this->fixture->transactions()->stored($roundId);
    }

    private function entities(): EntityManagerInterface
    {
        $entities = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entities);

        return $entities;
    }
}
