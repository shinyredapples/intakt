<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Doctrine\DBAL\Exception\InvalidArgumentException;
use Intakt\Core\Ai\Contract\AgentSessionNotFound;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Platform\Contract\AbandonedDeliveryHolds;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\MarkVerdictsStale;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Review\Contract\RoundEndings;
use Intakt\Core\Review\Contract\RoundEnds;
use Intakt\Core\Review\Contract\WithdrawalCause;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\Infrastructure\HoldRoundUntilEveryReviewerFinished;
use Intakt\Core\Review\UseCase\MarkVerdictsStale\MarkVerdictsStaleHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdictHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\AbandonedReviewerHolds;
use Intakt\Core\Review\UseCase\RunReviewRound\BlockReviewerOfFailedMessage;
use Intakt\Core\Review\UseCase\RunReviewRound\EndedRoundCheckouts;
use Intakt\Core\Review\UseCase\RunReviewRound\PanelState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReplacedHeadReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerPanels;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerStillHeld;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Core\Watcher\Contract\ReplacedHeads;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StaleVerdicts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedTask;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadMove;
use Intakt\Plugin\Forge\Contract\HeadMoveKind;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenFindingsWrites;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Watcher\RecordedTitle;
use Intakt\Tests\Core\Watcher\TrustedAuthors;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordingForgeWrites;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\StandingQueryBus;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

// The head moves through the watcher's own check of its earlier rounds, so Review's round keeps the state seen on a real install: the watcher's entry is stale and the round is not.
#[Group('persistence')]
#[CoversClass(ReplacedHeadReviews::class)]
#[CoversClass(ReviewerPanels::class)]
#[CoversClass(PanelState::class)]
#[CoversClass(EndedRoundCheckouts::class)]
#[CoversClass(BlockReviewerOfFailedMessage::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ReviewerLeases::class)]
#[CoversClass(HoldRoundUntilEveryReviewerFinished::class)]
#[CoversClass(ReviewRound::class)]
#[CoversClass(RoundReviewer::class)]
#[UsesClass(StaleVerdicts::class)]
#[UsesClass(StartedRounds::class)]
#[UsesClass(StartedRound::class)]
final class ReplacedHeadTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/5445';

    private RoundFixture $fixture;

    private StartedRounds $watched;

    private RecordingForgeWrites $forge;

    public function testAReviewerWhoseHeadWasReplacedBeforeItsFirstCallCallsNoVendorAndEnds(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        $this->moveTheHead(HeadMoveKind::Commits);
        $vendor = new VerdictPerRole();

        $this->deliverAll($old, $vendor);

        self::assertSame(0, $vendor->calls);
        self::assertSame([[ReviewerState::Blocked, null], [ReviewerState::Blocked, null]], $this->endsOf($old));
        self::assertCount(2, $this->fixture->bus->messages, 'No reviewer was queued again.');
        self::assertNotContains(LedgerEventKind::ReviewerStarted, $this->fixture->ledgerKinds());
    }

    public function testAReviewerWhoseHoldWasAbandonedCallsNoVendorOnceItsHeadWasReplaced(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        [$message] = $this->messagesOf($old);
        $this->fixture->takeAsDeliveryAndStop($message, '7');
        $this->moveTheHead(HeadMoveKind::Commits);
        $this->endTheHoldOf($message, '7');
        self::assertTrue($this->watchedAt(SampleIdentity::HEAD)->isStale());
        self::assertFalse($this->fixture->round($old)->hasStaleVerdicts());
        $vendor = new VerdictPerRole();

        $this->fixture->deliver($message, $vendor);

        self::assertSame(0, $vendor->calls);
        self::assertSame(ReviewerState::Blocked, $this->fixture->reviewer($message->reviewerId)->state());
        self::assertSame('a newer push replaced the head under review', $this->fixture->reviewer($message->reviewerId)->failure());
    }

    public function testAnInterruptedReviewerIsNotResumedOnceItsHeadWasReplaced(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        [$message] = $this->messagesOf($old);
        $this->fixture->leases($this->fixture->entities)->recordInterrupted($this->fixture->takeAndStop($message));
        $this->moveTheHead(HeadMoveKind::Commits);
        $vendor = new VerdictPerRole();

        $this->fixture->deliver($message, $vendor);

        self::assertSame(0, $vendor->calls);
        self::assertSame(ReviewerState::Blocked, $this->fixture->reviewer($message->reviewerId)->state());
    }

    public function testAReviewerThatLostItsSessionDoesNotStartOverOnceItsHeadWasReplaced(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        $calls = 0;
        $vendor = new RedeliveredDuringTheCall(function () use (&$calls): void {
            ++$calls;
            $this->moveTheHead(HeadMoveKind::Commits);
        }, AgentSessionNotFound::onResume());

        $this->fixture->deliver($this->messagesOf($old)[0], $vendor);

        self::assertSame(1, $calls);
        self::assertTrue($this->fixture->reviewer($this->messagesOf($old)[0]->reviewerId)->endedWithReplacedHead());
    }

    public function testAClosedStartGateDoesNotQueueAReviewerOfAReplacedHeadAgain(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        $this->moveTheHead(HeadMoveKind::Commits);
        $this->fixture->network->offline = true;

        $this->deliverAll($old, new VerdictPerRole());

        self::assertCount(2, $this->fixture->bus->messages);
        self::assertTrue($this->fixture->round($old)->endedWithReplacedHead());
    }

    public function testAReviewerAnotherWorkerStillRunsIsLeftAloneWhenItsHeadIsReplaced(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        $second = new VerdictPerRole();
        $refused = null;

        $this->fixture->deliver($this->messagesOf($old)[0], new RedeliveredDuringTheCall(function () use ($old, $second, &$refused): void {
            $this->moveTheHead(HeadMoveKind::Commits);
            $refused = $this->refusalOf($this->messagesOf($old)[0], $second);
        }));

        self::assertNotNull($refused);
        self::assertSame(0, $second->calls);
        self::assertSame(ReviewerState::Verdict, $this->fixture->reviewer($this->messagesOf($old)[0]->reviewerId)->state());
    }

    public function testARoundEndedWithItsReplacedHeadIsNeitherJudgedNorPublished(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        $this->moveTheHead(HeadMoveKind::Commits);

        $this->finish($old, new VerdictPerRole());

        self::assertSame(RoundState::Collecting, $this->fixture->round($old)->state());
        self::assertSame([], $this->fixture->judgings());
        self::assertSame([], $this->forge->published);
    }

    public function testAVerdictStoredBesideAnEndedReviewerDoesNotCompleteTheRound(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        [$first, $second] = $this->messagesOf($old);
        $this->fixture->deliver($first, new VerdictPerRole());
        $this->moveTheHead(HeadMoveKind::Commits);

        $this->fixture->deliver($second, new VerdictPerRole());

        self::assertSame([ReviewerState::Verdict, ReviewerState::Blocked], array_column($this->endsOf($old), 0));
        self::assertSame(RoundState::Collecting, $this->fixture->round($old)->state());
        self::assertSame([], $this->fixture->judgings());
    }

    public function testACallAlreadyRunningStoresItsVerdictButTheEndedRoundPublishesNothing(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        [$first, $second] = $this->messagesOf($old);

        $this->fixture->deliver($first, new RedeliveredDuringTheCall(function () use ($second): void {
            $this->moveTheHead(HeadMoveKind::Commits);
            $this->fixture->deliver($second, new VerdictPerRole());
            self::assertSame([], $this->fixture->discards->messages, 'The running reviewer still reads the checkout.');
        }));
        $this->publishAllOf($old);

        self::assertSame([ReviewerState::Verdict, ReviewerState::Blocked], array_column($this->endsOf($old), 0));
        self::assertSame([], $this->forge->published);
        self::assertSame([$old], $this->fixture->discards->rounds());
    }

    public function testTheCheckoutOfAnEndedRoundIsGivenUpOnceItsLastReviewerEnded(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        $this->moveTheHead(HeadMoveKind::Commits);
        [$first, $second] = $this->messagesOf($old);

        $this->fixture->deliver($first, new VerdictPerRole());
        self::assertSame([], $this->fixture->discards->messages);
        $this->fixture->deliver($second, new VerdictPerRole());

        self::assertSame([$old], $this->fixture->discards->rounds());
        self::assertSame($this->fixture->round($old)->checkoutRoot(), $this->fixture->discards->messages[0]->round->checkoutRoot);
    }

    public function testTheRoundOfTheReplacementHeadCompletesAndIsPublished(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        $this->moveTheHead(HeadMoveKind::Commits);
        $new = $this->startAt(SampleIdentity::NEW_HEAD);
        $vendor = new VerdictPerRole();

        $this->finish($old, $vendor);
        $this->finish($new, $vendor);

        self::assertSame([$new, $new], $vendor->rounds);
        self::assertSame(RoundState::Judged, $this->fixture->round($new)->state());
        self::assertSame([SampleIdentity::NEW_HEAD], $this->publishedHeads());
    }

    // On the real vendor stack over a scripted platform, because only it writes the usage rows that would show a paid call.
    public function testAHeadReplacedWhileItsReviewerMessagesWaitLeavesNoUsageOrPublicationAndItsReplacementCompletes(): void
    {
        $scripted = new ScriptedRound($this->fixture, self::getContainer());
        $vendor = $scripted->vendor($scripted->answering('approve'), $scripted->answering('approve'));
        $old = $this->startAt(SampleIdentity::HEAD);
        $this->moveTheHead(HeadMoveKind::Commits);
        $new = $this->startAt(SampleIdentity::NEW_HEAD);
        $usageBefore = $scripted->usagePhasesByCall();

        $this->finish($old, $vendor);
        $usageAfter = $scripted->usagePhasesByCall();
        $publishedForOld = $this->publishedHeads();
        $this->finish($new, $vendor);

        self::assertSame([[], [], []], [$usageBefore, $usageAfter, $publishedForOld]);
        self::assertSame([['started', 'settled'], ['started', 'settled']], array_values($scripted->usagePhasesByCall()));
        // Without the null rows, because only the row of a call's start names its round.
        self::assertSame([$new, $new], array_values(array_filter($scripted->payloadValues(LedgerEventKind::UsageRecorded, 'round'), static fn (mixed $round): bool => null !== $round)));
        self::assertSame([RoundState::Collecting, RoundState::Judged], array_map(fn (string $round): RoundState => $this->fixture->round($round)->state(), [$old, $new]));
        self::assertSame(RoundEnds::HeadReplaced, $this->service(RoundEndings::class)->lookup()->ofUnjudged($old, 2, $this->fixture->clock->now())?->end);
        self::assertSame([SampleIdentity::NEW_HEAD], $this->publishedHeads());
    }

    public function testAVerdictFinishedBeforeTheReplacementIsStillJudgedAndPublished(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        $vendor = new VerdictPerRole();
        $this->deliverAll($old, $vendor);
        $this->moveTheHead(HeadMoveKind::Commits);

        $this->finish($old, $vendor);

        self::assertSame(2, $vendor->calls);
        self::assertSame(RoundState::Judged, $this->fixture->round($old)->state());
        self::assertSame([SampleIdentity::HEAD], $this->publishedHeads());
    }

    public function testAHeadThatReturnsGetsAFreshReviewedRoundWhileTheEndedRoundStaysEnded(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        [$first, $second] = $this->messagesOf($old);
        $this->moveTheHead(HeadMoveKind::Commits);
        $vendor = new VerdictPerRole();
        $this->fixture->deliver($first, $vendor);

        $fresh = $this->startAt(SampleIdentity::HEAD);
        self::assertSame($fresh, $this->watchedAt(SampleIdentity::HEAD)->roundId());
        $this->fixture->deliver($second, $vendor);
        $this->finish($fresh, $vendor);

        self::assertSame([$fresh, $fresh], $vendor->rounds);
        self::assertSame([RoundState::Collecting, RoundState::Judged], array_map(fn (string $round): RoundState => $this->fixture->round($round)->state(), [$old, $fresh]));
        self::assertSame([SampleIdentity::HEAD], $this->publishedHeads());
    }

    public function testAReviewerCallsNoVendorWhenAnotherEndsAndTheHeadReturnsBetweenItsTwoReads(): void
    {
        $old = '';
        $vendor = new VerdictPerRole();
        $this->fixture = new RoundFixture(self::getContainer(), replacedHeads: new ReplacedHeadsAskedLate($this->service(ReplacedHeads::class), function () use (&$old, $vendor): void {
            $this->moveTheHead(HeadMoveKind::Commits);
            $this->fixture->deliver($this->messagesOf($old)[0], $vendor);
            $this->startAt(SampleIdentity::HEAD);
        }));
        $old = $this->startAt(SampleIdentity::HEAD);

        $this->fixture->deliver($this->messagesOf($old)[1], $vendor);

        self::assertNotSame($old, $this->watchedAt(SampleIdentity::HEAD)->roundId(), 'The watcher no longer knows of the move.');
        self::assertSame(0, $vendor->calls);
        self::assertSame([ReviewerState::Blocked, ReviewerState::Blocked], array_column($this->endsOf($old), 0));
    }

    public function testTheCheckoutOfAnEndedRoundIsGivenUpWhenItsLastReviewerMessageFailsForGood(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        $this->moveTheHead(HeadMoveKind::Commits);
        [$first, $second] = $this->messagesOf($old);
        $this->fixture->deliver($first, new VerdictPerRole());

        $this->failForGood($second);

        self::assertSame([$old], $this->fixture->discards->rounds());
        self::assertSame(RoundState::Collecting, $this->fixture->round($old)->state());
    }

    public function testTheCheckoutOfACurrentRoundIsKeptForItsJudgingWhenAReviewerMessageFailsForGood(): void
    {
        $round = $this->startAt(SampleIdentity::HEAD);
        [$first, $second] = $this->messagesOf($round);
        $this->fixture->deliver($first, new VerdictPerRole());

        $this->failForGood($second);

        self::assertSame([], $this->fixture->discards->messages);
        self::assertSame(RoundState::Complete, $this->fixture->round($round)->state());
    }

    public function testACheckoutThatCannotBeGivenUpIsLoggedAndStopsNoWorker(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        $this->moveTheHead(HeadMoveKind::Commits);
        $this->deliverAll($old, new VerdictPerRole());

        new EndedRoundCheckouts(new ReviewerPanels($this->fixture->entities), new FailingBus(), $this->fixture->log)->discardOnceDone($this->messagesOf($old)[1]->reviewerId);

        self::assertSame(['warning'], array_column($this->fixture->log->cleanLogs(), 0));
    }

    public function testAReviewerNotYetEndedWhenItsHeadReturnsRunsAsBefore(): void
    {
        $old = $this->startAt(SampleIdentity::HEAD);
        $this->moveTheHead(HeadMoveKind::Commits);
        $this->startAt(SampleIdentity::HEAD);
        $vendor = new VerdictPerRole();

        $this->deliverAll($old, $vendor);

        self::assertSame([$old, $old], $vendor->rounds);
    }

    public function testTheReviewersOfACurrentRoundCallTheVendor(): void
    {
        $round = $this->startAt(SampleIdentity::HEAD);
        $vendor = new VerdictPerRole();

        $this->deliverAll($round, $vendor);

        self::assertSame(2, $vendor->calls);
        self::assertSame(RoundState::Complete, $this->fixture->round($round)->state());
        self::assertSame([], $this->fixture->discards->messages);
    }

    public function testTheReviewersOfARoundStaleForAFailedCheckCallTheVendor(): void
    {
        $round = $this->startAt(SampleIdentity::HEAD);
        $this->watched->oweWithdrawalOnce($this->watchedAt(SampleIdentity::HEAD), WithdrawalCause::FailedCheck, static function (): void {});
        new MarkVerdictsStaleHandler($this->fixture->transactions(), $this->service(MessageBusInterface::class))(new MarkVerdictsStale($round, WithdrawalCause::FailedCheck));
        self::assertTrue($this->fixture->round($round)->hasStaleVerdicts());
        $vendor = new VerdictPerRole();

        $this->deliverAll($round, $vendor);

        self::assertSame(2, $vendor->calls);
        self::assertSame(RoundState::Complete, $this->fixture->round($round)->state());
    }

    public function testTheReviewersOfAHeadMovedByACleanMergeOfMainThatKeepsItsVerdictsCallTheVendor(): void
    {
        $round = $this->startAt(SampleIdentity::HEAD);
        $this->moveTheHead(HeadMoveKind::CleanMergeOfBase);
        $vendor = new VerdictPerRole();

        $this->deliverAll($round, $vendor);

        self::assertSame(2, $vendor->calls);
        self::assertSame(RoundState::Complete, $this->fixture->round($round)->state());
    }

    public function testTheReviewersOfARoundWhoseProofCannotBeReadCallTheVendor(): void
    {
        $unreadable = self::createStub(ReplacedHeads::class);
        $unreadable->method('wasReplaced')->willThrowException(new InvalidArgumentException('The watcher table cannot be read.'));
        $this->fixture = new RoundFixture(self::getContainer(), replacedHeads: $unreadable);
        $round = $this->startAt(SampleIdentity::HEAD);
        $this->moveTheHead(HeadMoveKind::Commits);
        $vendor = new VerdictPerRole();

        $this->deliverAll($round, $vendor);

        self::assertSame(2, $vendor->calls);
        self::assertSame(RoundState::Complete, $this->fixture->round($round)->state());
        self::assertSame(array_fill(0, 4, 'warning'), array_column($this->fixture->log->cleanLogs(), 0), 'Each of the two reviewers is asked before its start and before its call.');
    }

    public function testAReviewerBesideAnEndedOneCallsNoVendorWhenTheWatcherCannotBeRead(): void
    {
        $asked = 0;
        $this->watcherAnswers(static function () use (&$asked): bool {
            return 1 === ++$asked ? true : throw new InvalidArgumentException('The watcher table cannot be read.');
        });
        $old = $this->startAt(SampleIdentity::HEAD);
        [$first, $second] = $this->messagesOf($old);
        $vendor = new VerdictPerRole();
        $this->fixture->deliver($first, $vendor);

        $this->fixture->deliver($second, $vendor);

        self::assertSame(0, $vendor->calls);
        self::assertSame([ReviewerState::Blocked, ReviewerState::Blocked], array_column($this->endsOf($old), 0));
    }

    public function testAReviewerCallsNoVendorWhenAnotherEndsWhileTheWatcherCannotBeRead(): void
    {
        $vendor = new VerdictPerRole();
        $asked = 0;
        $old = '';
        $this->watcherAnswers(function () use (&$asked, &$old, $vendor): bool {
            $question = ++$asked;
            // The second question is the one right before the call, so the other reviewer, whose own question is the third, ends between this worker's two reads.
            if (2 === $question) {
                $this->fixture->deliver($this->messagesOf($old)[0], $vendor);
            }

            return $question > 2 ? true : throw new InvalidArgumentException('The watcher table cannot be read.');
        });
        $old = $this->startAt(SampleIdentity::HEAD);

        $this->fixture->deliver($this->messagesOf($old)[1], $vendor);

        self::assertSame(0, $vendor->calls);
        self::assertSame([ReviewerState::Blocked, ReviewerState::Blocked], array_column($this->endsOf($old), 0));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->watched = $this->service(StartedRounds::class);
        $this->forge = new RecordingForgeWrites();
    }

    /**
     * @param Closure(): bool $answer
     */
    private function watcherAnswers(Closure $answer): void
    {
        $watcher = self::createStub(ReplacedHeads::class);
        $watcher->method('wasReplaced')->willReturnCallback($answer);
        $this->fixture = new RoundFixture(self::getContainer(), replacedHeads: $watcher);
    }

    // Through the watcher's own start, so a head that returns replaces the record of its earlier round as it does on an install.
    private function startAt(string $head): string
    {
        $round = null;
        $this->watched->startOnce('alpha', $this->open($head), function () use ($head, &$round): QueuedRound {
            $round = $this->fixture->startAtHead(self::PULL, $head);

            return new QueuedRound($round, __DIR__);
        });
        self::assertIsString($round);
        $this->watched->recordOnce($this->watchedAt($head), static function (): void {});

        return $round;
    }

    // The watcher's own check of the rounds of earlier heads, with Review's real identity rules, so only a move whose verdicts no longer stand marks a round.
    private function moveTheHead(HeadMoveKind $kind): void
    {
        $queries = new StandingQueryBus($this->fixture->identityAt(SampleIdentity::HEAD, 2), $this->fixture->entities);
        $queries->move = new HeadMove($kind, new Paths('src/Thing.php'));
        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), RoundFixture::TASK, new RecordedTitle(), new TrustedAuthors());

        new StaleVerdicts($queries, $this->service(MessageBusInterface::class), $this->watched, $this->service(WatcherLedger::class), self::createStub(OpenFindingsWrites::class))->noteMovedHead($project, $this->open(SampleIdentity::NEW_HEAD), new WatchedTask(RoundFixture::TASK));
    }

    private function open(string $head): OpenChange
    {
        return new OpenChange(new ChangeId(self::PULL), new CommitId($head), $this->fixture->clock->now());
    }

    /**
     * @return list<ReviewWithReviewer>
     */
    private function messagesOf(string $round): array
    {
        $reviewers = array_map(static fn (RoundReviewer $reviewer): string => $reviewer->id()->toRfc4122(), $this->fixture->round($round)->reviewers());

        return array_values(array_filter($this->fixture->bus->messages, static fn (ReviewWithReviewer $message): bool => in_array($message->reviewerId, $reviewers, true)));
    }

    private function endTheHoldOf(ReviewWithReviewer $message, string $delivery): void
    {
        $holds = new AbandonedReviewerHolds($this->fixture->entities, $this->fixture->clock);
        self::assertInstanceOf(AbandonedDeliveryHolds::class, $holds);
        $connection = $this->fixture->entities->getConnection();
        $connection->transactional(static fn () => $holds->endHoldsOf($message, $delivery, $connection));
    }

    private function watchedAt(string $head): StartedRound
    {
        return $this->watched->roundAt('alpha', $this->open($head)) ?? self::fail('The watcher holds no round of the head.');
    }

    private function deliverAll(string $round, Vendor $vendor): void
    {
        foreach ($this->messagesOf($round) as $message) {
            $this->fixture->deliver($message, $vendor);
        }
    }

    private function refusalOf(ReviewWithReviewer $message, Vendor $vendor): ?ReviewerStillHeld
    {
        try {
            $this->fixture->deliver($message, $vendor);
        } catch (ReviewerStillHeld $held) {
            return $held;
        }

        return null;
    }

    private function failForGood(ReviewWithReviewer $message): void
    {
        ($this->fixture->failedMessages())(new WorkerMessageFailedEvent(new Envelope($message), 'async', new RuntimeException('gave up')));
    }

    // The judging and the publication too, because a round that publishes nothing must be shown to have had the chance.
    private function finish(string $round, Vendor $vendor): void
    {
        $this->deliverAll($round, $vendor);

        foreach ($this->fixture->judgings() as $judging) {
            if ($judging->roundId === $round) {
                $this->fixture->judge($vendor)($judging);
            }
        }

        $this->publishAllOf($round);
    }

    private function publishAllOf(string $round): void
    {
        $handed = new HandedOverChanges($this->fixture->ledger());
        $publish = new PublishVerdictHandler(
            $this->fixture->transactions(),
            new PublishedReviews(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']), $handed),
            $this->service(VerdictForTheLoop::class),
            $this->service(OwnerAsks::class),
            $this->forge,
            new ChangePublications(new LockFactory(new InMemoryStore())),
            $this->service(RoundStatusMirror::class),
            $this->fixture->log,
            new EventDispatcher(),
            $this->service(ListedHeads::class),
        );
        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $queue);

        foreach (array_map(static fn (Envelope $sent): object => $sent->getMessage(), $queue->getSent()) as $message) {
            if ($message instanceof PublishVerdict && $round === $message->roundId) {
                $publish($message);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function publishedHeads(): array
    {
        return array_map(static fn (array $published): string => $published['verdict']->head->hash, $this->forge->published);
    }

    /**
     * @return list<array{ReviewerState, ?string}>
     */
    private function endsOf(string $round): array
    {
        return array_map(static fn (RoundReviewer $reviewer): array => [$reviewer->state(), $reviewer->verdictJson()], $this->fixture->round($round)->reviewers());
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }
}
