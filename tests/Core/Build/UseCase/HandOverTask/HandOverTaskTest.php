<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\UseCase\HandOverTask\CurrentHandOver;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\HandOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\NewestBuildStep;
use Intakt\Core\Build\UseCase\HandOverTask\TaskNotHandedOver;
use Intakt\Core\Dashboard\Domain\HandOverItem;
use Intakt\Core\Dashboard\Domain\WaitingItem;
use Intakt\Core\Dashboard\Infrastructure\LedgerHandedOverTasks;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\Notifier\Contract\Delivery;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Infrastructure\LedgerNotices;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Core\Build\UseCase\SizeTask\KindRefusingLedger;
use Intakt\Tests\Core\Build\UseCase\SizeTask\PostedTaskComments;
use Intakt\Tests\Plugin\Notifier\ScriptedNotifier;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(HandOverTask::class)]
#[CoversClass(HandedOverTask::class)]
#[CoversClass(TaskNotHandedOver::class)]
#[CoversClass(CurrentHandOver::class)]
#[UsesClass(NewestBuildStep::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(OutcomeCause::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerEventKind::class)]
#[UsesClass(AppendResult::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(KeyedComment::class)]
#[UsesClass(ChangeAddress::class)]
#[UsesClass(LedgerHandedOverTasks::class)]
#[UsesClass(HandOverItem::class)]
#[UsesClass(WaitingItem::class)]
#[UsesClass(LedgerNotices::class)]
#[UsesClass(Notice::class)]
#[UsesClass(Delivery::class)]
final class HandOverTaskTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/9';
    private const string STEP = 'step-1';

    private KindRefusingLedger $ledger;
    private PostedTaskLabels $labels;
    private PostedTaskComments $comments;
    private LockFactory $locks;
    private ScriptedNotifier $notifier;
    private ReadBackLedger $noticeLedger;
    private ?string $configured = 'acme/widgets';
    private HandOverTask $handOver;

    public function testAHandOverLabelsTheIssueCommentsOnceAndAddsANeedsYouItem(): void
    {
        $this->handOver->handOver($this->task());

        self::assertSame([['alpha', 7, HandOverTask::LABEL]], $this->labels->added);
        self::assertCount(1, $this->comments->posted);
        self::assertSame([LedgerEventKind::TaskHandedOver, LedgerEventKind::HandOverCompleted], $this->kinds());
        self::assertStringContainsString('"cause":"review_cycles","change":"'.self::PULL.'","head":"a1"', $this->payloadOf(LedgerEventKind::TaskHandedOver));
    }

    public function testAHandOverPushesOneOwnerNoticeAndARepeatedHandOverPushesNone(): void
    {
        $this->handOver->handOver($this->task());
        $this->handOver->handOver($this->task());

        self::assertCount(1, $this->notifier->pushed);
        self::assertSame(NoticeKind::Owner, $this->notifier->pushed[0]->kind);
        self::assertSame('Task #7 of alpha needs you: review_cycles.', $this->notifier->pushed[0]->message);
        self::assertSame($this->task()->key(), $this->notifier->pushed[0]->state);
    }

    public function testAFailedPushIsRecordedAndTheHandOverStillCompletes(): void
    {
        $this->notifier = new ScriptedNotifier(Delivery::failed('scripted', 'the phone is off'));
        $this->handOver = $this->handOverOn($this->ledger);

        $this->handOver->handOver($this->task());

        self::assertSame([LedgerEventKind::TaskHandedOver, LedgerEventKind::HandOverCompleted], $this->kinds());
        self::assertSame([LedgerEventKind::NoticeSending, LedgerEventKind::NoticeDeliveryFailed], array_map(static fn (RecordedEvent $recorded): LedgerEventKind => $recorded->event->kind, [...$this->noticeLedger->readInOrder()]));
    }

    public function testACompletedHandOverWhosePushFailedDoesNotPushAgainWhenItRunsAgain(): void
    {
        $this->notifier = new ScriptedNotifier(Delivery::failed('scripted', 'the phone is off'), Delivery::delivered('scripted'));
        $this->handOver = $this->handOverOn($this->ledger);
        $this->handOver->handOver($this->task());

        $this->handOver->handOver($this->task());
        $this->handOver->handOver($this->task());

        self::assertCount(1, $this->notifier->pushed);
        self::assertCount(1, $this->comments->posted);
        self::assertSame([LedgerEventKind::TaskHandedOver, LedgerEventKind::HandOverCompleted], $this->kinds());
    }

    public function testAHandOverRetriedAfterAConfirmedPushDoesNotPushAgain(): void
    {
        $this->ledger->refused = LedgerEventKind::HandOverCompleted;

        try {
            $this->handOver->handOver($this->task());
            self::fail('The completion record failed, so the hand-over must stop.');
        } catch (TaskNotHandedOver) {
            $this->ledger->refused = null;
        }

        $this->handOver->handOver($this->task());

        self::assertCount(1, $this->notifier->pushed);
        self::assertSame([LedgerEventKind::TaskHandedOver, LedgerEventKind::HandOverCompleted], $this->kinds());
    }

    public function testATaskBuiltAgainAndHandedOverAgainPushesANewNotice(): void
    {
        $this->handOver->handOver($this->task());

        $this->handOver->handOver(new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'b2', $this->buildStepRecorded()));

        self::assertCount(2, $this->notifier->pushed);
    }

    public function testAHandOverRepeatedForTheSameTaskPostsNoSecondCommentAndNoSecondItem(): void
    {
        $this->handOver->handOver($this->task());
        $this->handOver->handOver($this->task());

        self::assertCount(1, $this->comments->posted);
        self::assertCount(1, $this->labels->added);
        self::assertCount(1, [...$this->ledger->readOfKind(LedgerEventKind::TaskHandedOver)]);
    }

    // The reviewers' probe of #4504, D2: a head a person pushed is no new build, so it is no new hand-over.
    public function testTwoHandOversOnHeadsA1AndB2WithNoBuildStepBetweenThemLeaveOneWaitingItemAndOneComment(): void
    {
        $this->handOver->handOver($this->task());
        $this->handOver->handOver(new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'b2', self::STEP));

        self::assertCount(1, $this->comments->posted);
        self::assertCount(1, $this->labels->added);
        self::assertCount(1, new LedgerHandedOverTasks($this->ledger)->stillWaiting());
    }

    public function testATaskBuiltAgainAndHandedOverAfterItsNewBuildStepGetsANewCommentAndItem(): void
    {
        $this->handOver->handOver($this->task());
        $this->handOver->handOver(new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'b2', $this->buildStepRecorded()));

        self::assertCount(2, $this->comments->posted);
        self::assertCount(2, [...$this->ledger->readOfKind(LedgerEventKind::TaskHandedOver)]);
    }

    // The reviewers' probe, because a second pull request of the same issue at the same build step is the same outcome.
    public function testTwoPullRequestsOfOneIssueAtTheSameBuildStepGiveOneCommentAndOneWaitingItem(): void
    {
        $this->handOver->handOver($this->task());
        $this->handOver->handOver(new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, 'https://github.com/acme/widgets/pull/10', 'b2', self::STEP));

        self::assertCount(1, $this->comments->posted);
        self::assertCount(1, new LedgerHandedOverTasks($this->ledger)->stillWaiting());
    }

    // The reviewers' probe, because a request that read the build step before a newer build and hand-over appended a second item.
    public function testAnOlderRequestAfterANewerBuildAndHandOverAddsNoSecondWaitingItem(): void
    {
        $earlier = new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', $this->buildStepRecorded());
        $later = new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', $this->buildStepRecorded());

        $this->handOver->handOver($later);
        $this->handOver->handOver($earlier);

        self::assertCount(1, $this->comments->posted);
        self::assertCount(1, new LedgerHandedOverTasks($this->ledger)->stillWaiting());
    }

    public function testARequestThatReadAnOlderBuildStepIsKeyedOnTheNewestOneReadUnderTheLock(): void
    {
        $earlier = new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', $this->buildStepRecorded());
        $newest = $this->buildStepRecorded();

        $this->handOver->handOver($earlier);

        self::assertStringContainsString('"build_step":"'.$newest.'"', $this->payloadOf(LedgerEventKind::TaskHandedOver));
    }

    // The reviewers' probe, because a hand-over completed under the head-based key it was written with before #4504 is still the task's hand-over.
    public function testATaskHandedOverBeforeTheUpgradeIsNotHandedOverAgain(): void
    {
        $old = new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', null);
        $this->ledger->append(new LedgerEvent(LedgerEventKind::TaskHandedOver, '{"project":"alpha","task":"7","cause":"review_cycles","change":"'.self::PULL.'","head":"a1"}', $old->key()));
        $this->ledger->append(new LedgerEvent(LedgerEventKind::HandOverCompleted, '{"project":"alpha","task":"7"}', $old->key()));

        $this->handOver->handOver($this->task());

        self::assertSame([], $this->comments->posted);
        self::assertCount(1, new LedgerHandedOverTasks($this->ledger)->stillWaiting());
    }

    public function testAHandOverLeftUnfinishedBeforeTheUpgradeIsFinishedUnderItsOldKey(): void
    {
        $old = new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', null);
        $this->ledger->append(new LedgerEvent(LedgerEventKind::TaskHandedOver, '{"project":"alpha","task":"7","cause":"review_cycles","change":"'.self::PULL.'","head":"a1"}', $old->key()));

        $this->handOver->handOver($old);

        self::assertSame([$old->key()], $this->comments->keys);
        self::assertNotNull($this->ledger->newestOfKindAbout(LedgerEventKind::HandOverCompleted, $old->key()));
    }

    // The reviewers' probe (F1), because recovery chose this hand-over before a new build step was recorded, and keying it on that step would comment before the rework decision.
    public function testAnUnfinishedHandOverOvertakenByANewBuildStepIsRefusedWithoutAWriteOrASecondItem(): void
    {
        $this->ledger->append(new LedgerEvent(LedgerEventKind::TaskHandedOver, '{"project":"alpha","task":"7","cause":"review_cycles","change":"'.self::PULL.'","head":"a1","build_step":"'.self::STEP.'"}', $this->task()->key()));
        $this->buildStepRecorded();

        try {
            $this->handOver->handOver($this->task());
            self::fail('A new build step was recorded since the item, so the hand-over must stop.');
        } catch (TaskNotHandedOver $refusal) {
            self::assertStringContainsString('superseded', $refusal->getMessage());
        }

        self::assertSame([], $this->comments->posted);
        self::assertSame([], $this->labels->added);
        self::assertCount(1, [...$this->ledger->readOfKind(LedgerEventKind::TaskHandedOver)]);
    }

    // The reviewers' probe (F2), because two rows written before the upgrade for heads a1 and b2 of one build are one hand-over, and the completed one is it.
    public function testLegacyHandOversOfOneBuildWithOnlyTheLaterCompletedGiveNoSecondCommentAndOneCompletedItem(): void
    {
        $this->buildStepRecorded();
        $a1 = $this->legacyItemOn('a1');
        $b2 = $this->legacyItemOn('b2');
        $this->ledger->append(new LedgerEvent(LedgerEventKind::HandOverCompleted, '{"project":"alpha","task":"7"}', $b2->key()));

        $this->handOver->handOver($a1);

        $waiting = new LedgerHandedOverTasks($this->ledger)->stillWaiting();
        self::assertSame([], $this->comments->posted);
        self::assertNull($this->ledger->newestOfKindAbout(LedgerEventKind::HandOverCompleted, $a1->key()));
        self::assertCount(1, $waiting);
        self::assertNotNull($waiting[0]->completedAt);
    }

    public function testTheKeyOfAHandOverChangesWithTheBuildStepAloneNotWithTheHeadOrPullRequest(): void
    {
        $key = $this->task()->key();

        self::assertSame($key, new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, 'https://github.com/acme/widgets/pull/10', 'b2', self::STEP)->key());
        self::assertNotSame($key, new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', 'step-2')->key());
    }

    public function testTheNeedsYouItemNamesTheBuildStepItIsKeyedOn(): void
    {
        $this->handOver->handOver($this->task());

        self::assertStringContainsString('"head":"a1","build_step":"'.self::STEP.'"', $this->payloadOf(LedgerEventKind::TaskHandedOver));
    }

    public function testAFailedLabelWriteLeavesTheHandOverToFinishOnTheNextTry(): void
    {
        $this->labels->failing = true;

        try {
            $this->handOver->handOver($this->task());
            self::fail('The label write failed, so the hand-over must stop.');
        } catch (TaskNotHandedOver) {
            $this->labels->failing = false;
        }

        $this->handOver->handOver($this->task());

        self::assertSame([['alpha', 7, HandOverTask::LABEL]], $this->labels->added);
        self::assertCount(1, $this->comments->posted);
        self::assertSame([LedgerEventKind::TaskHandedOver, LedgerEventKind::HandOverCompleted], $this->kinds());
    }

    // Read right after the failed write, because the card must show from the first row and claim the label and comment only after the completion row (#4504, D3).
    public function testAFailedLabelWriteLeavesACardSayingTheHandOverIsNotFinished(): void
    {
        $this->labels->failing = true;

        try {
            $this->handOver->handOver($this->task());
            self::fail('The label write failed, so the hand-over must stop.');
        } catch (TaskNotHandedOver) {
            $cards = array_map(WaitingItem::ofHandOver(...), new LedgerHandedOverTasks($this->ledger)->stillWaiting());
        }

        self::assertCount(1, $cards);
        self::assertStringContainsString('the hand-over is not finished', $cards[0]->consequence);
        self::assertStringNotContainsString('labelled the issue and commented once', $cards[0]->consequence);
    }

    // The reviewers' probe, because both forge writes succeeded and only the completion row failed, so the card must not say a write is missing for sure.
    public function testAFailedCompletionRecordLeavesACardSayingTheHandOverIsUnconfirmed(): void
    {
        $this->ledger->refused = LedgerEventKind::HandOverCompleted;

        try {
            $this->handOver->handOver($this->task());
            self::fail('The completion record failed, so the hand-over must stop.');
        } catch (TaskNotHandedOver) {
            $cards = array_map(WaitingItem::ofHandOver(...), new LedgerHandedOverTasks($this->ledger)->stillWaiting());
        }

        self::assertCount(1, $this->labels->added);
        self::assertCount(1, $this->comments->posted);
        self::assertStringContainsString('has not confirmed that it labelled the issue and commented on it', $cards[0]->consequence);
        self::assertStringNotContainsString('not written yet', $cards[0]->consequence);
    }

    public function testACompletedHandOverLeavesACardSayingTheIssueWasLabelledAndCommentedOn(): void
    {
        $this->handOver->handOver($this->task());

        $cards = array_map(WaitingItem::ofHandOver(...), new LedgerHandedOverTasks($this->ledger)->stillWaiting());

        self::assertCount(1, $cards);
        self::assertStringContainsString('labelled the issue and commented once why', $cards[0]->consequence);
    }

    public function testACrashAfterTheItemOnlyCompletesTheHandOver(): void
    {
        $this->comments->failure = new ForgeWriteFailed('GitHub answered 502 to a write.');

        try {
            $this->handOver->handOver($this->task());
            self::fail('The comment failed, so the hand-over must stop.');
        } catch (TaskNotHandedOver) {
            $this->comments->failure = null;
        }

        self::assertSame([LedgerEventKind::TaskHandedOver], $this->kinds());

        $this->handOver->handOver($this->task());

        self::assertSame([LedgerEventKind::TaskHandedOver, LedgerEventKind::HandOverCompleted], $this->kinds());
        self::assertCount(1, $this->comments->posted);
    }

    public function testARefusedItemRecordStopsTheHandOverBeforeAnyForgeWrite(): void
    {
        $this->ledger->refused = LedgerEventKind::TaskHandedOver;

        $this->expectException(TaskNotHandedOver::class);

        try {
            $this->handOver->handOver($this->task());
        } finally {
            self::assertSame([], $this->labels->added);
            self::assertSame([], $this->comments->posted);
        }
    }

    public function testAHandOverRetriedAfterItsProjectWasPointedAtAnotherRepositoryWritesNothingThereAndStaysUnfinished(): void
    {
        $this->labels->failing = true;

        try {
            $this->handOver->handOver($this->task());
            self::fail('The label write failed, so the hand-over must stop.');
        } catch (TaskNotHandedOver) {
            $this->labels->failing = false;
        }

        $this->configured = 'acme/gadgets';

        try {
            $this->handOver->handOver($this->task());
            self::fail('The pull request is not of the project\'s repository now, so the hand-over must stop.');
        } catch (TaskNotHandedOver $stopped) {
            self::assertStringContainsString('is not of the repository "acme/gadgets"', $stopped->getMessage());
        }

        self::assertSame([], $this->labels->added);
        self::assertSame([], $this->comments->posted);
        self::assertSame([LedgerEventKind::TaskHandedOver], $this->kinds());
    }

    public function testAPullRequestOfTheProjectsRepositorySpelledInAnotherCaseIsHandedOver(): void
    {
        $this->configured = 'Acme/Widgets';

        $this->handOver->handOver($this->task());

        self::assertSame([['alpha', 7, HandOverTask::LABEL]], $this->labels->added);
    }

    public function testAProjectNamingNoRepositoryLeavesTheRefusalToTheLabelWrite(): void
    {
        $this->configured = null;

        $this->handOver->handOver($this->task());

        self::assertSame([['alpha', 7, HandOverTask::LABEL]], $this->labels->added);
    }

    public function testAnAddressThatNamesNoGitHubRepositoryIsNotWrittenToTheProjectsRepository(): void
    {
        $this->expectException(TaskNotHandedOver::class);

        try {
            $this->handOver->handOver(new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, 'https://example.com/acme/widgets/pull/9', 'a1', self::STEP));
        } finally {
            self::assertSame([], $this->labels->added);
        }
    }

    public function testTwoTasksOfOneProjectKeepSeparateHandOvers(): void
    {
        $this->handOver->handOver($this->task());
        $this->handOver->handOver(new HandedOverTask('alpha', 8, OutcomeCause::Conflict, self::PULL, 'a1', self::STEP));

        self::assertCount(2, $this->comments->posted);
        self::assertCount(2, [...$this->ledger->readOfKind(LedgerEventKind::TaskHandedOver)]);
    }

    public function testAnIssueNumberBelowOneLeavesNoNeedsYouItemAndNoForgeWrite(): void
    {
        $this->expectExceptionObject(TaskNotHandedOver::notAnIssue('alpha', 0));

        try {
            $this->handOver->handOver(new HandedOverTask('alpha', 0, OutcomeCause::ReviewCycles, self::PULL, 'a1', self::STEP));
        } finally {
            self::assertSame([], $this->kinds());
            self::assertSame([], $this->labels->added);
        }
    }

    public function testIssueOneIsHandedOver(): void
    {
        $this->handOver->handOver(new HandedOverTask('alpha', 1, OutcomeCause::ReviewCycles, self::PULL, 'a1', self::STEP));

        self::assertSame([['alpha', 1, HandOverTask::LABEL]], $this->labels->added);
    }

    // Forced from inside the first one's item check, because that order wrote two items before the lock.
    public function testAHandOverThatOverlapsARunningOneIsRefusedAsBusyAndLeavesOneItem(): void
    {
        $refusals = [];
        $second = $this->handOverOn($this->ledger);
        $interleaving = self::createStub(Ledger::class);
        $interleaving->method('append')->willReturnCallback($this->ledger->append(...));
        $interleaving->method('readOfKindsMentioning')->willReturnCallback($this->ledger->readOfKindsMentioning(...));
        $interleaving->method('newestOfKindAbout')->willReturnCallback(function (LedgerEventKind $kind, string $key) use ($second, &$refusals): ?RecordedEvent {
            $observed = $this->ledger->newestOfKindAbout($kind, $key);

            if (LedgerEventKind::TaskHandedOver === $kind && [] === $refusals) {
                try {
                    $second->handOver($this->task());
                } catch (TaskNotHandedOver $refused) {
                    $refusals[] = $refused->getMessage();
                }
            }

            return $observed;
        });

        $this->handOverOn($interleaving)->handOver($this->task());

        self::assertSame([TaskNotHandedOver::busy('alpha', 7)->getMessage()], $refusals);
        self::assertCount(1, [...$this->ledger->readOfKind(LedgerEventKind::TaskHandedOver)]);
        self::assertCount(1, $this->comments->posted);
    }

    // The reviewers' probe, forced from inside the first read of the hand-over rows, because that order commented on a hand-over whose card a new build step had already cleared.
    public function testAHandOverOvertakenByABuildStepRecordedDuringItsDecisionIsRefusedWithoutAForgeWrite(): void
    {
        $this->ledger->append(new LedgerEvent(LedgerEventKind::TaskHandedOver, '{"project":"alpha","task":"7","cause":"review_cycles","change":"'.self::PULL.'","head":"a1","build_step":"'.self::STEP.'"}', $this->task()->key()));

        $this->assertRefusedWithoutAForgeWrite($this->ledgerBuildingDuringRead(1), $this->task());
    }

    // Forced from inside the read of the newest build step, because the new row is then keyed on the older step yet appended after the newer one.
    public function testAHandOverKeyedOnABuildStepOvertakenWhileItWasReadIsRefusedWithoutAForgeWrite(): void
    {
        $older = new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', $this->buildStepRecorded());

        $this->assertRefusedWithoutAForgeWrite($this->ledgerBuildingDuringRead(2), $older);
    }

    // The row of the overtaken build stays in the ledger, so it must not be taken for the hand-over of the newer build.
    public function testAHandOverOfTheNewerBuildIsFinishedAfterAnOvertakenRowWasLeftBehind(): void
    {
        $older = new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', $this->buildStepRecorded());

        try {
            $this->handOverOn($this->ledgerBuildingDuringRead(2))->handOver($older);
        } catch (TaskNotHandedOver) {
        }

        $this->handOver->handOver($older->keyedOn((string) new NewestBuildStep($this->ledger)->of('alpha', 7)));

        $waiting = new LedgerHandedOverTasks($this->ledger)->stillWaiting();
        self::assertCount(1, $this->comments->posted);
        self::assertCount(1, $this->labels->added);
        self::assertCount(1, $waiting);
        self::assertNotNull($waiting[0]->completedAt);
    }

    // Forced from inside the decision's read, because build steps are recorded without the hand-over lock and clear the waiting item the retried push would announce.
    public function testACompletedHandOverOvertakenByABuildStepDuringItsRetryIsRefusedWithoutAPush(): void
    {
        $this->notifier = new ScriptedNotifier(Delivery::failed('scripted', 'the phone is off'), Delivery::delivered('scripted'));
        $task = $this->task()->keyedOn($this->buildStepRecorded());
        $this->handOverOn($this->ledger)->handOver($task);

        try {
            $this->handOverOn($this->ledgerBuildingDuringRead(1))->handOver($task);
            self::fail('A build step was recorded during the retry, so the hand-over must stop.');
        } catch (TaskNotHandedOver $refusal) {
            self::assertStringContainsString('superseded', $refusal->getMessage());
        }

        self::assertCount(1, $this->notifier->pushed);
    }

    // Forced after the snapshot of the retry's last read, because no check can see a build step that lands after it, so the retry must not push at all.
    public function testACompletedHandOverOvertakenAfterItsLastReadDoesNotPushAgain(): void
    {
        $this->notifier = new ScriptedNotifier(Delivery::failed('scripted', 'the phone is off'), Delivery::delivered('scripted'));
        $task = $this->task()->keyedOn($this->buildStepRecorded());
        $this->handOverOn($this->ledger)->handOver($task);

        $this->handOverOn($this->ledgerBuildingDuringRead(3))->handOver($task);

        self::assertCount(1, $this->notifier->pushed);
    }

    // Forced after the snapshot of the unfinished retry's last read before its notice, because no check can see a build step that lands after it, so a push that failed once is not tried again.
    public function testAnUnfinishedHandOverWhosePushFailedDoesNotPushAgainWhenOvertakenAfterItsLastRead(): void
    {
        $this->notifier = new ScriptedNotifier(Delivery::failed('scripted', 'the phone is off'), Delivery::delivered('scripted'));
        $task = $this->task()->keyedOn($this->buildStepRecorded());
        $this->ledger->refused = LedgerEventKind::HandOverCompleted;

        try {
            $this->handOverOn($this->ledger)->handOver($task);
            self::fail('The completion record failed, so the hand-over must stop.');
        } catch (TaskNotHandedOver) {
            $this->ledger->refused = null;
        }

        $this->handOverOn($this->ledgerBuildingDuringRead(5))->handOver($task);

        self::assertCount(1, $this->notifier->pushed);
    }

    public function testTheKeyOfAHandOverDoesNotCollideWithAShiftedSplit(): void
    {
        self::assertNotSame(
            new HandedOverTask('alpha1', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', self::STEP)->key(),
            new HandedOverTask('alpha', 17, OutcomeCause::ReviewCycles, self::PULL, 'a1', self::STEP)->key(),
        );
    }

    protected function setUp(): void
    {
        $this->ledger = new KindRefusingLedger(new ReadBackLedger(new InMemoryLedger()));
        $this->labels = new PostedTaskLabels();
        $this->comments = new PostedTaskComments();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->notifier = new ScriptedNotifier();
        $this->noticeLedger = new ReadBackLedger(new InMemoryLedger());
        $this->handOver = $this->handOverOn($this->ledger);
    }

    // The notice rows go to a ledger of their own, so the hand-over's rows read as before.
    private function handOverOn(Ledger $ledger): HandOverTask
    {
        $notices = new LedgerNotices($this->noticeLedger, $this->notifier, $this->locks, new NullLogger());

        return new HandOverTask($ledger, $this->labels, $this->comments, $this->locks, $this->repositories(), new CurrentHandOver($ledger), new NewestBuildStep($ledger), $notices);
    }

    // Appended after the snapshot of the given read, because build steps are recorded without the hand-over lock and can land while a decision reads the ledger.
    private function ledgerBuildingDuringRead(int $read): Ledger
    {
        $reads = 0;
        $interleaving = self::createStub(Ledger::class);
        $interleaving->method('append')->willReturnCallback($this->ledger->append(...));
        $interleaving->method('newestOfKindAbout')->willReturnCallback($this->ledger->newestOfKindAbout(...));
        $interleaving->method('readOfKindsMentioning')->willReturnCallback(function (Mentions $mentions, LedgerEventKind ...$kinds) use ($read, &$reads): RecordedEvents {
            $snapshot = $this->ledger->readOfKindsMentioning($mentions, ...$kinds);

            if (++$reads === $read) {
                $this->buildStepRecorded();
            }

            return $snapshot;
        });

        return $interleaving;
    }

    private function assertRefusedWithoutAForgeWrite(Ledger $ledger, HandedOverTask $task): void
    {
        try {
            $this->handOverOn($ledger)->handOver($task);
            self::fail('A build step was recorded during the decision, so the hand-over must stop.');
        } catch (TaskNotHandedOver $refusal) {
            self::assertStringContainsString('superseded', $refusal->getMessage());
        }

        self::assertSame([], $this->comments->posted);
        self::assertSame([], $this->labels->added);
        self::assertSame([], new LedgerHandedOverTasks($this->ledger)->stillWaiting());
    }

    private function buildStepRecorded(): string
    {
        $this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, '{"project":"alpha","task":"7","step":"push"}'));

        return (string) new NewestBuildStep($this->ledger)->of('alpha', 7);
    }

    private function legacyItemOn(string $head): HandedOverTask
    {
        $legacy = new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, $head, null);
        $this->ledger->append(new LedgerEvent(LedgerEventKind::TaskHandedOver, '{"project":"alpha","task":"7","cause":"review_cycles","change":"'.self::PULL.'","head":"'.$head.'"}', $legacy->key()));

        return $legacy;
    }

    private function repositories(): ConfiguredRepositories
    {
        $repositories = self::createStub(ConfiguredRepositories::class);
        $repositories->method('nameOf')->willReturnCallback(fn (): ?string => $this->configured);

        return $repositories;
    }

    private function task(): HandedOverTask
    {
        return new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', self::STEP);
    }

    /**
     * @return list<LedgerEventKind>
     */
    private function kinds(): array
    {
        return array_map(static fn (RecordedEvent $recorded): LedgerEventKind => $recorded->event->kind, [...$this->ledger->readInOrder()]);
    }

    private function payloadOf(LedgerEventKind $kind): string
    {
        return array_first([...$this->ledger->readOfKind($kind)])?->event->payload ?? '';
    }
}
