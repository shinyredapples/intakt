<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowStatus;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\GreenHeadWait;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Review\Contract\ReviewRetries;
use Intakt\Core\Watcher\Contract\GreenHead;
use Intakt\Core\Watcher\Contract\GreenHeads;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\CommitId;

// A head counts once it has been green for the whole wait and no verdict of that exact commit is published, so a verdict of an older commit of the pull request leaves it listed.
final readonly class OverdueGreenHeads
{
    private const string AFTER = '-20 minutes';

    public function __construct(
        private GreenHeads $green,
        private PublishedReviews $published,
        private ReviewRetries $verdicts,
    ) {
    }

    /**
     * @return array<string, list<array{change: string, head: string, green_since: string, reason: string}>>
     */
    public function in(DateTimeImmutable $now, Board $board): array
    {
        $rounds = $this->roundsOf($board);
        $overdue = [];

        foreach ($this->green->since($now->modify(self::AFTER)) as $head) {
            if ($this->awaitsPublication($head)) {
                $overdue[$head->project][] = [
                    'change' => $head->change,
                    'head' => $head->head,
                    'green_since' => $head->greenSince->format(DATE_ATOM),
                    'reason' => null === $head->roundId ? GreenHeadWait::WaitingToStart->value : GreenHeadWait::of($rounds[$head->roundId] ?? null)->value,
                ];
            }
        }

        return $overdue;
    }

    /**
     * @return array<string, ReviewedRound>
     */
    private function roundsOf(Board $board): array
    {
        $rounds = [];

        foreach (BoardColumn::cases() as $column) {
            foreach ($board->cardsIn($column) as $card) {
                $rounds += $this->byId($card);
            }
        }

        return $rounds;
    }

    /**
     * @return array<string, ReviewedRound>
     */
    private function byId(Review $card): array
    {
        $byId = [];

        foreach ($card->rounds as $round) {
            $byId[$round->round] = $round;
        }

        return $byId;
    }

    // Only where Intakt publishes, because a live project's own heads are judged and never published, so they would stay listed for good.
    private function awaitsPublication(GreenHead $head): bool
    {
        return $this->published->arePublishedFor($head->project, $head->change)
            && !$this->verdicts->verdictAt($head->project, $head->change, new CommitId($head->head))->published;
    }
}
