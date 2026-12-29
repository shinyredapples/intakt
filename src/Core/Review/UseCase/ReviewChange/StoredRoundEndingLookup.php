<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ReviewChange;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\RoundEnding;
use Intakt\Core\Review\Contract\RoundEndingLookup;
use Intakt\Core\Review\Contract\RoundEnds;
use Intakt\Core\Review\UseCase\DecideRound\FailedVerdictSteps;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerPanels;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Not readonly, because it keeps the transport's listing and the replaced heads once a round needed them; never a service, because StoredRoundEndings builds one for each ledger read.
#[Exclude]
final class StoredRoundEndingLookup implements RoundEndingLookup
{
    /** @var array<string, true>|null */
    private ?array $parked = null;

    /** @var array<string, true>|null */
    private ?array $endedWithReplacedHead = null;

    /**
     * @param array<string, DateTimeImmutable> $failedAt
     */
    public function __construct(
        private readonly array $failedAt,
        private readonly FailedVerdictSteps $failedJudgings,
        private readonly ReviewerPanels $panels,
        private readonly ClockInterface $clock,
        private readonly UpperWait $upperWait,
        private readonly RoundEndReasons $reasons,
    ) {
    }

    public function ofUnjudged(string $roundId, int $reviewers, DateTimeImmutable $startedAt): ?RoundEnding
    {
        $failedAt = $this->failedAt[$roundId] ?? null;

        if ($failedAt instanceof DateTimeImmutable || $this->isParked($roundId)) {
            return new RoundEnding(RoundEnds::JudgingFailed, $this->reasons->judgingFailed(), $failedAt);
        }

        // Before the upper wait, because the push is still why the round never ended once that wait has run out too.
        if ($this->hasEndedWithReplacedHead($roundId)) {
            return new RoundEnding(RoundEnds::HeadReplaced, $this->reasons->headReplaced());
        }

        $seconds = $this->upperWait->secondsForReviewers($reviewers);
        $deadline = $startedAt->modify('+'.$seconds.' seconds');

        if ($this->clock->now() < $deadline) {
            return null;
        }

        return new RoundEnding(RoundEnds::NoOutcomeInTime, $this->reasons->noOutcomeInTime($seconds), $deadline);
    }

    // Listed on the first round the ledger records no failure of, so a read whose failures the ledger holds never lists the transport, and a read of many rounds lists it once.
    private function isParked(string $roundId): bool
    {
        $this->parked ??= $this->failedJudgings->parked();

        return isset($this->parked[$roundId]);
    }

    // Read for all rounds at once, because a page of many unjudged rounds would otherwise ask the database once for each.
    private function hasEndedWithReplacedHead(string $roundId): bool
    {
        $this->endedWithReplacedHead ??= $this->panels->roundsEndedWithReplacedHead();

        return isset($this->endedWithReplacedHead[$roundId]);
    }
}
