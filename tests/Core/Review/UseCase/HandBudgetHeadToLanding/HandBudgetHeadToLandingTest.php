<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\HandBudgetHeadToLanding;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\BootHandOverRecovery;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\EarlyOwnerAskRecovery;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingTag;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewCycleRecovery;
use Intakt\Core\Review\Contract\ReviewRoundRecovery;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\SizeHandOverRecovery;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictPublicationRecovery;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\CountedRetries;
use Intakt\Core\Review\UseCase\DecideRound\DecidedRounds;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\BudgetHandOffs;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\BudgetHeadOutcome;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\BudgetHeadSettled;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\FailedHandOffs;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandBudgetHeadToLanding;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandBudgetHeadToLandingHandler;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandOffNotDue;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandOffRetried;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\LandingExclusions;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\RetryFailedHandOff;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\LastRead;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerApprovedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerDecisionReads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StatusMirrors;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordingCommandBus;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;

// Scripted verdicts, the real judging and the real landing queue on one database, so each test sees what an install stores.
#[Group('persistence')]
#[CoversClass(HandBudgetHeadToLandingHandler::class)]
#[CoversClass(HandBudgetHeadToLanding::class)]
#[CoversClass(BudgetHandOffs::class)]
#[CoversClass(BudgetHeadOutcome::class)]
#[CoversClass(BudgetHeadSettled::class)]
#[CoversClass(LandingExclusions::class)]
#[CoversClass(HandOffNotDue::class)]
#[CoversClass(RetryFailedHandOff::class)]
#[CoversClass(FailedHandOffs::class)]
#[CoversClass(HandOffRetried::class)]
#[UsesClass(CountedRetries::class)]
#[CoversClass(DecidedRounds::class)]
#[CoversClass(RoundLedger::class)]
#[CoversClass(ListedHeads::class)]
#[CoversClass(LastRead::class)]
final class HandBudgetHeadToLandingTest extends KernelTestCase
{
    // Spelled as a forge may list it, because a round stores the address in lower case.
    private const string PULL = 'https://github.com/Acme/Widgets/pull/7';

    // A file of the reviewed checkout, because only a P1 on one can recur.
    private const string REVIEWED_FILE = 'RecordingBus.php';

    private LandingRig $rig;

    private RoundFixture $review;

    private InMemoryTransport $queue;

    private InMemoryTransport $failed;

    public function testARejectedHeadAtTheBudgetTakesTheLandingSlotUnderTheListedAddressAndTheNextListingKeepsIt(): void
    {
        $this->rejectedAtTheBudget();

        $this->deliver();

        self::assertSame([], $this->rig->queue()->releaseClosed('alpha', [new OpenChange(new ChangeId(self::PULL), new CommitId(LandingRig::THIRD), $this->review->clock->now())]));
        self::assertSame([self::PULL, 'handed_to_landing'], [$this->rig->holderOf('alpha'), $this->outcome()]);
    }

    public function testADeliveryRepeatedWhileLandingHasTheHeadHandsItOverOnce(): void
    {
        $this->rejectedAtTheBudget();

        $this->deliver();
        $this->deliver();

        self::assertSame([1, 1], [count($this->rig->queued), count($this->settled())]);
    }

    public function testADeliveryRepeatedAfterLandingRefusedTheHeadDoesNotHandItOverAgain(): void
    {
        $this->rejectedAtTheBudget();
        $this->rig->world->pullHeads[self::PULL] = LandingRig::THIRD;
        $this->rig->world->ci = [CiRunState::Failed];
        $this->deliver();
        $this->rig->runQueuedJobs();

        $this->deliver();

        self::assertSame([null, [], 1], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha'), count($this->settled())]);
        self::assertContains('landing_refused alpha '.self::PULL.' ci_not_green', $this->rig->lines());
    }

    public function testATaggedP1WithAReproducingInputIsNeverQueuedForLanding(): void
    {
        foreach ([1, 2, 3, 4, 5] as $head) {
            $this->rejected($head, new Finding('S-'.$head, Severity::P1, sprintf('src/Part%d.php', $head), 3, null, sprintf('Part %d leaks.', $head), FixableBy::Developer, false, 'The task asks for it.', new Evidence('tests/LeakProbeTest.php', 'FAILURES!'), tags: [FindingTag::Security]));
        }

        self::assertTrue($this->review->escalationsOfChange()->handedOverAtReviewBudget('alpha', self::PULL, str_repeat('5', 40)));
        self::assertSame([], $this->review->queuedHandOffs());
    }

    public function testARejectionBelowTheBudgetQueuesNoHandOff(): void
    {
        $this->rejected(1, $this->finding(1));
        $this->rejected(2, $this->finding(2));

        self::assertSame([], $this->review->queuedHandOffs());
    }

    public function testAProjectIntaktOnlyReviewsHandsNoHeadToLanding(): void
    {
        $this->review = new RoundFixture(self::getContainer(), new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']));
        $this->rejectedAtTheBudget();

        $this->deliver();

        $this->assertLeftOut('only_reviewed');
    }

    public function testAHeadThatANewerListedHeadReplacedIsNotHandedOver(): void
    {
        $this->rejectedAtTheBudget();
        $this->review->list(self::PULL, str_repeat('4', 40));

        $this->deliver();

        $this->assertLeftOut('replaced');
    }

    public function testAHeadOfAPullRequestThatIsNoLongerListedIsNotHandedOver(): void
    {
        foreach ([1, 2, 3] as $head) {
            $this->rejected($head, $this->finding($head));
        }

        $this->deliver();

        $this->assertLeftOut('replaced');
    }

    #[TestWith(['4444444444444444444444444444444444444444'])]
    #[TestWith([LandingRig::THIRD])]
    public function testARoundOpenedAfterTheDecisionLeavesTheChoiceToThatRound(string $head): void
    {
        $this->rejectedAtTheBudget();
        $this->review->startAtHead(self::PULL, $head);

        $this->deliver();

        $this->assertLeftOut('replaced');
    }

    public function testAnOpenOwnerFindingKeepsAHeadFromLandingBeforeItsVerdictIsPublished(): void
    {
        $this->rejectedAtTheBudgetWithAnOwnerFinding();

        $this->deliver();

        $this->assertLeftOut('owner_finding_open');
    }

    public function testAnOwnerApprovedHeadWithAPublishedOwnerFindingIsHandedOver(): void
    {
        $this->handedToIntakt();
        $round = $this->rejectedAtTheBudgetWithAnOwnerFinding();
        $this->review->transactions()->recordPublication($round, HeadStatus::Failure, OwnerFindings::Open);
        $this->ownerDecided(LedgerEventKind::OwnerApprovedHead);
        $this->review->clock->modify('+1 minute');
        $this->review->list(self::PULL, LandingRig::THIRD);

        $this->deliver();

        self::assertSame([self::PULL, ['handed_to_landing']], [$this->rig->holderOf('alpha'), $this->settled()]);
    }

    public function testAnOwnerApprovedHeadWhoseOwnerFindingWasNeverPublishedIsHandedOver(): void
    {
        $this->rejectedAtTheBudgetWithAnOwnerFinding();
        $this->ownerDecided(LedgerEventKind::OwnerApprovedHead);

        $this->deliver();

        self::assertSame([self::PULL, ['handed_to_landing']], [$this->rig->holderOf('alpha'), $this->settled()]);
    }

    public function testAnApprovalTheForgeVoidedLeavesAnUnpublishedOwnerFindingOpen(): void
    {
        $this->rejectedAtTheBudgetWithAnOwnerFinding();
        $this->ownerDecided(LedgerEventKind::OwnerApprovedHead);
        $this->appendOfTheHead(LedgerEventKind::OwnerApprovalsVoided, ['voided_until' => '2026-12-19T09:00:00+00:00']);

        $this->deliver();

        $this->assertLeftOut('owner_finding_open');
    }

    public function testAnOwnerApprovalDoesNotTakeAHeadWithAnOwnerFindingFromTheMaintainer(): void
    {
        $findings = [$this->ownerFinding(), $this->p1(self::REVIEWED_FILE, 'The bus loses the order.')];
        $this->sameP1OnHeads(1, 2);
        $this->rejected(3, ...$findings);
        $this->review->list(self::PULL, LandingRig::THIRD);
        $this->ownerDecided(LedgerEventKind::OwnerApprovedHead);

        $this->deliver();

        $this->assertLeftOut('with_the_maintainer');
    }

    public function testAnOwnerFindingAnEarlierRoundOfTheHeadPublishedKeepsItFromLanding(): void
    {
        $this->rejected(1, $this->finding(1));
        $this->rejected(2, $this->finding(2));
        $earlier = $this->rejected(3, $this->finding(3));
        $this->review->transactions()->recordPublication($earlier, HeadStatus::Failure, OwnerFindings::Open);
        $this->rejected(3, $this->finding(3));
        $this->review->list(self::PULL, LandingRig::THIRD);

        $this->deliver(1);

        self::assertSame(['owner_finding_open'], $this->settled());
        self::assertNull($this->rig->holderOf('alpha'));
    }

    public function testAHeadTheOwnerSentBackIsNotHandedToLanding(): void
    {
        $this->rejectedAtTheBudget();
        $this->ownerDecided(LedgerEventKind::OwnerSentBackHead);

        $this->deliver();

        $this->assertLeftOut('sent_back_by_the_owner');
    }

    public function testAHeadTheOwnerApprovedAfterSendingItBackIsHandedOver(): void
    {
        $this->rejectedAtTheBudget();
        $this->ownerDecided(LedgerEventKind::OwnerSentBackHead);
        $this->ownerDecided(LedgerEventKind::OwnerApprovedHead);

        $this->deliver();

        self::assertSame([self::PULL, ['handed_to_landing']], [$this->rig->holderOf('alpha'), $this->settled()]);
    }

    public function testAHeadHandedToTheMaintainerForAP1ThatCameBackIsNotHandedToLanding(): void
    {
        $this->sameP1OnHeads(1, 2, 3);

        $this->deliver();

        $this->assertLeftOut('with_the_maintainer');
    }

    public function testAHeadWithAnEscalationInTheQueueWaitsForItAndIsLeftOutAfterAnHour(): void
    {
        $this->rejected(1, $this->finding(1));
        $this->sameP1OnHeads(2, 3);

        self::assertSame(60_000, $this->postponed()->getRetryDelay());
        $this->review->clock->modify('+1 hour');
        $this->deliver();

        $this->assertLeftOut('escalation_pending');
    }

    public function testAHeadWhoseVerdictsWereWithdrawnIsNotHandedOver(): void
    {
        $round = $this->rejectedAtTheBudget();
        $this->review->transactions()->withLockedRound($round->id(), static fn (ReviewRound $locked) => $locked->markVerdictsStale());

        $this->deliver();

        $this->assertLeftOut('verdicts_withdrawn');
    }

    // Otherwise landing would take the verdict's own comment and label for an edit of the pull request and refuse the head. The hand-off itself comes late each time, because only the listing's own time counts.
    public function testAHeadWhoseVerdictIsPublishedIsHandedOverOnceAListingBeganAMinuteAfterThePublication(): void
    {
        $this->handedToIntakt();
        $round = $this->rejectedAtTheBudget();
        $delays = [$this->postponed()->getRetryDelay()];
        $this->review->transactions()->recordPublication($round, HeadStatus::Failure, OwnerFindings::None);
        $this->review->clock->modify('+59 seconds');
        $this->review->list(self::PULL, LandingRig::THIRD);
        $this->review->clock->modify('+5 minutes');
        $delays[] = $this->postponed()->getRetryDelay();
        self::assertSame([[60_000, 60_000], []], [$delays, $this->settled()]);

        $this->review->clock->modify('-4 minutes -59 seconds');
        $this->review->list(self::PULL, LandingRig::THIRD);
        $this->deliver();

        self::assertSame([self::PULL, ['handed_to_landing']], [$this->rig->holderOf('alpha'), $this->settled()]);
    }

    public function testAVerdictThatIsNeverPublishedHoldsItsHeadBackForAnHourOnly(): void
    {
        $this->handedToIntakt();
        $this->rejectedAtTheBudget();
        $this->review->clock->modify('+59 minutes +59 seconds');
        $this->postponed();

        $this->review->clock->modify('+1 second');
        $this->deliver();

        self::assertSame(self::PULL, $this->rig->holderOf('alpha'));
    }

    public function testAVerdictPublishedASecondBeforeTheJudgingTimeoutStillGetsItsFullMinute(): void
    {
        $this->handedToIntakt();
        $round = $this->rejectedAtTheBudget();
        $this->review->clock->modify('+59 minutes +59 seconds');
        $this->review->transactions()->recordPublication($round, HeadStatus::Failure, OwnerFindings::None);
        $this->review->clock->modify('+59 seconds');
        $this->review->list(self::PULL, LandingRig::THIRD);
        $this->postponed();

        $this->review->clock->modify('+1 second');
        $this->review->list(self::PULL, LandingRig::THIRD);
        $this->deliver();

        self::assertSame([self::PULL, ['handed_to_landing']], [$this->rig->holderOf('alpha'), $this->settled()]);
    }

    public function testAHandOffDeliveredLateButBeforeItsDeadlineStillHandsTheHeadOver(): void
    {
        $this->publishedAtTheBudget();
        $this->review->clock->modify('+54 minutes +59 seconds');
        $this->review->list(self::PULL, LandingRig::THIRD);

        $this->deliver();

        self::assertSame([self::PULL, ['handed_to_landing']], [$this->rig->holderOf('alpha'), $this->settled()]);
    }

    // Because a message can be hours late (no worker, or retried from the failure transport), when the builder may be reworking the head.
    #[TestWith(['+55 minutes'])]
    #[TestWith(['+1 hour'])]
    #[TestWith(['+3 days'])]
    public function testAHandOffDeliveredAfterItsDeadlineQueuesNothing(string $late): void
    {
        $this->publishedAtTheBudget();
        $this->review->clock->modify($late);

        $this->deliver();

        $this->assertLeftOut('overdue');
        self::assertSame([], $this->rig->queued);
    }

    public function testAHandOffTheLandingQueueRefusedIsNotRecordedAndHandsTheHeadOverOnItsRetry(): void
    {
        $this->rejectedAtTheBudget();
        $this->rig->refusingJobsOf = 'alpha';

        try {
            $this->deliver();
            self::fail('A refused queue must fail the message, so Messenger brings it back.');
        } catch (LandingNotChanged) {
            self::assertSame([null, [], []], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha'), $this->settled()]);
        }

        $this->rig->refusingJobsOf = null;
        $this->deliver();

        self::assertSame([self::PULL, ['handed_to_landing']], [$this->rig->holderOf('alpha'), $this->settled()]);
    }

    // The change's time lies between the watcher's last pass and the hand-over, and no decision is recorded, because only that order let it reach main.
    public function testAHeadTheOwnerSentBackAfterTheWatchersLastPassDoesNotReachMain(): void
    {
        $this->readByTheWatcherAfterItsVerdict();
        $this->changedOnTheForge('as handed over, and the comment "changes '.LandingRig::THIRD.'"');

        $this->handOverAndLand();

        $this->assertRefusedAsEdited();
    }

    public function testAHeadWhoseTextWasRewrittenAfterTheWatchersLastPassDoesNotReachMain(): void
    {
        $this->readByTheWatcherAfterItsVerdict();
        $this->changedOnTheForge('a text nobody reviewed');

        $this->handOverAndLand();

        $this->assertRefusedAsEdited();
    }

    public function testAHeadWhoseLastChangeIsIntaktsOwnVerdictIsReadyAsOfThatChangeAndLands(): void
    {
        $this->readByTheWatcherAfterItsVerdict();
        $verdictShownAt = $this->rig->world->pullUpdatedAt;

        $this->handOver();
        $readyAt = $this->rig->slots()->readyAtOf('alpha', self::PULL, LandingRig::THIRD);
        $this->rig->runQueuedJobs();

        self::assertEquals($verdictShownAt, $readyAt);
        self::assertSame([LandingRig::THIRD], array_map(static fn (BranchMerge $landing): string => $landing->head, $this->rig->world->moved));
        self::assertContains('head_landed alpha '.self::PULL, $this->rig->lines());
    }

    // The hand-over falls between the listing and the read of the comments in one pass, so the listing alone must not make the owner's comment known.
    public function testAHeadWhoseNewCommentIsListedButNotReadWaitsForTheReadAndIsLeftOutWhenItSentTheHeadBack(): void
    {
        $this->readByTheWatcherAfterItsVerdict();
        $this->changedOnTheForge('as handed over, and the comment "changes '.LandingRig::THIRD.'"');
        $commented = $this->rig->world->pullUpdatedAt;
        $this->review->listOnly(new OpenChange(new ChangeId(self::PULL), new CommitId(LandingRig::THIRD), $commented));

        self::assertSame([60_000, []], [$this->postponed()->getRetryDelay(), $this->settled()]);
        $this->ownerDecided(LedgerEventKind::OwnerSentBackHead);
        $this->review->list(self::PULL, LandingRig::THIRD, $commented);
        $this->deliver();

        $this->assertLeftOut('sent_back_by_the_owner');
    }

    // Whole passes of the real watcher, because a forge's update time holds whole seconds and only the moment of the read tells a send-back it saw from one posted later in the listed second.
    public function testASendBackPostedInTheListedSecondRightAfterTheReadKeepsMainUnchangedAndTheNextReadsLeaveTheHeadOut(): void
    {
        $forge = new ScriptedOwnerDecision();
        $watcher = $this->watcherReading($forge);
        $this->readByTheWatcherAfterItsVerdict();
        $this->changedOnTheForge('as handed over, and a comment that decides nothing');
        $this->watch($watcher);

        $forge->decision = new OwnerHeadDecision(OwnerDecisionKind::Changes, $this->review->clock->now(), 'The price is wrong.');
        $this->deliverUnlessPostponed();
        $this->review->clock->modify('+119 seconds');
        $this->watch($watcher);
        $this->deliverUnlessPostponed();
        $this->rig->runQueuedJobs();

        self::assertSame([], $this->rig->world->moved);
        $this->assertLeftOut('sent_back_by_the_owner');
    }

    public function testAHeadIsHandedOverOnlyAfterAReadThatBeganTwoMinutesAfterTheListedUpdate(): void
    {
        $watcher = $this->watcherReading(new ScriptedOwnerDecision());
        $this->readByTheWatcherAfterItsVerdict();
        $this->changedOnTheForge('as handed over, and a comment that decides nothing');
        $this->review->clock->modify('+119 seconds');
        $this->watch($watcher);
        self::assertSame([60_000, []], [$this->postponed()->getRetryDelay(), $this->settled()]);

        $this->review->clock->modify('+1 second');
        $this->watch($watcher);
        $this->handOverAndLand();

        self::assertSame([LandingRig::THIRD], array_map(static fn (BranchMerge $landing): string => $landing->head, $this->rig->world->moved));
    }

    // The hour of the unread change and not of the judging, because a comment a moment old is read by one of the next passes.
    public function testAHeadWithoutAPublicationIsLeftOutOnceItsNewestChangeStayedUnreadForAnHour(): void
    {
        $this->rejectedAtTheBudget();
        $this->review->clock->modify('+1 hour');
        $this->review->listOnly(new OpenChange(new ChangeId(self::PULL), new CommitId(LandingRig::THIRD), $this->review->clock->now()));
        $this->review->clock->modify('+59 minutes +59 seconds');
        $this->postponed();

        $this->review->clock->modify('+1 second');
        $this->deliver();

        $this->assertLeftOut('overdue');
    }

    // Each new change restarts the hour, so only the limit since the judging ends the wait while the reads of the comments keep failing.
    public function testAHeadWithoutAPublicationThatKeepsChangingUnreadIsLeftOutThreeHoursAfterTheJudging(): void
    {
        $this->rejectedAtTheBudget();
        foreach (['+59 minutes', '+59 minutes', '+59 minutes', '+2 minutes +59 seconds'] as $later) {
            $this->review->clock->modify($later);
            $this->review->listOnly(new OpenChange(new ChangeId(self::PULL), new CommitId(LandingRig::THIRD), $this->review->clock->now()));
            $this->postponed();
        }

        $this->review->clock->modify('+1 second');
        $this->deliver();

        $this->assertLeftOut('overdue');
    }

    public function testAHeadWithoutAPublicationWhoseLastChangeWasReadIsHandedOverAlsoThreeHoursAfterTheJudging(): void
    {
        $this->rejectedAtTheBudget();
        $this->review->clock->modify('+3 hours');

        $this->deliver();

        self::assertSame([self::PULL, ['handed_to_landing']], [$this->rig->holderOf('alpha'), $this->settled()]);
    }

    public function testAReplacedHeadWhoseNewChangeIsUnreadForAnHourIsRecordedAsReplaced(): void
    {
        $this->rejectedAtTheBudget();
        $this->review->listOnly(new OpenChange(new ChangeId(self::PULL), new CommitId(str_repeat('4', 40)), $this->review->clock->now()));
        $this->review->clock->modify('+1 hour');

        $this->deliver();

        $this->assertLeftOut('replaced');
    }

    public function testAHandOffThatWaitedThreeTimesAndMeetsOneFailureOfTheLandingQueueIsTriedAgainAndSucceeds(): void
    {
        $this->waitedThreeTimesThenPublished();
        $this->rig->refusingJobsOf = 'alpha';

        $this->consume();

        $sentBack = array_last($this->queue->getSent());
        self::assertSame([1, 4], [$sentBack?->last(FailedHandOffs::class)?->count, $sentBack?->last(RedeliveryStamp::class)?->getRetryCount()]);
        // Within a tenth of the transport's first delay, because the strategy adds up to that much jitter.
        self::assertEqualsWithDelta(1000, $sentBack?->last(DelayStamp::class)?->getDelay(), 100);
        self::assertSame([null, []], [$this->rig->holderOf('alpha'), $this->settled()]);

        $this->rig->refusingJobsOf = null;
        $this->review->clock->sleep(1.5);
        $this->consume();

        self::assertSame([self::PULL, ['handed_to_landing']], [$this->rig->holderOf('alpha'), $this->settled()]);
        self::assertSame([], $this->failed->getSent());
    }

    public function testAHandOffTheLandingQueueKeepsRefusingAfterThreeWaitsIsParkedOnceItsRetriesAreUsed(): void
    {
        $this->waitedThreeTimesThenPublished();
        $this->rig->refusingJobsOf = 'alpha';

        $this->consume();
        $this->review->clock->sleep(1.5);
        $this->consume();
        self::assertSame([], $this->failed->getSent());
        $this->review->clock->sleep(2.5);
        $this->consume();

        self::assertCount(1, $this->failed->getSent());
        self::assertSame([null, []], [$this->rig->holderOf('alpha'), $this->settled()]);
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
        $this->review = new RoundFixture(self::getContainer());
        $this->queue = new InMemoryTransport(new PhpSerializer(), $this->review->clock);
        $this->failed = new InMemoryTransport(new PhpSerializer(), $this->review->clock);
    }

    // The verdict appears only after the third delivery, so each one before it comes back a minute later and the fourth is due.
    private function waitedThreeTimesThenPublished(): void
    {
        $this->handedToIntakt();
        $round = $this->rejectedAtTheBudget();
        $this->queue->send(new Envelope($this->review->queuedHandOffs()[0]));

        $this->consume();
        $this->review->clock->sleep(61);
        $this->consume();
        $this->review->clock->sleep(61);
        $this->consume();

        self::assertSame([3, null], [array_last($this->queue->getSent())?->last(RedeliveryStamp::class)?->getRetryCount(), array_last($this->queue->getSent())?->last(FailedHandOffs::class)]);
        $this->review->transactions()->recordPublication($round, HeadStatus::Failure, OwnerFindings::None);
        $this->review->clock->sleep(61);
        $this->review->list(self::PULL, LandingRig::THIRD);
    }

    // Symfony's own worker, retry listeners and the async transport's strategy, because only a redelivery with its stamps shows what the waits before it used up.
    private function consume(): void
    {
        $strategy = self::getContainer()->get('messenger.retry.multiplier_retry_strategy.async');
        $events = new EventDispatcher();
        $events->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['async' => fn (): InMemoryTransport => $this->queue]), new ServiceLocator(['async' => static fn (): RetryStrategyInterface => $strategy])));
        $events->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['async' => fn (): InMemoryTransport => $this->failed])));
        $handler = fn (HandBudgetHeadToLanding $message) => $this->review->handOff($message, $this->rig->queue());
        $bus = new MessageBus([new RetryFailedHandOff(new CountedRetries($strategy)), new HandleMessageMiddleware(new HandlersLocator([HandBudgetHeadToLanding::class => [$handler]]))]);

        new Worker(['async' => $this->queue], $bus, $events, clock: $this->review->clock)->run(['sleep' => 0, 'stop_when_empty' => true]);
    }

    private function rejectedAtTheBudgetWithAnOwnerFinding(): ReviewRound
    {
        $this->rejected(1, $this->finding(1));
        $this->rejected(2, $this->finding(2));
        $round = $this->rejected(3, $this->finding(3), $this->ownerFinding());
        $this->review->list(self::PULL, LandingRig::THIRD);

        return $round;
    }

    private function ownerFinding(): Finding
    {
        return new Finding('O-3', Severity::P2, 'src/Part3.php', 60, null, 'Only the owner can confirm the price.', FixableBy::Owner, false, 'The task asks for it.', null);
    }

    // The forge's time lies a second after the publication, because the label is written after the round records it, and the watcher reads both a minute later.
    private function readByTheWatcherAfterItsVerdict(): void
    {
        $this->publishedAtTheBudget();
        // The watcher's own reading of the head, because landing refuses a handed-over head whose dependency change nobody read.
        $this->appendOfTheHead(LedgerEventKind::OwnerDecisionsShown, ['decisions' => []]);
        $world = $this->rig->world;
        $world->pullHeads[self::PULL] = LandingRig::THIRD;
        $world->taskUpdatedAt = $this->review->clock->now()->modify('-1 hour');
        $world->pullUpdatedAt = $this->review->clock->now()->modify('+1 second');
        $this->review->clock->modify('+1 minute');
        $this->review->list(self::PULL, LandingRig::THIRD, $world->pullUpdatedAt);
    }

    private function changedOnTheForge(string $content): void
    {
        $this->review->clock->modify('+10 seconds');
        $this->rig->world->pullUpdatedAt = $this->review->clock->now();
        $this->rig->world->pullContent = $content;
    }

    private function watcherReading(ScriptedOwnerDecision $forge): StatusMirrors
    {
        $clock = $this->review->clock;
        $entities = $this->review->entities;
        $logger = new NullLogger();
        $redactor = self::createStub(Redactor::class);
        $redactor->method('redact')->willReturnArgument(0);
        $approvals = new OwnerApprovedHeads(new WatchedHeads($this->review->ledger()), $forge, new ChangePublications(new LockFactory(new InMemoryStore())), new WatcherLedger($this->review->ledger()), $redactor, new OwnerDecisionReads(new ArrayAdapter(), $clock));
        $rounds = new StartedRounds($entities, new PendingHeads($entities, $clock), new DiscardedRounds(new RecordingCommandBus(), $logger));
        $find = new FindChangedPullRequests(self::createStub(OpenChanges::class), new SeenListings($entities, new LockFactory(new InMemoryStore())), $logger);

        return new StatusMirrors($find, $rounds, new RoundStatusMirror(self::createStub(LatestRoundStatus::class), new LockFactory(new InMemoryStore()), $logger), $approvals, self::createStub(EarlyOwnerAskRecovery::class), self::createStub(ReviewCycleRecovery::class), self::createStub(SizeHandOverRecovery::class), self::createStub(BootHandOverRecovery::class), self::createStub(VerdictPublicationRecovery::class), self::createStub(ReviewRoundRecovery::class), $logger);
    }

    // One whole pass, because only the real order of the listing and the read of the owner's decision shows what the read can miss.
    private function watch(StatusMirrors $watcher): void
    {
        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', self::createStub(ChangeTexts::class), self::createStub(AuthorTrust::class));
        $updatedAt = $this->rig->world->pullUpdatedAt;

        $watcher->reconcileAfter($project, fn () => $this->review->listOnly(new OpenChange(new ChangeId(self::PULL), new CommitId(LandingRig::THIRD), $updatedAt)));
    }

    private function deliverUnlessPostponed(): void
    {
        try {
            $this->deliver();
        } catch (HandOffNotDue) {
            self::assertSame([], $this->settled());
        }
    }

    private function handOver(): void
    {
        $this->review->clock->modify('+10 seconds');
        $this->rig->clock->modify($this->review->clock->now()->format('Y-m-d H:i:s'));
        $this->deliver();
        self::assertSame(self::PULL, $this->rig->holderOf('alpha'));
    }

    private function handOverAndLand(): void
    {
        $this->handOver();
        $this->rig->runQueuedJobs();
    }

    private function assertRefusedAsEdited(): void
    {
        self::assertSame([], $this->rig->world->moved);
        self::assertContains('landing_refused alpha '.self::PULL.' pull_request_edited', $this->rig->lines());
    }

    private function rejectedAtTheBudget(): ReviewRound
    {
        $this->rejected(1, $this->finding(1));
        $this->rejected(2, $this->finding(2));
        $round = $this->rejected(3, $this->finding(3));
        $this->review->list(self::PULL, LandingRig::THIRD);

        return $round;
    }

    private function publishedAtTheBudget(): void
    {
        $this->handedToIntakt();
        $this->review->transactions()->recordPublication($this->rejectedAtTheBudget(), HeadStatus::Failure, OwnerFindings::None);
    }

    // In a file of its own on each head, so no P1 recurs.
    private function finding(int $head): Finding
    {
        return $this->p1(sprintf('src/Part%d.php', $head), sprintf('Part %d loses the order.', $head));
    }

    private function p1(string $file, string $text): Finding
    {
        return new Finding('N'.crc32($text), Severity::P1, $file, 3, null, $text, FixableBy::Developer, false, 'The task asks for the order.', null);
    }

    private function sameP1OnHeads(int ...$heads): void
    {
        foreach ($heads as $head) {
            $this->rejected($head, $this->p1(self::REVIEWED_FILE, 'The bus loses the order.'));
        }

        $this->review->list(self::PULL, LandingRig::THIRD);
    }

    // The second reviewer rejects with a proven read, because a blind rejection counts as blocked.
    private function rejected(int $head, Finding ...$findings): ReviewRound
    {
        $vendor = new VerdictPerRole(['Look at part 2.' => new Verdict(Decision::Changes, array_values($findings), [], [])->provedBy(ApprovalProof::CheckoutRead)]);
        $sent = count($this->review->bus->messages);
        $judged = count($this->review->judgings());
        $round = $this->review->startAtHead(self::PULL, str_repeat((string) $head, 40));
        foreach (array_slice($this->review->bus->messages, $sent) as $message) {
            $this->review->deliver($message, $vendor);
        }
        foreach (array_slice($this->review->judgings(), $judged) as $judging) {
            $this->review->judge($vendor)($judging);
        }

        return $this->review->round($round);
    }

    // Written first, because a live project publishes the verdicts of a pull request handed to Intakt only.
    private function handedToIntakt(): void
    {
        $line = json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => LandingRig::FIRST], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertTrue($this->review->ledger()->append(new LedgerEvent(LedgerEventKind::ChangeHandedToIntakt, $line))->succeeded());
    }

    // Appended as the watcher writes it, because the hand-off reads the decision from the ledger and never from the forge.
    private function ownerDecided(LedgerEventKind $kind): void
    {
        $this->appendOfTheHead($kind, ['decided_at' => '2026-12-19T09:00:00+00:00', 'note' => '']);
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    private function appendOfTheHead(LedgerEventKind $kind, array $fields): void
    {
        $line = json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => LandingRig::THIRD, ...$fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertTrue($this->review->ledger()->append(new LedgerEvent($kind, $line))->succeeded());
    }

    private function deliver(int $position = 0): void
    {
        $this->review->handOff($this->review->queuedHandOffs()[$position], $this->rig->queue());
    }

    private function postponed(): HandOffNotDue
    {
        try {
            $this->deliver();
        } catch (HandOffNotDue $postponed) {
            return $postponed;
        }

        self::fail('The hand-off must come back.');
    }

    private function assertLeftOut(string $outcome): void
    {
        self::assertSame([[$outcome], null, []], [$this->settled(), $this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
    }

    private function outcome(): ?string
    {
        return array_first($this->settled());
    }

    /**
     * @return list<string>
     */
    private function settled(): array
    {
        $outcomes = [];
        foreach ($this->review->ledger()->readOfKind(LedgerEventKind::BudgetHeadSettled) as $line) {
            $outcomes[] = (string) PayloadFields::of($line)->text('outcome');
        }

        return $outcomes;
    }
}
