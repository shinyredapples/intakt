<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\EscalateRecurringP1;

use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\EscalationOutcome;
use Intakt\Core\Review\Contract\EscalationVerdict;
use Intakt\Core\Review\Contract\EscalationVerdictKept;
use Intakt\Core\Review\Contract\EscalationVerdictReused;
use Intakt\Core\Review\Contract\RecurringP1Found;
use Intakt\Core\Review\Contract\RecurringP1HandedOver;
use Intakt\Core\Review\Domain\KeptVerdict;
use Intakt\Core\Review\Infrastructure\KeptVerdicts;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalateRecurringP1;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalateRecurringP1Handler;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationRequests;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationsOfChange;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\HolderReReviews;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\RecordFailedEscalation;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\RecordFailedEscalationHandler;
use Intakt\Core\Review\UseCase\JudgeRound\RecordRecurringP1s;
use Intakt\Plugin\Vendor\Contract\EscalationReviews;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

// Heads B and C are judged while the round on head A still collects, so C's escalation review is queued as a second head's and A's later judging makes C the third head: the queued message is handled after the hand-over.
#[Group('persistence')]
#[CoversClass(EscalateRecurringP1Handler::class)]
#[CoversClass(EscalationsOfChange::class)]
#[CoversClass(RecordFailedEscalationHandler::class)]
#[UsesClass(EscalateRecurringP1::class)]
#[UsesClass(RecordFailedEscalation::class)]
#[UsesClass(EscalationRequests::class)]
#[UsesClass(HolderReReviews::class)]
#[UsesClass(RecordRecurringP1s::class)]
#[UsesClass(RecurringP1Found::class)]
#[UsesClass(RecurringP1HandedOver::class)]
#[UsesClass(EscalationVerdictReused::class)]
#[UsesClass(KeptVerdicts::class)]
#[UsesClass(KeptVerdict::class)]
final class EscalationAfterHandOverTest extends KernelTestCase
{
    private const string CHANGE = 'handed-over-change';
    private const string KEY = 'k';
    private const string OTHER_KEY = 'other';
    private const array OUTCOMES = [LedgerEventKind::EscalationReviewed, LedgerEventKind::EscalationVerdictReused, LedgerEventKind::EscalationFailed];

    private RoundFixture $fixture;

    public function testTheRoundHandedOverAfterItsEscalationWasQueuedIsTheThirdHeads(): void
    {
        [, $c, $queued] = $this->queuedThenHandedOver();

        self::assertSame($c, $queued->round);
        self::assertSame([$c], array_column($this->handOvers(), 'round'));
    }

    public function testAQueuedEscalationOfAHandedOverRoundReusesNoKeptVerdict(): void
    {
        [$b, , $queued] = $this->queuedThenHandedOver();
        $this->fixture->keptVerdicts()->keep(self::KEY, new EscalationVerdict(EscalationOutcome::Confirmed, 'Seeded.'), $b);

        $this->fixture->escalate($queued, self::createStub(EscalationReviews::class));

        self::assertSame([], $this->recordedOutcomes());
    }

    public function testAQueuedEscalationOfAHandedOverRoundAsksNoModelAndRecordsNoOutcome(): void
    {
        [, , $queued] = $this->queuedThenHandedOver();
        $reviews = $this->createMock(EscalationReviews::class);
        $reviews->expects(self::never())->method(self::anything());

        $this->fixture->escalate($queued, $reviews);

        self::assertSame([], $this->recordedOutcomes());
    }

    public function testAQueuedEscalationOfAHandedOverRoundStartsNoReReviewOnARejectionKeptForItsKey(): void
    {
        [$b, , $queued] = $this->queuedThenHandedOver();
        $this->fixture->keptVerdicts()->keep(self::KEY, new EscalationVerdict(EscalationOutcome::Rejected, 'Seeded.'), $b);

        $this->fixture->escalate($queued, self::createStub(EscalationReviews::class));

        self::assertSame([], $this->fixture->reviewStarts->starts);
    }

    public function testAQueuedEscalationOfASecondHeadThatIsNotHandedOverStillReusesTheKeptVerdict(): void
    {
        $b = $this->judgedAt('a');
        $c = $this->judgedAt('b');
        $queued = $this->fixture->escalations->messages[0];
        $this->fixture->keptVerdicts()->keep(self::KEY, new EscalationVerdict(EscalationOutcome::Confirmed, 'Seeded.'), $b);

        $this->fixture->escalate($queued, self::createStub(EscalationReviews::class));

        self::assertSame($c, $queued->round);
        self::assertContains(LedgerEventKind::EscalationVerdictReused, $this->fixture->ledgerKinds());
    }

    public function testARedeliveredRejectionOfAnotherKeyOnAHeadHandedOverForTheFirstKeyStartsNoReReview(): void
    {
        [, $c, $other] = $this->otherKeyQueuedThenHeadHandedOver();
        $kept = new EscalationVerdictKept($c, $other->finding, $other->key, EscalationOutcome::Rejected, 'Scripted rejection.');
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::EscalationReviewed, json_encode($kept, JSON_THROW_ON_ERROR)))->succeeded());

        $this->fixture->escalate($other, self::createStub(EscalationReviews::class));

        self::assertSame([], $this->fixture->reviewStarts->starts);
    }

    public function testAFirstDeliveryOfAnotherKeyOnAHeadHandedOverForTheFirstKeyRecordsNoOutcomeAndReusesNoVerdict(): void
    {
        [$b, , $other] = $this->otherKeyQueuedThenHeadHandedOver();
        $this->fixture->keptVerdicts()->keep(self::OTHER_KEY, new EscalationVerdict(EscalationOutcome::Confirmed, 'Seeded.'), $b);
        $reviews = $this->createMock(EscalationReviews::class);
        $reviews->expects(self::never())->method(self::anything());

        $this->fixture->escalate($other, $reviews);

        self::assertSame([], $this->recordedOutcomes());
    }

    public function testAParkedEscalationOfAnotherKeyOnAHeadHandedOverForTheFirstKeyRecordsNoFailure(): void
    {
        [, , $other] = $this->otherKeyQueuedThenHeadHandedOver();
        $commands = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $commands);

        $commands->dispatch(new Envelope(new RecordFailedEscalation($other->round, $other->finding, $other->key), [new ReceivedStamp('async')]));

        self::assertSame([], $this->recordedOutcomes());
    }

    public function testAQueuedEscalationOfARoundLeftUnderAnOldSpellingRecordsNothingOnceItsHeadIsHandedOverUnderTheCanonicalOne(): void
    {
        $change = 'https://github.com/example/example/pull/1';
        $this->judgedOf($change, 'a');
        $old = $this->judgedOf($change, 'b');
        $queued = $this->fixture->escalations->messages[0];
        self::assertInstanceOf(EscalateRecurringP1::class, $queued);
        self::assertSame($old, $queued->round);
        $this->fixture->moveToOldSpelling($change, 'https://github.com/Example/Example/pull/1');
        $this->judgedOf($change, 'c', ['F1' => self::OTHER_KEY]);
        $this->judgedOf($change, 'd', ['F1' => self::OTHER_KEY]);
        $canonical = $this->judgedOf($change, 'b', ['F1' => self::OTHER_KEY]);
        self::assertSame([$canonical], array_column($this->handOvers(), 'round'));

        $this->fixture->escalate($queued, self::createStub(EscalationReviews::class));

        self::assertSame([], $this->recordedOutcomes());
    }

    public function testADeliveryOfAHandedOverRoundEndsWithoutARetryWhileAnotherWorkerHoldsItsKey(): void
    {
        [, , $queued] = $this->queuedThenHandedOver();
        $locks = new LockFactory(new InMemoryStore());
        // Kept in a variable, because a lock that goes out of scope releases itself.
        $held = $locks->createLock(EscalateRecurringP1Handler::lockNameOf($queued->key));
        self::assertTrue($held->acquire());

        $this->fixture->escalate($queued, self::createStub(EscalationReviews::class), $locks);

        self::assertSame([], $this->recordedOutcomes());
    }

    public function testAFailureRecordOfAHandedOverRoundEndsWithoutARetryWhileAnotherWorkerHoldsItsKey(): void
    {
        [, , $queued] = $this->queuedThenHandedOver();
        $locks = self::getContainer()->get(LockFactory::class);
        self::assertInstanceOf(LockFactory::class, $locks);
        $held = $locks->createLock(EscalateRecurringP1Handler::lockNameOf($queued->key));
        self::assertTrue($held->acquire());
        $commands = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $commands);

        try {
            $commands->dispatch(new Envelope(new RecordFailedEscalation($queued->round, $queued->finding, $queued->key), [new ReceivedStamp('async')]));
        } finally {
            $held->release();
        }

        self::assertSame([], $this->recordedOutcomes());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    /**
     * @return array{string, string, EscalateRecurringP1}
     */
    private function queuedThenHandedOver(): array
    {
        $a = $this->fixture->startFromRepositoryAtHead(self::CHANGE, str_repeat('a', 40));
        $b = $this->judgedAt('b');
        $c = $this->judgedAt('c');
        $this->judged($a);
        $queued = $this->fixture->escalations->messages[0];
        self::assertInstanceOf(EscalateRecurringP1::class, $queued);

        return [$b, $c, $queued];
    }

    // Heads B and C flag both keys and A only the first, judged B, C, A, because then C is handed over for the first key while the second key's escalation of C is already queued.
    /**
     * @return array{string, string, EscalateRecurringP1}
     */
    private function otherKeyQueuedThenHeadHandedOver(): array
    {
        $both = ['F1' => self::KEY, 'F2' => self::OTHER_KEY];
        $a = $this->fixture->startFromRepositoryAtHead(self::CHANGE, str_repeat('a', 40));
        $b = $this->judged($this->fixture->startFromRepositoryAtHead(self::CHANGE, str_repeat('b', 40)), $both);
        $c = $this->judged($this->fixture->startFromRepositoryAtHead(self::CHANGE, str_repeat('c', 40)), $both);
        $this->judged($a);
        $other = array_find($this->fixture->escalations->messages, static fn (EscalateRecurringP1 $message): bool => self::OTHER_KEY === $message->key);
        self::assertInstanceOf(EscalateRecurringP1::class, $other);
        self::assertSame($c, $other->round);
        self::assertSame([[$c, self::KEY]], array_map(static fn (array $handOver): array => [$handOver['round'], $handOver['key']], $this->handOvers()));

        return [$b, $c, $other];
    }

    private function judgedAt(string $head): string
    {
        return $this->judgedOf(self::CHANGE, $head);
    }

    /**
     * @param array<string, string> $keys
     */
    private function judgedOf(string $change, string $head, array $keys = ['F1' => self::KEY]): string
    {
        return $this->judged($this->fixture->startFromRepositoryAtHead($change, str_repeat($head, 40)), $keys);
    }

    /**
     * @param array<string, string> $keys
     */
    private function judged(string $round, array $keys = ['F1' => self::KEY]): string
    {
        $payload = ['round' => $round, 'act' => array_keys($keys), 'follow_ups' => [], 'findings' => [], 'p1_keys' => $keys];
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::JudgeDone, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
        $this->fixture->recordRecurringP1s($this->fixture->ledger())->of($this->fixture->round($round));

        return $round;
    }

    /**
     * @return list<LedgerEventKind>
     */
    private function recordedOutcomes(): array
    {
        return array_values(array_filter($this->fixture->ledgerKinds(), static fn (LedgerEventKind $kind): bool => in_array($kind, self::OUTCOMES, true)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function handOvers(): array
    {
        $payloads = [];

        foreach ($this->fixture->ledger()->readOfKind(LedgerEventKind::RecurringP1HandedOver) as $recorded) {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
            $payloads[] = $payload;
        }

        return $payloads;
    }
}
