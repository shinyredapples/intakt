<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\JudgeRound;

use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\EscalationOutcome;
use Intakt\Core\Review\Contract\EscalationVerdict;
use Intakt\Core\Review\UseCase\JudgeRound\RecordRecurringP1s;
use Intakt\Core\Review\UseCase\JudgeRound\RecurringP1HandOvers;
use Intakt\Core\Review\UseCase\JudgeRound\RecurringP1s;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

// The reviewer's probe as it was written: rounds on heads A, B and C are all started before any is judged, so the judging order (B, C, A) differs from the round order.
#[Group('persistence')]
#[CoversClass(RecordRecurringP1s::class)]
#[CoversClass(RecurringP1s::class)]
#[CoversClass(RecurringP1HandOvers::class)]
final class JudgingAfterHeadHandOverTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testJudgingANewRoundThatFlagsOnlyAnotherKeyOnTheHandedOverHeadReusesNoKeptVerdict(): void
    {
        $b = $this->handedOverOnC();
        $this->fixture->keptVerdicts()->keep('second', new EscalationVerdict(EscalationOutcome::Confirmed, 'Seeded.'), $b);
        $queued = count($this->fixture->escalations->messages);

        $this->judged($this->startedAt('c'), ['F2' => 'second']);

        self::assertNotContains(LedgerEventKind::EscalationVerdictReused, $this->fixture->ledgerKinds());
        self::assertCount($queued, $this->fixture->escalations->messages);
    }

    public function testJudgingANewRoundThatFlagsOnlyAnotherKeyOnTheHandedOverHeadQueuesNoEscalation(): void
    {
        $this->handedOverOnC();
        $queued = count($this->fixture->escalations->messages);

        $this->judged($this->startedAt('c'), ['F2' => 'second']);

        self::assertCount($queued, $this->fixture->escalations->messages);
        self::assertNotContains(LedgerEventKind::EscalationVerdictReused, $this->fixture->ledgerKinds());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = new RoundFixture(self::getContainer());
    }

    // Returns head B's round, the one that also flagged the second key.
    private function handedOverOnC(): string
    {
        $a = $this->startedAt('a');
        $b = $this->startedAt('b');
        $c = $this->startedAt('c');
        $this->judged($b, ['F1' => 'first', 'F2' => 'second']);
        $this->judged($c, ['F1' => 'first']);
        $this->judged($a, ['F1' => 'first']);
        self::assertContains(LedgerEventKind::RecurringP1HandedOver, $this->fixture->ledgerKinds());

        return $b;
    }

    private function startedAt(string $head): string
    {
        return $this->fixture->startFromRepositoryAtHead('change', str_repeat($head, 40));
    }

    /**
     * @param array<string, string> $keys
     */
    private function judged(string $round, array $keys): void
    {
        $ledger = $this->fixture->ledger();
        $payload = ['round' => $round, 'act' => array_keys($keys), 'follow_ups' => [], 'findings' => [], 'p1_keys' => $keys];
        self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::JudgeDone, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
        $this->fixture->recordRecurringP1s($ledger)->of($this->fixture->round($round));
    }
}
