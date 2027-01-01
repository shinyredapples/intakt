<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\FailingHead;
use Intakt\Core\Dashboard\Domain\GreenHeadWait;
use Intakt\Core\Dashboard\Domain\OverdueHead;
use Intakt\Core\Dashboard\Domain\ProjectCard;
use Intakt\Core\Dashboard\Domain\ProjectOrder;
use Intakt\Core\Dashboard\Domain\ProjectOutcome;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\ReviewOutcome;
use Intakt\Core\Dashboard\Domain\TierLine;
use Intakt\Core\Dashboard\Domain\WorkingCard;
use Intakt\Core\Dashboard\UseCase\ShowStatus\OverdueGreenHeads;
use Intakt\Core\Lanes\Contract\OpenPullRequestCounts;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Merge\Contract\LandingBoards;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenFigures;
use Symfony\Component\Clock\ClockInterface;

// Every figure comes from one moment of the ledger, so one head never counts as both running and failing and a cost never holds a call its tokens lack; never from the whole ledger, because a watcher pass and a reviewer's start publish the cards while the ledger keeps growing (#5270): the cards are placed from the rows that place them, the watcher's lines are read by kind, only the cards shown read their reviewers, and the usage rows are counted page by page. How an unjudged round ended and the tiers are read apart. A configured project the ledger never named still gets its card.
final readonly class ProjectCards
{
    private const int RECENT = 3;

    public function __construct(
        private Ledger $ledger,
        private LedgerReviewPages $reviewPages,
        private LedgerFailingHeads $failingHeads,
        private BoardLedgerRead $moment,
        private RoundSpending $spending,
        private TierResolver $tiers,
        private Redactor $redactor,
        private ConfiguredProjects $configured,
        private RoundPayloads $payloads,
        private OpenPullRequestCounts $openPullRequests,
        private LandingBoards $landing,
        private OverdueGreenHeads $overdueGreenHeads,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<ProjectCard>
     */
    public function now(): array
    {
        return $this->moment->atOneMoment($this->read(...));
    }

    public function of(string $name): ?ProjectCard
    {
        return array_find($this->now(), static fn (ProjectCard $card): bool => $card->name === $name);
    }

    /**
     * @return list<ProjectCard>
     */
    private function read(): array
    {
        $placing = $this->ledger->readOfKinds(...BoardCardRows::PLACING, ...WatcherLines::ALL);
        $cards = $this->reviewPages->cardReadAt(new BoardLedgerMoment($placing, []));
        $ordered = $this->checkedLastFirst($this->reviewsOf($cards->board()), $placing);
        $reviews = $this->spentOn($this->withReviewersOfTheShown($cards, $ordered));
        $failing = $this->failingHeads->in($placing);
        $overdue = $this->overdueIn($cards->board());

        return array_map(fn (string $name): ProjectCard => $this->cardOf(
            $name,
            array_filter($reviews, static fn (Review $review): bool => $review->project === $name),
            array_values(array_filter($failing, static fn (FailingHead $head): bool => $head->project === $name)),
        )->withOverdue($overdue[$name] ?? []), $this->namesOf($reviews));
    }

    /**
     * @return list<Review>
     */
    private function reviewsOf(Board $board): array
    {
        return array_merge(...array_map($board->cardsIn(...), BoardColumn::cases()));
    }

    // Equal judging times keep the ledger's order of judgments this way, because the sort of the last decided changes keeps the order it is given on a tie and the judgment recorded last must never be the one cut off; keyed by the place on the board, because the working cards are listed in the board's order and a sort by start time would keep this order on a tie instead.
    /**
     * @param list<Review> $reviews
     *
     * @return array<int, Review>
     */
    private function checkedLastFirst(array $reviews, RecordedEvents $events): array
    {
        $order = [];
        $place = 0;

        foreach ($events as $recorded) {
            $verdict = LedgerEventKind::JudgeDone === $recorded->event->kind ? $this->payloads->verdictStepOf($recorded) : null;

            if ($verdict instanceof VerdictStepDone) {
                $order[$verdict->round] ??= $place;
            }

            ++$place;
        }

        uasort($reviews, static fn (Review $one, Review $other): int => ($order[$other->lastCheckedRound()->round ?? ''] ?? -1) <=> ($order[$one->lastCheckedRound()->round ?? ''] ?? -1));

        return $reviews;
    }

    // Only the reviews a card names, those in progress and each project's latest outcomes, read their reviewers and the panel's decision, each kept in its place, because the counts need none of them and every other review's reviewer rows would grow with the ledger.
    /**
     * @param array<int, Review> $reviews
     *
     * @return array<int, Review>
     */
    private function withReviewersOfTheShown(BoardCardRead $cards, array $reviews): array
    {
        $shown = array_filter($reviews, static fn (Review $review): bool => $review->activeRound() instanceof ReviewedRound);

        foreach (array_unique(array_map(static fn (Review $review): string => $review->project, $reviews)) as $project) {
            $shown += $this->newestChecked(array_filter($reviews, static fn (Review $review): bool => $review->project === $project));
        }

        if ([] === $shown) {
            return $reviews;
        }

        return array_replace($reviews, array_combine(array_keys($shown), $cards->withReviewers(array_values($shown))));
    }

    // Ordered by the time each was judged, because the board orders its cards so; a tie keeps the given order and the keys stay, because the caller puts each review back in its place.
    /**
     * @param array<int, Review> $reviews
     *
     * @return array<int, Review>
     */
    private function newestChecked(array $reviews): array
    {
        $checked = array_filter($reviews, static fn (Review $review): bool => $review->lastCheckedRound() instanceof ReviewedRound);
        uasort($checked, static fn (Review $one, Review $other): int => self::checkedOrStarted($other) <=> self::checkedOrStarted($one));

        return array_slice($checked, 0, self::RECENT, true);
    }

    private static function checkedOrStarted(Review $review): ?DateTimeImmutable
    {
        $round = $review->lastCheckedRound();

        return $round instanceof ReviewedRound ? $round->checkedAt ?? $round->startedAt : null;
    }

    // Every round with the tokens and cost of its calls, counted page by page, because the card sums them over every review of its project.
    /**
     * @param array<int, Review> $reviews
     *
     * @return array<int, Review>
     */
    private function spentOn(array $reviews): array
    {
        $spent = $this->spending->of($this->roundsOf($reviews));

        return array_map(static fn (Review $review): Review => $review->withRounds(array_map(
            static fn (ReviewedRound $round): ReviewedRound => $round->withTokens($spent[$round->round][0] ?? TokenFigures::none())->withCost($spent[$round->round][1] ?? Cost::none()),
            $review->rounds,
        )), $reviews);
    }

    /**
     * @param array<int, Review> $reviews
     *
     * @return list<string>
     */
    private function roundsOf(array $reviews): array
    {
        $rounds = [];

        foreach ($reviews as $review) {
            foreach ($review->rounds as $round) {
                $rounds[$round->round] = true;
            }
        }

        return array_map(strval(...), array_keys($rounds));
    }

    // The status command's rule and reasons, because a head listed there and missing on its card would leave the owner to guess which one is right.
    /**
     * @return array<string, list<OverdueHead>>
     */
    private function overdueIn(Board $board): array
    {
        return array_map(
            static fn (array $heads): array => array_map(static fn (array $head): OverdueHead => new OverdueHead($head['change'], $head['head'], GreenHeadWait::from($head['reason'])), $heads),
            $this->overdueGreenHeads->in($this->clock->now(), $board),
        );
    }

    /**
     * @param array<int, Review> $reviews
     * @param list<FailingHead>  $failing
     */
    private function cardOf(string $name, array $reviews, array $failing): ProjectCard
    {
        // A handed-over head waits on the Maintainer, not on the owner, and is no longer retried, so it neither fails the card nor counts in its amber link.
        $retrying = array_values(array_filter($failing, static fn (FailingHead $head): bool => !$head->handedOver));
        $running = array_filter($reviews, static fn (Review $review): bool => $review->activeRound() instanceof ReviewedRound);

        return new ProjectCard(
            $name,
            count($running),
            // By the judge's call and not the column, because a review whose changes wait on the builder sits in In review and was judged all the same.
            count(array_filter($reviews, static fn (Review $review): bool => $review->latest()->isChecked())),
            count($retrying),
            count(array_filter($reviews, static fn (Review $review): bool => BoardColumn::WaitingOnYou === $review->column())),
            [] === $retrying ? null : $this->redactor->redact(array_first($retrying)->fault->cause),
            array_reduce($reviews, static fn (TokenFigures $sum, Review $review): TokenFigures => $sum->plus($review->tokens()), TokenFigures::none()),
            array_reduce($reviews, static fn (Cost $sum, Review $review): Cost => $sum->plus($review->cost()), Cost::none()),
            array_map(WorkingCard::ofReview(...), $this->inBoardOrder(array_filter($running, static fn (Review $review): bool => BoardColumn::InReview === $review->column()))),
            $this->recentOutcomes($reviews),
            $this->tierLines($name),
            $this->openPullRequests->of($name),
            $this->landing->of($name),
        );
    }

    /**
     * @param array<int, Review> $reviews
     *
     * @return list<Review>
     */
    private function inBoardOrder(array $reviews): array
    {
        ksort($reviews);

        return array_values($reviews);
    }

    // The newest first, because the board orders its cards so and the owner reads what ended last.
    /**
     * @param array<int, Review> $reviews
     *
     * @return list<ProjectOutcome>
     */
    private function recentOutcomes(array $reviews): array
    {
        $ended = array_values(array_filter(array_map(static fn (Review $review): ?ReviewedRound => $review->lastCheckedRound(), array_values($this->newestChecked($reviews)))));

        return array_map(
            static fn (ReviewedRound $round): ProjectOutcome => new ProjectOutcome($round->title(), ReviewOutcome::of($round)?->plainWords() ?? 'Checked', $round->round),
            $ended,
        );
    }

    /**
     * @return list<TierLine>
     */
    private function tierLines(string $project): array
    {
        return array_map(function (Tier $tier) use ($project): TierLine {
            try {
                $resolved = $this->tiers->resolve($project, $tier);
            } catch (TierResolutionFailure $failure) {
                return new TierLine($tier->value, '-', $this->redactor->redact($failure->getMessage()));
            }

            return new TierLine($tier->value, $resolved->provider->value, $resolved->model);
        }, Tier::cases());
    }

    /**
     * @param array<int, Review> $reviews
     *
     * @return list<string>
     */
    // Only names the project filter lists too, because a card links to the filter's choice of its project; a failing head of any other project adds no card, because the filter runs on every page and would need one more read of the ledger for it.
    private function namesOf(array $reviews): array
    {
        return ProjectOrder::sorted([
            ...$this->configured->names(),
            ...array_map(static fn (Review $review): string => $review->project, $reviews),
        ]);
    }
}
