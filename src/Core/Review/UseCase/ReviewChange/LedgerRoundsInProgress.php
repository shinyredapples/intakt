<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ReviewChange;

use Intakt\Core\Review\Contract\RoundEnding;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\ReviewStarted;
use Intakt\Core\Review\Contract\RoundEndings;
use Intakt\Core\Review\Contract\RoundsInProgress;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

// From the ledger, by the rules the review page ends a round with, so a round a dead worker left behind stops counting at its upper wait, as it does on the page.
#[AsAlias(RoundsInProgress::class)]
final readonly class LedgerRoundsInProgress implements RoundsInProgress
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private RoundEndings $endings,
    ) {
    }

    #[Override]
    public function count(): int
    {
        $judged = $this->judgedRounds();
        $lookup = $this->endings->lookup();
        $running = 0;

        foreach ($this->ledger->readOfKind(LedgerEventKind::ReviewStarted) as $recorded) {
            $started = $this->payloads->of($recorded, ReviewStarted::class);

            if (null !== $started && !isset($judged[$started->round]) && !$lookup->ofUnjudged($started->round, $started->reviewers, $recorded->recordedAt) instanceof RoundEnding) {
                ++$running;
            }
        }

        return $running;
    }

    /**
     * @return array<string, true>
     */
    private function judgedRounds(): array
    {
        $judged = [];

        foreach ($this->ledger->readOfKind(LedgerEventKind::JudgeDone) as $recorded) {
            $done = $this->payloads->of($recorded, VerdictStepDone::class);

            if (null !== $done) {
                $judged[$done->round] = true;
            }
        }

        return $judged;
    }
}
