<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\DecideRound;

use Intakt\Core\Review\UseCase\DecideRound\DecidedRounds;
use Intakt\Core\Review\UseCase\DecideRound\RecordFailedVerdictStep;
use Intakt\Core\Review\UseCase\DecideRound\RecordFailedVerdictStepHandler;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\MessageBus;

// The real judging and the real record of a failed judging over the watcher's own started round, because the slot must be free exactly when the end a round records commits.
#[CoversClass(DecidedRounds::class)]
#[CoversClass(RecordFailedVerdictStepHandler::class)]
#[UsesClass(RecordFailedVerdictStep::class)]
#[UsesClass(ReviewSlots::class)]
#[UsesClass(StartedRound::class)]
final class RoundEndFreesReviewSlotTest extends KernelTestCase
{
    private RoundFixture $fixture;

    private VerdictPerRole $vendor;

    public function testARoundStartedByTheWatcherHoldsItsReviewSlotUntilItsVerdictIsRecorded(): void
    {
        $roundId = $this->completedRoundStartedByTheWatcher();
        $whileCollecting = $this->fixture->reviewSlots()->free();

        foreach ($this->fixture->judgings() as $judging) {
            $this->fixture->judge($this->vendor)($judging);
        }

        self::assertSame([0, 1], [$whileCollecting, $this->fixture->reviewSlots()->free()], $roundId);
    }

    public function testAJudgingThatFailsForGoodFreesTheReviewSlotOfItsRound(): void
    {
        $roundId = $this->completedRoundStartedByTheWatcher();

        // A bus without handlers, because only the record's transaction matters here and not the publication it queues.
        $this->fixture->failedJudgingRecorder(new MessageBus(), new NullLogger())(new RecordFailedVerdictStep($roundId));

        self::assertSame(1, $this->fixture->reviewSlots()->free());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->vendor = new VerdictPerRole([]);
    }

    private function completedRoundStartedByTheWatcher(): string
    {
        $roundId = $this->fixture->startOn($this->fixture->bus, 2);
        foreach ($this->fixture->bus->messages as $message) {
            $this->fixture->deliver($message, $this->vendor);
        }
        $this->fixture->entities->persist(new StartedRound('alpha', RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'), $roundId));
        $this->fixture->entities->flush();
        $this->fixture->entities->clear();

        return $roundId;
    }
}
