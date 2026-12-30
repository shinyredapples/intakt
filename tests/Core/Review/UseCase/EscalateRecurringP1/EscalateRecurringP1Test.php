<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\EscalateRecurringP1;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Budget\Contract\ReviewAdmissionClosed;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\EscalationFailed;
use Intakt\Core\Review\Contract\EscalationOutcome;
use Intakt\Core\Review\Contract\EscalationRequest;
use Intakt\Core\Review\Contract\EscalationReviewed;
use Intakt\Core\Review\Contract\EscalationReviewFailed;
use Intakt\Core\Review\Contract\EscalationStillPending;
use Intakt\Core\Review\Contract\EscalationVerdict;
use Intakt\Core\Review\Contract\EscalationVerdictKept;
use Intakt\Core\Review\Contract\EscalationVerdictReused;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\MarkVerdictsStale;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\RecurringP1Found;
use Intakt\Core\Review\Contract\RecurringP1HandedOver;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\ResolvedFinding;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\StartReview;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Core\Review\Contract\TaskHandedOverOnRecurringP1;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Domain\KeptVerdict;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\CitedCodeNotShown;
use Intakt\Core\Review\Infrastructure\EscalationAgent;
use Intakt\Core\Review\Infrastructure\EscalationPrompt;
use Intakt\Core\Review\Infrastructure\KeptVerdicts;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Core\Review\UseCase\DecideRound\RecordRecurringP1s;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\BoundTransientEscalationFailures;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalateRecurringP1;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalateRecurringP1Handler;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationBusy;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationCallFailed;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationLimited;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationRequests;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationsOfChange;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\HolderReReviews;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\RecordFailedEscalation;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\RecordFailedEscalationHandler;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\ReReviewHeldBack;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\TransientEscalationFailures;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\PullRequestClosed;
use Intakt\Plugin\Vendor\Contract\EscalationReviews;
use Intakt\Plugin\Vendor\Contract\ProviderFailedTransiently;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\ProviderRejectedTheKey;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorAccountBusy;
use Intakt\Tests\Core\Review\UseCase\DecideRound\ScriptedDecision;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchOnFailureStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Uid\Uuid;
use Throwable;

#[Group('persistence')]
#[CoversClass(EscalateRecurringP1Handler::class)]
#[CoversClass(EscalateRecurringP1::class)]
#[CoversClass(EscalationRequests::class)]
#[CoversClass(EscalationsOfChange::class)]
#[CoversClass(HolderReReviews::class)]
#[CoversClass(ReReviewHeldBack::class)]
#[UsesClass(ReviewAdmissionClosed::class)]
#[CoversClass(EscalationBusy::class)]
#[CoversClass(EscalationCallFailed::class)]
#[CoversClass(RecordRecurringP1s::class)]
#[CoversClass(RoundLedger::class)]
#[CoversClass(EscalationVerdictKept::class)]
#[CoversClass(EscalationReviewFailed::class)]
#[CoversClass(EscalationLimited::class)]
#[CoversClass(BoundTransientEscalationFailures::class)]
#[CoversClass(TransientEscalationFailures::class)]
#[CoversClass(RecordFailedEscalation::class)]
#[CoversClass(RecordFailedEscalationHandler::class)]
#[CoversClass(EscalationStillPending::class)]
#[CoversClass(TaskHandedOverOnRecurringP1::class)]
#[UsesClass(RecurringP1HandedOver::class)]
#[UsesClass(EscalationAgent::class)]
#[UsesClass(EscalationPrompt::class)]
#[UsesClass(CitedCodeNotShown::class)]
#[UsesClass(EscalationReviewed::class)]
#[UsesClass(EscalationFailed::class)]
#[UsesClass(EscalationVerdictReused::class)]
#[UsesClass(EscalationRequest::class)]
#[UsesClass(EscalationVerdict::class)]
#[UsesClass(RecurringP1Found::class)]
#[UsesClass(KeptVerdicts::class)]
#[UsesClass(KeptVerdict::class)]
final class EscalateRecurringP1Test extends KernelTestCase
{
    private const string CHANGE = 'escalated-change';
    private const string HEAD_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string HEAD_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string HEAD_C = 'cccccccccccccccccccccccccccccccccccccccc';
    private const string HEAD_D = 'dddddddddddddddddddddddddddddddddddddddd';
    // Another change of the same checkout, so a finding on it has the same key as on CHANGE and reuses the verdict kept there.
    private const string OTHER_CHANGE = 'other-escalated-change';
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string FORGE_SPELLING = 'https://github.com/Acme/Widgets/pull/7';
    // Changes RecordingBus.php and VerdictPerRole.php, files of the fixture's checkout, so a finding naming either has a key and its code to show.
    private const string DIFF = RoundFixture::DIFF_OF_RECORDING_BUS."diff --git a/VerdictPerRole.php b/VerdictPerRole.php\n@@ -5 +5 @@\n-old\n+new\n";

    private RoundFixture $fixture;

    public function testARecurringP1WithoutAKeptVerdictQueuesOneEscalationReviewForThatFindingAlone(): void
    {
        $second = $this->recurredOnASecondHead();

        self::assertEquals([new EscalateRecurringP1($second, 'F1', $this->keyOf('F1'), (string) hash_file('sha256', __DIR__.'/../RunReviewRound/RecordingBus.php'))], $this->fixture->escalations->messages);
    }

    public function testARecurringP1WithAKeptVerdictQueuesNoEscalationReview(): void
    {
        $first = $this->judged($this->completedAt(self::HEAD_A, $this->keyedP1()));
        $this->fixture->keptVerdicts()->keep($this->keyOf('F1'), new EscalationVerdict(EscalationOutcome::Confirmed, 'Seeded.'), $first);

        $this->judged($this->completedAt(self::HEAD_B, $this->repeated($this->keyedP1())));

        self::assertSame([], $this->fixture->escalations->messages);
    }

    public function testTheEscalationReviewIsAskedAboutTheRecurringFindingAloneWithTheRoundsDiff(): void
    {
        $this->judged($this->completedAt(self::HEAD_A, $this->keyedP1(), $this->otherP1()));
        $second = $this->judged($this->completedAt(self::HEAD_B, $this->repeated($this->keyedP1()), $this->repeated($this->otherP1(), 'F2')));
        $escalations = new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.'));

        $this->fixture->escalate($this->fixture->escalations->messages[0], $escalations);

        [$project, $round, $messages] = $escalations->calls[0];
        self::assertSame(['alpha', $second, 1], [$project, $round->toRfc4122(), count($escalations->calls)]);
        self::assertStringContainsString('The bus loses a message.', $this->textOf($messages));
        self::assertStringContainsString('+new', $this->textOf($messages));
        self::assertStringNotContainsString('The vendor forgets the model.', $this->textOf($messages));
    }

    public function testAConfirmedEscalationKeepsItsVerdictAndRecordsEscalationReviewedWithOutcomeConfirmed(): void
    {
        $second = $this->recurredOnASecondHead();

        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')));

        self::assertSame([['round' => $second, 'finding' => 'F1', 'key' => $this->keyOf('F1'), 'outcome' => 'confirmed', 'reasons' => 'The bus drops it.']], $this->payloadsOf(LedgerEventKind::EscalationReviewed));
        self::assertSame([EscalationOutcome::Confirmed, $second], [$this->keptOf('F1')?->outcome, $this->keptOf('F1')?->round]);
    }

    public function testARejectedEscalationKeepsItsVerdictWithItsReasonsTrimmed(): void
    {
        $this->recurredOnASecondHead();

        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Rejected, "  The retry in send() delivers it.\n")));

        self::assertSame([EscalationOutcome::Rejected, 'The retry in send() delivers it.'], [$this->keptOf('F1')?->outcome, $this->keptOf('F1')?->reasons]);
        self::assertSame(['rejected'], array_column($this->payloadsOf(LedgerEventKind::EscalationReviewed), 'outcome'));
    }

    public function testAnAnswerThatIsNoEscalationVerdictKeepsNoVerdictAndRecordsAFailedEscalationWithIntaktsReason(): void
    {
        $second = $this->recurredOnASecondHead();

        $this->escalateQueued(new ScriptedEscalations(null));

        self::assertSame([null, []], [$this->keptOf('F1'), $this->payloadsOf(LedgerEventKind::EscalationReviewed)]);
        self::assertSame([['round' => $second, 'finding' => 'F1', 'key' => $this->keyOf('F1'), 'reason' => EscalationAgent::UNREADABLE]], $this->payloadsOf(LedgerEventKind::EscalationFailed));
    }

    public function testAnEscalationOfAFindingTheRoundDoesNotHoldRecordsAFailedEscalationWithoutAskingAModel(): void
    {
        $second = $this->recurredOnASecondHead();
        $escalations = new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'Never asked.'));

        $this->fixture->escalate(new EscalateRecurringP1($second, 'F9', $this->keyOf('F1')), $escalations);

        self::assertSame([[], [EscalationRequests::FINDING_GONE]], [$escalations->calls, array_column($this->payloadsOf(LedgerEventKind::EscalationFailed), 'reason')]);
    }

    public function testAFindingWhoseFileTheDiffCannotHoldWholeRecordsAFailedEscalationWithoutAskingAModel(): void
    {
        $diff = "diff --git a/RecordingBus.php b/RecordingBus.php\n@@ -1 +1 @@\n".str_repeat("+line\n", intdiv(PromptCut::CEILING_BYTES, 6) + 1);
        $this->judged($this->completedWithDiffAt(self::HEAD_A, $diff, $this->keyedP1()));
        $this->judged($this->completedWithDiffAt(self::HEAD_B, $diff, $this->repeated($this->keyedP1())));
        $escalations = new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'Never asked.'));

        $this->escalateQueued($escalations);

        self::assertSame([[], null], [$escalations->calls, $this->keptOf('F1')]);
        $reason = $this->payloadsOf(LedgerEventKind::EscalationFailed)[0]['reason'] ?? null;
        self::assertIsString($reason);
        self::assertStringStartsWith('The diff of the files the finding cites holds', $reason);
    }

    public function testAnEscalationOfAKeyAnotherRoundHasEscalatedSinceReusesThatVerdictWithoutAskingAModel(): void
    {
        $second = $this->recurredOnASecondHead();
        $this->fixture->keptVerdicts()->keep($this->keyOf('F1'), new EscalationVerdict(EscalationOutcome::Confirmed, 'Seeded.'), 'other-round');
        $escalations = new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Rejected, 'Never asked.'));

        $this->escalateQueued($escalations);

        self::assertSame([], $escalations->calls);
        self::assertSame([['round' => $second, 'finding' => 'F1', 'key' => $this->keyOf('F1'), 'outcome' => 'confirmed', 'verdict_round' => 'other-round', 'settled_queued' => true]], $this->payloadsOf(LedgerEventKind::EscalationVerdictReused));
    }

    public function testALaterRoundOfAnEscalatedKeyReusesTheKeptVerdictAtItsJudgingAndQueuesNoEscalation(): void
    {
        $second = $this->recurredOnASecondHead();
        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')));

        $third = $this->judged($this->completedAt(self::HEAD_B, $this->repeated($this->keyedP1())));

        self::assertCount(1, $this->fixture->escalations->messages);
        self::assertSame([[$third, $second]], array_map(static fn (array $reused): array => [$reused['round'], $reused['verdict_round']], $this->payloadsOf(LedgerEventKind::EscalationVerdictReused)));
    }

    public function testARedeliveredEscalationAsksNoModelAndRecordsNothingMore(): void
    {
        $this->recurredOnASecondHead();
        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')));
        $again = new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Rejected, 'Asked twice.'));

        $this->escalateQueued($again);

        self::assertSame([[], 1, [], []], [$again->calls, count($this->payloadsOf(LedgerEventKind::EscalationReviewed)), $this->payloadsOf(LedgerEventKind::EscalationVerdictReused), $this->payloadsOf(LedgerEventKind::EscalationFailed)]);
    }

    public function testARedeliveryAfterAFailedEscalationAsksNoModelAndRecordsOneFailure(): void
    {
        $this->recurredOnASecondHead();
        $this->escalateQueued(new ScriptedEscalations(null));
        $again = new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'Asked after a failure.'));

        $this->escalateQueued($again);

        self::assertSame([[], null, 1], [$again->calls, $this->keptOf('F1'), count($this->payloadsOf(LedgerEventKind::EscalationFailed))]);
    }

    public function testARedeliveryOfAnEscalationThatReusedAVerdictRecordsTheReuseOnce(): void
    {
        [$second, $third] = $this->bothQueuedAfterAThirdHead();
        $answer = new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'Already handled.'));
        $this->fixture->escalate($second, $answer);

        $this->fixture->escalate($third, $answer);
        $this->fixture->escalate($third, $answer);

        self::assertSame([1, 1], [count($answer->calls), count($this->payloadsOf(LedgerEventKind::EscalationVerdictReused))]);
    }

    public function testWhenTwoRoundsOfOneKeyRaceTheLoserKeepsNoVerdictAndReusesTheWinners(): void
    {
        [$second, $third] = $this->bothQueuedAfterAThirdHead();
        $key = $this->keyOf('F1');
        $winnerKeepsFirst = fn (): null => $this->fixture->keptVerdicts()->keep($key, new EscalationVerdict(EscalationOutcome::Rejected, 'Kept first.'), $third->round);

        $this->fixture->escalate($second, new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'Kept second.'), $winnerKeepsFirst));

        self::assertSame([], $this->payloadsOf(LedgerEventKind::EscalationReviewed));
        self::assertSame([['round' => $second->round, 'finding' => 'F1', 'key' => $key, 'outcome' => 'rejected', 'verdict_round' => $third->round, 'settled_queued' => true]], $this->payloadsOf(LedgerEventKind::EscalationVerdictReused));
        self::assertSame(['Kept first.', $third->round], [$this->keptOf('F1')?->reasons, $this->keptOf('F1')?->round]);
    }

    public function testAnEscalationDeliveredWhileAnotherOfTheSameKeyRunsIsRetriedLaterAndThenReusesItsVerdict(): void
    {
        [$second, $third] = $this->bothQueuedAfterAThirdHead();
        $overlapping = new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Rejected, 'Second answer.'));
        $busy = [];
        $first = new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'First answer.'), function () use ($third, $overlapping, &$busy): void {
            try {
                $this->fixture->escalate($third, $overlapping);
            } catch (EscalationBusy $refused) {
                $busy[] = $refused;
            }
        });

        $this->fixture->escalate($second, $first);
        $this->fixture->escalate($third, $overlapping);

        self::assertSame([1, 0, 1], [count($first->calls), count($overlapping->calls), count($busy)]);
        self::assertSame([$third->round], array_column($this->payloadsOf(LedgerEventKind::EscalationVerdictReused), 'round'));
    }

    public function testARedeliveryThatRunsAfterTheKeyLockExpiredLeavesTheRoundAndKeyOneOutcome(): void
    {
        $this->recurredOnASecondHead();
        $message = $this->fixture->escalations->messages[0];
        $redelivered = new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'Inner answer.'));
        $outer = new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'Outer answer.'), function () use ($message, $redelivered): void {
            $this->fixture->escalate($message, $redelivered, new LockFactory(new InMemoryStore()));
        });

        $this->fixture->escalate($message, $outer);

        self::assertSame(['Inner answer.'], array_column($this->payloadsOf(LedgerEventKind::EscalationReviewed), 'reasons'));
        self::assertSame([[], []], [$this->payloadsOf(LedgerEventKind::EscalationVerdictReused), $this->payloadsOf(LedgerEventKind::EscalationFailed)]);
    }

    public function testAFailureThatARedeliveryRecordedAfterTheKeyLockExpiredIsRecordedOnce(): void
    {
        $this->recurredOnASecondHead();
        $message = $this->fixture->escalations->messages[0];
        $outer = new ScriptedEscalations(null, function () use ($message): void {
            $this->fixture->escalate($message, new ScriptedEscalations(null), new LockFactory(new InMemoryStore()));
        });

        $this->fixture->escalate($message, $outer);

        self::assertCount(1, $this->payloadsOf(LedgerEventKind::EscalationFailed));
    }

    public function testAProviderFailureLeavesTheQueueRetryingWithoutTheProvidersMessageInTheFailedMessage(): void
    {
        $this->recurredOnASecondHead();
        $message = $this->fixture->escalations->messages[0];
        $marker = 'synthetic-private-provider-response';
        $rejecting = new ScriptedEscalations(null, static function () use ($marker): never {
            throw new ProviderRejectedTheKey(new RuntimeException($marker));
        });

        try {
            $this->fixture->escalate($message, $rejecting);
            self::fail('The provider failure did not reach the queue.');
        } catch (EscalationCallFailed $failure) {
            self::assertSame([null, false], [$failure->getPrevious(), str_contains($failure->getMessage(), $marker)]);
            self::assertStringContainsString('the provider rejected the key', $failure->getMessage());
        }

        self::assertSame([], [...$this->payloadsOf(LedgerEventKind::EscalationFailed), ...$this->payloadsOf(LedgerEventKind::EscalationReviewed)]);
        self::assertStringNotContainsString($marker, serialize($this->parkedAfterTheLastRetry($message, $failure)));
        self::assertLoggedError('critical', sprintf('Error thrown while handling message %1$s. Removing from transport after 2 retries. Error: "Handling "%1$s" failed: %2$s"', EscalateRecurringP1::class, $failure->getMessage()));
    }

    public function testAQueuedEscalationCarriesTheRecordOfItsFailureAsItsFailureStamp(): void
    {
        $this->recurredOnASecondHead();
        $message = $this->fixture->escalations->messages[0];

        self::assertEquals(new RecordFailedEscalation($message->round, $message->finding, $message->key), $this->fixture->escalations->envelopes[0]->last(DispatchOnFailureStamp::class)?->getMessage());
    }

    public function testABusyVendorAccountIsWaitedOutWithAForcedRetryAndRecordsNoFailedEscalation(): void
    {
        $this->recurredOnASecondHead();

        try {
            $this->escalateQueued($this->throwing(VendorAccountBusy::at('main')));
            self::fail('The busy account did not reach the queue.');
        } catch (EscalationLimited $limited) {
            self::assertSame([true, null], [$limited->forceRetry(), $limited->getRetryDelay()]);
        }

        self::assertSame([], $this->payloadsOf(LedgerEventKind::EscalationFailed));
    }

    public function testARateLimitedEscalationIsRetriedAfterTheProvidersResetWithAForcedRetry(): void
    {
        $this->recurredOnASecondHead();

        try {
            $this->escalateQueued($this->throwing(new ProviderRateLimited(30, new RuntimeException('limited'))));
            self::fail('The rate limit did not reach the queue.');
        } catch (EscalationLimited $limited) {
            self::assertSame([true, 30000], [$limited->forceRetry(), $limited->getRetryDelay()]);
        }
    }

    public function testATransientFailureAfterForcedRetriesIsStillRetriedAndRecordsNoFailedEscalation(): void
    {
        $this->recurredOnASecondHead();

        $this->withStrongTier($this->throwing(new ProviderFailedTransiently(new RuntimeException('overloaded'))));

        $failed = $this->failedDelivery($this->received(new RedeliveryStamp(2)));

        self::assertSame([true, 1], [$failed->willRetry(), $failed->getEnvelope()->last(TransientEscalationFailures::class)?->count]);
        self::assertEqualsWithDelta(1000, $this->retryDelay(), 100);
        self::assertSame([], $this->payloadsOf(LedgerEventKind::EscalationFailed));
    }

    public function testABusyVendorAccountAfterTheTransientFailuresRanOutIsStillRetried(): void
    {
        $this->recurredOnASecondHead();

        $this->withStrongTier($this->throwing(VendorAccountBusy::at('main')));

        $failed = $this->failedDelivery($this->received(new RedeliveryStamp(2), new TransientEscalationFailures(2)));

        self::assertSame([true, 2], [$failed->willRetry(), $failed->getEnvelope()->last(TransientEscalationFailures::class)?->count]);
    }

    public function testAVendorThatKeepsFailingTransientlyEndsWithOneFailedEscalationForTheRoundAndKey(): void
    {
        $second = $this->recurredOnASecondHead();
        $failing = $this->throwing(new ProviderFailedTransiently(new RuntimeException('overloaded')));

        $delays = $this->deliveredUntilParked($this->fixture->escalations->envelopes[0], $failing);

        self::assertSame([3, 2], [count($failing->calls), count($delays)]);
        self::assertEqualsWithDelta(1000, $delays[0], 100);
        self::assertEqualsWithDelta(2000, $delays[1], 200);
        self::assertSame([['round' => $second, 'finding' => 'F1', 'key' => $this->keyOf('F1'), 'reason' => RecordFailedEscalationHandler::PARKED]], $this->payloadsOf(LedgerEventKind::EscalationFailed));
        self::assertLoggedError('critical', sprintf('Error thrown while handling message %1$s. Removing from transport after 2 retries. Error: "Handling "%1$s" failed: The provider failed the escalation review\'s call 3 times; the escalation is parked."', EscalateRecurringP1::class));
        self::assertLoggedError('error', sprintf('The escalation review of finding F1 in round %s failed for good; no verdict was kept.', $second));
    }

    public function testAnEscalationQueuedBeforeTheFailureStampExistedStillRecordsItsFailureWhenParked(): void
    {
        $this->recurredOnASecondHead();
        $unstamped = $this->fixture->escalations->envelopes[0]->withoutAll(DispatchOnFailureStamp::class);

        $this->deliveredUntilParked($unstamped, $this->throwing(new ProviderFailedTransiently(new RuntimeException('overloaded'))));

        self::assertCount(1, $this->payloadsOf(LedgerEventKind::EscalationFailed));
        self::assertLoggedError('critical', sprintf('Error thrown while handling message %1$s. Removing from transport after 2 retries. Error: "Handling "%1$s" failed: The provider failed the escalation review\'s call 3 times; the escalation is parked."', EscalateRecurringP1::class));
        self::assertLoggedError('error', sprintf('The escalation review of finding F1 in round %s failed for good; no verdict was kept.', $this->fixture->escalations->messages[0]->round));
    }

    public function testAnEscalationParkedAfterItsRetriesForAnyOtherErrorRecordsOneFailedEscalation(): void
    {
        $second = $this->recurredOnASecondHead();
        $rejecting = $this->throwing(new ProviderRejectedTheKey(new RuntimeException('rejected')));

        $this->deliveredUntilParked($this->fixture->escalations->envelopes[0], $rejecting);

        self::assertSame([3, [RecordFailedEscalationHandler::PARKED]], [count($rejecting->calls), array_column($this->payloadsOf(LedgerEventKind::EscalationFailed), 'reason')]);
        self::assertLoggedError('critical', sprintf('Error thrown while handling message %1$s. Removing from transport after 2 retries. Error: "Handling "%1$s" failed: %2$s"', EscalateRecurringP1::class, EscalationCallFailed::of($this->keyOf('F1'), new ProviderRejectedTheKey(new RuntimeException('rejected')))->getMessage()));
        self::assertLoggedError('error', sprintf('The escalation review of finding F1 in round %s failed for good; no verdict was kept.', $second));
    }

    public function testARecordOfAFailedEscalationWritesNothingWhenTheRoundAndKeyAreSettled(): void
    {
        $this->recurredOnASecondHead();
        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')));
        $message = $this->fixture->escalations->messages[0];

        $this->commands()->dispatch(new Envelope(new RecordFailedEscalation($message->round, $message->finding, $message->key), [new ReceivedStamp('async')]));

        self::assertSame([[], 1], [$this->payloadsOf(LedgerEventKind::EscalationFailed), count($this->payloadsOf(LedgerEventKind::EscalationReviewed))]);
    }

    public function testARecordOfAFailedEscalationOfARoundHandedOverAfterItsEscalationWasQueuedRecordsNoFailureAndLogsNoError(): void
    {
        [$a, $message] = $this->queuedBeforeTheFirstHeadIsJudged();
        $this->judgedAfterAll($a);

        $this->commands()->dispatch(new Envelope(new RecordFailedEscalation($message->round, $message->finding, $message->key), [new ReceivedStamp('async')]));

        self::assertSame([[$message->round], []], [array_column($this->payloadsOf(LedgerEventKind::RecurringP1HandedOver), 'round'), $this->payloadsOf(LedgerEventKind::EscalationFailed)]);
    }

    /**
     * @return iterable<string, array{?Throwable}>
     */
    public static function failuresDuringTheCall(): iterable
    {
        yield 'an error' => [new RuntimeException('Scripted provider failure.')];
        yield 'a busy account' => [VendorAccountBusy::at('main')];
        yield 'a rate limit' => [new ProviderRateLimited(30, new RuntimeException('limited'))];
        yield 'a transient failure' => [new ProviderFailedTransiently(new RuntimeException('unavailable'))];
        yield 'no readable answer' => [null];
    }

    #[DataProvider('failuresDuringTheCall')]
    public function testACallThatFailsAfterAHandOverCommittedDuringItIsNeitherRetriedNorRecorded(?Throwable $failure): void
    {
        [$a, $message] = $this->queuedBeforeTheFirstHeadIsJudged();

        $this->fixture->escalate($message, new ScriptedEscalations(null, function () use ($a, $failure): void {
            $this->judgedAfterAll($a);

            if ($failure instanceof Throwable) {
                throw $failure;
            }
        }));

        self::assertSame([$message->round], array_column($this->payloadsOf(LedgerEventKind::RecurringP1HandedOver), 'round'));
        self::assertSame([[], [], []], [$this->payloadsOf(LedgerEventKind::EscalationReviewed), $this->payloadsOf(LedgerEventKind::EscalationFailed), $this->fixture->reviewStarts->starts]);
    }

    public function testARejectionThatArrivesAfterAHandOverCommittedDuringTheCallIsDiscarded(): void
    {
        [$a, $message] = $this->queuedBeforeTheFirstHeadIsJudged();

        $this->fixture->escalate($message, new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Rejected, 'The retry in send() delivers it.'), fn () => $this->judgedAfterAll($a)));

        self::assertSame([$message->round], array_column($this->payloadsOf(LedgerEventKind::RecurringP1HandedOver), 'round'));
        self::assertSame([[], [], []], [$this->payloadsOf(LedgerEventKind::EscalationReviewed), $this->payloadsOf(LedgerEventKind::EscalationFailed), $this->fixture->reviewStarts->starts]);
    }

    public function testAHandOverCommittedRightAfterTheFirstCheckOfARejectionStartsNoReReview(): void
    {
        [$a, $message] = $this->queuedBeforeTheFirstHeadIsJudged();
        $this->fixture->reviewStarts->failure = new RuntimeException('The repository could not be read.');

        try {
            $this->fixture->escalate($message, $this->rejecting());
            self::fail('The failed start was swallowed.');
        } catch (RuntimeException $failure) {
            self::assertSame('The repository could not be read.', $failure->getMessage());
        }

        $handOver = new AfterTheFirstUnlockedRead($this->fixture->ledger(), $this->aTransactionIsOpen(...), fn () => $this->judgedAfterAll($a));
        $this->fixture->escalateReadingHandOversFrom($handOver, $message, $this->rejecting());

        self::assertSame([[$message->round], []], [array_column($this->payloadsOf(LedgerEventKind::RecurringP1HandedOver), 'round'), $this->fixture->reviewStarts->starts]);
    }

    public function testARecordOfAFailedEscalationWhoseKeyIsHeldComesBackLater(): void
    {
        $this->recurredOnASecondHead();
        $message = $this->fixture->escalations->messages[0];
        $held = self::getContainer()->get(LockFactory::class)->createLock(EscalateRecurringP1Handler::lockNameOf($message->key));
        $held->acquire();

        try {
            $this->commands()->dispatch(new Envelope(new RecordFailedEscalation($message->round, $message->finding, $message->key), [new ReceivedStamp('async')]));
            self::fail('The held key did not send the record back.');
        } catch (HandlerFailedException $failed) {
            self::assertCount(1, $failed->getWrappedExceptions(EscalationBusy::class));
            self::assertSame([], $this->payloadsOf(LedgerEventKind::EscalationFailed));
        } finally {
            $held->release();
        }
    }

    public function testTheLedgerEventsShowAConfirmedAndARejectedEscalationAndALaterRoundsReuse(): void
    {
        $this->judged($this->completedAt(self::HEAD_A, $this->keyedP1(), $this->otherP1()));
        $this->judged($this->completedAt(self::HEAD_B, $this->repeated($this->keyedP1()), $this->repeated($this->otherP1(), 'F2')));
        [$bus, $vendor] = $this->fixture->escalations->messages;
        $this->workerAnswers($this->fixture->escalations->messages, new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.'), new EscalationVerdict(EscalationOutcome::Rejected, 'The vendor keeps it.'));
        $this->judged($this->completedAt(self::HEAD_B, $this->repeated($this->keyedP1())));

        $printed = $this->ledgerEvents();

        self::assertSame(1, substr_count($printed, ' escalation_reviewed {"round":"'.$bus->round.'","finding":"F1","key":"'.$bus->key.'","outcome":"confirmed","reasons":"The bus drops it."}'));
        self::assertSame(1, substr_count($printed, ' escalation_reviewed {"round":"'.$vendor->round.'","finding":"F2","key":"'.$vendor->key.'","outcome":"rejected","reasons":"The vendor keeps it."}'));
        self::assertSame(1, substr_count($printed, ' escalation_verdict_reused '));
        self::assertGreaterThan(strrpos($printed, ' escalation_reviewed '), strpos($printed, ' escalation_verdict_reused '));
    }

    public function testWhileTheEscalationIsQueuedAndNotYetHandledTheReaderRefusesToGiveAnOutcome(): void
    {
        $this->recurredOnASecondHead();

        $this->expectException(EscalationStillPending::class);

        $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE);
    }

    public function testAfterAConfirmedEscalationTheChangesLatestHeadReadsConfirmed(): void
    {
        $this->recurredOnASecondHead();

        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')));

        self::assertSame(EscalationOutcome::Confirmed, $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE));
    }

    public function testAfterARejectedEscalationTheChangesLatestHeadReadsRejected(): void
    {
        $this->recurredOnASecondHead();

        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Rejected, 'The retry delivers it.')));

        self::assertSame(EscalationOutcome::Rejected, $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE));
    }

    public function testAFailedEscalationLeavesTheChangeWithoutAnOutcomeAndNoLongerPending(): void
    {
        $this->recurredOnASecondHead();

        $this->escalateQueued(new ScriptedEscalations(null));

        self::assertNull($this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE));
    }

    public function testAnotherRoundOnTheConfirmedHeadKeepsTheConfirmation(): void
    {
        $this->recurredOnASecondHead();
        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')));

        $this->fixture->startAtHead(self::CHANGE, self::HEAD_B);

        self::assertSame(EscalationOutcome::Confirmed, $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE));
    }

    public function testARoundOnANewerHeadHasNoEscalationOutcomeUntilItIsEscalated(): void
    {
        $this->recurredOnASecondHead();
        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')));

        $this->fixture->startAtHead(self::CHANGE, self::HEAD_C);

        self::assertNull($this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE));
    }

    public function testAChangeWithoutRoundsOrWithoutARecurrenceHasNoEscalationOutcome(): void
    {
        $this->judged($this->completedAt(self::HEAD_A, $this->keyedP1()));

        self::assertSame([null, null], [$this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE), $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', 'another-change')]);
    }

    public function testARoundOpenedOnANewerHeadWhileTheLedgerIsReadIsNotAnsweredWithTheOldHeadsConfirmation(): void
    {
        $this->recurredOnASecondHead();
        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')));

        $ledger = new BeforeEachReadMentioning($this->fixture->ledger(), function (int $read): void {
            if (1 === $read) {
                $this->fixture->startAtHead(self::CHANGE, self::HEAD_C);
            }
        });

        self::assertNull($this->fixture->escalationsOfChange($ledger)->outcomeAtLatestHead('alpha', self::CHANGE));
    }

    public function testAChangeThatGetsANewHeadAtEveryReadIsStillPendingAfterThreeReads(): void
    {
        $this->recurredOnASecondHead();
        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')));

        $ledger = new BeforeEachReadMentioning($this->fixture->ledger(), function (int $read): void {
            $this->fixture->startAtHead(self::CHANGE, str_repeat(dechex($read), 40));
        });

        $this->expectException(EscalationStillPending::class);

        $this->fixture->escalationsOfChange($ledger)->outcomeAtLatestHead('alpha', self::CHANGE);
    }

    public function testAChangeThatGetsANewHeadAtTwoReadsIsAnsweredAtTheThird(): void
    {
        $this->recurredOnASecondHead();
        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')));

        $ledger = new BeforeEachReadMentioning($this->fixture->ledger(), function (int $read): void {
            if ($read <= 2) {
                $this->fixture->startAtHead(self::CHANGE, str_repeat((string) $read, 40));
            }
        });

        self::assertNull($this->fixture->escalationsOfChange($ledger)->outcomeAtLatestHead('alpha', self::CHANGE));
    }

    public function testAChangeNamedInTheForgesSpellingReadsTheConfirmationOfItsCanonicalRounds(): void
    {
        $this->confirmedUnder(self::PULL);

        self::assertSame(EscalationOutcome::Confirmed, $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::FORGE_SPELLING));
    }

    public function testAConfirmationOfRoundsLeftUnderAnOldSpellingIsReadForTheCanonicalAddress(): void
    {
        $this->confirmedUnder(self::FORGE_SPELLING);

        self::assertSame(EscalationOutcome::Confirmed, $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::PULL));
    }

    public function testANewerCanonicalRoundOnAnotherHeadIsTheLatestBesideRoundsLeftUnderAnOldSpelling(): void
    {
        $this->confirmedUnder(self::FORGE_SPELLING);

        $this->fixture->startAtHead(self::PULL, self::HEAD_C);

        self::assertNull($this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::PULL));
    }

    public function testARejectionStartsTheNextRoundOfTheChangeOnTheRejectedHeadFromItsRepository(): void
    {
        $this->recurredFromARepository();

        $this->escalateQueued($this->rejecting());

        self::assertEquals([new StartReviewAtHead(new StartReview('alpha', RoundFixture::TASK, new RequestedRound(self::CHANGE, 3, new ChangeSource('/repos/alpha', 'main'))), new CommitId(self::HEAD_B))], $this->fixture->reviewStarts->starts);
    }

    // The start of the re-review found the pull request merged, so the rejection is settled with no round started and no failure to retry.
    public function testARejectionWhoseReReviewStopsForAMergedPullRequestSettlesWithoutStartingARound(): void
    {
        $this->recurredFromARepository();
        $this->fixture->reviewStarts->failure = PullRequestClosed::before(new ChangeId(self::CHANGE), BranchChangeState::Merged);

        $this->escalateQueued($this->rejecting());

        self::assertSame([null, []], [$this->fixture->reviewStarts->failure, $this->fixture->reviewStarts->starts]);
    }

    public function testAConfirmationAndAFailedEscalationStartNoRound(): void
    {
        $this->judged($this->readFromARepositoryAt(self::HEAD_A, $this->keyedP1(), $this->otherP1()));
        $this->judged($this->readFromARepositoryAt(self::HEAD_B, $this->repeated($this->keyedP1()), $this->repeated($this->otherP1(), 'F2')));

        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')));
        $this->fixture->escalate($this->fixture->escalations->messages[1], new ScriptedEscalations(null));

        self::assertSame([], $this->fixture->reviewStarts->starts);
    }

    public function testARedeliveredRejectionStartsTheHoldersReReviewOnce(): void
    {
        $this->recurredFromARepository();
        $this->escalateQueued($this->rejecting());

        $this->escalateQueued($this->rejecting());

        self::assertCount(1, $this->fixture->reviewStarts->starts);
    }

    public function testARedeliveryAfterAStartThatFailedStartsTheHoldersReReview(): void
    {
        $this->recurredFromARepository();
        $this->fixture->reviewStarts->failure = new RuntimeException('The repository could not be read.');

        try {
            $this->escalateQueued($this->rejecting());
            self::fail('The failed start was swallowed.');
        } catch (RuntimeException $failure) {
            self::assertSame('The repository could not be read.', $failure->getMessage());
        }

        $this->escalateQueued($this->rejecting());

        self::assertCount(1, $this->fixture->reviewStarts->starts);
    }

    public function testARejectionWhileADeployHoldsRoundsBackStartsNoReReviewAndComesBackLater(): void
    {
        $this->recurredFromARepository();
        $this->fixture->deployAdmission->close();

        try {
            $this->escalateQueued($this->rejecting());
            self::fail('The re-review started while a deploy held rounds back.');
        } catch (ReReviewHeldBack $held) {
            self::assertSame([ReviewAdmissionClosed::BY_A_DEPLOY, true, []], [$held->getMessage(), $held->forceRetry(), $this->fixture->reviewStarts->starts]);
        }
    }

    public function testARejectionWithoutTheProxyImageStartsNoReReviewAndComesBackLater(): void
    {
        $connection = $this->fixture->entities->getConnection();
        $outside = $connection->getTransactionNestingLevel();
        $queuedAtLevel = [];
        $proxy = self::createStub(ReviewProxy::class);
        $proxy->method('queueBuildAfter')->willReturnCallback(static function () use ($connection, &$queuedAtLevel): void {
            $queuedAtLevel[] = $connection->getTransactionNestingLevel();
        });
        $this->fixture = new RoundFixture(self::getContainer(), proxy: $proxy);
        $this->recurredFromARepository();
        // Refused by the start itself, because only the start knows the panel of the re-review.
        $this->fixture->reviewStarts->failure = ReviewProxyUnavailable::imageMissing('intakt-egress-proxy:sample');

        try {
            $this->escalateQueued($this->rejecting());
            self::fail('The re-review started without the proxy image.');
        } catch (ReReviewHeldBack $held) {
            self::assertSame([true, [], [$outside]], [$held->forceRetry(), $this->fixture->reviewStarts->starts, $queuedAtLevel]);
        }
    }

    public function testTheReReviewCommitsBeforeTheRoundStartLockIsReleased(): void
    {
        $this->recurredFromARepository();
        $connection = $this->fixture->entities->getConnection();
        $outside = $connection->getTransactionNestingLevel();
        $atRelease = [];
        $this->fixture->deployAdmission->onRelease(function () use ($connection, &$atRelease): void {
            $atRelease[] = [$connection->getTransactionNestingLevel(), count($this->fixture->reviewStarts->starts)];
        });

        $this->escalateQueued($this->rejecting());

        self::assertSame([[$outside, 1]], $atRelease);
    }

    public function testARejectionHeldBackByADeployStartsItsReReviewOnceTheDeployReopensAdmission(): void
    {
        $this->recurredFromARepository();
        $this->fixture->deployAdmission->close();

        try {
            $this->escalateQueued($this->rejecting());
        } catch (ReReviewHeldBack) {
            $this->fixture->deployAdmission->open();
        }

        $this->escalateQueued($this->rejecting());

        self::assertCount(1, $this->fixture->reviewStarts->starts);
    }

    public function testARejectionInARoundWithoutARepositoryStartsNoRound(): void
    {
        $this->judged($this->readFromARepositoryAt(self::HEAD_A, $this->keyedP1()));
        $withoutSource = $this->fixture->startWithDiffAtHead(self::CHANGE, self::HEAD_B, self::DIFF);
        $this->judged($this->delivered($withoutSource, new Verdict(Decision::Changes, [$this->repeated($this->keyedP1())], [], [])));

        $this->escalateQueued($this->rejecting());

        self::assertSame([], $this->fixture->reviewStarts->starts);
    }

    public function testARejectionReusedByAQueuedEscalationOfANewerHeadStartsTheReReviewOfThatHead(): void
    {
        $this->recurredFromARepository();
        $this->judged($this->readFromARepositoryOfAt(self::OTHER_CHANGE, self::HEAD_A, $this->keyedP1()));
        $this->judged($this->readFromARepositoryOfAt(self::OTHER_CHANGE, self::HEAD_C, $this->repeated($this->keyedP1())));
        [$second, $newer] = $this->fixture->escalations->messages;
        $this->fixture->escalate($second, $this->rejecting());

        $this->fixture->escalate($newer, $this->rejecting());

        self::assertSame([[3, self::HEAD_B], [3, self::HEAD_C]], $this->startedRoundsAndHeads());
        self::assertSame([$newer->round], array_column($this->payloadsOf(LedgerEventKind::EscalationVerdictReused), 'round'));
    }

    public function testAScriptedThreeRoundTaskRecordsTheRecurrenceItsEscalationReviewAndTheHandOverInTheLedgerEvents(): void
    {
        $first = $this->judged($this->completedAt(self::HEAD_A, $this->keyedP1()));
        $second = $this->judged($this->completedAt(self::HEAD_B, $this->repeated($this->keyedP1())));
        $this->escalateQueued($this->rejecting());
        $third = $this->judged($this->completedAt(self::HEAD_C, $this->repeated($this->keyedP1())));

        $printed = $this->ledgerEvents();

        self::assertSame(2, substr_count($printed, ' recurring_p1_found '));
        self::assertSame(1, substr_count($printed, ' escalation_reviewed {"round":"'.$second.'","finding":"F1"'));
        self::assertSame(1, substr_count($printed, ' recurring_p1_handed_over {"round":"'.$third.'","finding":"F1"'));
        self::assertStringContainsString('"earlier_rounds":[{"round":"'.$first.'"},{"round":"'.$second.'"}]', $printed);
        self::assertGreaterThan(strpos($printed, ' escalation_reviewed '), strpos($printed, ' recurring_p1_handed_over '));
        self::assertCount(1, $this->fixture->escalations->messages);
    }

    public function testAfterAHandOverTheChangesLatestHeadGivesNoOutcomeButTheHandOver(): void
    {
        $this->recurredOnASecondHead();
        $this->judged($this->completedAt(self::HEAD_C, $this->repeated($this->keyedP1())));

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE);
    }

    public function testANewerHeadThatNoLongerFlagsTheP1AfterAHandOverReadsNoOutcome(): void
    {
        $this->recurredOnASecondHead();
        $this->judged($this->completedAt(self::HEAD_C, $this->repeated($this->keyedP1())));

        $this->judged($this->completedAt(self::HEAD_D, $this->otherP1()));

        self::assertNull($this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE));
    }

    public function testAnOrdinaryEarlierRoundOnTheHeadStillLetsTheRejectionStartTheReReview(): void
    {
        $this->judged($this->readFromARepositoryAt(self::HEAD_A, $this->keyedP1()));
        $this->judged($this->readFromARepositoryAt(self::HEAD_B));
        $this->judged($this->readFromARepositoryAt(self::HEAD_B, $this->repeated($this->keyedP1())));

        $this->escalateQueued($this->rejecting());

        self::assertSame(['rejected'], array_column($this->payloadsOf(LedgerEventKind::EscalationReviewed), 'outcome'));
        self::assertSame([[4, self::HEAD_B]], array_map(static fn (StartReviewAtHead $start): array => [$start->start->round->number, $start->head->hash], $this->fixture->reviewStarts->starts));
    }

    public function testARejectionInTheRoundThatARejectionOnItsHeadStartedStartsNoFurtherReReview(): void
    {
        $this->recurredFromARepository();
        $this->judged($this->readFromARepositoryAt(self::HEAD_B, $this->repeated($this->keyedP1())));
        [$second, $third] = $this->fixture->escalations->messages;
        $this->fixture->escalate($second, $this->rejecting());

        $this->fixture->escalate($third, $this->rejecting());

        self::assertSame([], $this->fixture->reviewStarts->starts);
    }

    public function testARejectionTheJudgingReusedOnAnEarlierRoundOfTheHeadLeavesTheReReviewToALaterRejection(): void
    {
        $this->judged($this->readFromARepositoryAt(self::HEAD_A, $this->keyedP1(), $this->secondKeyedP1()));
        $this->judged($this->readFromARepositoryAt(self::HEAD_B, $this->repeated($this->keyedP1()), $this->repeated($this->secondKeyedP1(), 'F2')));
        $this->escalateQueued($this->rejecting());
        $this->judged($this->readFromARepositoryAt(self::HEAD_B, $this->repeated($this->keyedP1()), $this->repeated($this->secondKeyedP1(), 'F2')));
        $this->judged($this->readFromARepositoryAt(self::HEAD_B, $this->repeated($this->keyedP1()), $this->repeated($this->secondKeyedP1(), 'F2')));

        $this->fixture->escalate($this->fixture->escalations->messages[3], $this->rejecting());

        self::assertSame([[3, self::HEAD_B]], $this->startedRoundsAndHeads());
    }

    public function testARejectionTheEscalationHandlerReusedOnAnEarlierRoundOfTheHeadStartsNoFurtherReReview(): void
    {
        $this->judged($this->readFromARepositoryAt(self::HEAD_A, $this->keyedP1(), $this->secondKeyedP1()));
        $this->judged($this->readFromARepositoryAt(self::HEAD_B, $this->repeated($this->keyedP1()), $this->repeated($this->secondKeyedP1(), 'F2')));
        $this->judged($this->readFromARepositoryAt(self::HEAD_B, $this->repeated($this->keyedP1()), $this->repeated($this->secondKeyedP1(), 'F2')));
        $this->escalateQueued($this->rejecting());
        $this->fixture->escalate($this->fixture->escalations->messages[2], $this->rejecting());
        $this->judged($this->readFromARepositoryAt(self::HEAD_B, $this->repeated($this->keyedP1()), $this->repeated($this->secondKeyedP1(), 'F2')));

        $this->fixture->escalate($this->fixture->escalations->messages[4], $this->rejecting());

        self::assertSame([true], array_column($this->payloadsOf(LedgerEventKind::EscalationVerdictReused), 'settled_queued'));
        self::assertStringContainsString('"settled_queued":true', $this->ledgerEvents());
        self::assertSame([], $this->startedRoundsAndHeads());
    }

    public function testAfterARejectionTheReReviewHoldsTheFindingOpenAndItsReviewersAreShownTheReasons(): void
    {
        $this->recurredFromARepository();
        $this->escalateQueued($this->rejecting());

        $next = $this->fixture->startAtHead(self::CHANGE, self::HEAD_B);
        $vendor = new VerdictPerRole(['Look at part 1.' => new Verdict(Decision::Approve, [], [new ResolvedFinding('F1')], [])]);
        $this->fixture->deliver($this->messagesOf($next)[0], $vendor);

        self::assertEquals(['F1' => new EscalationVerdict(EscalationOutcome::Rejected, 'The retry in send() delivers it.')], $vendor->briefs['Look at part 1.']->escalations);
        self::assertSame(['F1'], array_map(static fn (Finding $finding): string => $finding->id, $vendor->briefs['Look at part 1.']->open));
    }

    public function testAfterAConfirmationTheNextRoundsReviewersAreShownIt(): void
    {
        $this->recurredFromARepository();
        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')));

        $next = $this->fixture->round($this->fixture->startAtHead(self::CHANGE, self::HEAD_C));

        self::assertEquals(['F1' => new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')], $this->fixture->escalationsOfChange()->ofOpenFindings($next));
    }

    public function testAVerdictOfOldCodeIsNotShownOnceTheFindingRecursUnderANewKey(): void
    {
        $this->recurredFromARepository();
        $this->escalateQueued($this->rejecting());
        (void) $this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::RecurringP1Found, json_encode(['round' => $this->fixture->escalations->messages[0]->round, 'finding' => 'F1', 'key' => str_repeat('0', 64), 'first_round' => $this->fixture->escalations->messages[0]->round], JSON_THROW_ON_ERROR)));

        $next = $this->fixture->round($this->fixture->startAtHead(self::CHANGE, self::HEAD_C));

        self::assertSame([], $this->fixture->escalationsOfChange()->ofOpenFindings($next));
    }

    public function testTheRecurrenceOfTheNewestRoundDecidesWhenAnOlderRoundsJudgingAppendsLater(): void
    {
        $first = $this->judged($this->readFromARepositoryAt(self::HEAD_A, $this->keyedP1()));
        $this->judged($this->readFromARepositoryAt(self::HEAD_B, $this->repeated($this->keyedP1())));
        $this->escalateQueued($this->rejecting());
        (void) $this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::RecurringP1Found, json_encode(['round' => $first, 'finding' => 'F1', 'key' => str_repeat('0', 64), 'first_round' => $first], JSON_THROW_ON_ERROR)));

        $next = $this->fixture->round($this->fixture->startAtHead(self::CHANGE, self::HEAD_C));

        self::assertEquals(['F1' => new EscalationVerdict(EscalationOutcome::Rejected, 'The retry in send() delivers it.')], $this->fixture->escalationsOfChange()->ofOpenFindings($next));
    }

    public function testTheTechnicalWriterIsShownNoEscalationOfAFindingOutsideItsBrief(): void
    {
        $this->recurredFromARepository();
        $this->escalateQueued($this->rejecting());
        $model = new ReviewerModel(Tier::Standard, Provider::Anthropic);
        $next = $this->fixture->startOnPanel(new Panel([
            new PanelReviewer(new ReviewerRole('correctness', 'Check the change.'), $model, 4),
            new PanelReviewer(new ReviewerRole(ReviewerRole::TECHNICAL_WRITER, 'Check the docs.'), $model, 4),
        ], QuorumPolicy::All), self::CHANGE);
        $vendor = new VerdictPerRole();

        foreach ($this->messagesOf($next->id()->toRfc4122()) as $message) {
            $this->fixture->deliver($message, $vendor);
        }

        self::assertEquals(['F1' => new EscalationVerdict(EscalationOutcome::Rejected, 'The retry in send() delivers it.')], $vendor->briefs['Check the change.']->escalations);
        self::assertSame([], $vendor->briefs['Check the docs.']->open);
        self::assertSame([], $vendor->briefs['Check the docs.']->escalations);
    }

    public function testARejectionOnAHeadWhoseVerdictsWereWithdrawnStartsNoRound(): void
    {
        $this->recurredFromARepository();
        $rounds = $this->fixture->transactions();
        $rounds->withLockedRound(Uuid::fromString($this->fixture->escalations->messages[0]->round), static fn (ReviewRound $round) => $round->markVerdictsStale());

        $this->escalateQueued($this->rejecting());

        self::assertSame([], $this->fixture->reviewStarts->starts);
    }

    public function testAWithdrawalThatCameDuringTheStartIsMarkedAgainForTheNewRound(): void
    {
        $this->recurredFromARepository();
        $round = $this->fixture->escalations->messages[0]->round;
        $this->fixture->reviewStarts->duringTheStart = fn () => $this->fixture->transactions()->withLockedRound(Uuid::fromString($round), static fn (ReviewRound $locked) => $locked->markVerdictsStale());

        $this->escalateQueued($this->rejecting());

        self::assertEquals([new MarkVerdictsStale($round)], $this->fixture->reviewStarts->withdrawals);
    }

    public function testARedeliveryAfterAWithdrawalMarksTheRoundAnEarlierDeliveryStarted(): void
    {
        $this->recurredFromARepository();
        $round = $this->fixture->escalations->messages[0]->round;
        $this->escalateQueued($this->rejecting());
        $this->fixture->transactions()->withLockedRound(Uuid::fromString($round), static fn (ReviewRound $locked) => $locked->markVerdictsStale());

        $this->escalateQueued($this->rejecting());

        self::assertCount(1, $this->fixture->reviewStarts->starts);
        self::assertEquals([new MarkVerdictsStale($round)], $this->fixture->reviewStarts->withdrawals);
    }

    public function testTheReReviewKeepsTheLabelsThatSteeredTheRejectedRoundsPanel(): void
    {
        $this->judged($this->readFromARepositoryAt(self::HEAD_A, $this->keyedP1()));
        $labelled = $this->fixture->startFromRepositoryAtHead(self::CHANGE, self::HEAD_B, new Labels('review:full'));
        $this->judged($this->delivered($labelled, new Verdict(Decision::Changes, [$this->repeated($this->keyedP1())], [], [])));

        $this->escalateQueued($this->rejecting());

        self::assertEquals(new Labels('review:full'), $this->fixture->reviewStarts->starts[0]->start->labels);
    }

    public function testTheReReviewKeepsTheTrustNoticeReasonOfTheRejectedRound(): void
    {
        $this->judged($this->readFromARepositoryAt(self::HEAD_A, $this->keyedP1()));
        $leftOut = $this->fixture->startWithPublishedTextLeftOutAtHead(self::CHANGE, self::HEAD_B);
        $this->judged($this->delivered($leftOut, new Verdict(Decision::Changes, [$this->repeated($this->keyedP1())], [], [])));

        $this->escalateQueued($this->rejecting());

        self::assertSame(RequestedRound::UNCONFIRMED_TRUST, $this->fixture->reviewStarts->starts[0]->start->round->publishedTextLeftOut);
    }

    public function testAResolvedFindingCarriesNoEscalationIntoTheNextRound(): void
    {
        $this->recurredFromARepository();
        $this->escalateQueued($this->rejecting());
        $this->judged($this->delivered($this->fixture->startAtHead(self::CHANGE, self::HEAD_B), new Verdict(Decision::Approve, [], [new ResolvedFinding('F1')], [])));

        $fourth = $this->fixture->round($this->fixture->startAtHead(self::CHANGE, self::HEAD_C));

        self::assertSame([], $this->fixture->escalationsOfChange()->ofOpenFindings($fourth));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function confirmedUnder(string $address): void
    {
        $this->recurredOnASecondHead();
        $this->escalateQueued(new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Confirmed, 'The bus drops it.')));
        $this->fixture->moveToOldSpelling(self::CHANGE, $address);
    }

    /**
     * @return array{EscalateRecurringP1, EscalateRecurringP1}
     */
    private function bothQueuedAfterAThirdHead(): array
    {
        $this->recurredOnASecondHead();
        $this->judged($this->completedAt(self::HEAD_B, $this->repeated($this->keyedP1())));
        [$second, $third] = $this->fixture->escalations->messages;

        return [$second, $third];
    }

    private function recurredOnASecondHead(): string
    {
        $this->judged($this->completedAt(self::HEAD_A, $this->keyedP1()));

        return $this->judged($this->completedAt(self::HEAD_B, $this->repeated($this->keyedP1())));
    }

    // B and C are judged while A's round still collects, so C's escalation is queued as a second head's; judging A later makes C the third head.
    /**
     * @return array{string, EscalateRecurringP1}
     */
    private function queuedBeforeTheFirstHeadIsJudged(): array
    {
        $a = $this->fixture->startFromRepositoryAtHead(self::CHANGE, self::HEAD_A);
        $this->judged($this->readFromARepositoryAt(self::HEAD_B, $this->keyedP1()));
        $this->judged($this->readFromARepositoryAt(self::HEAD_C, $this->repeated($this->keyedP1())));

        return [$a, $this->fixture->escalations->messages[0]];
    }

    // Without a repeat, because the first round's brief holds no finding its reviewers could name.
    private function judgedAfterAll(string $round): void
    {
        $this->judged($this->delivered($round, new Verdict(Decision::Changes, [$this->keyedP1()], [], [])));
    }

    private function escalateQueued(ScriptedEscalations $escalations): void
    {
        $this->fixture->escalate($this->fixture->escalations->messages[0], $escalations);
    }

    private function recurredFromARepository(): void
    {
        $this->judged($this->readFromARepositoryAt(self::HEAD_A, $this->keyedP1()));
        $this->judged($this->readFromARepositoryAt(self::HEAD_B, $this->repeated($this->keyedP1())));
    }

    private function readFromARepositoryAt(string $head, Finding ...$findings): string
    {
        return $this->readFromARepositoryOfAt(self::CHANGE, $head, ...$findings);
    }

    private function readFromARepositoryOfAt(string $change, string $head, Finding ...$findings): string
    {
        $round = $this->fixture->startFromRepositoryAtHead($change, $head);

        return $this->delivered($round, new Verdict(Decision::Changes, array_values($findings), [], []));
    }

    private function rejecting(): ScriptedEscalations
    {
        return new ScriptedEscalations(new EscalationVerdict(EscalationOutcome::Rejected, 'The retry in send() delivers it.'));
    }

    // Open only while a handler holds the round's and change's locks, because handlers run their locked work in its transaction.
    private function aTransactionIsOpen(): bool
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);

        return $entities->getConnection()->isTransactionActive();
    }

    private function throwing(Throwable $failure): ScriptedEscalations
    {
        return new ScriptedEscalations(null, static function () use ($failure): never {
            throw $failure;
        });
    }

    // A worker's steps without its wait, because the in-memory transport holds a delayed retry back until its delay has passed; each retry is received again at once, then the queued record of the failure.
    /**
     * @return list<int>
     */
    private function deliveredUntilParked(Envelope $queued, EscalationReviews $reviews): array
    {
        $this->withStrongTier($reviews);
        $delivery = $queued;
        $delays = [];

        while ($this->failedDelivery($delivery->with(new ReceivedStamp('async')))->willRetry()) {
            $delivery = array_last($this->asyncQueue()->getSent());
            self::assertInstanceOf(Envelope::class, $delivery);
            $delays[] = $delivery->last(DelayStamp::class)?->getDelay() ?? 0;
        }

        foreach ($this->asyncQueue()->getSent() as $sent) {
            if ($sent->getMessage() instanceof RecordFailedEscalation) {
                $this->commands()->dispatch($sent->with(new ReceivedStamp('async')));
            }
        }

        return $delays;
    }

    private function commands(): MessageBusInterface
    {
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    // The async queue emptied too, because the rounds the fixture started queued their judgings there.
    private function withStrongTier(EscalationReviews $reviews): void
    {
        $container = self::getContainer();
        $container->set(Vendor::class, new VerdictPerRole());
        $container->set(EscalationReviews::class, $reviews);
        $this->asyncQueue()->reset();
    }

    // With the received stamp, because only a received envelope is handled at once instead of being sent to the async transport again.
    private function received(StampInterface ...$stamps): Envelope
    {
        return $this->fixture->escalations->envelopes[0]->with(new ReceivedStamp('async'), ...$stamps);
    }

    // Through the application's bus, middleware and failure listeners, because they decide whether a worker retries or parks the message.
    private function failedDelivery(Envelope $received): WorkerMessageFailedEvent
    {
        try {
            $this->commands()->dispatch($received);
        } catch (HandlerFailedException $failed) {
            $event = new WorkerMessageFailedEvent($failed->getEnvelope(), 'async', $failed);
            self::getContainer()->get('event_dispatcher')->dispatch($event);

            return $event;
        }

        self::fail('The escalation did not fail.');
    }

    private function retryDelay(): ?int
    {
        return array_last($this->asyncQueue()->getSent())?->last(DelayStamp::class)?->getDelay();
    }

    private function asyncQueue(): InMemoryTransport
    {
        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $queue);

        return $queue;
    }

    private function completedWithDiffAt(string $head, string $diff, Finding ...$findings): string
    {
        return $this->delivered($this->fixture->startWithDiffAtHead(self::CHANGE, $head, $diff), new Verdict(Decision::Changes, array_values($findings), [], []));
    }

    private function delivered(string $round, Verdict $verdict): string
    {
        $vendor = new VerdictPerRole(['Look at part 1.' => $verdict]);

        foreach ($this->messagesOf($round) as $message) {
            $this->fixture->deliver($message, $vendor);
        }

        return $round;
    }

    // Only the reviewers of this round, so the rounds started before are not delivered again.
    /**
     * @return list<ReviewWithReviewer>
     */
    private function messagesOf(string $round): array
    {
        return array_values(array_filter($this->fixture->bus->messages, fn (ReviewWithReviewer $message): bool => $this->fixture->reviewer($message->reviewerId)->round()->id()->toRfc4122() === $round));
    }

    // Names a file of the fixture's checkout, so it gets a key; tied to a requirement, so the goalpost rule keeps it a P1 in later rounds.
    private function keyedP1(): Finding
    {
        return new Finding('A', Severity::P1, 'RecordingBus.php', 3, null, 'The bus loses a message.', FixableBy::Builder, false, 'Every message is delivered.', null);
    }

    private function completedAt(string $head, Finding ...$findings): string
    {
        return $this->completedWithDiffAt($head, self::DIFF, ...$findings);
    }

    // An empty answer, so the fallback puts every P1 on the act list whatever ids the round gave it.
    private function judged(string $round): string
    {
        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))(new DecideRound($round));

        return $round;
    }

    private function otherP1(): Finding
    {
        return new Finding('B', Severity::P1, 'VerdictPerRole.php', 5, null, 'The vendor forgets the model.', FixableBy::Builder, false, 'Every model is kept.', null);
    }

    // On a file the diff holds, so its escalation is reviewed, under another key than keyedP1().
    private function secondKeyedP1(): Finding
    {
        return new Finding('B', Severity::P1, 'RecordingBus.php', 3, null, 'The bus drops its stamps.', FixableBy::Builder, false, 'Every stamp is kept.', null);
    }

    private function repeated(Finding $finding, string $id = 'F1'): Finding
    {
        return new Finding($id, $finding->severity, $finding->file, $finding->line, null, $finding->text, FixableBy::Builder, true, $finding->requirement, null);
    }

    /**
     * @return list<array{int|null, string}>
     */
    private function startedRoundsAndHeads(): array
    {
        return array_map(static fn (StartReviewAtHead $start): array => [$start->start->round->number, $start->head->hash], $this->fixture->reviewStarts->starts);
    }

    // The user messages only, because they hold what the escalation is shown; the system message is fixed text.
    private function textOf(MessageBag $messages): string
    {
        $users = array_filter($messages->getMessages(), static fn (object $message): bool => $message instanceof UserMessage);

        return implode("\n", array_map(static fn (UserMessage $message): string => (string) $message->asText(), $users));
    }

    private function keyOf(string $finding): string
    {
        $keys = $this->payloadsOf(LedgerEventKind::JudgeDone)[0]['p1_keys'] ?? null;
        self::assertIsArray($keys);
        $key = $keys[$finding] ?? null;
        self::assertIsString($key);

        return $key;
    }

    // A real worker on a Doctrine queue in SQLite, because the evidence must come from the application's own handler as messenger:consume runs it; only the strong tier is scripted, since no test may reach a provider.
    /**
     * @param list<EscalateRecurringP1> $messages
     */
    private function workerAnswers(array $messages, EscalationVerdict ...$verdicts): void
    {
        $container = self::getContainer();
        $container->set(Vendor::class, new VerdictPerRole());
        $container->set(EscalationReviews::class, new VerdictsInTurn(array_values($verdicts)));
        $queue = new DoctrineTransport(new Connection(['queue_name' => 'escalations'], $container->get('doctrine.dbal.default_connection')), new PhpSerializer());
        foreach ($messages as $message) {
            $queue->send(new Envelope($message));
        }

        new Worker(['async' => $queue], $container->get('command.bus'), $container->get(EventDispatcherInterface::class), $container->get(LoggerInterface::class))->run(['sleep' => 0, 'stop_when_empty' => true]);

        self::assertSame(0, $queue->getMessageCount());
    }

    // Through the application's failure listeners, because they decide what a parked message keeps once a worker has used up its retries.
    private function parkedAfterTheLastRetry(EscalateRecurringP1 $message, EscalationCallFailed $failure): Envelope
    {
        $failed = self::getContainer()->get('messenger.transport.failed');
        self::assertInstanceOf(InMemoryTransport::class, $failed);
        $failed->reset();
        $envelope = new Envelope($message, [new RedeliveryStamp(2)]);

        self::getContainer()->get('event_dispatcher')->dispatch(new WorkerMessageFailedEvent($envelope, 'async', new HandlerFailedException($envelope, [EscalateRecurringP1Handler::class => $failure])));

        $parked = $failed->getSent();
        self::assertCount(1, $parked);

        return $parked[0];
    }

    private function ledgerEvents(): string
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $tester = new CommandTester(new Application($kernel)->find('intakt:ledger:events'));
        $tester->execute([]);

        return $tester->getDisplay();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function payloadsOf(LedgerEventKind $kind): array
    {
        return array_values(array_map(static function (RecordedEvent $event): array {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($event->event->payload, true, 8, JSON_THROW_ON_ERROR);

            return $payload;
        }, iterator_to_array($this->fixture->ledger()->readOfKind($kind))));
    }

    private function keptOf(string $finding): ?KeptVerdict
    {
        return $this->fixture->keptVerdicts()->ofKey($this->keyOf($finding));
    }
}
